<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\Role;
use App\Models\User;
use App\Models\WfmStatus;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccessListTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $clerk;

    private Role $buyer;

    private Role $viewer;

    private int $grid;

    private int $status;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        $this->admin = User::factory()->admin()->create();
        $this->clerk = User::factory()->create(['name' => 'Clara Clerk']);
        $this->buyer = Role::firstOrCreate(['code' => 'buyer'], ['name' => 'Buyer']);
        $this->viewer = Role::firstOrCreate(['code' => 'viewer'], ['name' => 'Viewer']);
        $this->clerk->roles()->attach([$this->buyer->id, $this->viewer->id]);

        $this->grid = Meta::where('code', 'proc_orders_grid')->value('id');
        $this->status = WfmStatus::where('workflow_meta_id', Meta::where('code', 'proc_order_workflow')->value('id'))->value('id');
        DB::table('meta_permissions')->insert([
            ['meta_id' => $this->grid, 'role_id' => $this->viewer->id, 'can_view' => true, 'can_create' => false, 'can_edit' => false, 'can_delete' => false],
            ['meta_id' => $this->grid, 'role_id' => $this->buyer->id, 'can_view' => true, 'can_create' => true, 'can_edit' => false, 'can_delete' => false],
        ]);
        DB::table('wfm_status_permissions')->insert(['status_id' => $this->status, 'role_id' => $this->buyer->id, 'can_enter' => true, 'can_see' => true]);
    }

    public function test_only_admins_see_the_lists_and_workspaces(): void
    {
        Sanctum::actingAs($this->clerk);
        $this->getJson('/api/access/user-roles')->assertForbidden();
        $this->getJson('/api/access/meta-permissions')->assertForbidden();
        $this->getJson('/api/access/status-permissions')->assertForbidden();
        $this->getJson("/api/users/{$this->clerk->id}/workspace")->assertForbidden();
    }

    public function test_lists_show_every_role_and_right_with_filters(): void
    {
        Sanctum::actingAs($this->admin);

        $pairs = $this->getJson('/api/access/user-roles?search=Clara')->assertOk()->json();
        $this->assertEqualsCanonicalizing(['Buyer', 'Viewer'], array_column(array_column($pairs, 'role'), 'name'));
        $this->assertCount(1, $this->getJson("/api/access/user-roles?search=Clara&role_id={$this->buyer->id}")->json());

        $rights = collect($this->getJson('/api/access/meta-permissions?search=orders')->assertOk()->json());
        $this->assertTrue($rights->firstWhere('role.code', 'buyer')['can_create']);
        $this->assertFalse($rights->firstWhere('role.code', 'viewer')['can_create']);

        $statuses = $this->getJson("/api/access/status-permissions?role_id={$this->buyer->id}")->assertOk()->json();
        $this->assertSame([$this->status], array_column(array_column($statuses, 'status'), 'id'));
    }

    public function test_workflows_list_and_workspace_show_statuses_rights_moves_and_grids(): void
    {
        $workflow = Meta::where('code', 'proc_order_workflow')->value('id');
        Sanctum::actingAs($this->clerk);
        $this->getJson('/api/access/workflows')->assertForbidden();
        $this->getJson("/api/access/workflows/{$workflow}/workspace")->assertForbidden();

        Sanctum::actingAs($this->admin);
        $row = collect($this->getJson('/api/access/workflows')->assertOk()->json())->firstWhere('id', $workflow);
        $this->assertGreaterThan(0, $row['statuses_count']);
        $this->assertGreaterThan(0, $row['transitions_count']);
        $this->assertGreaterThanOrEqual(1, $row['grids_count']);
        $this->assertSame(['Buyer'], $row['roles']);

        $ws = $this->getJson("/api/access/workflows/{$workflow}/workspace")->assertOk()->json();
        $status = collect($ws['statuses'])->firstWhere('id', $this->status);
        $this->assertFalse($status['enter_open']);
        $this->assertSame(['Buyer'], array_column($status['roles'], 'name'));
        $this->assertNotEmpty($ws['transitions']);
        $this->assertContains($this->grid, array_column($ws['grids'], 'id'));

        // Not a workflow: not found.
        $this->getJson("/api/access/workflows/{$this->grid}/workspace")->assertNotFound();
    }

    public function test_a_persons_workspace_adds_up_what_their_roles_give(): void
    {
        Sanctum::actingAs($this->admin);

        $ws = $this->getJson("/api/users/{$this->clerk->id}/workspace")->assertOk()->json();
        $this->assertFalse($ws['is_admin']);
        $this->assertSame(['Buyer', 'Viewer'], array_column($ws['roles'], 'name'));

        $grid = collect($ws['metas'])->firstWhere('meta.id', $this->grid);
        $this->assertTrue($grid['can_view']);
        $this->assertTrue($grid['can_create']);
        $this->assertFalse($grid['can_delete']);
        $this->assertSame(['Buyer', 'Viewer'], $grid['from']);

        $this->assertSame(['Buyer'], $ws['statuses'][0]['from']);
        $this->assertTrue($ws['statuses'][0]['can_enter']);
    }
}
