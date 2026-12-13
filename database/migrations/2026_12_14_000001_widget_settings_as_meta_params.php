<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Widget settings become meta_params: every library widget gets a settings meta (type
 * widget_def, metas.widget_id = the widget) with one param per prop, and widgets.props goes.
 * meta_param_map links a datagrid's columns to a widget's settings, for one grid → widget link
 * (meta_meta_map type widget_view): the grid shows its rows as that widget.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('meta_types')->where('code', 'widget_def')->exists()) {
            DB::table('meta_types')->insert([
                'code' => 'widget_def',
                'name' => 'Widget settings',
                'description' => 'A library widget\'s settings, one param each.',
            ]);
        }
        $typeId = DB::table('meta_types')->where('code', 'widget_def')->value('id');

        Schema::create('meta_param_map', function (Blueprint $table) {
            $table->id();
            // The grid → widget link this mapping belongs to.
            $table->foreignId('meta_map_id')->constrained('meta_meta_map')->cascadeOnDelete();
            // The grid's column…
            $table->foreignId('src_param_id')->constrained('meta_params')->cascadeOnDelete();
            // …fills this setting of the widget.
            $table->foreignId('trg_param_id')->constrained('meta_params')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['meta_map_id', 'trg_param_id']);
        });

        foreach (DB::table('widgets')->orderBy('id')->get() as $widget) {
            $base = 'widget_'.$widget->code.'_settings';
            $code = $base;
            for ($n = 2; DB::table('metas')->where('code', $code)->exists(); $n++) {
                $code = "{$base}_{$n}";
            }
            $metaId = DB::table('metas')->insertGetId([
                'code' => $code,
                'name' => "{$widget->name} (settings)",
                'type_id' => $typeId,
                'widget_id' => $widget->id,
                'description' => "The settings of the {$widget->name} widget.",
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $props = json_decode((string) $widget->props, true);
            $this->params($metaId, is_array($props) ? $props : [], null);
        }

        Schema::table('widgets', fn (Blueprint $table) => $table->dropColumn('props'));
    }

    /** One param per prop (a list's fields as its children), as WidgetSettings saves them. */
    private function params(int $metaId, array $props, ?int $parentId): void
    {
        foreach (array_values($props) as $i => $prop) {
            $key = (string) ($prop['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $type = (string) ($prop['type'] ?? 'text');
            $default = $prop['default'] ?? null;
            $plain = $default === null || is_scalar($default) && mb_strlen((string) $default) <= 255;
            $config = array_filter([
                'options' => $prop['options'] ?? null,
                'meta_types' => $prop['meta_types'] ?? null,
                'hint' => $prop['hint'] ?? null,
            ], fn ($v) => $v !== null);
            if (! $plain) {
                $config['default'] = $default;
            }
            $id = DB::table('meta_params')->insertGetId([
                'main_meta_id' => $metaId,
                'parent_id' => $parentId,
                'order_number' => $i + 1,
                'field_path' => $key,
                'param_name' => $key,
                'label_name' => mb_substr((string) ($prop['label'] ?? $key), 0, 255),
                'data_type' => $type,
                'default_value' => $plain && $default !== null ? (is_bool($default) ? ($default ? '1' : '0') : (string) $default) : null,
                'is_show' => true,
                'json_config' => $config ? json_encode($config) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($type === 'list' && is_array($prop['fields'] ?? null)) {
                $this->params($metaId, $prop['fields'], $id);
            }
        }
    }

    public function down(): void
    {
        Schema::table('widgets', fn (Blueprint $table) => $table->longText('props')->nullable()->after('description'));
        $typeId = DB::table('meta_types')->where('code', 'widget_def')->value('id');

        foreach (DB::table('metas')->where('type_id', $typeId)->whereNotNull('widget_id')->get() as $meta) {
            $params = DB::table('meta_params')->where('main_meta_id', $meta->id)->orderBy('order_number')->get();
            $build = function (?int $parentId) use (&$build, $params): array {
                return $params->where('parent_id', $parentId)->map(function ($p) use ($build) {
                    $config = json_decode((string) $p->json_config, true) ?: [];
                    $prop = ['key' => $p->field_path, 'label' => $p->label_name, 'type' => $p->data_type];
                    $default = $config['default'] ?? ($p->default_value === null ? null : match ($p->data_type) {
                        'number' => is_numeric($p->default_value) ? $p->default_value + 0 : $p->default_value,
                        'boolean' => $p->default_value === '1',
                        default => $p->default_value,
                    });
                    if ($default !== null) {
                        $prop['default'] = $default;
                    }
                    foreach (['options', 'meta_types', 'hint'] as $key) {
                        if (isset($config[$key])) {
                            $prop[$key] = $config[$key];
                        }
                    }
                    if ($p->data_type === 'list') {
                        $prop['fields'] = $build($p->id);
                    }

                    return $prop;
                })->values()->all();
            };
            DB::table('widgets')->where('id', $meta->widget_id)->update(['props' => json_encode($build(null))]);
        }

        Schema::dropIfExists('meta_param_map');
        DB::table('metas')->where('type_id', $typeId)->delete();
        DB::table('meta_types')->where('code', 'widget_def')->delete();
    }
};
