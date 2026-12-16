<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payments taken on record forms (App\Support\RecordPayments): one row per invoice opened with a
 * payment integration (QPay) for a record of a form whose json_config.pay says which field is the
 * amount and what marks it paid. The provider calls back at /api/payments/callback/{customer}/{token};
 * the payment is always checked with the provider before the record is marked paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('integration_id')->index();
            $table->unsignedBigInteger('meta_id');
            $table->string('record_id', 64);
            $table->decimal('amount', 18, 2);
            $table->string('currency', 3)->default('MNT');
            $table->string('description')->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('provider', 32);
            $table->string('invoice_id', 128)->nullable();
            $table->text('qr_text')->nullable();
            $table->mediumText('qr_image')->nullable();
            $table->string('pay_url')->nullable();
            $table->json('app_links')->nullable();
            $table->string('callback_token', 64)->unique();
            $table->decimal('paid_amount', 18, 2)->nullable();
            $table->string('provider_payment_id', 128)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->text('error')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['meta_id', 'record_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_requests');
    }
};
