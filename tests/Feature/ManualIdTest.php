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
 * A form whose primary key param is shown (is_show) takes the id typed by hand: saving with an
 * id updates that record, or creates it with that id. Changing it on a record saves under the new id
 * the same way and leaves the record it was opened as untouched.
 * Here the purchase order form (lines in proc_purchase_order_lines.purchase_order_id).
 */
class ManualIdTest extends TestCase
{
    use RefreshDatabase;

    private int $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->form = Meta::where('code', 'proc_order_form')->value('id');
    }

    private function showId(): void
    {
        MetaParam::where('main_meta_id', $this->form)->where('is_primary', true)->update(['is_show' => true]);
    }

    /** An existing order as the form loads it, without its own id. */
    private function order(): array
    {
        $id = DB::table('proc_purchase_orders')->min('id');
        $row = $this->getJson("/api/metas/{$this->form}/data/{$id}")->assertOk()->json();

        return [$id, $row];
    }

    public function test_a_new_id_creates_the_record_with_it(): void
    {
        $this->showId();
        [, $row] = $this->order();
        $row['id'] = 9001;
        unset($row['po_number']);
        $row['lines'] = array_map(fn ($l) => array_diff_key($l, ['id' => 1, 'purchase_order_id' => 1]), $row['lines']);

        $this->postJson("/api/metas/{$this->form}/data", $row)->assertCreated()->assertJsonPath('id', 9001);
        $this->assertTrue(DB::table('proc_purchase_orders')->where('id', 9001)->exists());
        $this->assertSame(count($row['lines']), DB::table('proc_purchase_order_lines')->where('purchase_order_id', 9001)->count());
    }

    public function test_an_existing_id_updates_that_record(): void
    {
        $this->showId();
        [$id, $row] = $this->order();
        $before = DB::table('proc_purchase_orders')->count();

        $this->postJson("/api/metas/{$this->form}/data", ['notes' => 'Typed by hand'] + $row)
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('_existing', true);
        $this->assertSame($before, DB::table('proc_purchase_orders')->count());
        $this->assertSame('Typed by hand', DB::table('proc_purchase_orders')->where('id', $id)->value('notes'));
    }

    public function test_changing_the_id_saves_a_new_record_and_leaves_the_old_one(): void
    {
        $this->showId();
        [$id, $row] = $this->order();
        $before = DB::table('proc_purchase_orders')->where('id', $id)->first();
        $oldLines = DB::table('proc_purchase_order_lines')->where('purchase_order_id', $id)->orderBy('id')->pluck('id')->all();
        unset($row['po_number']);

        $this->putJson("/api/metas/{$this->form}/data/{$id}", ['id' => 9002, 'notes' => 'The copy'] + $row)
            ->assertCreated()
            ->assertJsonPath('id', 9002);

        $this->assertEquals($before, DB::table('proc_purchase_orders')->where('id', $id)->first());
        $this->assertSame($oldLines, DB::table('proc_purchase_order_lines')->where('purchase_order_id', $id)->orderBy('id')->pluck('id')->all());
        $newLines = DB::table('proc_purchase_order_lines')->where('purchase_order_id', 9002)->pluck('id')->all();
        $this->assertCount(count($oldLines), $newLines);
        $this->assertSame([], array_intersect($oldLines, $newLines));
        $this->assertSame('The copy', DB::table('proc_purchase_orders')->where('id', 9002)->value('notes'));
    }

    public function test_changing_the_id_to_one_in_use_updates_that_record_and_leaves_the_old_one(): void
    {
        $this->showId();
        [$id, $row] = $this->order();
        $other = DB::table('proc_purchase_orders')->where('id', '!=', $id)->value('id');
        $otherPo = DB::table('proc_purchase_orders')->where('id', $other)->value('po_number');
        $notes = DB::table('proc_purchase_orders')->where('id', $id)->value('notes');

        $this->putJson("/api/metas/{$this->form}/data/{$id}", ['id' => $other, 'po_number' => $otherPo, 'notes' => 'Into the other'] + $row)
            ->assertOk()
            ->assertJsonPath('id', $other)
            ->assertJsonPath('_existing', true);
        $this->assertSame('Into the other', DB::table('proc_purchase_orders')->where('id', $other)->value('notes'));
        $this->assertSame($notes, DB::table('proc_purchase_orders')->where('id', $id)->value('notes'));
    }

    public function test_without_the_id_shown_a_sent_id_is_ignored(): void
    {
        [$id, $row] = $this->order();
        unset($row['po_number']);
        $row['lines'] = array_map(fn ($l) => array_diff_key($l, ['id' => 1, 'purchase_order_id' => 1]), $row['lines']);

        $this->postJson("/api/metas/{$this->form}/data", $row)->assertCreated()->assertJsonPath('id', fn ($v) => $v !== $id);
    }
}
