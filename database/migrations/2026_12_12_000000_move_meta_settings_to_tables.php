<?php

use App\Support\MetaSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings move out of json_config into tables and columns of their own (see MetaSettings):
 * meta_datagrids, meta_styles (a grid's style rules), meta_forms, meta_apps, metas.path (an app's
 * or screen's page), metas.style (an app's menu style, a tab set's look) and metas.ref_meta_id (an
 * app's menu style meta). A drilldown becomes a param of type "drilldown" (its passed values stay
 * in meta_meta_map, now under that param), and a workspace's header fields params of type
 * "header". The API keeps showing all of them inside json_config.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('metas', function (Blueprint $table) {
            $table->string('path')->nullable()->after('ref_meta_id');
            $table->string('style', 30)->nullable()->after('path');
        });

        Schema::create('meta_datagrids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meta_id')->unique()->constrained('metas')->cascadeOnDelete();
            $table->json('sort')->nullable();
            $table->json('group_by')->nullable();
            $table->string('filter_layout', 16)->nullable();
            $table->unsignedSmallInteger('frozen_columns')->nullable();
            $table->boolean('row_numbers')->nullable();
            $table->string('row_height', 16)->nullable();
            $table->boolean('row_actions')->nullable();
            // false: every record on one page.
            $table->boolean('pagination')->nullable();
            $table->unsignedInteger('page_size')->nullable();
            $table->json('page_sizes')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->timestamps();
        });

        Schema::create('meta_styles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meta_id')->constrained('metas')->cascadeOnDelete();
            // The column it styles; none: the whole row.
            $table->foreignId('param_id')->nullable()->constrained('meta_params')->cascadeOnDelete();
            $table->unsignedInteger('order_number')->default(1);
            $table->text('criteria')->nullable();
            // bold, italic, underline: a comma list.
            $table->string('text_style', 32)->nullable();
            $table->string('text_color', 16)->nullable();
            $table->string('background_color', 16)->nullable();
            $table->timestamps();
            $table->index(['meta_id', 'order_number']);
        });

        Schema::create('meta_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meta_id')->unique()->constrained('metas')->cascadeOnDelete();
            $table->string('layout', 16)->nullable();
            $table->boolean('save_and_add')->nullable();
            $table->json('process_main_at')->nullable();
            $table->foreignId('print_meta_id')->nullable()->constrained('metas')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('meta_apps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meta_id')->unique()->constrained('metas')->cascadeOnDelete();
            $table->string('menu_side', 16)->nullable();
            $table->json('mobile')->nullable();
            $table->boolean('show_icon')->nullable();
            $table->boolean('show_cover')->nullable();
            $table->boolean('show_background')->nullable();
            $table->timestamps();
        });

        foreach (DB::table('metas')->orderBy('id')->pluck('id') as $id) {
            MetaSettings::store((int) $id, false);
        }
    }

    public function down(): void
    {
        $types = DB::table('meta_types')->pluck('code', 'id');
        $now = now();
        foreach (DB::table('metas')->orderBy('id')->get(['id', 'type_id', 'json_config', 'path', 'style', 'ref_meta_id']) as $meta) {
            $type = $types[$meta->type_id] ?? null;
            $config = json_decode((string) $meta->json_config, true) ?: [];
            $columns = [];

            if ($row = DB::table('meta_datagrids')->where('meta_id', $meta->id)->first()) {
                foreach (MetaSettings::GRID_KEYS as $key) {
                    $value = in_array($key, ['sort', 'group_by', 'page_sizes'], true) ? json_decode((string) $row->{$key}, true) : $row->{$key};
                    if ($value !== null) {
                        $config[$key] = in_array($key, ['row_numbers', 'row_actions', 'pagination'], true) ? (bool) $value : $value;
                    }
                }
            }
            $rules = DB::table('meta_styles')->where('meta_id', $meta->id)->orderBy('order_number')->get();
            if ($rules->isNotEmpty()) {
                $config['styles'] = $rules->map(fn ($r) => array_filter([
                    'when' => $r->criteria,
                    'field' => $r->param_id ? DB::table('meta_params')->where('id', $r->param_id)->value('field_path') : null,
                    ...array_fill_keys(array_filter(explode(',', (string) $r->text_style)), true),
                    'color' => $r->text_color,
                    'background' => $r->background_color,
                ], fn ($v) => $v !== null && $v !== ''))->all();
            }
            if ($row = DB::table('meta_forms')->where('meta_id', $meta->id)->first()) {
                foreach (['layout', 'save_and_add', 'process_main_at'] as $key) {
                    $value = $key === 'process_main_at' ? json_decode((string) $row->{$key}, true) : $row->{$key};
                    if ($value !== null) {
                        $config[$key] = $key === 'save_and_add' ? (bool) $value : $value;
                    }
                }
                if ($row->print_meta_id) {
                    DB::table('meta_meta_map')->insert(['src_meta_id' => $meta->id, 'trg_meta_id' => $row->print_meta_id, 'type' => 'print', 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            if ($row = DB::table('meta_apps')->where('meta_id', $meta->id)->first()) {
                foreach (MetaSettings::APP_KEYS as $key) {
                    $value = $key === 'mobile' ? json_decode((string) $row->{$key}, true) : $row->{$key};
                    if ($value !== null) {
                        $config[$key] = in_array($key, ['show_icon', 'show_cover', 'show_background'], true) ? (bool) $value : $value;
                    }
                }
            }
            if ($type === 'app') {
                if ($meta->style !== null) {
                    $config['menu_style'] = $meta->style;
                }
                if ($meta->ref_meta_id !== null) {
                    $config['menu_style_meta_id'] = (int) $meta->ref_meta_id;
                    $columns['ref_meta_id'] = null;
                }
            }
            if (in_array($type, ['app', 'screen'], true) && $meta->path !== null) {
                $config['path'] = $meta->path;
            }
            if ($type === 'tabs' && $meta->style !== null) {
                $config['tab_style'] = $meta->style;
            }
            $header = DB::table('meta_params')->where('main_meta_id', $meta->id)->where('data_type', 'header')->orderBy('order_number')->get();
            if ($header->isNotEmpty()) {
                $config['header'] = $header->where('is_show', true)->pluck('field_path')->values()->all();
                if ($title = $header->firstWhere('is_label', true)) {
                    $config['title_field'] = $title->field_path;
                }
            }

            // Drilldown params: their values go back to the meta (or the column), the rest into json_config.
            foreach (DB::table('meta_params')->where('main_meta_id', $meta->id)->where('data_type', 'drilldown')->get() as $drill) {
                $settings = array_filter(['label' => $drill->label_name, 'open_in' => $drill->render_type], fn ($v) => $v !== null)
                    + (json_decode((string) $drill->json_config, true) ?: []);
                $links = DB::table('meta_meta_map')->where('src_param_id', $drill->id)->where('type', 'drilldown');
                if ($links->exists()) {
                    $links->update(['src_param_id' => $drill->parent_id]);
                } else {
                    DB::table('meta_meta_map')->insert(['src_meta_id' => $meta->id, 'src_param_id' => $drill->parent_id, 'trg_meta_id' => $drill->ref_meta_id, 'type' => 'drilldown', 'created_at' => $now, 'updated_at' => $now]);
                }
                if ($drill->parent_id === null) {
                    $config['drilldown'] = $settings;
                } elseif ($settings !== []) {
                    $column = json_decode((string) DB::table('meta_params')->where('id', $drill->parent_id)->value('json_config'), true) ?: [];
                    DB::table('meta_params')->where('id', $drill->parent_id)->update(['json_config' => json_encode(['drilldown' => $settings] + $column)]);
                }
            }

            DB::table('metas')->where('id', $meta->id)->update([...$columns, 'json_config' => $config === [] ? null : json_encode($config)]);
        }

        DB::table('meta_params')->whereIn('data_type', MetaSettings::PARAM_TYPES)->delete();
        Schema::dropIfExists('meta_apps');
        Schema::dropIfExists('meta_forms');
        Schema::dropIfExists('meta_styles');
        Schema::dropIfExists('meta_datagrids');
        Schema::table('metas', function (Blueprint $table) {
            $table->dropColumn(['path', 'style']);
        });
    }
};
