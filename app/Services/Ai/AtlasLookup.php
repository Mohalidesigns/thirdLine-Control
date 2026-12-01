<?php

namespace App\Services\Ai;

use App\Models\Control;
use App\Models\ControlException;
use App\Models\Incident;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Questions about the state of the registers — which, how many, overdue,
 * untested — answered from the registers themselves.
 *
 * Retrieval finds text that reads like the question. It cannot count, and it
 * cannot see that something is absent, so a language model given a dozen
 * records will make up the rest. Nothing here is generated: the question is
 * either understood completely, word for word, or left to retrieval.
 */
class AtlasLookup
{
    private const LISTED = 10;

    private const FILLER = [
        'a', 'an', 'and', 'any', 'are', 'all', 'at', 'been', 'by', 'can', 'currently', 'do', 'does', 'did', 'for', 'give', 'had', 'has',
        'have', 'how', 'i', 'in', 'is', 'list', 'many', 'me', 'now', 'of', 'on', 'our', 'please', 'show', 'tell', 'that', 'the',
        'their', 'them', 'there', 'this', 'to', 'us', 'were', 'what', 'which', 'with', 'we', 'you', 'number', 'count', 'current', 'yet',
        'today', 'it', 'its', 'still', 'was',
    ];

    private const NEGATIVE = ['no', 'not', 'without', 'lack', 'lacking', 'missing', 'never', 'havent', 'hasnt', 'arent', 'isnt'];

