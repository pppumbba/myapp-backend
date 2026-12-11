<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\User;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** POST /batch: the project manager's Save button, several changes in one transaction. */
class BatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_changes_to_several_tables_are_saved_together(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
        $grid = Meta::where('code', 'proc_items_grid')->firstOrFail();
        $grid->update(['json_config' => ['row_height' => 'compact']]);
        $param = MetaParam::where('main_meta_id', $grid->id)->firstOrFail();

        $this->postJson('/api/batch', ['ops' => [
            ['method' => 'PUT', 'path' => "/metas/{$grid->id}", 'body' => ['description' => 'Saved together']],
            ['method' => 'PUT', 'path' => "/metas/{$grid->id}", 'body' => ['json_config_patch' => ['filter_layout' => 'panel']]],
            ['method' => 'PUT', 'path' => "/params/{$param->id}", 'body' => ['label_name' => 'Renamed']],
        ]])->assertOk()
            ->assertJsonPath('results.0.status', 200)
            ->assertJsonPath('results.0.body.description', 'Saved together')
            ->assertJsonPath('results.2.body.label_name', 'Renamed');

        $grid->refresh();
        $this->assertSame('Saved together', $grid->description);
        // The patch kept the keys it did not name.
        $this->assertSame('compact', $grid->json_config['row_height']);
        $this->assertSame('panel', $grid->json_config['filter_layout']);
        $this->assertSame('Renamed', $param->fresh()->label_name);
    }

    public function test_a_later_change_uses_the_id_an_earlier_one_made(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
        $grid = Meta::where('code', 'proc_items_grid')->firstOrFail();
        $param = fn (string $code, array $more = []) => [
            'label_name' => $code, 'param_name' => $code, 'field_path' => $code, 'data_type' => 'string', 'order_number' => 90, ...$more,
        ];

        $this->postJson('/api/batch', ['ops' => [
            ['method' => 'POST', 'path' => "/metas/{$grid->id}/params", 'body' => $param('batch_group'), 'ref' => 'group'],
            ['method' => 'POST', 'path' => "/metas/{$grid->id}/params", 'body' => $param('batch_inside', ['parent_id' => '@ref:group'])],
        ]])->assertOk();

        $group = MetaParam::where('main_meta_id', $grid->id)->where('param_name', 'batch_group')->firstOrFail();
        $this->assertSame($group->id, MetaParam::where('param_name', 'batch_inside')->value('parent_id'));

        // In keys too: a workflow's layout puts a status made just before.
        $workflow = Meta::where('code', 'proc_order_workflow')->firstOrFail();
        $this->postJson('/api/batch', ['ops' => [
            ['method' => 'POST', 'path' => "/workflows/{$workflow->id}/statuses", 'body' => ['code' => 'batch_new', 'name' => 'Batch new'], 'ref' => 'status'],
            ['method' => 'PUT', 'path' => "/workflows/{$workflow->id}/layout", 'body' => ['layout' => ['statuses' => ['@ref:status' => ['x' => 5, 'y' => 6]]]]],
        ]])->assertOk();
        $made = DB::table('wfm_status')->where('code', 'batch_new')->value('id');
        $this->assertSame(['x' => 5, 'y' => 6], $workflow->fresh()->json_config['layout']['statuses'][$made]);

        // A name no earlier op made: nothing is saved.
        $this->postJson('/api/batch', ['ops' => [
            ['method' => 'POST', 'path' => "/metas/{$grid->id}/params", 'body' => $param('batch_lost', ['parent_id' => '@ref:nothing'])],
        ]])->assertUnprocessable()->assertHeader('X-Batch-Op', '0');
        $this->assertFalse(MetaParam::where('param_name', 'batch_lost')->exists());
    }

    public function test_one_failing_change_undoes_them_all(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
        $grid = Meta::where('code', 'proc_items_grid')->firstOrFail();
        $before = $grid->description;
        $param = MetaParam::where('main_meta_id', $grid->id)->firstOrFail();

        $this->postJson('/api/batch', ['ops' => [
            ['method' => 'PUT', 'path' => "/metas/{$grid->id}", 'body' => ['description' => 'Never kept']],
            ['method' => 'PUT', 'path' => "/params/{$param->id}", 'body' => ['label_name' => 'Never kept either']],
            ['method' => 'PUT', 'path' => "/metas/{$grid->id}", 'body' => ['code' => str_repeat('x', 300)]],
        ]])->assertUnprocessable()
            ->assertHeader('X-Batch-Op', '2')
            ->assertJsonValidationErrors('code');

        $this->assertSame($before, $grid->fresh()->description);
        $this->assertNotSame('Never kept either', $param->fresh()->label_name);
    }

    public function test_a_batch_only_runs_this_api_with_the_callers_rights(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        $grid = Meta::where('code', 'proc_items_grid')->firstOrFail();

        // No batch in a batch, nothing outside the API.
        Sanctum::actingAs(User::factory()->admin()->create());
        foreach (['/batch', '/../metas', 'http://example.com/x', '//example.com/x'] as $path) {
            $this->postJson('/api/batch', ['ops' => [['method' => 'POST', 'path' => $path, 'body' => []]]])
                ->assertUnprocessable()->assertJsonValidationErrors('ops.0.path');
        }
        $this->postJson('/api/batch', ['ops' => [['method' => 'GET', 'path' => "/metas/{$grid->id}"]]])
            ->assertJsonValidationErrors('ops.0.method');

        // Someone who may not change the meta: refused there, as on its own route.
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/batch', ['ops' => [
            ['method' => 'PUT', 'path' => "/metas/{$grid->id}", 'body' => ['description' => 'Not mine']],
        ]])->assertForbidden()->assertHeader('X-Batch-Op', '0');
        $this->assertNotSame('Not mine', $grid->fresh()->description);
    }
}
