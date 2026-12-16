<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The company's Figma, through a personal access token with file read access: lists a file's
 * frames, renders one as PNG, JPG or PDF (Figma's own image links last 30 days, so
 * DesignImports keeps a copy), and reads a frame's layers for turning it into a drawing.
 */
class Figma extends Provider implements DesignProvider
{
    private const API = 'https://api.figma.com/v1';

    /** Frame-like layers a file's pages hold at the top, offered as pictures. */
    public const FRAME_TYPES = ['FRAME', 'COMPONENT', 'COMPONENT_SET', 'INSTANCE', 'SECTION', 'GROUP'];

    public function key(): string
    {
        return 'figma';
    }

    public function kind(): string
    {
        return 'design';
    }

    public function label(): string
    {
        return 'Figma';
    }

    public function description(): string
    {
        return 'Place Figma frames as pictures, or turn them into drawings.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'access_token', 'label' => 'Access token', 'type' => 'secret', 'required' => true, 'help' => 'Figma → Settings → Security → Personal access tokens, with read access to file content. Files the token’s owner can open can be imported.'],
        ];
    }

    public function test(Integration $integration, ?string $to): string
    {
        $me = $this->call($integration, '/me')->json();

        return __('Signed in to Figma as :name.', ['name' => $me['handle'] ?? $me['email'] ?? '']);
    }

    public function formats(): array
    {
        return ['png', 'jpg', 'pdf'];
    }

    /**
     * The file key and frame id (as the API writes it, 1:2) in a Figma link:
     * figma.com/file/KEY/…, /design/KEY/… or /proto/KEY/…, ?node-id=1-2.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function parseLink(string $link): array
    {
        $link = trim($link);
        if (preg_match('~^[A-Za-z0-9]{10,64}$~', $link)) {
            return [$link, null];
        }
        throw_unless(preg_match('~figma\.com/(?:file|design|proto|board)/([A-Za-z0-9]{10,64})~', $link, $m), RuntimeException::class, __('That is not a Figma file link.'));
        $node = null;
        $query = parse_url($link, PHP_URL_QUERY);
        if (is_string($query)) {
            parse_str($query, $params);
            $id = is_string($params['node-id'] ?? null) ? $params['node-id'] : null;
            $node = $id !== null && preg_match('~^\d+[-:]\d+$~', $id) ? str_replace('-', ':', $id) : null;
        }

        return [$m[1], $node];
    }

    /**
     * The file's name and the frames at the top of its pages, with small previews (Figma's links).
     *
     * @return array{name: string, frames: list<array{id: string, name: string, page: string, width: int, height: int, thumbnail: ?string}>}
     */
    public function frames(Integration $integration, string $fileKey): array
    {
        $file = $this->call($integration, "/files/{$fileKey}", ['depth' => 2])->json();
        $frames = [];
        foreach ((array) ($file['document']['children'] ?? []) as $page) {
            foreach ((array) ($page['children'] ?? []) as $node) {
                if (! in_array($node['type'] ?? '', self::FRAME_TYPES, true) || ($node['visible'] ?? true) === false) {
                    continue;
                }
                $box = (array) ($node['absoluteBoundingBox'] ?? []);
                $frames[] = [
                    'id' => (string) $node['id'], 'name' => (string) ($node['name'] ?? ''), 'page' => (string) ($page['name'] ?? ''),
                    'width' => (int) round($box['width'] ?? 0), 'height' => (int) round($box['height'] ?? 0), 'thumbnail' => null,
                ];
                if (count($frames) >= 200) {
                    break 2;
                }
            }
        }
        // Previews for the first ones, in one call.
        $first = array_slice(array_column($frames, 'id'), 0, 60);
        if ($first) {
            $images = (array) ($this->call($integration, "/images/{$fileKey}", ['ids' => implode(',', $first), 'format' => 'png', 'scale' => 0.25])->json('images') ?? []);
            foreach ($frames as &$frame) {
                $frame['thumbnail'] = is_string($images[$frame['id']] ?? null) ? $images[$frame['id']] : null;
            }
            unset($frame);
        }

        return ['name' => (string) ($file['name'] ?? $fileKey), 'frames' => $frames];
    }

    /** One layer and everything in it (for a drawing). */
    public function node(Integration $integration, string $fileKey, string $nodeId): array
    {
        $node = $this->call($integration, "/files/{$fileKey}/nodes", ['ids' => $nodeId])->json("nodes.{$nodeId}.document");
        throw_unless(is_array($node), RuntimeException::class, __('That frame is not in the file any more.'));

        return $node;
    }

    /**
     * Rendered links for several layers at once.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function renders(Integration $integration, string $fileKey, array $ids, string $format = 'png', float $scale = 2): array
    {
        $out = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            $images = (array) ($this->call($integration, "/images/{$fileKey}", ['ids' => implode(',', $chunk), 'format' => $format, 'scale' => $scale])->json('images') ?? []);
            $out += array_filter($images, 'is_string');
        }

        return $out;
    }

    /** The links of the file's image fills, by imageRef. @return array<string, string> */
    public function fills(Integration $integration, string $fileKey): array
    {
        return array_filter((array) ($this->call($integration, "/files/{$fileKey}/images")->json('meta.images') ?? []), 'is_string');
    }

    /** $node: a frame id (1:2), or fill:{imageRef} for an image fill as it was uploaded. */
    public function render(Integration $integration, string $key, ?string $node, string $format, ?float $scale): array
    {
        throw_unless($node, RuntimeException::class, __('Pick a frame.'));
        if (str_starts_with($node, 'fill:')) {
            $link = $this->fills($integration, $key)[substr($node, 5)] ?? null;
        } else {
            $format = in_array($format, $this->formats(), true) ? $format : 'png';
            $link = $this->renders($integration, $key, [$node], $format, max(0.5, min(4, $scale ?? 2)))[$node] ?? null;
        }
        throw_unless($link, RuntimeException::class, __('Figma could not draw that frame (it may be empty or hidden).'));

        return $this->download($link);
    }

    /** @return array{bytes: string, mime: string} */
    public function download(string $link): array
    {
        throw_unless(str_starts_with($link, 'https://'), RuntimeException::class, __('Figma answered with an unexpected link.'));
        try {
            $response = Http::timeout(60)->get($link);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Figma could not be reached.'));
        }
        throw_unless($response->successful(), RuntimeException::class, 'Figma: '.$response->status());

        return ['bytes' => $response->body(), 'mime' => strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0])) ?: 'application/octet-stream'];
    }

    private function call(Integration $integration, string $path, array $query = []): Response
    {
        $token = $integration->secret('access_token');
        throw_unless($token, RuntimeException::class, __('Add the Figma access token first.'));

        return $integration->track(function () use ($token, $path, $query) {
            try {
                $response = Http::timeout(60)->acceptJson()->withHeaders(['X-Figma-Token' => $token])->get(self::API.$path, $query);
            } catch (ConnectionException) {
                throw new RuntimeException(__('Figma could not be reached.'));
            }
            if ($response->failed()) {
                $message = $response->json('err') ?: $response->json('message') ?: (string) $response->status();
                throw new RuntimeException(match ($response->status()) {
                    403 => __('Figma refused the token (403): it may have expired, lack file read access, or not open this file.'),
                    404 => __('Figma has no such file, or the token’s owner can’t open it.'),
                    429 => __('Figma asks to slow down; try again in a minute.'),
                    default => 'Figma: '.Str::limit((string) $message, 300),
                });
            }

            return $response;
        });
    }
}
