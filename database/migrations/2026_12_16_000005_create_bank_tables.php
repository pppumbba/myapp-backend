<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank statements (App\Support\Banks): a company's bank integrations (Khan Bank, Golomt Bank
 * Corporate Gateway) read the statements of their bank_accounts once a day into
 * bank_transactions, one row per statement line (never twice: unique per account and the bank's
 * own reference). Incoming lines are matched to records by bank_match_rules: exactly one record
 * whose reference is in the line's description and whose amount is the line's is marked paid
 * (set_field = set_value), the previous value kept so the match can be undone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('integration_id')->index();
            $table->string('account_number', 64);
            $table->string('iban', 64)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->date('read_until')->nullable();
            $table->dateTime('last_read_at')->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('last_error_at')->nullable();
            $table->timestamps();
            $table->unique(['integration_id', 'account_number']);
        });

        Schema::create('bank_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bank_account_id')->index();
            $table->string('bank_ref', 64);
            $table->dateTime('posted_at')->nullable()->index();
            $table->string('direction', 3);
            $table->decimal('amount', 18, 2);
            $table->string('currency', 3)->nullable();
            $table->decimal('balance', 18, 2)->nullable();
            $table->text('description')->nullable();
            $table->string('counterparty_name')->nullable();
            $table->string('counterparty_account', 64)->nullable();
            $table->json('raw')->nullable();
            $table->unsignedBigInteger('matched_rule_id')->nullable();
            $table->unsignedBigInteger('matched_meta_id')->nullable();
            $table->unsignedBigInteger('matched_record_id')->nullable();
            $table->text('matched_previous')->nullable();
            $table->dateTime('matched_at')->nullable();
            $table->unsignedBigInteger('matched_by')->nullable();
            $table->timestamps();
            $table->unique(['bank_account_id', 'bank_ref']);
            $table->index(['matched_meta_id', 'matched_record_id']);
        });

        Schema::create('bank_match_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('meta_id');
            $table->string('reference_field', 64);
            $table->string('amount_field', 64);
            $table->string('set_field', 64);
            $table->string('set_value');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_match_rules');
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('bank_accounts');
    }
};
