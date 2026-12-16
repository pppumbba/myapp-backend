<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ExchangeRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Mongolbank's rates (its answer made up in the shape its rate table's data has) and rates by hand. */
class ExchangeRatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ExchangeRates::forget();
        $this->travelTo('2026-12-16 10:00:00');
        Http::fake(['www.mongolbank.mn/*' => Http::response(['success' => true, 'data' => [
            ['RATE_DATE' => '2026-12-15', 'USD' => '3,619.44', 'JPY' => '22.36', 'XAU' => '13,419,598.62'],
            ['RATE_DATE' => '2026-12-14', 'USD' => '3,618.29', 'JPY' => '22.30', 'XAU' => '13,400,000.00'],
            ['RATE_DATE' => '2026-01-02', 'USD' => '3,400.00'],
        ]])]);
    }

    public function test_mongolbank_rates_are_read_for_recent_days_and_not_doubled(): void
    {
        ExchangeRates::readMongolbank();
        ExchangeRates::readMongolbank();

        // The January day is older than the first read's 90 days.
        $this->assertSame(6, DB::table('exchange_rates')->count());
        $this->assertSame(13419598.62, (float) DB::table('exchange_rates')->where('currency', 'XAU')->where('rate_date', '2026-12-15')->value('rate'));
        Http::assertSentCount(1);
    }

    public function test_rate_takes_the_day_or_the_one_before_and_a_manual_rate_wins(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        ExchangeRates::readMongolbank();

        $this->getJson('/api/exchange-rates/rate?currency=usd&date=2026-12-14')->assertOk()->assertJson(['rate' => 3618.29, 'date' => '2026-12-14', 'source' => 'mongolbank']);
        // A Sunday after the last published day: the latest before it.
        $this->getJson('/api/exchange-rates/rate?currency=USD&date=2026-12-20')->assertOk()->assertJson(['rate' => 3619.44, 'date' => '2026-12-15']);
        $this->getJson('/api/exchange-rates/rate?currency=MNT')->assertOk()->assertJson(['rate' => 1]);
        $this->getJson('/api/exchange-rates/rate?currency=EUR&date=2026-12-15')->assertNotFound();

        $id = $this->postJson('/api/exchange-rates', ['rate_date' => '2026-12-15', 'currency' => 'usd', 'rate' => 3620])->assertCreated()->json('id');
        $this->getJson('/api/exchange-rates/rate?currency=USD&date=2026-12-15')->assertOk()->assertJson(['rate' => 3620, 'source' => 'manual']);
        $this->getJson('/api/exchange-rates?from=2026-12-14&to=2026-12-15&currencies=USD,JPY')->assertOk()
            ->assertJsonPath('days.0.date', '2026-12-15')->assertJsonPath('days.0.rates.USD.source', 'manual')->assertJsonPath('days.1.rates.JPY.rate', 22.3);

        $mongolbank = DB::table('exchange_rates')->where('source', 'mongolbank')->value('id');
        $this->deleteJson("/api/exchange-rates/{$mongolbank}")->assertUnprocessable();
        $this->deleteJson("/api/exchange-rates/{$id}")->assertNoContent();
    }

    public function test_only_admins_keep_rates_but_everyone_reads_them(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/exchange-rates')->assertOk();
        $this->postJson('/api/exchange-rates', ['rate_date' => '2026-12-15', 'currency' => 'USD', 'rate' => 1])->assertForbidden();
        $this->postJson('/api/exchange-rates/fetch')->assertForbidden();
    }
}
