<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A chat service's incoming webhook (kept as a secret): posts to the one channel it was made for,
 * so the outbox's chat is not used. A long message goes in parts no longer than the service takes.
 */
abstract class WebhookChat extends Provider implements ChatProvider
{
    /** Why the webhook address can't be used, or null. */
    abstract protected function urlProblem(string $url): ?string;

    /** @return array<string, mixed> The request body for one part of a message. */
    abstract protected function payload(string $text): array;

    /** The longest part the service takes, in characters. */
    abstract protected function limit(): int;

    /** The id of the posted message, when the service gives one. */
    protected function messageId(Response $response): ?string
    {
        return null;
    }

    /** The address to post to (a service may add options to it). */
    protected function postUrl(string $url): string
    {
        return $url;
    }

    public function fields(): array
    {
        return [['key' => 'webhook_url', 'label' => 'Webhook URL', 'type' => 'secret', 'required' => true, 'placeholder' => $this->placeholder(), 'help' => $this->help()]];
    }

    abstract protected function placeholder(): string;

    abstract protected function help(): string;

    public function check(array $settings, array $secrets): array
    {
        $url = trim((string) ($secrets['webhook_url'] ?? ''));
        // The saved one when left empty on an edit (the controller merges it in).
        if ($url !== '' && ($problem = $this->urlProblem($url))) {
            return [$settings, ['secrets.webhook_url' => $problem]];
        }

        return [$settings, []];
    }

    public function test(Integration $integration, ?string $to): string
    {
        $this->post($integration, null, __('Test message from :app: your :service integration works.', ['app' => config('app.name'), 'service' => $this->label()]));

        return __('Sent. Look for the message in the channel.');
    }

    public function post(Integration $integration, ?string $chat, string $text): ?string
    {
        $url = trim((string) $integration->secret('webhook_url'));
        if ($problem = $this->urlProblem($url)) {
            throw new RuntimeException($problem);
        }
        $id = null;
        foreach (self::parts($text, $this->limit()) as $part) {
            try {
                $response = Http::timeout(15)->acceptJson()->asJson()->withoutRedirecting()->post($this->postUrl($url), $this->payload($part));
            } catch (ConnectionException) {
                throw new RuntimeException(__(':service could not be reached.', ['service' => $this->label()]));
            }
            throw_unless($response->successful(), RuntimeException::class, $this->label().': '.Str::limit($response->body() ?: (string) $response->status(), 200));
            $id ??= $this->messageId($response);
        }

        return $id;
    }

    /**
     * A message cut into parts of at most $limit characters, at line breaks where it can.
     *
     * @return list<string>
     */
    public static function parts(string $text, int $limit): array
    {
        $parts = [];
        $text = trim($text);
        while (mb_strlen($text) > $limit) {
            $cut = mb_strrpos(mb_substr($text, 0, $limit), "\n");
            $cut = $cut !== false && $cut > $limit / 2 ? $cut : $limit;
            $parts[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }
        $parts[] = $text;

        return $parts;
    }

    /** Whether the address is https on one of these hosts (or their subdomains). */
    protected static function onHosts(string $url, array $hosts): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (strtolower($parts['scheme'] ?? '') !== 'https' || $host === '') {
            return false;
        }

        return collect($hosts)->contains(fn ($h) => $host === $h || str_ends_with($host, '.'.$h));
    }
}
