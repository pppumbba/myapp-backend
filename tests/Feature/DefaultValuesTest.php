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

/** A field left out of a new record or line (a form never sends the ones it hides) takes its default value. */
class DefaultValuesTest extends TestCase
{
    use RefreshDatabase;

    private int $form;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        $this->user = User::factory()->admin()->create();
        Sanctum::actingAs($this->user);
        $this->form = Meta::where('code', 'proc_order_form')->value('id');
        $lineForm = Meta::where('code', 'proc_order_line_form')->value('id');

        $this->field($this->form, 'notes')->update(['is_show' => false, 'default_value' => 'By {user_id}']);
        $this->field($this->form, 'expected_date')->update(['is_show' => false, 'default_value' => '{today}']);
        $this->field($lineForm, 'description')->update(['is_show' => false, 'default_value' => 'From stock']);
    }

    private function field(int $meta, string $path): MetaParam
    {
        return MetaParam::where('main_meta_id', $meta)->where('field_path', $path)->firstOrFail();
    }

    private function line(): array
    {
        return ['item_id' => DB::table('proc_items')->value('id'), 'quantity' => 1, 'unit_price' => 10];
    }

    public function test_fields_left_out_of_a_new_record_and_its_lines_take_their_defaults(): void
    {
        $this->postJson("/api/metas/{$this->form}/data", [
            'supplier_id' => DB::table('proc_suppliers')->value('id'),
            'order_date' => '2026-12-13',
            'lines' => [$this->line()],
        ])->assertCreated()
            ->assertJsonPath('notes', "By {$this->user->id}")
            ->assertJsonPath('expected_date', fn ($v) => str_starts_with((string) $v, now()->toDateString()))
            ->assertJsonPath('lines.0.description', 'From stock');
    }

    public function test_a_field_sent_empty_stays_empty_and_saved_records_and_lines_are_not_filled(): void
    {
        $order = $this->postJson("/api/metas/{$this->form}/data", [
            'supplier_id' => DB::table('proc_suppliers')->value('id'),
            'order_date' => '2026-12-13',
            'notes' => null,
            'lines' => [['description' => null] + $this->line()],
        ])->assertCreated()
            ->assertJsonPath('notes', null)
            ->assertJsonPath('lines.0.description', null)
            ->json();

        // Changing it: the record and its kept line stay as they are; only the new line is filled.
        $this->putJson("/api/metas/{$this->form}/data/{$order['id']}", [
            'lines' => [['id' => $order['lines'][0]['id']] + $this->line(), $this->line()],
        ])->assertOk()
            ->assertJsonPath('notes', null)
            ->assertJsonPath('lines.0.description', null)
            ->assertJsonPath('lines.1.description', 'From stock');
    }
}
