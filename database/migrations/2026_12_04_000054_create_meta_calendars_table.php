<?php

use App\Models\MetaCalendar;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * meta_calendars: a calendar meta's settings (start, end, length, bar text, colour, key names and
 * day view row fields, its colours, what one record is called, the first view and the hours shown)
 * move out of metas.json_config into a row of their own. The API keeps showing them in json_config.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_calendars', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meta_id')->unique()->constrained('metas')->cascadeOnDelete();
            $table->string('start_field', 64)->nullable();
            $table->string('end_field', 64)->nullable();
            $table->string('duration_field', 64)->nullable();
            $table->string('title_field', 64)->nullable();
            $table->string('color_field', 64)->nullable();
            $table->json('colors')->nullable();
            $table->string('legend_field', 64)->nullable();
            $table->string('group_field', 64)->nullable();
            $table->string('item_label', 100)->nullable();
            $table->string('default_view', 8)->nullable();
            $table->unsignedTinyInteger('day_start')->nullable();
            $table->unsignedTinyInteger('day_end')->nullable();
            $table->timestamps();
        });

        // The calendars there are: their settings move over, out of json_config.
        foreach ($this->calendars() as $meta) {
            $config = json_decode((string) $meta->json_config, true) ?: [];
            $columns = MetaCalendar::columnsOf($config);
            DB::table('meta_calendars')->insert(['meta_id' => $meta->id, ...$this->stored($columns), 'created_at' => now(), 'updated_at' => now()]);
            $rest = array_diff_key($config, array_flip(MetaCalendar::KEYS));
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => $rest === [] ? null : json_encode($rest)]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('meta_calendars')->get() as $row) {
            $meta = DB::table('metas')->where('id', $row->meta_id)->first();
            if (! $meta) {
                continue;
            }
            $config = json_decode((string) $meta->json_config, true) ?: [];
            foreach (MetaCalendar::KEYS as $key) {
                $value = $key === 'colors' ? json_decode((string) $row->colors, true) : $row->{$key};
                if ($value !== null) {
                    $config[$key] = $value;
                }
            }
            DB::table('metas')->where('id', $meta->id)->update(['json_config' => $config === [] ? null : json_encode($config)]);
        }
        Schema::dropIfExists('meta_calendars');
    }

    /** @return iterable<object> */
    private function calendars(): iterable
    {
        return DB::table('metas')
            ->join('meta_types', 'meta_types.id', '=', 'metas.type_id')
            ->where('meta_types.code', 'calendar')
            ->select('metas.id', 'metas.json_config')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    private function stored(array $columns): array
    {
        // MetaCalendar no longer has colours (2026_12_12_000006 drops them); older code did.
        if (array_key_exists('colors', $columns)) {
            $columns['colors'] = $columns['colors'] === null ? null : json_encode($columns['colors']);
        }

        return $columns;
    }
};
