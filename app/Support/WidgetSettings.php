<?php

namespace App\Support;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use App\Models\Widget;

/**
 * A library widget's settings, kept as the meta_params of its settings meta (type widget_def,
 * metas.widget_id = the widget). The API still reads and writes them as `props`:
 * [{key, label, type, default, options, meta_types, fields, hint}].
 *
 * A setting is a param: field_path/param_name = key, label_name = label, data_type = type,
 * default_value = a plain default (a list's rows, or any non-text default, in json_config.default),
 * and json_config holds options, meta_types and hint. A list setting's fields are its child
 * params (parent_id). Params are matched by key when saved, so a setting keeps its id, and the
 * grid columns mapped to it (meta_param_map) stay mapped.
 */
class WidgetSettings
{
    public const META_TYPE = 'widget_def';

    /** The widget's settings meta, made when it has none. */
    public static function meta(Widget $widget): Meta
    {
        $existing = $widget->relationLoaded('settingsMeta') ? $widget->settingsMeta : $widget->settingsMeta()->first();
        if ($existing) {
            return $existing;
        }
        $typeId = MetaType::where('code', self::META_TYPE)->value('id');
        abort_unless($typeId, 422, 'The widget_def meta type is missing. Run the migrations.');
        $base = 'widget_'.$widget->code.'_settings';
        $code = $base;
        for ($n = 2; Meta::where('code', $code)->exists(); $n++) {
            $code = "{$base}_{$n}";
        }
        $meta = Meta::create([
            'code' => $code,
            'name' => "{$widget->name} (settings)",
            'type_id' => $typeId,
            'widget_id' => $widget->id,
            'description' => "The settings of the {$widget->name} widget.",
            'is_active' => true,
        ]);
        $widget->setRelation('settingsMeta', $meta);

        return $meta;
    }

    /**
     * The settings as props, in order.
     *
     * @return list<array<string, mixed>>
     */
    public static function props(Widget $widget): array
    {
        $meta = $widget->relationLoaded('settingsMeta') ? $widget->settingsMeta : $widget->settingsMeta()->first();
        if (! $meta) {
            return [];
        }
        $params = $meta->relationLoaded('params') ? $meta->params : $meta->params()->get();
        $byParent = $params->sortBy('order_number')->groupBy(fn (MetaParam $p) => (int) $p->parent_id);

        $build = function (int $parentId) use (&$build, $byParent): array {
            return ($byParent->get($parentId) ?? collect())->map(function (MetaParam $p) use ($build) {
                $config = $p->json_config ?? [];
                $prop = ['key' => $p->field_path, 'label' => $p->label_name ?? $p->field_path, 'type' => $p->data_type];
                $default = array_key_exists('default', $config) ? $config['default'] : self::typed($p->data_type, $p->default_value);
                if ($default !== null) {
                    $prop['default'] = $default;
                }
                foreach (['options', 'meta_types', 'hint'] as $key) {
                    if (array_key_exists($key, $config)) {
                        $prop[$key] = $config[$key];
                    }
                }
                if ($p->data_type === 'list') {
                    $prop['fields'] = $build($p->id);
                }

                return $prop;
            })->values()->all();
        };

        return $build(0);
    }

    /**
     * Saves props as the settings meta's params: matched by key, so ids (and their mappings) stay.
     *
     * @param  list<array<string, mixed>>  $props
     */
    public static function save(Widget $widget, array $props): void
    {
        $meta = self::meta($widget);
        self::saveLevel($meta, $props, null);
        $meta->unsetRelation('params');
    }

    /** @param list<array<string, mixed>> $props */
    private static function saveLevel(Meta $meta, array $props, ?int $parentId): void
    {
        $existing = MetaParam::where('main_meta_id', $meta->id)->where('parent_id', $parentId)->get()->keyBy('field_path');
        $kept = [];
        foreach (array_values($props) as $i => $prop) {
            $key = (string) ($prop['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $type = (string) ($prop['type'] ?? 'text');
            $default = $prop['default'] ?? null;
            // Text, numbers and yes/no go in default_value as text; anything else in json_config.
            $plain = $default === null || is_scalar($default) && mb_strlen((string) $default) <= 255;
            if (is_bool($default)) {
                $default = $default ? '1' : '0';
            } elseif ($plain && $default !== null) {
                $default = (string) $default;
            }
            $config = array_filter([
                'options' => $prop['options'] ?? null,
                'meta_types' => $prop['meta_types'] ?? null,
                'hint' => $prop['hint'] ?? null,
            ], fn ($v) => $v !== null);
            if (! $plain) {
                $config['default'] = $default;
            }
            $values = [
                'order_number' => $i + 1,
                'param_name' => $key,
                'label_name' => mb_substr((string) ($prop['label'] ?? $key), 0, 255),
                'data_type' => $type,
                'default_value' => $plain ? $default : null,
                'is_show' => true,
                'json_config' => $config ?: null,
            ];
            $param = $existing->get($key);
            if ($param) {
                $param->update($values);
            } else {
                $param = MetaParam::create($values + ['main_meta_id' => $meta->id, 'parent_id' => $parentId, 'field_path' => $key]);
            }
            $kept[] = $param->id;
            // A list's rows have their own settings: the param's children.
            self::saveLevel($meta, $type === 'list' && is_array($prop['fields'] ?? null) ? $prop['fields'] : [], $param->id);
        }
        MetaParam::where('main_meta_id', $meta->id)->where('parent_id', $parentId)->whereNotIn('id', $kept)->get()->each->delete();
    }

    /** A plain default as its setting's type reads it: a number, yes/no, or text. */
    private static function typed(string $type, ?string $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'number' => is_numeric($value) ? $value + 0 : $value,
            'boolean' => in_array(strtolower($value), ['1', 'true', 'yes'], true),
            default => $value,
        };
    }
}
