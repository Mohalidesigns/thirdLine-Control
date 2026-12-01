<?php

namespace App\Http\Controllers;

use App\Http\Requests\AiAssistRequest;
use App\Models\AiKnowledgeChunk;
use App\Models\User;
use App\Services\Ai\AiDraft;
use App\Services\Ai\AiService;
use App\Services\Ai\Exceptions\AiException;
use App\Services\Ai\OllamaClient;
use App\Services\Ai\RetrievalService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Atlas, the conversational assistant (§C.6 #9).
 *
 * A separate controller from AiAssistController because the drawer is a
 * different interaction: no subject, no accept/reject, and the conversation
 * lives in the browser rather than in a table. Deliberately so — persisting
 * chat history server-side would create a second store of tenant questions
 * alongside ai_interactions, with its own retention question and no
 * governance benefit. Each interaction is already audited individually.
 */
class AtlasController extends Controller
{
    public function __construct(private AiService $ai) {}

    /**
     * Streamed only so the connection is not idle: a proxy gives up on a
     * silent upstream long before a small model on a CPU has finished. The
     * blanks sent meanwhile are legal before JSON. The status line has gone
     * by then, so a failure is said in the body.
     */
    public function ask(AiAssistRequest $request): StreamedResponse
    {
        $user = $request->user();
        $input = $request->validated();

        return response()->stream(function () use ($user, $input) {
            set_time_limit(0);
            $last = time();

            app()->instance(OllamaClient::HEARTBEAT, function () use (&$last) {
                if (time() - $last >= 5) {
                    $last = time();
                    echo ' ';
                    $this->flush();
                }
            });

            try {
                $body = $this->answer($user, $input);
            } catch (AiException $e) {
                $body = ['error' => true, 'message' => $e->userMessage(), 'status' => $e->status()];
            } catch (\Throwable $e) {
                report($e);
                $body = ['error' => true, 'message' => 'Atlas could not answer that.', 'status' => 'Failed'];
            } finally {
                app()->forgetInstance(OllamaClient::HEARTBEAT);
            }

            echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
        }, 200, ['Content-Type' => 'application/json', 'X-Accel-Buffering' => 'no', 'Cache-Control' => 'no-store']);
    }

    private function flush(): void
    {
        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }

    private function answer(User $user, array $input): array
    {
        $draft = $this->ai->run('atlas.chat', $user, $input);
        $preview = $draft->preview();
        $content = (array) ($preview['content'] ?? []);

        $insufficient = (bool) ($preview['insufficient_context'] || ($content['insufficient_context'] ?? false));

        return [
            'interaction_id' => $preview['interaction_id'],
            // The explicit "I don't have that". Rendered as its own state in
            // the drawer, never as prose the user might read as an answer.
            'insufficient_context' => $insufficient,
            // Not sent when withheld: a page cannot show what it never had.
            'answer' => $insufficient ? '' : (string) ($content['answer'] ?? ''),
            'related' => $insufficient ? $this->related($user, $draft) : [],
            'citations' => $preview['citations'],
            'confidence' => $preview['confidence'],
            'low_confidence' => $preview['low_confidence'],
            'suggested_actions' => array_values(array_filter(
                (array) ($content['suggested_actions'] ?? []),
                'is_string',
            )),
        ];
    }

    /** The records the search found, for the reader to judge instead. */
    private function related(User $user, AiDraft $draft): array
    {
        return collect($draft->interaction->retrieved_context ?? [])
            ->unique(fn (array $hit) => "{$hit['type']}:{$hit['id']}")->take(5)
            ->map(function (array $hit) use ($user) {
                $chunk = AiKnowledgeChunk::withoutGlobalScopes()->where('tenant_id', $user->tenant_id)
                    ->permittedTo(app(RetrievalService::class)->permissionsFor($user))
                    ->where('source_type', $hit['type'])->where('source_id', $hit['id'])->first();

                return $chunk ? [
                    'record_type' => $hit['type'], 'record_id' => $hit['id'], 'reference' => $chunk->metadata['reference'] ?? null,
                    'label' => $chunk->title, 'title' => $chunk->title, 'route' => config("ai.retrieval.sources.{$hit['type']}.route"),
                ] : null;
            })->filter()->values()->all();
    }
}
