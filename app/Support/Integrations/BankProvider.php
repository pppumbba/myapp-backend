<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Carbon\CarbonImmutable;

/**
 * A bank whose statements are read (App\Support\Banks). Each returns its lines in one shape:
 * ref (the bank's own id for the line, unique per account), posted_at (Y-m-d H:i:s or null),
 * direction (in or out), amount (positive), currency, balance, description, counterparty_name,
 * counterparty_account and raw (the line as the bank sent it).
 */
interface BankProvider
{
    /** @return list<array{number: string, iban: ?string, currency: ?string, name: ?string}> */
    public function accounts(Integration $integration): array;

    /** @return list<array{ref: string, posted_at: ?string, direction: string, amount: string, currency: ?string, balance: ?string, description: ?string, counterparty_name: ?string, counterparty_account: ?string, raw: array}> */
    public function statement(Integration $integration, string $account, CarbonImmutable $from, CarbonImmutable $to): array;
}
