<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\CustomerSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The company's Canva, through its own Canva Connect integration (Canva developer portal: client
 * id and secret, our callback as its redirect URL). An admin signs in once (Connect, OAuth with
 * PKCE); the refresh token is kept encrypted with the other secrets and rotates on every use.
 * Exports designs as PNG, JPG or PDF, and fills brand templates (Canva Enterprise) from records.
 * Exports, autofills and uploads are jobs at Canva: started, then asked until done.
 */
class Canva extends Provider implements DesignProvider
{
    private const API = 'https://api.canva.com/rest/v1';

    private const AUTHORIZE = 'https://www.canva.com/api/oauth/authorize';

    public const SCOPES = 'profile:read design:meta:read design:content:read design:content:write brandtemplate:meta:read brandtemplate:content:read asset:read asset:write';

    /** How many times a job is asked about, one second apart. */
    private const JOB_TRIES = 45;

    public function key(): string
    {
        return 'canva';
    }

    public function kind(): string
    {
        return 'design';
    }

    public function label(): string
    {
        return 'Canva';
    }

    public function description(): string
    {
        return 'Bring Canva designs in as pictures or PDFs, and fill brand templates from records.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true, 'help' => 'From your integration in Canva’s developer portal (Your integrations).'],
            ['key' => 'client_secret', 'label' => 'Client secret', 'type' => 'secret', 'required' => true],
            ['key' => 'redirect_url', 'label' => 'Redirect URL', 'type' => 'readonly', 'help' => 'Add this under Authentication → Authorized redirects, and give the integration the design, brand template, asset and profile scopes.'],
            ['key' => 'connected_as', 'label' => 'Connected as', 'type' => 'readonly', 'help' => 'Filled in after Connect to Canva.'],
        ];
    }

    public function keptSecrets(): array
    {
        return ['refresh_token'];
    }

    public function check(array $settings, array $secrets): array
    {
        return [[...$settings, 'redirect_url' => self::redirectUrl()], []];
    }

    public static function redirectUrl(): string
    {
        return url('/api/canva/callback');
    }

    public function test(Integration $integration, ?string $to): string
    {
        $name = $this->call($integration, 'get', '/users/me/profile')->json('profile.display_name');

        return __('Connected to Canva as :name.', ['name' => $name ?: '—']);
    }

    public function formats(): array
    {
        return ['png', 'jpg', 'pdf'];
    }

    // ------------------------------------------------------------------ sign-in

    /** Where Connect sends the admin: Canva's consent page, back to our callback with $state. */
    public function authorizeUrl(Integration $integration, string $state, string $verifier): string
    {
        throw_unless($integration->setting('client_id'), RuntimeException::class, __('Add the Client ID first.'));

        return self::AUTHORIZE.'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $integration->setting('client_id'),
            'redirect_uri' => self::redirectUrl(),
            'scope' => self::SCOPES,
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 's256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Back from Canva with a code: keeps the refresh token and who signed in. */
    public function connect(Integration $integration, string $code, string $verifier): string
    {
        $tokens = $this->token($integration, ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => self::redirectUrl()]);
        $name = (string) ($this->call($integration, 'get', '/users/me/profile', [], $tokens['access_token'])->json('profile.display_name') ?? '');
        $integration->forceFill(['settings' => [...($integration->settings ?? []), 'connected_as' => $name !== '' ? $name : null]])->save();

        return $name;
    }

    /**
     * Asks Canva for tokens and keeps the refresh token (Canva hands a new one each time and the
     * old one stops working) and the access token for its few hours.
     *
     * @return array{access_token: string}
     */
    private function token(Integration $integration, array $grant): array
    {
        $secret = $integration->secret('client_secret');
        throw_unless($secret && $integration->setting('client_id'), RuntimeException::class, __('Add the Client ID and secret first.'));
        try {
            $response = Http::timeout(30)->asForm()->acceptJson()->withBasicAuth((string) $integration->setting('client_id'), $secret)
                ->post(self::API.'/oauth/token', $grant);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Canva could not be reached.'));
        }
        if ($response->failed() || ! $response->json('access_token')) {
            $message = $response->json('error_description') ?: $response->json('message') ?: $response->json('error') ?: $response->status();
            throw new RuntimeException(__('Canva refused the sign-in: :message. Press Connect to Canva again.', ['message' => Str::limit((string) $message, 200)]));
        }
        $secrets = (array) ($integration->secrets ?? []);
        $secrets['refresh_token'] = (string) ($response->json('refresh_token') ?: ($secrets['refresh_token'] ?? ''));
        $integration->forceFill(['secrets' => $secrets])->save();
        Cache::put($this->cacheKey($integration), (string) $response->json('access_token'), max(60, (int) $response->json('expires_in', 14400) - 120));

        return ['access_token' => (string) $response->json('access_token')];
    }

    private function accessToken(Integration $integration): string
    {
        $cached = Cache::get($this->cacheKey($integration));
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        // One refresh at a time: the refresh token works once.
        return Cache::lock($this->cacheKey($integration).':refresh', 20)->block(20, function () use ($integration) {
            $cached = Cache::get($this->cacheKey($integration));
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
            $integration->refresh();
            $refresh = $integration->secret('refresh_token');
            throw_unless($refresh, RuntimeException::class, __('Canva is not connected yet: press Connect to Canva on the Integrations page.'));

            return $this->token($integration, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh])['access_token'];
        });
    }

    private function cacheKey(Integration $integration): string
    {
        return 'canva_token:'.(CustomerSchema::current()?->id ?? 0).':'.$integration->id;
    }

    // ------------------------------------------------------------------ designs

    /**
     * The designs the signed-in person can see, newest change first, by title.
     *
     * @return array{items: list<array{id: string, title: string, thumbnail: ?string, pages: ?int, edit_url: ?string}>, continuation: ?string}
     */
    public function designs(Integration $integration, ?string $query, ?string $continuation): array
    {
        $answer = $this->call($integration, 'get', '/designs', array_filter(['query' => $query ?: null, 'continuation' => $continuation ?: null, 'sort_by' => 'modified_descending']))->json();

        return [
            'items' => array_map(fn (array $d) => [
                'id' => (string) $d['id'], 'title' => (string) ($d['title'] ?? ''), 'thumbnail' => $d['thumbnail']['url'] ?? null,
                'pages' => isset($d['page_count']) ? (int) $d['page_count'] : null, 'edit_url' => $d['urls']['edit_url'] ?? null,
            ], array_values(array_filter((array) ($answer['items'] ?? []), 'is_array'))),
            'continuation' => $answer['continuation'] ?? null,
        ];
    }

    /** $node: the page number (1 when empty). */
    public function render(Integration $integration, string $key, ?string $node, string $format, ?float $scale): array
    {
        $format = in_array($format, $this->formats(), true) ? $format : 'png';
        $page = max(1, (int) ($node ?: 1));
        $links = $this->export($integration, $key, $format, $format === 'pdf' ? null : [$page]);
        throw_unless($links, RuntimeException::class, __('Canva made no file for that design.'));

        return $this->download($links[0]);
    }

    /**
     * Exports a design (all pages, or these) and hands back Canva's download links (they last a day).
     *
     * @param  list<int>|null  $pages
     * @return list<string>
     */
    public function export(Integration $integration, string $designId, string $format, ?array $pages = null): array
    {
        $type = ['type' => $format === 'jpg' ? 'jpg' : $format];
        if ($format === 'jpg') {
            $type['quality'] = 90;
        }
        if ($pages) {
            $type['pages'] = $pages;
        }
        $job = $this->call($integration, 'post', '/exports', ['design_id' => $designId, 'format' => $type])->json('job');
        $job = $this->wait($integration, '/exports/', (array) $job);

        return array_values(array_filter((array) ($job['urls'] ?? []), 'is_string'));
    }

    // ------------------------------------------------------------------ brand templates

    /** @return array{items: list<array{id: string, title: string, thumbnail: ?string}>, continuation: ?string} */
    public function templates(Integration $integration, ?string $continuation): array
    {
        $answer = $this->call($integration, 'get', '/brand-templates', array_filter(['continuation' => $continuation ?: null, 'dataset' => 'non_empty']))->json();

        return [
            'items' => array_map(fn (array $t) => ['id' => (string) $t['id'], 'title' => (string) ($t['title'] ?? ''), 'thumbnail' => $t['thumbnail']['url'] ?? null],
                array_values(array_filter((array) ($answer['items'] ?? []), 'is_array'))),
            'continuation' => $answer['continuation'] ?? null,
        ];
    }

    /**
     * The fields a brand template fills, by name: text or image (charts are not filled here).
     *
     * @return array<string, string>
     */
    public function dataset(Integration $integration, string $templateId): array
    {
        $fields = (array) ($this->call($integration, 'get', '/brand-templates/'.rawurlencode($templateId).'/dataset')->json('dataset') ?? []);

        return collect($fields)->filter(fn ($f) => is_array($f) && in_array($f['type'] ?? '', ['text', 'image'], true))->map(fn ($f) => (string) $f['type'])->all();
    }

    /**
     * A new design from a brand template with these values; its id and edit link.
     *
     * @param  array<string, array{type: string}>  $data
     * @return array{id: string, url: ?string}
     */
    public function autofill(Integration $integration, string $templateId, array $data, ?string $title): array
    {
        $job = $this->call($integration, 'post', '/autofills', array_filter(['brand_template_id' => $templateId, 'title' => $title ? Str::limit($title, 250, '') : null, 'data' => (object) $data]))->json('job');
        $job = $this->wait($integration, '/autofills/', (array) $job);
        $design = (array) ($job['result']['design'] ?? []);
        throw_unless(! empty($design['id']), RuntimeException::class, __('Canva made no design from the template.'));

        return ['id' => (string) $design['id'], 'url' => $design['urls']['edit_url'] ?? $design['url'] ?? null];
    }

    /** Puts a picture in the company's Canva uploads; its asset id, for an image field. */
    public function upload(Integration $integration, string $bytes, string $name): string
    {
        $job = $this->call($integration, 'post-bytes', '/asset-uploads', ['bytes' => $bytes, 'name' => $name])->json('job');
        $job = $this->wait($integration, '/asset-uploads/', (array) $job);
        throw_unless(! empty($job['asset']['id']), RuntimeException::class, __('Canva did not take the picture :name.', ['name' => $name]));

        return (string) $job['asset']['id'];
    }

    // ------------------------------------------------------------------ calls

    /** Asks about a job until it succeeds; a failure throws with Canva's reason. */
    private function wait(Integration $integration, string $path, array $job): array
    {
        for ($try = 0; ($job['status'] ?? '') === 'in_progress' && $try < self::JOB_TRIES; $try++) {
            Sleep::for(1)->second();
            $job = (array) $this->call($integration, 'get', $path.rawurlencode((string) ($job['id'] ?? '')))->json('job');
        }
        if (($job['status'] ?? '') === 'failed') {
            throw new RuntimeException('Canva: '.($job['error']['message'] ?? $job['error']['code'] ?? __('the job failed')));
        }
        throw_unless(($job['status'] ?? '') === 'success', RuntimeException::class, __('Canva is taking too long; try again in a minute.'));

        return $job;
    }

    /** @return array{bytes: string, mime: string} */
    public function download(string $link): array
    {
        throw_unless(str_starts_with($link, 'https://'), RuntimeException::class, __('Canva answered with an unexpected link.'));
        try {
            $response = Http::timeout(120)->get($link);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Canva could not be reached.'));
        }
        throw_unless($response->successful(), RuntimeException::class, 'Canva: '.$response->status());

        return ['bytes' => $response->body(), 'mime' => strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0])) ?: 'application/octet-stream'];
    }

    /** $method get, post (JSON) or post-bytes ($body: bytes and name). */
    private function call(Integration $integration, string $method, string $path, array $body = [], ?string $token = null): Response
    {
        return $integration->track(function () use ($integration, $method, $path, $body, $token) {
            $http = Http::timeout(60)->acceptJson()->withToken($token ?? $this->accessToken($integration));
            try {
                $response = match ($method) {
                    'get' => $http->get(self::API.$path, $body),
                    'post-bytes' => $http->withHeaders(['Asset-Upload-Metadata' => json_encode(['name_base64' => base64_encode(Str::limit($body['name'], 50, ''))])])
                        ->withBody($body['bytes'], 'application/octet-stream')->post(self::API.$path),
                    default => $http->post(self::API.$path, $body),
                };
            } catch (ConnectionException) {
                throw new RuntimeException(__('Canva could not be reached.'));
            }
            if ($response->failed()) {
                if ($response->status() === 401) {
                    Cache::forget($this->cacheKey($integration));
                }
                $message = $response->json('message') ?: $response->json('code') ?: (string) $response->status();
                throw new RuntimeException(match ($response->status()) {
                    401 => __('Canva no longer accepts the sign-in: press Connect to Canva again.'),
                    403 => __('Canva refused (403): :message. Brand templates and autofill need Canva Enterprise, and the integration needs the scopes.', ['message' => Str::limit((string) $message, 200)]),
                    429 => __('Canva asks to slow down; try again in a minute.'),
                    default => 'Canva: '.Str::limit((string) $message, 300),
                });
            }

            return $response;
        });
    }
}
