<?php

namespace App\Console\Commands;

use App\Models\AiConfiguration;
use App\Models\AiKnowledgeChunk;
use App\Models\AiPrompt;
use App\Models\FeatureFlag;
use App\Models\Tenant;
use App\Services\Ai\OllamaClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Whether Atlas can answer on this installation, and what stops it. Prints
 * counts and settings only: its output lands in deploy logs.
 */
class CheckAi extends Command
{
    protected $signature = 'ai:check {--ping : Also time a short reply from the model}';

    protected $description = 'Check that Atlas can answer: model server, model, prompt, switches and index';

    public function handle(OllamaClient $client): int
    {
        try {
            return $this->check($client);
        } catch (\Throwable $e) {
            Log::warning('ai:check failed', ['error' => $e->getMessage()]);
            $this->line('  FAIL  the check itself failed (see the application log)');

            return self::FAILURE;
        }
    }

    private function check(OllamaClient $client): int
    {
        $model = (string) config('services.ollama.default_model');
        $ok = true;
        $line = function (bool $pass, string $text) use (&$ok) {
            $ok = $ok && $pass;
            $this->line(($pass ? '  ok    ' : '  FAIL  ').$text);
        };

        try {
            $models = $client->models();
            $line(true, 'model server answers');
            $line(in_array($model, $models, true) || in_array("{$model}:latest", $models, true), "model {$model} is installed");
        } catch (\Throwable) {
            $line(false, 'model server does not answer (OLLAMA_BASE_URL)');
        }

        $prompt = AiPrompt::query()->whereNull('tenant_id')->where('key', 'atlas.chat')->where('is_active', true)->max('version');
        $line($prompt !== null, 'Atlas prompt '.($prompt ? "version {$prompt}" : 'missing: run AiPromptSeeder'));
        $line(FeatureFlag::withoutGlobalScopes()->where('key', 'ai-atlas')->where('is_enabled', true)->exists(), 'feature flag ai-atlas is on');

        $enabled = AiConfiguration::withoutGlobalScopes()->where('capability_key', 'atlas.chat')->where('is_enabled', true)->distinct()->count('tenant_id');
        $line($enabled > 0, "Atlas enabled for {$enabled} of ".Tenant::count().' organisation(s) (Administration, AI governance)');

        $chunks = AiKnowledgeChunk::withoutGlobalScopes()->count();
        $stale = AiKnowledgeChunk::withoutGlobalScopes()->where('is_stale', true)->count();
        $line($chunks > 0, "{$chunks} indexed passage(s), {$stale} out of date".($chunks ? '' : ': run ai:reindex --all'));

        if ($this->option('ping')) {
            try {
                $reply = $client->chat(['model' => $model, 'stream' => false, 'messages' => [['role' => 'user', 'content' => 'Reply with OK.']], 'options' => ['num_predict' => 5]]);
                $line(true, "model replied in {$reply['latency_ms']} ms");
            } catch (\Throwable $e) {
                $line(false, 'model did not reply ('.class_basename($e).')');
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
