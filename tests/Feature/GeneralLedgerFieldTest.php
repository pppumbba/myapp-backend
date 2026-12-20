<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A form's gl field: its get meta gives journal lines for the form's values, and saving the
 * record saves them as the record's gl_book entry (balanced, replaced on edit, gone on delete).
 */
class GeneralLedgerFieldTest extends TestCase
{
    use RefreshDatabase;

    private int $form;

    private int $param;

    private int $cash;

    private int $sales;

    private int $line;

    private int $journal;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());

        Schema::create('objects', function (Blueprint $t) {
            $t->id();
            $t->string('code');
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('fin_account', function (Blueprint $t) {
            $t->id();
            $t->string('code');
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('gl_book', function (Blueprint $t) {
            $t->id();
            $t->date('book_date')->nullable();
            $t->string('book_number')->nullable();
            $t->text('description')->nullable();
            $t->bigInteger('book_type_id')->nullable();
            $t->bigInteger('related_book_id')->nullable();
            $t->bigInteger('object_id')->nullable();
            $t->bigInteger('template_id')->nullable();
            $t->timestamps();
        });
        Schema::create('gl_book_dtl', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('gl_book_id')->nullable();
            $t->bigInteger('sub_number')->nullable();
            $t->bigInteger('account_id')->nullable();
            $t->text('description')->nullable();
            $t->decimal('debit_amount', 20, 6)->nullable();
            $t->decimal('credit_amount', 20, 6)->nullable();
            $t->bigInteger('customer_id')->nullable();
            $t->timestamps();
        });
        Schema::create('cash_docs', function (Blueprint $t) {
            $t->id();
            $t->date('book_date')->nullable();
            $t->string('book_number')->nullable();
            $t->decimal('amount', 20, 6)->nullable();
            $t->text('description')->nullable();
            $t->timestamps();
        });
        $this->cash = DB::table('fin_account')->insertGetId(['code' => '1001', 'name' => 'Касс']);
        $this->sales = DB::table('fin_account')->insertGetId(['code' => '5001', 'name' => 'Орлого']);

        $type = fn (string $code) => MetaType::where('code', $code)->value('id');
        $field = fn (int $meta, int $order, string $path, string $type, array $extra = []) => MetaParam::create($extra + ['main_meta_id' => $meta, 'order_number' => $order, 'field_path' => $path, 'param_name' => $path, 'label_name' => $path, 'data_type' => $type, 'is_show' => true]);

        // The journal form and its line form.
        $line = Meta::create(['code' => 'gl_line', 'name' => 'Line', 'type_id' => $type('form'), 'table_name' => 'gl_book_dtl', 'is_active' => true]);
        $field($line->id, 1, 'id', 'integer', ['is_primary' => true, 'is_show' => false]);
        foreach (['gl_book_id' => 'integer', 'sub_number' => 'integer', 'account_id' => 'integer', 'debit_amount' => 'decimal', 'credit_amount' => 'decimal', 'description' => 'string'] as $i => $t) {
            $field($line->id, 2, $i, $t);
        }
        $journal = Meta::create(['code' => 'gl_journal', 'name' => 'Journal', 'type_id' => $type('form'), 'table_name' => 'gl_book', 'is_active' => true]);
        $field($journal->id, 1, 'id', 'integer', ['is_primary' => true, 'is_show' => false]);
        $field($journal->id, 2, 'lines', 'detail', ['ref_meta_id' => $line->id, 'json_config' => ['foreign_key' => 'gl_book_id']]);

        // The get meta: cash debit, sales credit, both the form's amount.
        $get = Meta::create(['code' => 'cash_gl', 'name' => 'Cash entry', 'type_id' => $type('get'), 'is_active' => true,
            'query_string' => "select 1 as sub_number, {$this->cash} as account_id, :amount as debit_amount, null as credit_amount, 'Касс' as description\nunion all select 1, {$this->sales}, null, :amount, 'Орлого'"]);

        $form = Meta::create(['code' => 'cash_form', 'name' => 'Cash in', 'type_id' => $type('form'), 'table_name' => 'cash_docs', 'is_active' => true]);
        $field($form->id, 1, 'id', 'integer', ['is_primary' => true, 'is_show' => false]);
        $field($form->id, 2, 'book_date', 'date');
        $field($form->id, 3, 'book_number', 'string');
        $field($form->id, 4, 'amount', 'decimal');
        $field($form->id, 5, 'description', 'string');
        $this->param = $field($form->id, 6, 'journal', 'gl', ['ref_meta_id' => $get->id])->id;
        $this->form = $form->id;
        $this->line = $line->id;
        $this->journal = $journal->id;
    }

    private function entry(float $amount): array
    {
        return [
            ['sub_number' => 1, 'account_id' => $this->cash, 'debit_amount' => $amount],
            ['sub_number' => 1, 'account_id' => $this->sales, 'credit_amount' => $amount],
        ];
    }

    public function test_the_field_names_the_journal_forms_and_its_get_meta_gives_the_lines(): void
    {
        $this->getJson("/api/metas/{$this->form}/gl/{$this->param}")->assertOk()
            ->assertJsonPath('journal_form_id', $this->journal)
            ->assertJsonPath('line_form_id', $this->line);

        $this->postJson("/api/metas/{$this->form}/gl/{$this->param}/lines", ['values' => ['amount' => 250]])->assertOk()
            ->assertJsonCount(2, 'lines')
            ->assertJsonPath('lines.0.account_id', $this->cash)
            ->assertJsonPath('lines.1.credit_amount', fn ($v) => (float) $v === 250.0);
    }

    public function test_a_details_lines_reach_the_get_meta_as_json(): void
    {
        Meta::where('code', 'cash_gl')->update(['query_string' => "select 1 as sub_number, {$this->cash} as account_id, (select sum(json_extract(value, '$.cost')) from json_each(:items)) as debit_amount, null as credit_amount"]);

        $this->postJson("/api/metas/{$this->form}/gl/{$this->param}/lines", ['values' => ['items' => [['cost' => 120], ['cost' => 80.5]], 'journal' => [['x' => 1]]]])->assertOk()
            ->assertJsonPath('lines.0.debit_amount', fn ($v) => (float) $v === 200.5);
    }

    public function test_the_journal_page_finds_the_journal_form(): void
    {
        $this->getJson('/api/gl/forms')->assertOk()->assertJsonPath('journal_form_id', $this->journal)->assertJsonPath('line_form_id', $this->line);
    }

    public function test_saving_the_record_saves_replaces_and_deletes_its_entry(): void
    {
        $doc = $this->postJson("/api/metas/{$this->form}/data", ['book_date' => '2026-12-20', 'book_number' => 'КО-1', 'amount' => 500, 'description' => 'Борлуулалт', 'journal' => $this->entry(500)])
            ->assertCreated()
            ->assertJsonCount(2, 'journal')
            ->json();

        $book = DB::table('gl_book')->first();
        $this->assertSame('КО-1', $book->book_number);
        $this->assertSame((int) $doc['id'], (int) $book->related_book_id);
        $this->assertSame('cash_docs', DB::table('objects')->where('id', $book->object_id)->value('code'));
        $this->assertSame($book->id, $doc['_gl_book_id']);

        // Edited: the same entry, its lines replaced.
        $this->putJson("/api/metas/{$this->form}/data/{$doc['id']}", ['amount' => 700, 'journal' => $this->entry(700)])->assertOk();
        $this->assertSame(1, DB::table('gl_book')->count());
        $this->assertSame(700.0, (float) DB::table('gl_book_dtl')->sum('debit_amount'));

        // Not sent: the entry stays as it is.
        $this->putJson("/api/metas/{$this->form}/data/{$doc['id']}", ['description' => 'x'])->assertOk()->assertJsonCount(2, 'journal');

        $this->deleteJson("/api/metas/{$this->form}/data/{$doc['id']}")->assertNoContent();
        $this->assertSame(0, DB::table('gl_book')->count());
        $this->assertSame(0, DB::table('gl_book_dtl')->count());
    }

    public function test_an_unbalanced_or_unknown_account_entry_is_refused_and_nothing_is_saved(): void
    {
        $lines = $this->entry(500);
        $lines[1]['credit_amount'] = 400;
        $this->postJson("/api/metas/{$this->form}/data", ['book_date' => '2026-12-20', 'amount' => 500, 'journal' => $lines])
            ->assertStatus(422)->assertJsonValidationErrors('journal');

        $lines = $this->entry(500);
        $lines[0]['account_id'] = 999;
        $this->postJson("/api/metas/{$this->form}/data", ['book_date' => '2026-12-20', 'amount' => 500, 'journal' => $lines])
            ->assertStatus(422)->assertJsonValidationErrors('journal.0.account_id');

        $lines = $this->entry(500);
        $lines[0]['credit_amount'] = 500;
        $this->postJson("/api/metas/{$this->form}/data", ['book_date' => '2026-12-20', 'amount' => 500, 'journal' => $lines])
            ->assertStatus(422)->assertJsonValidationErrors('journal.0.debit_amount');

        $this->assertSame(0, DB::table('cash_docs')->count());
        $this->assertSame(0, DB::table('gl_book')->count());
    }
}
