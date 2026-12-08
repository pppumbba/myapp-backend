<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\User;
use App\Support\Xlsx;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuickColumnsTest extends TestCase
{
    use RefreshDatabase;

    private Meta $grid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        $this->grid = Meta::where('code', 'proc_items_grid')->firstOrFail();
    }

    /** @return array<string, array{0: string, 1: string}> param name => [field path, data type] */
    private function columns(): array
    {
        return MetaParam::where('main_meta_id', $this->grid->id)->get()
            ->mapWithKeys(fn ($p) => [$p->param_name => [$p->field_path, $p->data_type, $p->label_name]])->all();
    }

    public function test_a_query_adds_only_the_columns_the_meta_does_not_have(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $before = count($this->columns());

        $this->postJson("/api/metas/{$this->grid->id}/params/from-query", [
            'sql' => 'SELECT id, code, unit_price, 2 AS min_stock, \'x\' AS "Өнгө" FROM proc_items WHERE (:item IS NULL OR id = :item)',
        ])->assertOk()
            ->assertJsonPath('added', ['Min stock', 'Өнгө'])
            ->assertJsonPath('skipped', ['Id', 'Code', 'Unit price']);

        $columns = $this->columns();
        $this->assertCount($before + 2, $columns);
        $this->assertSame(['min_stock', 'integer', 'Min stock'], $columns['min_stock']);
        // A name that makes no param name keeps its own field path, which is how the rows read it.
        $this->assertSame(['Өнгө', 'string', 'Өнгө'], $columns['column1']);

        // Running it again adds nothing; a query the database refuses says why.
        $this->postJson("/api/metas/{$this->grid->id}/params/from-query", ['sql' => 'SELECT min_stock FROM (SELECT 1 AS min_stock) t'])->assertOk()->assertJsonPath('added', []);
        $this->postJson("/api/metas/{$this->grid->id}/params/from-query", ['sql' => 'SELECT nope FROM nowhere'])->assertUnprocessable();
    }

    public function test_only_admins_may_run_a_query_for_columns(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/metas/{$this->grid->id}/params/from-query", ['sql' => 'SELECT 1 AS one'])->assertForbidden();
    }

    public function test_an_excel_header_row_adds_its_new_columns(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $file = UploadedFile::fake()->createWithContent('items.xlsx', Xlsx::write('Items', ['Name', 'Shelf life', 'Хэмжээ'], [['Pens', 12, 'Large'], ['Ink', 6, 'Small']]));

        $this->post("/api/metas/{$this->grid->id}/params/from-excel", ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('added', ['Shelf life', 'Хэмжээ'])
            ->assertJsonPath('skipped', ['Name']);

        $columns = $this->columns();
        $this->assertSame(['shelf_life', 'integer', 'Shelf life'], $columns['shelf_life']);
        $this->assertSame(['column1', 'string', 'Хэмжээ'], $columns['column1']);
    }
}
