<?php

namespace App\Support;

use App\Models\Content;
use App\Models\DesignImport;
use App\Models\Integration;
use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\User;
use App\Support\Integrations\Canva;
use App\Support\Integrations\DesignProvider;
use App\Support\Integrations\Figma;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Pictures from Figma and Canva. A Figma frame or a Canva design's page is rendered by the tool
 * and kept as our own copy (design_imports, files under design-imports/ on the local disk),
 * served at /api/design-images/{customer}/{uid} so site pages, drawings, documents and file
 * fields can show it; Refresh renders it again at the same address.
 *
 * Also: a Figma frame turned into a drawing (shapes the drawing editor edits, vectors as
 * pictures), and a Canva brand template filled from a record (json_config.canva on the form),
 * its PDF or PNG kept in one of the record's file fields.
 */
class DesignImports
{
    public const DIRECTORY = 'design-imports';

    public const PROVIDERS = ['figma', 'canva'];

    /** What a picture may be: by type, its file extension. */
    public const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    private const MAX_BYTES = 30 * 1024 * 1024;

    /** Layers drawn as pictures when a frame becomes a drawing (the editor has no paths). */
    private const AS_PICTURE = ['VECTOR', 'STAR', 'POLYGON', 'REGULAR_POLYGON', 'BOOLEAN_OPERATION'];

    private const MAX_LAYERS = 600;

    /** A design connection that is switched on. */
    public static function integration(int $id, ?string $provider = null): Integration
    {
        $integration = Integration::whereIn('provider', $provider ? [$provider] : self::PROVIDERS)->where('is_active', true)->find($id);
        throw_unless($integration, RuntimeException::class, __('That Figma or Canva connection is not switched on.'));

        return $integration;
    }

    /**
     * Renders and keeps a picture.
     *
     * @param  array{source_key: string, source_node?: ?string, source_url?: ?string, name: string, format: string, scale?: ?float}  $source
     */
    public static function import(Integration $integration, array $source, ?User $user, ?array $ready = null): DesignImport
    {
        $import = new DesignImport([
            'uid' => Str::random(40),
            'integration_id' => $integration->id,
            'provider' => $integration->provider,
            'source_key' => $source['source_key'],
            'source_node' => $source['source_node'] ?? null,
            'source_url' => isset($source['source_url']) ? Str::limit((string) $source['source_url'], 990, '') : null,
            'name' => Str::limit($source['name'] ?: $source['source_key'], 250, ''),
            'format' => $source['format'],
            'scale' => $source['scale'] ?? null,
            'created_by' => $user?->id,
        ]);
        self::fetch($import, $integration, $ready);
        $import->save();

        return $import;
    }

    /** Renders it again from the tool, at the same address. */
    public static function refresh(DesignImport $import): DesignImport
    {
        $integration = self::integration((int) $import->integration_id, $import->provider);
        try {
            self::fetch($import, $integration);
            $import->last_error = null;
            $import->save();
        } catch (Throwable $e) {
            $import->forceFill(['last_error' => Str::limit($e->getMessage(), 1000)])->save();
            throw $e;
        }

        return $import;
    }

    public static function remove(DesignImport $import): void
    {
        Storage::disk('local')->delete($import->path);
        $import->delete();
    }

    /** The kept file's bytes. */
    public static function bytes(DesignImport $import): string
    {
        $bytes = Storage::disk('local')->get($import->path);
        throw_unless(is_string($bytes), RuntimeException::class, __('The picture is missing from storage; refresh it.'));

        return $bytes;
    }

    /** @param  array{bytes: string, mime: string}|null  $ready  bytes already fetched */
    private static function fetch(DesignImport $import, Integration $integration, ?array $ready = null): void
    {
        $provider = $integration->provider();
        throw_unless($provider instanceof DesignProvider, RuntimeException::class, __('That connection does not make pictures.'));
        ['bytes' => $bytes, 'mime' => $mime] = $ready ?? $provider->render($integration, $import->source_key, $import->source_node, (string) $import->format, $import->scale);
        $mime = self::sniff($bytes) ?? $mime;
        $extension = self::TYPES[$mime] ?? null;
        throw_unless($extension, RuntimeException::class, __(':tool sent a :type file, which cannot be kept.', ['tool' => $provider->label(), 'type' => $mime]));
        throw_if(strlen($bytes) > self::MAX_BYTES, RuntimeException::class, __('The picture is larger than :size.', ['size' => Contents::size(self::MAX_BYTES)]));

        $path = self::DIRECTORY.'/'.$import->uid.'.'.$extension;
        Storage::disk('local')->put($path, $bytes);
        if ($import->path && $import->path !== $path) {
            Storage::disk('local')->delete($import->path);
        }
        $size = $extension === 'pdf' ? false : @getimagesizefromstring($bytes);
        $import->fill([
            'path' => $path, 'mime' => $mime, 'size' => strlen($bytes), 'format' => $extension,
            'width' => $size ? $size[0] : null, 'height' => $size ? $size[1] : null, 'synced_at' => now(),
        ]);
    }

