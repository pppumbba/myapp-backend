<?php

namespace App\Support\Assistant;

use App\Support\AiKey;
use App\Support\Integrations\OpenAiCompatible;
use Illuminate\Http\Client\ConnectionException;

/**
 * The assistant's tool loop on an OpenAI-style chat completions server: the same tools and rules
 * as on Claude (AssistantTools), in that API's shape. Each round the model may call tools; their
 * results go back until it answers in text, or MAX rounds pass.
 */
class OpenAiCompatibleChat
{
    /**
     * @param  list<array{role: string, content: string}>  $messages  the conversation, as text
     * @return ?string the reply, or null when it took too many rounds
     *
     * @throws AssistantCallFailed
     */
    public static function run(AiKey $key, string $system, AssistantTools $tools, array $messages, int $maxRounds): ?string
    {
        $definitions = array_map(fn (array $tool) => ['type' => 'function', 'function' => [
            'name' => $tool['name'], 'description' => $tool['description'], 'parameters' => $tool['inputSchema'],
        ]], AssistantTools::definitions());
        $messages = [['role' => 'system', 'content' => $system], ...$messages];

        for ($round = 0; $round < $maxRounds; $round++) {
            try {
                $response = OpenAiCompatible::http($key->key, 120)->post($key->baseUrl.'/chat/completions', [
                    'model' => $key->model, 'messages' => $messages, 'tools' => $definitions,
                ]);
            } catch (ConnectionException) {
                throw new AssistantCallFailed('unreachable', __('The AI server could not be reached.'));
            }
            if ($response->failed()) {
                $kind = match ($response->status()) {
                    401, 403 => 'refused',
                    429 => 'busy',
                    default => 'failed',
                };
                throw new AssistantCallFailed($kind, OpenAiCompatible::error($response->json(), $response->status()));
            }

            $message = $response->json('choices.0.message');
            if (! is_array($message)) {
                throw new AssistantCallFailed('failed', __('The AI server gave an answer the assistant can’t read.'));
            }
            $calls = array_values(array_filter((array) ($message['tool_calls'] ?? []), fn ($call) => is_array($call) && isset($call['function']['name'])));
            if ($calls === []) {
                return trim((string) ($message['content'] ?? ''));
            }

            // The turn goes back as it came, then one result per call.
            $messages[] = ['role' => 'assistant', 'content' => $message['content'] ?? null, 'tool_calls' => $calls];
            foreach ($calls as $i => $call) {
                $arguments = $call['function']['arguments'] ?? [];
                $input = is_array($arguments) ? $arguments : json_decode((string) $arguments, true);
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'] ?? 'call_'.$i,
                    'content' => is_array($input) ? $tools->run($call['function']['name'], $input) : json_encode(['error' => 'The arguments were not valid JSON.']),
                ];
            }
        }

        return null;
    }
}
