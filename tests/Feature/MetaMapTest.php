<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\MetaTypeSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A map's fields (location, title, colour, legend) are positions on its params, shown in
 * json_config; its records come all at once, only those with a place.
 */
class MetaMapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MetaTypeSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    private function position(int $metaId, string $position): ?string
    {
        return DB::table('meta_params')->where('main_meta_id', $metaId)->where('position', $position)->value('field_path');
    }

    public function test_a_maps_fields_are_positions_on_its_params_and_shown_in_json_config(): void
    {
        $settings = ['location_field' => 'place', 'title_field' => 'name', 'color_field' => 'color', 'legend_field' => 'status'];
        $id = $this->postJson('/api/metas', [
            'code' => 'shops_map', 'name' => 'Shops', 'type_id' => DB::table('meta_types')->where('code', 'map')->value('id'),
            'table_name' => 'shops', 'json_config' => [...$settings, 'filter_layout' => 'sidebar'],
        ])->assertCreated()->json('id');

        // A missing field is added, hidden; the place as a map param.
        $this->assertSame('place', $this->position($id, 'location'));
        $this->assertSame('map', DB::table('meta_params')->where('main_meta_id', $id)->where('position', 'location')->value('data_type'));
        $this->assertNull(DB::table('metas')->where('id', $id)->value('json_config'));
        $this->assertSame('sidebar', DB::table('metas')->where('id', $id)->value('filter_layout'));

        $this->assertEquals([...$settings, 'filter_layout' => 'sidebar'], $this->getJson("/api/metas/{$id}")->assertOk()->json('json_config'));

        // Setting json_config replaces them.
        $this->putJson("/api/metas/{$id}", ['json_config' => ['location_field' => 'spot']])->assertOk();
        $this->assertSame('spot', $this->position($id, 'location'));
        $this->assertNull($this->position($id, 'title'));
    }

    public function test_a_new_calendar_gantt_or_map_starts_with_its_fields(): void
    {
        $make = fn (string $type) => $this->postJson('/api/metas', [
            'code' => "new_{$type}", 'name' => ucfirst($type), 'type_id' => DB::table('meta_types')->where('code', $type)->value('id'), 'table_name' => "{$type}_rows",
        ])->assertCreated()->json('id');
        $fields = fn (int $id) => DB::table('meta_params')->where('main_meta_id', $id)->orderBy('order_number')->pluck('field_path')->all();

        $calendar = $make('calendar');
        $this->assertSame(['id', 'title', 'starts_at', 'ends_at'], $fields($calendar));
        $config = $this->getJson("/api/metas/{$calendar}")->json('json_config');
        $this->assertSame(['starts_at', 'ends_at', 'title'], [$config['start_field'], $config['end_field'], $config['title_field']]);

        $gantt = $make('gantt');
        $this->assertSame(['id', 'name', 'start_date', 'end_date', 'progress'], $fields($gantt));
        $this->assertSame('progress', $this->position($gantt, 'progress'));

        $map = $make('map');
        $this->assertSame(['id', 'name', 'location'], $fields($map));
        $this->assertSame('location', $this->position($map, 'location'));
        $this->assertSame('map', DB::table('meta_params')->where('main_meta_id', $map)->where('field_path', 'location')->value('data_type'));

        // A datagrid gets none.
        $this->assertSame([], $fields($make('datagrid')));
    }

    public function test_a_new_calendar_gantt_or_map_makes_its_table_when_it_is_not_there(): void
    {
        $type = fn (string $code) => DB::table('meta_types')->where('code', $code)->value('id');

        $res = $this->postJson('/api/metas', ['code' => 'visits_map', 'name' => 'Visits', 'type_id' => $type('map'), 'table_name' => 'visits'])->assertCreated();
        $this->assertSame('visits', $res->json('made_table'));
        $this->assertSame(['id', 'name', 'location', 'created_at', 'updated_at'], Schema::getColumnListing('visits'));

        $this->postJson('/api/metas', ['code' => 'plan_gantt', 'name' => 'Plan', 'type_id' => $type('gantt'), 'table_name' => 'plan_tasks'])->assertCreated();
        $this->assertSame(['id', 'name', 'start_date', 'end_date', 'progress', 'created_at', 'updated_at'], Schema::getColumnListing('plan_tasks'));

        // A table that is there already is left as it is.
        Schema::create('bookings', fn (Blueprint $t) => $t->id());
        $res = $this->postJson('/api/metas', ['code' => 'bookings_calendar', 'name' => 'Bookings', 'type_id' => $type('calendar'), 'table_name' => 'bookings'])->assertCreated();
        $this->assertNull($res->json('made_table'));
        $this->assertSame(['id'], Schema::getColumnListing('bookings'));

        // A grid makes none.
        $this->postJson('/api/metas', ['code' => 'things_grid', 'name' => 'Things', 'type_id' => $type('datagrid'), 'table_name' => 'things_made'])->assertCreated();
        $this->assertFalse(Schema::hasTable('things_made'));
    }

    public function test_a_map_lists_every_record_with_a_place_in_one_page(): void
    {
        Schema::create('map_shops', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('place', 40)->nullable();
        });
        DB::table('map_shops')->insert([
            ...array_map(fn (int $i) => ['name' => "Shop {$i}", 'place' => '47.9'.$i.',106.9'], range(1, 150)),
            ['name' => 'Nowhere', 'place' => null],
            ['name' => 'Blank', 'place' => ''],
        ]);

        $id = $this->postJson('/api/metas', [
            'code' => 'map_shops_map', 'name' => 'Shops', 'type_id' => DB::table('meta_types')->where('code', 'map')->value('id'),
            'table_name' => 'map_shops', 'json_config' => ['location_field' => 'place', 'title_field' => 'name'],
        ])->assertCreated()->json('id');
        DB::table('meta_params')->where('main_meta_id', $id)->update(['is_show' => true]);
        DB::table('meta_params')->insert(['main_meta_id' => $id, 'field_path' => 'id', 'param_name' => 'id', 'data_type' => 'integer', 'is_primary' => true, 'order_number' => 0]);

        $page = $this->getJson("/api/metas/{$id}/data?per_page=1000")->assertOk();
        $this->assertSame(150, $page->json('total'));
        $this->assertCount(150, $page->json('data'));
    }
}
