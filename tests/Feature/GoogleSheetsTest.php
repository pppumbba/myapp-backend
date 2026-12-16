<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\SheetSync;
use App\Models\User;
use App\Support\SheetSyncs;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GoogleSheetsTest extends TestCase
{
    use RefreshDatabase;

    private const SHEET = 'https://docs.google.com/spreadsheets/d/1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789/edit#gid=0';

    private const SHEET_ID = '1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    /** A made-up service account with a throwaway key made for these tests, signed for real so the JWT step runs. */
    private function serviceAccount(): string
    {
        $pem = file_get_contents(base_path('tests/fixtures/google-test-key.pem'));

        return json_encode(['type' => 'service_account', 'client_email' => 'sync@shop-test.iam.gserviceaccount.com', 'private_key_id' => 'k1', 'private_key' => $pem]);
    }

    private function integration(): int
    {
        return $this->postJson('/api/integrations', ['provider' => 'google_sheets', 'secrets' => ['service_account' => $this->serviceAccount()]])->assertCreated()->json('id');
    }

    private function grid(): int
    {
        return Meta::where('code', 'proc_suppliers_grid')->value('id');
    }

    /** Google answering: a token, a spreadsheet with a tab "Old" only, and every write. */
    private function fakeGoogle(array $firstCell = []): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'sheets.googleapis.com/v4/spreadsheets/*/values/*A1:A1' => Http::response($firstCell === [] ? ['range' => 'x'] : ['values' => $firstCell]),
            'sheets.googleapis.com/v4/spreadsheets/'.self::SHEET_ID.'?*' => Http::response(['sheets' => [['properties' => ['title' => 'Old']]]]),
            'sheets.googleapis.com/*' => Http::response([]),
        ]);
    }

    public function test_a_key_that_is_not_a_service_account_is_refused_and_a_good_one_shows_its_email(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'google_sheets', 'secrets' => ['service_account' => '{"type":"user"}']])
            ->assertUnprocessable()->assertJsonValidationErrors('secrets.service_account');

        $id = $this->integration();
        $this->getJson('/api/integrations')->assertJsonPath('integrations.0.settings.client_email', 'sync@shop-test.iam.gserviceaccount.com')
            ->assertJsonMissingPath('integrations.0.secrets');

        $this->fakeGoogle();
        $this->postJson("/api/integrations/{$id}/test")->assertOk()->assertJsonPath('message', fn (string $m) => str_contains($m, 'sync@shop-test.iam.gserviceaccount.com'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://oauth2.googleapis.com/token' && count(explode('.', $r['assertion'])) === 3);
    }

    public function test_a_grid_replaces_its_tab_making_the_tab_first(): void
    {
        $integration = $this->integration();
        $this->fakeGoogle();

        $sync = $this->postJson("/api/metas/{$this->grid()}/sheet-syncs", ['integration_id' => $integration, 'spreadsheet' => self::SHEET, 'sheet_name' => 'Suppliers', 'mode' => 'replace', 'schedule' => 'daily'])
            ->assertCreated()->assertJsonPath('spreadsheet_id', self::SHEET_ID)->json('id');
        $suppliers = DB::table('proc_suppliers')->count();

        $this->postJson("/api/metas/{$this->grid()}/sheet-syncs/{$sync}/run")->assertOk()->assertJsonPath('sync.last_rows', $suppliers)->assertJsonPath('sync.last_error', null);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), ':batchUpdate') && $r['requests'][0]['addSheet']['properties']['title'] === 'Suppliers');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), rawurlencode("'Suppliers'").':clear'));
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), 'valueInputOption=RAW') && count($r['values']) === $suppliers + 1
            && $r->hasHeader('Authorization', 'Bearer ya29.test'));
    }

    public function test_append_adds_headers_only_on_an_empty_tab(): void
    {
        $integration = $this->integration();
        $sync = SheetSync::create(['meta_id' => $this->grid(), 'integration_id' => $integration, 'spreadsheet_id' => self::SHEET_ID, 'sheet_name' => 'Old', 'mode' => 'append', 'created_by' => User::value('id')]);
        $suppliers = DB::table('proc_suppliers')->count();

        $this->fakeGoogle(firstCell: [['Name']]);
        SheetSyncs::run($sync);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), ':batchUpdate'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':append?') && count($r['values']) === $suppliers);
    }

    public function test_a_failing_sync_keeps_googles_message_and_only_due_ones_run(): void
    {
        $integration = $this->integration();
        $grid = $this->grid();
        $due = SheetSync::create(['meta_id' => $grid, 'integration_id' => $integration, 'spreadsheet_id' => self::SHEET_ID, 'sheet_name' => 'A', 'mode' => 'replace', 'schedule' => 'hourly', 'created_by' => User::value('id')]);
        $byHand = SheetSync::create(['meta_id' => $grid, 'integration_id' => $integration, 'spreadsheet_id' => self::SHEET_ID, 'sheet_name' => 'B', 'mode' => 'replace', 'created_by' => User::value('id')]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test']),
            'sheets.googleapis.com/*' => Http::response(['error' => ['message' => 'The caller does not have permission']], 403),
        ]);

        $this->assertSame(['synced' => 0, 'failed' => 1], SheetSyncs::runDue());

        $this->assertStringStartsWith('Google Sheets: The caller does not have permission Is the spreadsheet shared with sync@shop-test.iam.gserviceaccount.com', $due->fresh()->last_error);
        $this->assertNull($byHand->fresh()->last_error);
    }

    public function test_only_people_who_may_change_the_grid_set_up_syncs(): void
    {
        $integration = $this->integration();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/metas/{$this->grid()}/sheet-syncs", ['integration_id' => $integration, 'spreadsheet' => self::SHEET, 'sheet_name' => 'S', 'mode' => 'replace'])->assertForbidden();
    }
}
