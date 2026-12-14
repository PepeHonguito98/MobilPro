<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuentas financieras: a nombre de quién figura la cuenta (titular), para mostrarlo junto al alias y el CBU
 * cuando el cliente transfiere. Opcional; las cuentas existentes quedan sin él.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuentas_financieras', function (Blueprint $table) {
            $table->string('titular', 120)->nullable()->after('cbu');
        });
    }

    public function down(): void
    {
        Schema::table('cuentas_financieras', function (Blueprint $table) {
            $table->dropColumn('titular');
        });
    }
};
