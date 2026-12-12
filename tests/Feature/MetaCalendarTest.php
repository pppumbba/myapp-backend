<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\User;
use Database\Seeders\MetaTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A calendar's settings live in meta_calendars, its fields (start, end, title…) as positions on its
 * params, while the API keeps showing them all in json_config.
 */
class MetaCalendarTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = [
        'start_field' => 'starts_at', 'end_field' => 'ends_at', 'title_field' => 'title', 'color_field' => 'color',
        'legend_field' => 'status', 'group_field' => 'stylist',
        'default_view' => 'week', 'day_start' => 8, 'day_end' => 20,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MetaTypeSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    private function type(string $code): int
    {
        return (int) DB::table('meta_types')->where('code', $code)->value('id');
    }

    private function position(int $metaId, string $position): ?string
    {
        return DB::table('meta_params')->where('main_meta_id', $metaId)->where('position', $position)->value('field_path');
    }

    private function stored(int $id): ?array
    {
        return json_decode((string) DB::table('metas')->where('id', $id)->value('json_config'), true);
    }

    public function test_a_calendars_settings_are_kept_in_their_own_row_and_shown_in_json_config(): void
    {
        $id = $this->postJson('/api/metas', [
            'code' => 'appointments_calendar', 'name' => 'Appointments', 'type_id' => $this->type('calendar'),
            'table_name' => 'appointments', 'json_config' => [...self::SETTINGS, 'filter_layout' => 'sidebar'],
        ])->assertCreated()->json('id');

        // Fields are positions on its params (added, hidden, as it has none); the rest in meta_calendars;
        // json_config keeps only the other keys.
        $this->assertSame(['starts_at', 'status', 'stylist'], [$this->position($id, 'start'), $this->position($id, 'legend'), $this->position($id, 'group')]);
        $this->assertSame(0, DB::table('meta_params')->where('main_meta_id', $id)->where('is_show', true)->count());
        $row = DB::table('meta_calendars')->where('meta_id', $id)->first();
        $this->assertSame(20, (int) $row->day_end);
        $this->assertNull($this->stored($id));
        $this->assertSame('sidebar', DB::table('metas')->where('id', $id)->value('filter_layout'));

        // Read back in the same shape.
        $config = $this->getJson("/api/metas/{$id}")->assertOk()->json('json_config');
        $this->assertEquals([...self::SETTINGS, 'filter_layout' => 'sidebar'], $config);

        // Setting json_config replaces them: what it leaves out is cleared.
        $this->putJson("/api/metas/{$id}", ['json_config' => ['start_field' => 'booked_at', 'filter_layout' => 'sidebar']])->assertOk();
        $this->assertEquals(['start_field' => 'booked_at', 'filter_layout' => 'sidebar'], $this->getJson("/api/metas/{$id}")->json('json_config'));
        $this->assertNull(DB::table('meta_calendars')->where('meta_id', $id)->value('day_end'));
        $this->assertNull($this->position($id, 'group'));

        // Changing anything else leaves them alone.
        $this->putJson("/api/metas/{$id}", ['name' => 'Bookings'])->assertOk();
        $this->assertSame('booked_at', $this->position($id, 'start'));

        // Deleting the calendar takes its row with it.
        $this->deleteJson("/api/metas/{$id}")->assertSuccessful();
        $this->assertSame(0, DB::table('meta_calendars')->count());
    }

    public function test_a_calendar_has_no_colour_list_or_item_label(): void
    {
        $id = $this->postJson('/api/metas', [
            'code' => 'cal', 'name' => 'Calendar', 'type_id' => $this->type('calendar'), 'table_name' => 'appointments',
            'json_config' => ['color_field' => 'color', 'colors' => ['done' => 'green'], 'item_label' => 'visit'],
        ])->assertCreated()->json('id');

        $this->assertSame(['color_field' => 'color'], $this->getJson("/api/metas/{$id}")->json('json_config'));
        $this->assertNull($this->stored($id));
    }

    public function test_a_gantts_keys_of_the_same_names_are_not_calendar_settings(): void
    {
        // A Gantt chart uses some of the same names: they are positions on its params, not meta_calendars.
        $config = ['start_field' => 'starts_on', 'end_field' => 'ends_on', 'color_field' => 'status'];
        $id = $this->postJson('/api/metas', [
            'code' => 'project_gantt', 'name' => 'Projects', 'type_id' => $this->type('gantt'), 'table_name' => 'projects', 'json_config' => $config,
        ])->assertCreated()->assertJsonPath('json_config.start_field', 'starts_on')->json('id');

        $this->assertNull($this->stored($id));
        $this->assertSame(0, DB::table('meta_calendars')->count());
    }

    public function test_a_copy_and_a_restored_version_keep_the_calendars_settings(): void
    {
        $meta = Meta::create(['code' => 'cal', 'name' => 'Calendar', 'type_id' => $this->type('calendar'), 'table_name' => 'appointments', 'json_config' => self::SETTINGS]);

        $copy = $this->postJson("/api/metas/{$meta->id}/copy")->assertCreated()->json('id');
        $this->assertSame('stylist', $this->position($copy, 'group'));
        $this->assertSame('week', DB::table('meta_calendars')->where('meta_id', $copy)->value('default_view'));

        // A change, then back to the version before it.
        $this->putJson("/api/metas/{$meta->id}", ['json_config' => ['start_field' => 'booked_at']])->assertOk();
        $version = DB::table('meta_versions')->where('meta_id', $meta->id)->orderBy('id')->value('id');
        $this->assertNotNull($version);
        $this->postJson("/api/meta-versions/{$version}/restore")->assertSuccessful();
        $this->assertEquals(self::SETTINGS, $this->getJson("/api/metas/{$meta->id}")->json('json_config'));
    }

    public function test_a_version_from_when_fields_were_in_meta_calendars_restores_them_as_positions(): void
    {
        $meta = Meta::create(['code' => 'cal', 'name' => 'Calendar', 'type_id' => $this->type('calendar'), 'table_name' => 'appointments']);
        $versionId = DB::table('meta_versions')->insertGetId([
            'meta_id' => $meta->id, 'version_no' => 99, 'code' => 'cal', 'name' => 'Calendar', 'hash' => str_repeat('0', 64), 'created_at' => now(),
            'snapshot' => json_encode([
                'meta' => [...Meta::find($meta->id)->getAttributes(), 'json_config' => '{"filter_layout":"sidebar"}'],
                'parts' => ['calendar' => [['id' => 9, 'meta_id' => $meta->id, 'start_field' => 'starts_at', 'title_field' => 'title', 'default_view' => 'day']]],
            ]),
        ]);

        $this->postJson("/api/meta-versions/{$versionId}/restore")->assertSuccessful();
        $this->assertEquals(
            ['filter_layout' => 'sidebar', 'start_field' => 'starts_at', 'title_field' => 'title', 'default_view' => 'day'],
            $this->getJson("/api/metas/{$meta->id}")->json('json_config'),
        );
        $this->assertSame('starts_at', $this->position($meta->id, 'start'));
    }
}
