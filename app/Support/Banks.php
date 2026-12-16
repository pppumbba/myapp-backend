<?php

namespace App\Support;

use App\Models\Integration;
use App\Support\Integrations\BankProvider;
use App\Support\Integrations\Integrations;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Reads the company's bank statements (bank_accounts → bank_transactions) through its bank
 * integrations, then matches the new incoming lines (BankMatcher). Each account reads from the day
 * before it last read up to today (the first time, the last FIRST_DAYS days); lines already kept
 * are skipped by their bank reference, so reading twice never doubles a line.
 */
class Banks
{
    public const FIRST_DAYS = 30;

    /** The banks' own day: statements are asked for by Ulaanbaatar dates. */
    public const TIMEZONE = 'Asia/Ulaanbaatar';

    /**
     * Reads every switched-on account of every switched-on bank integration.
     *
     * @return array{accounts: int, lines: int, failed: int, matched: int}
     */
    public static function readAll(?int $integrationId = null): array
    {
        $counts = ['accounts' => 0, 'lines' => 0, 'failed' => 0, 'matched' => 0];
        $keys = collect(Integrations::providers())->filter(fn ($p) => $p instanceof BankProvider)->keys()->all();
        $integrations = Integration::whereIn('provider', $keys)->where('is_active', true)
            ->when($integrationId, fn ($q) => $q->whereKey($integrationId))->orderBy('id')->get();

        foreach ($integrations as $integration) {
            // A new bank connection: its accounts come from the bank first.
            if (! DB::table('bank_accounts')->where('integration_id', $integration->id)->exists()) {
                try {
                    self::refreshAccounts($integration);
                } catch (Throwable) {
                    $counts['failed']++;

                    continue;
                }
            }
            foreach (DB::table('bank_accounts')->where('integration_id', $integration->id)->where('is_active', true)->orderBy('id')->get() as $account) {
                try {
                    $counts['lines'] += self::read($integration, $account);
                    $counts['accounts']++;
                } catch (Throwable) {
                    $counts['failed']++;
                }
            }
        }
        $counts['matched'] = BankMatcher::matchNew();

        return $counts;
    }

    /**
     * The bank's accounts for this integration: new ones are added (switched on), known ones get
     * their name and currency updated. Accounts the bank no longer lists are kept as they are.
     *
     * @return int the accounts the bank listed
     */
    public static function refreshAccounts(Integration $integration): int
    {
        $provider = self::provider($integration);
        $accounts = $integration->track(fn () => $provider->accounts($integration));
        foreach ($accounts as $a) {
            $values = ['iban' => $a['iban'], 'currency' => $a['currency'] ? strtoupper(substr($a['currency'], 0, 3)) : null, 'name' => $a['name'], 'updated_at' => now()];
            $updated = DB::table('bank_accounts')->where('integration_id', $integration->id)->where('account_number', $a['number'])->update($values);
            if ($updated === 0 && ! DB::table('bank_accounts')->where('integration_id', $integration->id)->where('account_number', $a['number'])->exists()) {
                DB::table('bank_accounts')->insert([...$values, 'integration_id' => $integration->id, 'account_number' => $a['number'], 'is_active' => true, 'created_at' => now()]);
            }
        }

        return count($accounts);
    }

    /** Reads one account's new lines; returns how many were new. Errors are kept on the account, then thrown. */
    public static function read(Integration $integration, object $account): int
    {
        $today = CarbonImmutable::today(self::TIMEZONE);
        $from = $account->read_until ? CarbonImmutable::parse($account->read_until)->subDay() : $today->subDays(self::FIRST_DAYS);
        try {
            $provider = self::provider($integration);
            $lines = $integration->track(fn () => $provider->statement($integration, $account->account_number, $from, $today));
        } catch (Throwable $e) {
            DB::table('bank_accounts')->where('id', $account->id)->update(['last_error' => mb_substr($e->getMessage(), 0, 1000), 'last_error_at' => now(), 'updated_at' => now()]);
            throw $e;
        }

        $rows = array_map(fn (array $l) => [
            'bank_account_id' => $account->id, 'bank_ref' => mb_substr($l['ref'], 0, 64), 'posted_at' => $l['posted_at'],
            'direction' => $l['direction'] === 'out' ? 'out' : 'in', 'amount' => $l['amount'], 'currency' => $l['currency'] ?? $account->currency,
            'balance' => $l['balance'], 'description' => $l['description'], 'counterparty_name' => $l['counterparty_name'] ? mb_substr($l['counterparty_name'], 0, 255) : null,
            'counterparty_account' => $l['counterparty_account'] ? mb_substr($l['counterparty_account'], 0, 64) : null,
            'raw' => json_encode($l['raw'], JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
        ], $lines);
        $new = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            $new += DB::table('bank_transactions')->insertOrIgnore($chunk);
        }
        DB::table('bank_accounts')->where('id', $account->id)->update([
            'read_until' => $today->toDateString(), 'last_read_at' => now(), 'last_error' => null, 'last_error_at' => null, 'updated_at' => now(),
        ]);

        return $new;
    }

    private static function provider(Integration $integration): BankProvider
    {
        $provider = $integration->provider();
        throw_unless($provider instanceof BankProvider, RuntimeException::class, __('This integration is not a bank.'));

        return $provider;
    }
}
