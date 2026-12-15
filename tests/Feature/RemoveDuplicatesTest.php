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

/**
 * A form with Remove duplicates (meta_forms.remove_duplicates): a new record whose is_unique
 * fields all match one already there updates that one instead. Here the supplier form, with
 * name + country as the key.
 */
class RemoveDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    private int $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->form = Meta::where('code', 'proc_supplier_form')->value('id');
        MetaParam::where('main_meta_id', $this->form)->whereIn('field_path', ['name', 'country'])->update(['is_unique' => true]);
    }

    private function removeDuplicates(bool $on): void
    {
        $this->putJson("/api/metas/{$this->form}", ['json_config' => ['remove_duplicates' => $on]])
            ->assertOk()
            ->assertJsonPath('json_config.remove_duplicates', $on);
    }

    private function supplier(array $extra = []): array
    {
        return $extra + ['name' => 'Gobi Steel', 'country' => 'Mongolia', 'is_active' => true, 'supplier_type_id' => DB::table('proc_supplier_types')->where('code', 'foreign')->value('id')];
    }

    public function test_a_new_record_matching_every_unique_field_updates_the_one_there(): void
    {
        $this->removeDuplicates(true);
        $id = $this->postJson("/api/metas/{$this->form}/data", $this->supplier(['is_active' => true]))->assertCreated()->json('id');

        $this->postJson("/api/metas/{$this->form}/data", $this->supplier(['is_active' => false]))
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('_existing', true);

        $this->assertSame(1, DB::table('proc_suppliers')->where('name', 'Gobi Steel')->count());
        $this->assertFalse((bool) DB::table('proc_suppliers')->where('id', $id)->value('is_active'));
    }

    public function test_the_unique_match_wins_over_a_typed_id(): void
    {
        $this->removeDuplicates(true);
        MetaParam::where('main_meta_id', $this->form)->where('is_primary', true)->update(['is_show' => true]);
        $id = $this->postJson("/api/metas/{$this->form}/data", $this->supplier())->assertCreated()->json('id');

        $this->postJson("/api/metas/{$this->form}/data", $this->supplier(['id' => 9999, 'is_active' => false]))
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('_existing', true);
        $this->assertFalse(DB::table('proc_suppliers')->where('id', 9999)->exists());
        $this->assertFalse((bool) DB::table('proc_suppliers')->where('id', $id)->value('is_active'));
    }

    public function test_a_new_id_on_a_record_needs_its_own_unique_values(): void
    {
        $this->removeDuplicates(true);
        MetaParam::where('main_meta_id', $this->form)->where('is_primary', true)->update(['is_show' => true]);
        $id = $this->postJson("/api/metas/{$this->form}/data", $this->supplier())->assertCreated()->json('id');

        $this->putJson("/api/metas/{$this->form}/data/{$id}", $this->supplier(['id' => 9998]))->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson("/api/metas/{$this->form}/data/{$id}", $this->supplier(['id' => 9998, 'country' => 'China']))->assertCreated()->assertJsonPath('id', 9998);
        $this->assertSame('Mongolia', DB::table('proc_suppliers')->where('id', $id)->value('country'));
    }

    public function test_matching_only_some_unique_fields_adds_a_new_record(): void
    {
        $this->removeDuplicates(true);
        $this->postJson("/api/metas/{$this->form}/data", $this->supplier())->assertCreated();
        $this->postJson("/api/metas/{$this->form}/data", $this->supplier(['country' => 'China']))->assertCreated();

        $this->assertSame(2, DB::table('proc_suppliers')->where('name', 'Gobi Steel')->count());
    }

    public function test_editing_a_record_into_another_ones_key_is_refused(): void
    {
        $this->removeDuplicates(true);
        $this->postJson("/api/metas/{$this->form}/data", $this->supplier())->assertCreated();
        $other = $this->postJson("/api/metas/{$this->form}/data", $this->supplier(['country' => 'China']))->json('id');

        $this->putJson("/api/metas/{$this->form}/data/{$other}", ['country' => 'Mongolia'])->assertUnprocessable();
    }

    public function test_without_the_setting_unique_fields_still_refuse_a_duplicate(): void
    {
        $this->postJson("/api/metas/{$this->form}/data", $this->supplier(['country' => 'Testland']))->assertCreated();
        $this->postJson("/api/metas/{$this->form}/data", $this->supplier(['country' => 'Testland']))->assertUnprocessable();
    }
}
