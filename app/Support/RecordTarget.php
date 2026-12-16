<?php

namespace App\Support;

use App\Http\Controllers\Api\V1\MetaDataController;
use App\Models\Meta;
use App\Models\MetaParam;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The table a meta's records live in, its key, and columns checked to be its own: used where
 * something outside a form changes a record (bank matching, payments). A query-only meta, a
 * system table or a column the table lacks stops it.
 */
class RecordTarget
{
    /**
     * @param  list<string>  $columns
     * @return array{table: string, key: string, meta: Meta}
     */
    public static function of(int $metaId, array $columns = []): array
    {
        $meta = Meta::find($metaId);
        $table = trim((string) $meta?->table_name);
        throw_if($table === '', RuntimeException::class, __('The rule’s screen has no table of its own.'));
        $lower = strtolower($table);
        throw_if(in_array($lower, MetaDataController::BLOCKED_TABLES, true) || str_starts_with($lower, 'bank_') || $lower === 'payment_requests' || $lower === 'integrations', RuntimeException::class, __('This table cannot be matched.'));
        throw_unless(Schema::hasTable($table), RuntimeException::class, __('The table ":table" does not exist.', ['table' => $table]));
        $key = MetaParam::where('main_meta_id', $meta->id)->where('is_primary', true)->value('field_path') ?: 'id';
        foreach (array_unique([$key, ...$columns]) as $column) {
            throw_unless(Schema::hasColumn($table, $column), RuntimeException::class, __('":table" has no column ":field".', ['table' => $table, 'field' => $column]));
        }

        return ['table' => $table, 'key' => $key, 'meta' => $meta];
    }
}
