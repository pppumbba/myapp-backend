<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E-barimt receipts issued from record forms (App\Support\EBarimtReceipts): which record, B2C or
 * B2B, the amounts sent, and what PosAPI answered (the 33-digit id, lottery, QR data, its date,
 * needed to return it). A returned receipt is kept, marked returned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ebarimt_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('integration_id')->nullable();
            $table->unsignedBigInteger('meta_id');
            $table->string('record_id', 64);
            $table->string('type', 16);
            $table->string('customer_tin', 14)->nullable();
            $table->string('customer_name')->nullable();
            $table->string('consumer_no', 16)->nullable();
            $table->decimal('total_amount', 18, 2);
            $table->decimal('total_vat', 18, 2)->default(0);
            $table->decimal('total_city_tax', 18, 2)->default(0);
            $table->string('payment_code', 16)->default('CASH');
            $table->string('status', 16)->default('issued');
            $table->string('receipt_id', 40)->nullable()->unique();
            $table->string('lottery', 32)->nullable();
            $table->text('qr_data')->nullable();
            $table->string('receipt_date', 32)->nullable();
            $table->json('items')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->unsignedBigInteger('returned_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['meta_id', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ebarimt_receipts');
    }
};
