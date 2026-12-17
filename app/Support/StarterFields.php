<?php

namespace App\Support;

use App\Http\Controllers\Api\V1\MetaDataController;
use App\Models\Meta;
use App\Models\MetaParam;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The fields a new calendar, gantt or map starts with, so it works before anything else is set:
 * an id, what names a record, and the fields that place it, each holding its position (start,
 * end, title, location…) so the type's settings already point at them. Only a meta made with no
 * fields gets them (one made with json_config fields has those already); its table is made too
 * when it doesn't exist yet (makeTable).
 */
class StarterFields
{
    /** @var array<string, list<array{field_path: string, label_name: string, data_type: string, position?: string, is_label?: bool}>> */
    private const FIELDS = [
        'calendar' => [
            ['field_path' => 'title', 'label_name' => 'Title', 'data_type' => 'string', 'position' => 'title', 'is_label' => true],
            ['field_path' => 'starts_at', 'label_name' => 'Starts', 'data_type' => 'datetime', 'position' => 'start'],
            ['field_path' => 'ends_at', 'label_name' => 'Ends', 'data_type' => 'datetime', 'position' => 'end'],
        ],
        'gantt' => [
            ['field_path' => 'name', 'label_name' => 'Name', 'data_type' => 'string', 'position' => 'title', 'is_label' => true],
            ['field_path' => 'start_date', 'label_name' => 'Start', 'data_type' => 'date', 'position' => 'start'],
            ['field_path' => 'end_date', 'label_name' => 'End', 'data_type' => 'date', 'position' => 'end'],
            ['field_path' => 'progress', 'label_name' => 'Progress', 'data_type' => 'decimal', 'position' => 'progress'],
        ],
        'map' => [
            ['field_path' => 'name', 'label_name' => 'Name', 'data_type' => 'string', 'position' => 'title', 'is_label' => true],
            ['field_path' => 'location', 'label_name' => 'Place', 'data_type' => 'map', 'position' => 'location'],
        ],
    ];

    /** Adds the starter fields to a just-made meta of these types that has none; true when it did. */
    public static function add(Meta $meta): bool
    {
        $fields = self::FIELDS[MetaSettings::typeCode($meta->type_id)] ?? null;
        if ($fields === null || MetaParam::where('main_meta_id', $meta->id)->exists()) {
            return false;
        }
        $positions = MetaSettings::hasPositions();

        MetaParam::create([
            'main_meta_id' => $meta->id, 'order_number' => 1, 'field_path' => 'id', 'param_name' => 'id', 'label_name' => 'Id',
            'data_type' => 'integer', 'is_primary' => true, 'is_show' => false,
        ]);
        foreach ($fields as $i => $field) {
            MetaParam::create([
                'main_meta_id' => $meta->id,
                'order_number' => $i + 2,
                'field_path' => $field['field_path'],
                'param_name' => $field['field_path'],
                'label_name' => $field['label_name'],
                'data_type' => $field['data_type'],
                'is_show' => true,
                'is_label' => $field['is_label'] ?? false,
                'is_criteria' => $field['is_label'] ?? false,
                'position' => $positions ? ($field['position'] ?? null) : null,
            ]);
        }

        return true;
    }

    /**
     * Makes the meta's table from its starter fields: id, the fields, created_at and updated_at.
     * Only a new table: none when the name is empty, not a plain name, one of the app's own
     * tables, or already there (the meta then reads that one). Not in a transaction: making a
     * table ends one on MySQL. Returns the table made, or null.
     */
    public static function makeTable(Meta $meta): ?string
    {
        $table = strtolower(trim((string) $meta->table_name));
        if (! preg_match('/^[a-z][a-z0-9_]{1,62}$/', $table)
            || in_array($table, MetaDataController::BLOCKED_TABLES, true) || str_starts_with($table, 'meta_')
            || Schema::hasTable($table)) {
            return null;
        }
        $specs = MetaParam::where('main_meta_id', $meta->id)->whereNull('parent_id')->where('field_path', '<>', 'id')
            ->orderBy('order_number')->get()->map(fn (MetaParam $p) => Structure::spec($p))->all();

        try {
            Schema::create($table, function (Blueprint $t) use ($specs) {
                $t->id();
                foreach ($specs as $spec) {
                    Structure::column($t, $spec);
                }
                $t->timestamps();
            });
        } catch (Throwable $e) {
            Schema::dropIfExists($table);
            report($e);

            return null;
        }

        return $table;
    }
}
