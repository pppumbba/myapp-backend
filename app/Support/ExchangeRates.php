<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Exchange rates in MNT per one unit of a currency (exchange_rates). Mongolbank's official daily
 * rates are read once a day: its rate table's data (every day since 2001, newest first, numbers
 * as text with thousands commas) is fetched once per run and written into each company. A rate
 * typed by hand (source manual) wins on its day. Mongolbank says a day's rate is valid for
 * accounting on the next day; rate() gives the rate published on the date asked or before it.
 */
class ExchangeRates
{
    public const SOURCE = 'mongolbank';

    public const MANUAL = 'manual';

    /** Mongolbank's own data behind its rate table (not a documented API: it may change). */
    private const URL = 'https://www.mongolbank.mn/en/currency-rate-movement/data';

    /** Days read the first time; later reads go back a few days before the last one kept. */
    public const FIRST_DAYS = 90;

    /** @var array<string, array<string, string>>|null Mongolbank's rates by date, fetched once per run. */
    private static ?array $fetched = null;

    /**
     * Reads Mongolbank's rates into this company: the days since the last kept (or FIRST_DAYS).
     *
     * @return int rows added or changed
     */
    public static function readMongolbank(): int
    {
        $last = DB::table('exchange_rates')->where('source', self::SOURCE)->max('rate_date');
        $since = $last ? CarbonImmutable::parse($last)->subDays(3)->toDateString() : CarbonImmutable::today(Banks::TIMEZONE)->subDays(self::FIRST_DAYS)->toDateString();
        $rows = [];
        foreach (self::mongolbank() as $date => $rates) {
            if ($date < $since) {
                continue;
            }
            foreach ($rates as $currency => $rate) {
                $rows[] = ['rate_date' => $date, 'currency' => $currency, 'rate' => $rate, 'source' => self::SOURCE, 'created_at' => now(), 'updated_at' => now()];
            }
        }
        $count = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $count += DB::table('exchange_rates')->upsert($chunk, ['rate_date', 'currency', 'source'], ['rate', 'updated_at']);
        }

        return $count;
    }

    /**
     * Mongolbank's rates by date (Y-m-d => [currency => rate]), newest first.
     *
     * @return array<string, array<string, string>>
     */
    public static function mongolbank(): array
    {
        if (self::$fetched !== null) {
            return self::$fetched;
        }
        try {
            $response = Http::timeout(60)->retry(2, 2000, throw: false)->withoutRedirecting()
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; rates reader)', 'Accept' => 'application/json'])
                ->post(self::URL);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Mongolbank could not be reached.'));
        }
        $data = $response->json('data');
        throw_if($response->failed() || ! is_array($data), RuntimeException::class, __('Mongolbank’s rates could not be read (HTTP :status).', ['status' => $response->status()]));

        $byDate = [];
        foreach ($data as $row) {
            $date = is_array($row) ? (string) ($row['RATE_DATE'] ?? '') : '';
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                continue;
            }
            foreach ($row as $currency => $value) {
                if ($currency === 'RATE_DATE' || ! preg_match('/^[A-Z]{3}$/', (string) $currency)) {
                    continue;
                }
                $number = str_replace([',', ' '], '', (string) $value);
                if (is_numeric($number) && (float) $number > 0) {
                    $byDate[$date][$currency] = $number;
                }
            }
        }
        throw_if($byDate === [], RuntimeException::class, __('Mongolbank sent no rates.'));
        krsort($byDate);

        return self::$fetched = $byDate;
    }

    /** Forgets the fetched rates (a new run, or tests). */
    public static function forget(): void
    {
        self::$fetched = null;
    }

    /**
     * The rate of a currency on a date: that day's, else the latest before it; a manual rate wins
     * on its day. MNT is 1.
     *
     * @return array{rate: float, date: string, source: string}|null
     */
    public static function rate(string $currency, ?string $date = null): ?array
    {
        $currency = strtoupper(trim($currency));
        $date = $date ? CarbonImmutable::parse($date)->toDateString() : CarbonImmutable::today(Banks::TIMEZONE)->toDateString();
        if ($currency === 'MNT') {
            return ['rate' => 1.0, 'date' => $date, 'source' => 'MNT'];
        }
        $row = DB::table('exchange_rates')->where('currency', $currency)->where('rate_date', '<=', $date)
            ->orderByDesc('rate_date')->orderByRaw('CASE WHEN source = ? THEN 0 ELSE 1 END', [self::MANUAL])->first();

        return $row ? ['rate' => (float) $row->rate, 'date' => substr((string) $row->rate_date, 0, 10), 'source' => $row->source] : null;
    }
}
