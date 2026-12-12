<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A gantt's or calendar's form (its ref_meta_id) becomes two buttons, as a grid has: "Add {item}"
 * in its toolbar and "Edit {item}", which also opens a record when it is pressed. {item} was its
 * item_label (task / event when none), which goes: from a gantt's json_config and meta_calendars.
 */
return new class extends Migration
{
    private const DEFAULT_ITEM = ['gantt' => 'task', 'calendar' => 'event'];

    public function up(): void
    {
        $hasColumn = Schema::hasColumn('meta_calendars', 'item_label');
        foreach ($this->metas() as $meta) {
            $config = json_decode((string) $meta->json_config, true) ?: [];
            $item = $config['item_label'] ?? ($hasColumn ? DB::table('meta_calendars')->where('meta_id', $meta->id)->value('item_label') : null);
            $item = is_string($item) && trim($item) !== '' ? trim($item) : self::DEFAULT_ITEM[$meta->code];
            unset($config['item_label']);
            $update = ['json_config' => $config === [] ? null : json_encode($config)];

            if ($meta->ref_meta_id && DB::table('metas')->where('id', $meta->ref_meta_id)->exists()) {
                $has = DB::table('meta_actions')->where('grid_meta_id', $meta->id)->pluck('action')->all();
                $order = (int) DB::table('meta_actions')->where('grid_meta_id', $meta->id)->max('order_number');
                foreach ([['add', "Add {$item}", 'plus', false], ['edit', "Edit {$item}", 'edit', true]] as [$action, $label, $icon, $needsRow]) {
                    if (in_array($action, $has, true)) {
                        continue;
                    }
                    DB::table('meta_actions')->insert([
                        'grid_meta_id' => $meta->id, 'action' => $action, 'label' => $label, 'icon_cls' => $icon,
                        'form_meta_id' => $meta->ref_meta_id, 'needs_row' => $needsRow, 'show_in_toolbar' => true, 'show_in_row' => false,
                        'order_number' => ++$order, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $update['ref_meta_id'] = null;
            }
            DB::table('metas')->where('id', $meta->id)->update($update);
        }

        if ($hasColumn) {
            Schema::table('meta_calendars', function (Blueprint $table) {
                $table->dropColumn('item_label');
            });
        }
    }

    public function down(): void
    {
        Schema::table('meta_calendars', function (Blueprint $table) {
            $table->string('item_label', 100)->nullable()->after('meta_id');
        });

        // The form comes back as its ref_meta, and the item from the Add button's label; the buttons stay.
        foreach ($this->metas() as $meta) {
            $add = DB::table('meta_actions')->where('grid_meta_id', $meta->id)->where('action', 'add')->orderBy('order_number')->first(['label', 'form_meta_id']);
            if (! $add || $meta->ref_meta_id) {
                continue;
            }
            $item = preg_match('/^Add (.+)$/', (string) $add->label, $m) && $m[1] !== self::DEFAULT_ITEM[$meta->code] ? $m[1] : null;
            $update = ['ref_meta_id' => $add->form_meta_id];
            if ($item !== null && $meta->code === 'gantt') {
                $update['json_config'] = json_encode([...(json_decode((string) $meta->json_config, true) ?: []), 'item_label' => $item]);
            }
            DB::table('metas')->where('id', $meta->id)->update($update);
            if ($item !== null && $meta->code === 'calendar') {
                DB::table('meta_calendars')->updateOrInsert(['meta_id' => $meta->id], ['item_label' => $item]);
            }
        }
    }

    /** The gantt and calendar metas, with their type's code. */
    private function metas(): iterable
    {
        return DB::table('metas')->join('meta_types', 'meta_types.id', '=', 'metas.type_id')
            ->whereIn('meta_types.code', ['gantt', 'calendar'])
            ->get(['metas.id', 'metas.ref_meta_id', 'metas.json_config', 'meta_types.code']);
    }
};