    /** The file's type by its first bytes (what the tool says is not always right). */
    private static function sniff(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\x89PNG") => 'image/png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, 'GIF8') => 'image/gif',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($bytes, '%PDF') => 'application/pdf',
            default => null,
        };
    }

    // ---------------------------------------------------------------- Figma frame → drawing

    /**
     * A Figma frame as a drawing (see the frontend's lib/drawing.ts): frames, groups, rectangles,
     * ellipses, lines and text become shapes the editor edits, with their fills, strokes, corner
     * radius, shadow, opacity and constraints; image fills, vectors and boolean shapes become
     * pictures kept here. Turned layers are placed by their bounding box, unturned.
     */
    public static function drawing(Integration $integration, string $fileKey, string $nodeId, ?User $user): array
    {
        $figma = $integration->provider();
        throw_unless($figma instanceof Figma, RuntimeException::class, __('Pick a Figma connection.'));
        $root = $figma->node($integration, $fileKey, $nodeId);
        $box = (array) ($root['absoluteBoundingBox'] ?? []);
        throw_unless(isset($box['width'], $box['height']), RuntimeException::class, __('That layer has no size to draw.'));

        $count = 0;
        $pictures = [];
        $fills = [];
        $shapes = self::children((array) ($root['children'] ?? []), $box, $count, $pictures, $fills);

        // Pictures: Figma renders the layers in one call and lists the image fills in another;
        // each is then kept. One Figma no longer has stays an empty picture.
        $links = [];
        $rendered = $pictures ? $figma->renders($integration, $fileKey, array_map('strval', array_keys($pictures)), 'png', 2) : [];
        $fillLinks = $fills ? $figma->fills($integration, $fileKey) : [];
        foreach ([...array_map(fn ($id) => [(string) $id, $rendered[$id] ?? null, $pictures[$id]], array_keys($pictures)), ...array_map(fn ($ref) => ['fill:'.$ref, $fillLinks[$ref] ?? null, $fills[$ref]], array_keys($fills))] as [$node, $link, $name]) {
            if (! $link) {
                continue;
            }
            try {
                $links[$node] = self::import($integration, ['source_key' => $fileKey, 'source_node' => $node, 'name' => $name, 'format' => 'png', 'scale' => 2], $user, $figma->download($link))->url();
            } catch (RuntimeException) {
                continue;
            }
        }
        $shapes = self::withLinks($shapes, $links);

        return array_filter([
            'w' => (int) round($box['width']), 'h' => (int) round($box['height']),
            'fill' => self::color((array) ($root['fills'] ?? [])) ?? '#ffffff',
            'radius' => isset($root['cornerRadius']) ? (int) round($root['cornerRadius']) : null,
            'clip' => (bool) ($root['clipsContent'] ?? false),
            'shadow' => self::shadow((array) ($root['effects'] ?? [])),
            'shapes' => $shapes,
        ], fn ($v) => $v !== null);
    }

    /**
     * One Figma layer as a shape placed in its parent ($parent: the parent's bounding box).
     *
     * @param  array<string, string>  $pictures  layers to render, id => name
     * @param  array<string, string>  $fills  image fills to fetch, imageRef => name
     */
    private static function shape(array $node, array $parent, int &$count, array &$pictures, array &$fills): ?array
    {
        if (++$count > self::MAX_LAYERS || ! isset($node['absoluteBoundingBox']['x'])) {
            return null;
        }
        $box = (array) $node['absoluteBoundingBox'];
        $type = (string) ($node['type'] ?? '');
        $shape = [
            'id' => 'f'.preg_replace('/\W/', '_', (string) ($node['id'] ?? Str::random(6))),
            'name' => Str::limit((string) ($node['name'] ?? $type), 120, ''),
            'x' => round((float) $box['x'] - (float) ($parent['x'] ?? 0), 1),
            'y' => round((float) $box['y'] - (float) ($parent['y'] ?? 0), 1),
            'w' => max(1, round((float) ($box['width'] ?? 1), 1)),
            'h' => max(1, round((float) ($box['height'] ?? 1), 1)),
        ];
        if (($node['visible'] ?? true) === false) {
            $shape['hidden'] = true;
        }
        if (isset($node['opacity']) && (float) $node['opacity'] < 1) {
            $shape['opacity'] = round((float) $node['opacity'], 2);
        }
        $constraints = (array) ($node['constraints'] ?? []);
        $axis = ['LEFT' => 'start', 'TOP' => 'start', 'RIGHT' => 'end', 'BOTTOM' => 'end', 'CENTER' => 'center', 'LEFT_RIGHT' => 'stretch', 'TOP_BOTTOM' => 'stretch', 'SCALE' => 'scale'];
        foreach (['ch' => 'horizontal', 'cv' => 'vertical'] as $key => $side) {
            $c = $axis[$constraints[$side] ?? ''] ?? null;
            if ($c && $c !== 'start') {
                $shape[$key] = $c;
            }
        }
        $shadow = self::shadow((array) ($node['effects'] ?? []));
        if ($shadow) {
            $shape['shadow'] = $shadow;
        }

        $imageFill = collect((array) ($node['fills'] ?? []))->first(fn ($f) => is_array($f) && ($f['type'] ?? '') === 'IMAGE' && ($f['visible'] ?? true) !== false && ! empty($f['imageRef']));

        if (in_array($type, self::AS_PICTURE, true) || ($imageFill && in_array($type, ['VECTOR', 'ELLIPSE'], true))) {
            $pictures[(string) $node['id']] = $shape['name'];

            return [...$shape, 'type' => 'image', 'src' => 'node:'.$node['id'], 'fit' => 'contain'];
        }
        if ($imageFill && in_array($type, ['RECTANGLE', 'FRAME', 'COMPONENT', 'INSTANCE'], true) && empty($node['children'])) {
            $fills[(string) $imageFill['imageRef']] = $shape['name'];

            return [...$shape, 'type' => 'image', 'src' => 'fill:'.$imageFill['imageRef'], 'fit' => ($imageFill['scaleMode'] ?? 'FILL') === 'FIT' ? 'contain' : 'cover', ...self::radius($node)];
        }

        $look = array_filter([
            'fill' => self::color((array) ($node['fills'] ?? [])),
            'stroke' => self::color((array) ($node['strokes'] ?? [])),
            'strokeWidth' => ! empty($node['strokes']) && isset($node['strokeWeight']) ? round((float) $node['strokeWeight'], 1) : null,
        ], fn ($v) => $v !== null);

        return match ($type) {
            'TEXT' => [...$shape, ...self::text($node)],
            'ELLIPSE' => [...$shape, 'type' => 'ellipse', ...$look],
            'LINE' => [...$shape, 'type' => 'line', 'h' => max(1, $shape['h']), 'stroke' => $look['stroke'] ?? '#000000', 'strokeWidth' => $look['strokeWidth'] ?? 1],
            'RECTANGLE' => [...$shape, 'type' => 'rect', ...$look, ...self::radius($node)],
            'FRAME', 'COMPONENT', 'COMPONENT_SET', 'INSTANCE', 'SECTION' => [
                ...$shape, 'type' => 'frame', ...$look, ...self::radius($node), 'clip' => (bool) ($node['clipsContent'] ?? false),
                'children' => self::children((array) ($node['children'] ?? []), $box, $count, $pictures, $fills),
            ],
            'GROUP' => [
                ...$shape, 'type' => 'group',
                'children' => self::children((array) ($node['children'] ?? []), $box, $count, $pictures, $fills),
            ],
            default => null,
        };
    }

    /** A layer's children as shapes (a loop: the lists are filled in place). */
    private static function children(array $nodes, array $box, int &$count, array &$pictures, array &$fills): array
    {
        $shapes = [];
        foreach ($nodes as $node) {
            $shape = self::shape((array) $node, $box, $count, $pictures, $fills);
            if ($shape !== null) {
                $shapes[] = $shape;
            }
        }

        return $shapes;
    }

    private static function text(array $node): array
    {
        $style = (array) ($node['style'] ?? []);

        return array_filter([
            'type' => 'text',
            'text' => (string) ($node['characters'] ?? ''),
            'fill' => self::color((array) ($node['fills'] ?? [])) ?? '#000000',
            'fontSize' => isset($style['fontSize']) ? round((float) $style['fontSize'], 1) : null,
            'fontWeight' => isset($style['fontWeight']) ? (int) $style['fontWeight'] : null,
            'align' => ['CENTER' => 'center', 'RIGHT' => 'right'][$style['textAlignHorizontal'] ?? ''] ?? null,
            'valign' => ['CENTER' => 'middle', 'BOTTOM' => 'bottom'][$style['textAlignVertical'] ?? ''] ?? null,
            'lineHeight' => isset($style['lineHeightPx'], $style['fontSize']) && (float) $style['fontSize'] > 0 ? round((float) $style['lineHeightPx'] / (float) $style['fontSize'], 2) : null,
        ], fn ($v) => $v !== null);
    }

    private static function radius(array $node): array
    {
        return isset($node['cornerRadius']) && (float) $node['cornerRadius'] > 0 ? ['radius' => (int) round($node['cornerRadius'])] : [];
    }

    /** The top visible solid paint as #rrggbb, or rgba() when see-through. */
    private static function color(array $paints): ?string
    {
        $paint = collect($paints)->reverse()->first(fn ($p) => is_array($p) && ($p['type'] ?? '') === 'SOLID' && ($p['visible'] ?? true) !== false);
        if (! $paint || ! is_array($paint['color'] ?? null)) {
            return null;
        }
        $c = $paint['color'];
        [$r, $g, $b] = array_map(fn ($k) => (int) round(max(0, min(1, (float) ($c[$k] ?? 0))) * 255), ['r', 'g', 'b']);
        $a = round((float) ($c['a'] ?? 1) * (float) ($paint['opacity'] ?? 1), 2);

        return $a < 1 ? "rgba({$r}, {$g}, {$b}, {$a})" : sprintf('#%02x%02x%02x', $r, $g, $b);
    }

    private static function shadow(array $effects): ?string
    {
        $drop = collect($effects)->first(fn ($e) => is_array($e) && ($e['type'] ?? '') === 'DROP_SHADOW' && ($e['visible'] ?? true) !== false);
        if (! $drop) {
            return null;
        }
        $blur = (float) ($drop['radius'] ?? 0);

        return $blur <= 4 ? 'sm' : ($blur <= 16 ? 'md' : 'lg');
    }

    /** Puts the kept pictures' addresses in place of node:/fill: markers. */
    private static function withLinks(array $shapes, array $links): array
    {
        return array_map(function (array $s) use ($links) {
            if (($s['type'] ?? '') === 'image' && is_string($s['src'] ?? null)) {
                $key = str_starts_with($s['src'], 'node:') ? substr($s['src'], 5) : $s['src'];
                $s['src'] = $links[$key] ?? '';
            }
            if (isset($s['children'])) {
                $s['children'] = self::withLinks($s['children'], $links);
            }

            return $s;
        }, $shapes);
    }

    // ---------------------------------------------------------------- Canva brand template fill

    /**
     * A form's Canva settings, or null when it fills no template.
     *
     * @return array{integration_id: ?int, template_id: string, template_name: ?string, fields: array<string, string>, format: string, file_field: string, title_field: ?string}|null
     */
    public static function canvaSettings(Meta $meta): ?array
    {
        $s = $meta->json_config['canva'] ?? null;
        if (! is_array($s) || empty($s['template_id']) || empty($s['file_field']) || ! is_array($s['fields'] ?? null) || $s['fields'] === []) {
            return null;
        }

        return [
            'integration_id' => ! empty($s['integration_id']) ? (int) $s['integration_id'] : null,
            'template_id' => (string) $s['template_id'],
            'template_name' => isset($s['template_name']) ? (string) $s['template_name'] : null,
            'fields' => collect($s['fields'])->filter(fn ($v, $k) => is_string($k) && is_string($v) && $v !== '')->all(),
            'format' => in_array($s['format'] ?? null, ['pdf', 'png', 'jpg'], true) ? $s['format'] : 'pdf',
            'file_field' => (string) $s['file_field'],
            'title_field' => ($s['title_field'] ?? null) ?: null,
        ];
    }

    /**
     * Fills the form's brand template with a saved record, exports it and keeps the file in the
     * record's file field. Text fields take the shown value (a lookup's name); image fields take
     * the first picture in a file field.
     *
     * @return array{content: array, design_url: ?string}
     */
    public static function fill(Meta $meta, string $recordId, ?User $user): array
    {
        $settings = self::canvaSettings($meta);
        throw_unless($settings, RuntimeException::class, __('This form fills no Canva template.'));
        $integration = $settings['integration_id']
            ? self::integration($settings['integration_id'], 'canva')
            : (Integration::where('provider', 'canva')->where('is_active', true)->orderBy('id')->first() ?? throw new RuntimeException(__('Canva is not switched on.')));
        /** @var Canva $canva */
        $canva = $integration->provider();
        $param = MetaParam::where('main_meta_id', $meta->id)->where('field_path', $settings['file_field'])->whereIn('data_type', Contents::TYPES)->first();
        throw_unless($param, RuntimeException::class, __('The file field for the Canva file is gone from the form.'));
        $table = trim((string) GridReuse::origin($meta)->table_name);
        throw_unless($table !== '', RuntimeException::class, __('This form has no table to keep the file on.'));
        throw_unless(ctype_digit($recordId), RuntimeException::class, __('Save the record first.'));

        $record = Documents::record($meta, $recordId, $user);
        $types = $canva->dataset($integration, $settings['template_id']);
        $data = [];
        foreach ($settings['fields'] as $templateField => $field) {
            $type = $types[$templateField] ?? null;
            if ($type === 'image') {
                $picture = self::picture($record['values'][$field] ?? null);
                if ($picture) {
                    $data[$templateField] = ['type' => 'image', 'asset_id' => $canva->upload($integration, $picture['bytes'], $picture['name'])];
                }
            } elseif ($type === 'text') {
                $value = $record['names'][$field] ?? $record['values'][$field] ?? null;
                $text = is_scalar($value) ? trim((string) $value) : '';
                if ($text !== '') {
                    $data[$templateField] = ['type' => 'text', 'text' => Str::limit($text, 2000, '')];
                }
            }
        }
        throw_if($data === [], RuntimeException::class, __('The record fills none of the template’s fields.'));

        $titleValue = $settings['title_field'] ? ($record['names'][$settings['title_field']] ?? $record['values'][$settings['title_field']] ?? null) : null;
        $title = trim(($settings['template_name'] ?? 'Canva').' '.(is_scalar($titleValue) && $titleValue !== '' ? $titleValue : $recordId));
        $design = $canva->autofill($integration, $settings['template_id'], $data, $title);
        $links = $canva->export($integration, $design['id'], $settings['format'], $settings['format'] === 'pdf' ? null : [1]);
        throw_unless($links, RuntimeException::class, __('Canva made no file for the design.'));
        ['bytes' => $bytes] = $canva->download($links[0]);
        $extension = self::TYPES[self::sniff($bytes) ?? ''] ?? $settings['format'];

        $content = Contents::put($meta, $param, $table, (int) $recordId, $bytes, Str::limit(Str::slug($title, ' ') ?: 'canva', 200, '').'.'.$extension, $extension, $user);

        return ['content' => Contents::info($content), 'design_url' => $design['url']];
    }

    /** @return array{bytes: string, name: string}|null the first picture in a file field's value */
    private static function picture(mixed $value): ?array
    {
        $files = is_array($value) ? (array_is_list($value) ? $value : [$value]) : [];
        foreach ($files as $file) {
            $id = is_array($file) ? ($file['id'] ?? null) : (is_object($file) ? ($file->id ?? null) : null);
            $content = $id ? Content::find($id) : null;
            if ($content && in_array(strtolower((string) $content->file_extension), ['png', 'jpg', 'jpeg', 'webp', 'gif'], true) && Storage::disk('local')->exists($content->physical_path)) {
                return ['bytes' => (string) Storage::disk('local')->get($content->physical_path), 'name' => (string) $content->file_name];
            }
        }

        return null;
    }
}
