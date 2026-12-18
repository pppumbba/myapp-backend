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
 * A detail's json_config.where: two details keep their lines in one table. Here the order form's
 * lines are those without a description, and a second detail, returns, those marked "return".
 */
class DetailLineFilterTest extends TestCase
{
    use RefreshDatabase;

    private int $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->form = Meta::where('code', 'proc_order_form')->value('id');

        $lines = MetaParam::where('main_meta_id', $this->form)->where('field_path', 'lines')->first();
        $lines->update(['json_config' => ['where' => ['description' => null]] + $lines->json_config]);
        MetaParam::create([
            'main_meta_id' => $this->form, 'order_number' => 99, 'field_path' => 'returns', 'param_name' => 'returns', 'label_name' => 'Returns',
            'data_type' => 'detail', 'ref_meta_id' => $lines->ref_meta_id, 'is_show' => true,
            'json_config' => ['foreign_key' => 'purchase_order_id', 'where' => ['description' => 'return']],
        ]);
    }

    private function line(string $item, int $quantity): array
    {
        return ['item_id' => DB::table('proc_items')->where('code', $item)->value('id'), 'quantity' => $quantity, 'unit_price' => 1000];
    }

    private function order(array $values): array
    {
        return $values + ['supplier_id' => DB::table('proc_suppliers')->value('id'), 'order_date' => '2026-12-18'];
    }

    public function test_each_detail_saves_and_loads_only_its_own_lines(): void
    {
        $order = $this->postJson("/api/metas/{$this->form}/data", $this->order([
            'lines' => [$this->line('IT-002', 5), $this->line('OF-002', 10)],
            'returns' => [$this->line('IT-002', 1)],
        ]))->assertCreated()
            ->assertJsonCount(2, 'lines')
            ->assertJsonCount(1, 'returns')
            ->assertJsonPath('returns.0.description', 'return')
            ->assertJsonPath('total_amount', fn ($v) => (float) $v === 15000.0)
            ->json();

        $this->assertSame(3, DB::table('proc_purchase_order_lines')->where('purchase_order_id', $order['id'])->count());
        $this->getJson("/api/metas/{$this->form}/data/{$order['id']}")->assertOk()->assertJsonCount(2, 'lines')->assertJsonCount(1, 'returns');
    }

    public function test_saving_one_detail_leaves_the_other_detail_lines_alone(): void
    {
        $order = $this->postJson("/api/metas/{$this->form}/data", $this->order([
            'lines' => [$this->line('IT-002', 5)],
            'returns' => [$this->line('IT-002', 1), $this->line('OF-002', 2)],
        ]))->assertCreated()->json();

        // Lines sent again with one more, returns not sent: both returns stay.
        $this->putJson("/api/metas/{$this->form}/data/{$order['id']}", ['lines' => [...$order['lines'], $this->line('OF-002', 3)]])
            ->assertOk()->assertJsonCount(2, 'lines')->assertJsonCount(2, 'returns');

        // Returns emptied: only they go; the lines stay.
        $this->putJson("/api/metas/{$this->form}/data/{$order['id']}", ['returns' => []])
            ->assertOk()->assertJsonCount(2, 'lines')->assertJsonCount(0, 'returns');
        $this->assertSame(2, DB::table('proc_purchase_order_lines')->where('purchase_order_id', $order['id'])->count());
    }

    public function test_a_where_on_a_column_the_lines_do_not_have_is_refused(): void
    {
        $returns = MetaParam::where('main_meta_id', $this->form)->where('field_path', 'returns')->first();
        $returns->update(['json_config' => ['where' => ['kind' => 'return']] + $returns->json_config]);

        $this->postJson("/api/metas/{$this->form}/data", $this->order(['lines' => [$this->line('IT-002', 1)]]))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, '"kind"'));
    }
}
