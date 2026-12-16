<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Statement files (App\Support\BankStatementImport): a bank account can exist without a bank
 * integration (integration_id null, bank_name says which bank), its lines imported from the
 * bank's Excel or CSV export. import_map remembers which column of that bank's file is what.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->unsignedBigInteger('integration_id')->nullable()->change();
            $table->string('bank_name')->nullable()->after('integration_id');
            $table->json('import_map')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->dropColumn(['bank_name', 'import_map']);
        });
    }
};
