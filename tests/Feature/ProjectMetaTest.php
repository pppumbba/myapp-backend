<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaType;
use App\Models\User;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Project metas: their params map metas to them (ref_meta_id), params without one are folders. */
class ProjectMetaTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_project_maps_metas_in_folders(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
        $type = MetaType::where('code', 'project')->firstOrFail();
        $grid = Meta::where('code', 'proc_items_grid')->firstOrFail();

        $project = $this->postJson('/api/metas', ['code' => 'stock_project', 'name' => 'Stock', 'type_id' => $type->id])->assertCreated()->json('id');
        $folder = $this->postJson("/api/metas/{$project}/params", [
            'label_name' => 'Catalog', 'param_name' => 'catalog', 'field_path' => 'catalog', 'data_type' => 'string', 'order_number' => 1,
        ])->assertCreated()->json('id');
        $this->postJson("/api/metas/{$project}/params", [
            'label_name' => $grid->name, 'param_name' => $grid->code, 'field_path' => $grid->code, 'data_type' => 'string',
            'ref_meta_id' => $grid->id, 'parent_id' => $folder, 'order_number' => 1,
        ])->assertCreated();

        $this->getJson("/api/metas/{$project}/params")->assertOk()
            ->assertJsonPath('0.label_name', 'Catalog')
            ->assertJsonPath('0.children.0.ref_meta_id', $grid->id);

        // Removing the folder takes its rows out of the project; the meta itself stays.
        $this->deleteJson("/api/params/{$folder}")->assertNoContent();
        $this->getJson("/api/metas/{$project}/params")->assertOk()->assertJsonCount(0);
        $this->assertModelExists($grid);
    }

    public function test_a_project_keeps_its_open_tabs_without_a_version(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
        $type = MetaType::where('code', 'project')->firstOrFail();
        $grid = Meta::where('code', 'proc_items_grid')->firstOrFail();
        $project = $this->postJson('/api/metas', ['code' => 'tabs_project', 'name' => 'Tabs', 'type_id' => $type->id, 'json_config' => ['keep' => 1]])->assertCreated()->json('id');
        $row = $this->postJson("/api/metas/{$project}/params", [
            'label_name' => $grid->name, 'param_name' => $grid->code, 'field_path' => $grid->code, 'data_type' => 'string',
            'ref_meta_id' => $grid->id, 'order_number' => 1,
        ])->assertCreated()->json('id');
        $versions = DB::table('meta_versions')->where('meta_id', $project)->count();

        // Rows of another meta are left out.
        $other = $grid->params()->value('id');
        $this->putJson("/api/metas/{$project}/tabs", ['open' => [$row, $other], 'active' => $row])
            ->assertOk()->assertExactJson(['open' => [$row], 'active' => $row]);

        $config = Meta::find($project)->json_config;
        $this->assertSame(['open' => [$row], 'active' => $row], $config['tabs']);
        $this->assertSame(1, $config['keep']);
        $this->assertSame($versions, DB::table('meta_versions')->where('meta_id', $project)->count());

        $this->putJson("/api/metas/{$grid->id}/tabs", ['open' => [], 'active' => null])->assertUnprocessable();
    }

    public function test_new_customer_schemas_get_the_project_type(): void
    {
        foreach (['customer-core.sql', 'customer-core.pgsql.sql'] as $file) {
            $this->assertStringContainsString("VALUES ('project', 'Project'", File::get(database_path("schema/{$file}")));
        }
    }
}
