<?php

use App\Models\MetaParam;
use App\Support\MetaSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A matrix's settings move from json_config (and its grids from meta_meta_map matrix_rows and
 * matrix_columns) to its params: row, column, value and weight positions (see
 * MetaSettings::saveMatrix). Down puts them back in json_config and meta_meta_map.
 */
return new class extends Migration
{
    private const KEYS = ['rows', 'columns', 'cell', 'best', 'weight', 'total'];

    public function up(): void
    {
        foreach ($this->matrices() as $meta) {
            $config = json_decode((string) $meta->json_config, true);
            $config = is_array($config) ? $config : [];
            $links = DB::table('meta_meta_map')->where('src_meta_id', $meta->id)->whereNull('src_param_id')->whereIn('type', ['matrix_rows', 'matrix_columns']);
            foreach ($links->get(['type', 'trg_meta_id']) as $link) {
                $side = $link->type === 'matrix_rows' ? 'rows' : 'columns';
                $config[$side] = ['meta_id' => (int) $link->trg_meta_id] + (array) ($config[$side] ?? []);
            }
            $links->delete();
            if (! array_intersect(self::KEYS, array_keys($config))) {
                continue;
            }
            // MetaSettings moves the keys to params and leaves the rest.
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => json_encode($config)]);
            MetaSettings::store((int) $meta->id, false);
        }
    }

    public function down(): void
    {
        $now = now();
        foreach ($this->matrices() as $meta) {
            $params = DB::table('meta_params')->where('main_meta_id', $meta->id)->whereIn('position', ['row', 'column', 'value', 'weight'])->get();
            if ($params->isEmpty()) {
                continue;
            }
            $config = MetaSettings::matrixConfig(MetaParam::hydrate($params->map(fn ($p) => (array) $p)->all()));
            foreach (['rows' => 'matrix_rows', 'columns' => 'matrix_columns'] as $side => $type) {
                if (isset($config[$side]['meta_id'])) {
                    DB::table('meta_meta_map')->insert(['src_meta_id' => $meta->id, 'trg_meta_id' => $config[$side]['meta_id'], 'type' => $type, 'created_at' => $now, 'updated_at' => $now]);
                    unset($config[$side]['meta_id']);
                }
            }
            $old = json_decode((string) $meta->json_config, true);
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => json_encode([...(is_array($old) ? $old : []), ...$config])]);
            DB::table('meta_params')->whereIn('id', $params->pluck('id'))->delete();
        }
    }

    /** @return Collection<int, object> */
    private function matrices()
    {
        $type = DB::table('meta_types')->where('code', 'matrix')->value('id');

        return $type ? DB::table('metas')->where('type_id', $type)->get(['id', 'json_config']) : collect();
    }
};
