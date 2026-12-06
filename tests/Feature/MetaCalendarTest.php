<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\User;
use Database\Seeders\MetaTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A calendar's settings live in meta_calendars, while the API keeps showing them in json_config. */
class MetaCalendarTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = [
        'start_field' => 'starts_at', 'end_field' => 'ends_at', 'title_field' => 'title', 'color_field' => 'color',
        'legend_field' => 'status', 'colors' => ['requested' => 'amber', 'Ирээгүй' => 'fe9a00'], 'group_field' => 'stylist',
        'item_label' => 'appointment', 'default_view' => 'week', 'day_start' => 8, 'day_end' => 20,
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

        // Stored in meta_calendars; json_config keeps only the other keys.
        $row = DB::table('meta_calendars')->where('meta_id', $id)->first();
        $this->assertSame('starts_at', $row->start_field);
        $this->assertSame(['requested' => 'amber', 'Ирээгүй' => 'fe9a00'], json_decode($row->colors, true));
        $this->assertSame(20, (int) $row->day_end);
        $this->assertSame(['filter_layout' => 'sidebar'], $this->stored($id));

        // Read back in the same shape.
        $config = $this->getJson("/api/metas/{$id}")->assertOk()->json('json_config');
        $this->assertEquals([...self::SETTINGS, 'filter_layout' => 'sidebar'], $config);

        // Setting json_config replaces them: what it leaves out is cleared.
        $this->putJson("/api/metas/{$id}", ['json_config' => ['start_field' => 'booked_at', 'filter_layout' => 'sidebar']])->assertOk();
        $this->assertEquals(['start_field' => 'booked_at', 'filter_layout' => 'sidebar'], $this->getJson("/api/metas/{$id}")->json('json_config'));
        $this->assertNull(DB::table('meta_calendars')->where('meta_id', $id)->value('colors'));

        // Changing anything else leaves them alone.
        $this->putJson("/api/metas/{$id}", ['name' => 'Bookings'])->assertOk();
        $this->assertSame('booked_at', DB::table('meta_calendars')->where('meta_id', $id)->value('start_field'));

        // Deleting the calendar takes its row with it.
        $this->deleteJson("/api/metas/{$id}")->assertSuccessful();
        $this->assertSame(0, DB::table('meta_calendars')->count());
    }

    public function test_other_metas_keep_the_same_keys_in_json_config(): void
    {
        // A Gantt chart uses some of the same names; they stay where they are.
        $config = ['start_field' => 'starts_on', 'end_field' => 'ends_on', 'color_field' => 'status', 'colors' => ['late' => 'red']];
        $id = $this->postJson('/api/metas', [
            'code' => 'project_gantt', 'name' => 'Projects', 'type_id' => $this->type('gantt'), 'table_name' => 'projects', 'json_config' => $config,
        ])->assertCreated()->json('id');

        $this->assertSame($config, $this->stored($id));
        $this->assertSame(0, DB::table('meta_calendars')->count());
    }

    public function test_a_copy_and_a_restored_version_keep_the_calendars_settings(): void
    {
        $meta = Meta::create(['code' => 'cal', 'name' => 'Calendar', 'type_id' => $this->type('calendar'), 'table_name' => 'appointments', 'json_config' => self::SETTINGS]);

        $copy = $this->postJson("/api/metas/{$meta->id}/copy")->assertCreated()->json('id');
        $this->assertSame('stylist', DB::table('meta_calendars')->where('meta_id', $copy)->value('group_field'));

        // A change, then back to the version before it.
        $this->putJson("/api/metas/{$meta->id}", ['json_config' => ['start_field' => 'booked_at']])->assertOk();
        $version = DB::table('meta_versions')->where('meta_id', $meta->id)->orderBy('id')->value('id');
        $this->assertNotNull($version);
        $this->postJson("/api/meta-versions/{$version}/restore")->assertSuccessful();
        $this->assertEquals(self::SETTINGS, $this->getJson("/api/metas/{$meta->id}")->json('json_config'));
    }
}
