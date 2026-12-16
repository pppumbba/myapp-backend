<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Access;
use App\Support\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Exchange rates (App\Support\ExchangeRates): anyone signed in reads them (scripts ask rate());
 * admins add a rate by hand, remove one, or read Mongolbank's now.
 */
class ExchangeRatesController extends Controller
{
    /** GET /exchange-rates?from=&to=&currencies=USD,EUR — rates by day, newest first, and every currency kept. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'currencies' => ['nullable', 'string', 'max:200']]);
        $to = CarbonImmutable::parse($data['to'] ?? 'today')->toDateString();
        $from = CarbonImmutable::parse($data['from'] ?? CarbonImmutable::parse($to)->subDays(30)->toDateString())->toDateString();
        abort_if(CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 400, 422, __('Pick at most about a year.'));
        $currencies = array_values(array_filter(array_map(fn ($c) => strtoupper(trim($c)), explode(',', (string) ($data['currencies'] ?? 'USD,EUR,CNY,RUB,JPY,KRW')))));

        $rows = DB::table('exchange_rates')->whereBetween('rate_date', [$from, $to])->whereIn('currency', $currencies)
            ->orderByDesc('rate_date')->get(['id', 'rate_date', 'currency', 'rate', 'source']);
        $days = [];
        foreach ($rows as $r) {
            $date = substr((string) $r->rate_date, 0, 10);
            $current = $days[$date][$r->currency] ?? null;
            // A manual rate wins on its day.
            if (! $current || $r->source === ExchangeRates::MANUAL) {
                $days[$date][$r->currency] = ['id' => $r->id, 'rate' => (float) $r->rate, 'source' => $r->source];
            }
        }

        return response()->json([
            'from' => $from, 'to' => $to, 'currencies' => $currencies,
            'all_currencies' => DB::table('exchange_rates')->distinct()->orderBy('currency')->pluck('currency'),
            'days' => collect($days)->map(fn ($rates, $date) => ['date' => $date, 'rates' => $rates])->values(),
            'last_read' => DB::table('exchange_rates')->where('source', ExchangeRates::SOURCE)->max('updated_at'),
        ]);
    }

    /** GET /exchange-rates/rate?currency=USD&date=2026-12-15 — MNT per unit on that day (or the latest before). */
    public function rate(Request $request): JsonResponse
    {
        $data = $request->validate(['currency' => ['required', 'string', 'max:8'], 'date' => ['nullable', 'date']]);
        $rate = ExchangeRates::rate($data['currency'], $data['date'] ?? null);

        return $rate ? response()->json($rate) : response()->json(['message' => __('There is no rate for :currency on that day.', ['currency' => strtoupper($data['currency'])])], 404);
    }

    /** POST /exchange-rates {rate_date, currency, rate} — a rate by hand (it wins on its day). */
    public function store(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $data = $request->validate(['rate_date' => ['required', 'date'], 'currency' => ['required', 'string', 'regex:/^[A-Za-z]{3}$/'], 'rate' => ['required', 'numeric', 'gt:0', 'max:999999999999']]);
        $key = ['rate_date' => CarbonImmutable::parse($data['rate_date'])->toDateString(), 'currency' => strtoupper($data['currency']), 'source' => ExchangeRates::MANUAL];
        DB::table('exchange_rates')->updateOrInsert($key, ['rate' => $data['rate'], 'created_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now()]);

        return response()->json(DB::table('exchange_rates')->where($key)->first(), 201);
    }

    /** DELETE /exchange-rates/{id} — a rate typed by hand (Mongolbank's are kept). */
    public function destroy(Request $request, int $id): Response
    {
        Access::requireAdmin($request->user());
        $row = DB::table('exchange_rates')->find($id) ?? abort(404);
        abort_unless($row->source === ExchangeRates::MANUAL, 422, __('Only rates typed by hand can be removed.'));
        DB::table('exchange_rates')->where('id', $id)->delete();

        return response()->noContent();
    }

    /** POST /exchange-rates/fetch — Mongolbank's rates read now. */
    public function fetch(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        try {
            return response()->json(['count' => ExchangeRates::readMongolbank()]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
