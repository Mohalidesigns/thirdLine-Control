<?php

namespace App\Console\Commands;

use App\Models\ControlException;
use App\Models\MonitoringFinding;
use App\Services\AuditTrailService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Before monitoring rules learned to update the exception they already
 * raised, every failing run opened a new one. This closes those copies:
 * per tenant + rule + control it keeps the oldest open exception, moves the
 * later runs' findings onto it, and closes the rest as Superseded.
 *
 * Dry run unless --apply is given.
 */
class DedupeMonitoringExceptions extends Command
{
    protected $signature = 'atheris:dedupe-monitoring-exceptions
        {--apply : Close the duplicates. Without it, only report what would change}
        {--tenant= : Limit to one tenant id}';

    protected $description = 'Close duplicate open exceptions raised by the same monitoring rule on the same control, keeping the oldest';

    public function handle(AuditTrailService $audit): int
    {
        $apply = (bool) $this->option('apply');

        $groups = ControlException::withoutGlobalScopes()
            ->where('source_type', 'Monitoring')
            ->whereNotNull('monitoring_rule_id')
            ->whereIn('status', ControlException::OPEN_STATUSES)
            ->when($this->option('tenant'), fn ($q, $t) => $q->where('tenant_id', (int) $t))
            ->orderBy('id')
            ->get()
            ->groupBy(fn (ControlException $e) => implode(':', [$e->tenant_id, $e->monitoring_rule_id, $e->control_id ?? 'none']))
            ->filter(fn (Collection $group) => $group->count() > 1);

        if ($groups->isEmpty()) {
            $this->info('No duplicate open monitoring exceptions found.');

            return self::SUCCESS;
        }

        $rows = [];
        $closed = 0;

        foreach ($groups as $group) {
            /** @var ControlException $keep */
            $keep = $group->first();
            $duplicates = $group->slice(1);

            $rows[] = [
                $keep->tenant_id,
                $keep->monitoring_rule_id,
                $keep->control_id ?? '—',
                $keep->reference,
                $duplicates->count(),
                $duplicates->pluck('reference')->implode(', '),
            ];

            if ($apply) {
                DB::transaction(fn () => $this->merge($keep, $duplicates, $audit));
            }

            $closed += $duplicates->count();
        }

        $this->table(['Tenant', 'Rule', 'Control', 'Keep', 'Duplicates', 'References'], $rows);

        if ($apply) {
            $this->info("Closed {$closed} duplicate exception(s) across {$groups->count()} rule/control group(s).");
        } else {
            $this->warn("Dry run: {$closed} duplicate exception(s) across {$groups->count()} group(s) would be closed. Re-run with --apply to close them.");
        }

        return self::SUCCESS;
    }

    /** @param Collection<int, ControlException> $duplicates */
    private function merge(ControlException $keep, Collection $duplicates, AuditTrailService $audit): void
    {
        $latest = $duplicates->last();

        foreach ($duplicates as $duplicate) {
            $before = ['status' => $duplicate->status, 'closure_type' => $duplicate->closure_type];
            $note = "Duplicate of {$keep->reference}: raised again by the same monitoring rule on the same control while {$keep->reference} was still open. Closed by duplicate cleanup; its findings now sit on {$keep->reference}.";

            MonitoringFinding::withoutGlobalScopes()
                ->where('exception_id', $duplicate->id)
                ->update(['exception_id' => $keep->id]);

            $duplicate->update([
                'status' => 'Verified-Closed',
                'closure_type' => 'Superseded',
                'closure_notes' => $note,
                'is_overdue' => false,
            ]);

            $duplicate->logActivity('Status Change', $before['status'], 'Verified-Closed', $note);

            $audit->record(
                'closed_as_duplicate',
                $duplicate,
                $before,
                ['status' => 'Verified-Closed', 'closure_type' => 'Superseded', 'kept_exception' => $keep->reference],
                $note,
                false,
            );
        }

        $keep->update([
            'title' => $latest->title,
            'description' => $latest->description,
            'last_monitoring_run_id' => max(
                (int) $keep->last_monitoring_run_id,
                (int) $duplicates->max(fn ($d) => $d->last_monitoring_run_id ?? $d->source_id),
            ),
            'last_seen_at' => $duplicates->max(fn ($d) => $d->last_seen_at ?? $d->created_at),
            'occurrence_count' => (int) $keep->occurrence_count + (int) $duplicates->sum(fn ($d) => max(1, (int) $d->occurrence_count)),
        ]);

        $keep->logActivity('Comment', null, null, sprintf(
            'Merged %d duplicate exception(s) raised by later runs of the same monitoring rule: %s.',
            $duplicates->count(),
            $duplicates->pluck('reference')->implode(', '),
        ));

        $audit->record(
            'merged_monitoring_duplicates',
            $keep,
            null,
            ['closed' => $duplicates->pluck('reference')->all()],
            "Kept as the open exception for its monitoring rule; {$duplicates->count()} duplicate(s) closed.",
            false,
        );
    }
}