    private const SEVERITY = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];

    /** @return array{answer: string, citations: array<int, array<string, mixed>>}|null null = not a question this understands */
    public function answer(User $user, string $question): ?array
    {
        $words = collect(preg_split('/[^a-z]+/', str_replace(["'", '’'], '', mb_strtolower($question)), -1, PREG_SPLIT_NO_EMPTY))
            ->diff(self::FILLER)->unique()->values();

        foreach (['control', 'exception', 'risk', 'incident'] as $type) {
            if ($words->contains($type) || $words->contains("{$type}s")) {
                $rest = $words->diff([$type, "{$type}s"])->values();
                $found = $user->can("view {$type}s") ? $this->{$type.'s'}($user, $rest) : null;

                return $found === null ? null : $this->write($user, $type, ...$found);
            }
        }

        return null;
    }

    /** @return array{0: string, 1: Builder}|null */
    private function controls(User $user, Collection $words): ?array
    {
        $query = Control::withoutGlobalScope('tenant')->where('tenant_id', $user->tenant_id)
            ->where('is_template', false)->where('status', 'Active');
        $noun = 'active '.$this->flag($query, $words, 'icfr', 'is_icfr', 'ICFR ').$this->flag($query, $words, 'key', 'is_key_control', 'key ').'control(s)';
        $words = $words->diff(['key', 'icfr', 'active'])->values();
        $negative = $words->intersect(self::NEGATIVE)->isNotEmpty();
        $rest = $words->diff(self::NEGATIVE)->values();
        $tests = ['test', 'tests', 'tested', 'testing', 'untested'];

        if ($rest->isEmpty() && ! $negative) {
            return [$noun, $query];
        }

        if ($rest->intersect($tests)->isNotEmpty() && ($negative || $rest->contains('untested'))
            && $rest->diff([...$tests, 'quarter', 'month', 'year'])->isEmpty()) {
            $start = match (true) {
                $rest->contains('month') => now()->startOfMonth(),
                $rest->contains('year') => now()->startOfYear(),
                default => now()->startOfQuarter(),
            };

            return [
                "{$noun} with no test submitted since {$start->format('j F Y')}",
                $query->whereDoesntHave('testInstances', fn ($q) => $q->withoutGlobalScope('tenant')->where('submitted_at', '>=', $start)),
            ];
        }

        if ($negative && $rest->intersect(['owner', 'owners'])->isNotEmpty() && $rest->diff(['owner', 'owners', 'assigned'])->isEmpty()) {
            return ["{$noun} with no owner assigned", $query->whereNull('owner_id')];
        }

        if (! $negative && $rest->intersect(['ineffective', 'failing'])->isNotEmpty() && $rest->diff(['ineffective', 'failing', 'rated'])->isEmpty()) {
            return ["{$noun} rated ineffective or partially effective", $query->whereIn('operating_effectiveness', ['Ineffective', 'Partially Effective'])];
        }

        return null;
    }

    /** @return array{0: string, 1: Builder}|null */
    private function exceptions(User $user, Collection $words): ?array
    {
        $query = ControlException::withoutGlobalScope('tenant')->where('tenant_id', $user->tenant_id)->open();
        $severity = $this->severity($query, $words);
        $rest = $words->diff(array_keys(self::SEVERITY))->diff(['severity', 'open', 'outstanding'])->values();

        return match (true) {
            $rest->isEmpty() => ["open {$severity}exception(s)", $query],
            $rest->diff(['overdue', 'late'])->isEmpty() => ["overdue {$severity}exception(s)", $query->where('is_overdue', true)],
            default => null,
        };
    }

    /** @return array{0: string, 1: Builder}|null */
    private function risks(User $user, Collection $words): ?array
    {
        $query = Risk::withoutGlobalScope('tenant')->where('tenant_id', $user->tenant_id)->active();
        $negative = $words->intersect(self::NEGATIVE)->isNotEmpty();
        $rest = $words->diff(self::NEGATIVE)->diff(['active'])->values();

        return match (true) {
            $rest->isEmpty() && ! $negative => ['active risk(s)', $query],
            $rest->diff(['assessed', 'assessment', 'unassessed', 'scored'])->isEmpty() && ($negative || $rest->contains('unassessed')) => ['active risk(s) not yet assessed', $query->unassessed()],
            default => null,
        };
    }

    /** @return array{0: string, 1: Builder}|null */
    private function incidents(User $user, Collection $words): ?array
    {
        $query = Incident::withoutGlobalScope('tenant')->where('tenant_id', $user->tenant_id)->open();
        $severity = $this->severity($query, $words);

        return $words->diff(array_keys(self::SEVERITY))->diff(['severity', 'open', 'outstanding'])->isEmpty()
            ? ["open {$severity}incident(s)", $query] : null;
    }

    private function flag(Builder $query, Collection $words, string $word, string $column, string $label): string
    {
        if (! $words->contains($word)) {
            return '';
        }

        $query->where($column, true);

        return $label;
    }

    private function severity(Builder $query, Collection $words): string
    {
        $chosen = array_values(array_intersect_key(self::SEVERITY, array_flip($words->all())));

        if ($chosen === []) {
            return '';
        }

        $query->whereIn('severity', $chosen);

        return mb_strtolower(implode(' or ', $chosen)).'-severity ';
    }

    /** Filtered by the same policy that opens the record. */
    private function write(User $user, string $type, string $what, Builder $query): array
    {
        $reference = match ($type) {
            'control' => 'control_ref', 'risk' => 'code', 'incident' => 'incident_ref', default => 'reference'
        };
        $records = $query->orderBy($reference)->get()->filter(fn (Model $r) => $user->can('view', $r))->values();
        $listed = $records->take(self::LISTED);
        $answer = $records->isEmpty() ? "None. There are no {$what} that you can open." : "{$records->count()} {$what} that you can open:\n"
            .$listed->map(fn (Model $r) => "- {$r->{$reference}} {$r->title}")->implode("\n")
            .($records->count() > self::LISTED ? "\nThe first ".self::LISTED.' are listed.' : '');

        return [
            'answer' => $answer,
            'citations' => $listed->map(fn (Model $r) => [
                'record_type' => $type,
                'record_id' => $r->getKey(),
                'label' => config("ai.retrieval.sources.{$type}.label", $type),
                'reference' => $r->{$reference},
                'title' => null,
                'route' => config("ai.retrieval.sources.{$type}.route"),
                'claim' => null,
            ])->all(),
        ];
    }
}
