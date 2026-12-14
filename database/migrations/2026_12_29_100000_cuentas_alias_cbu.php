<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuentas financieras: alias y CBU (o CVU) como datos de la cuenta, para tenerlos a mano al cobrar o
 * transferir. Opcionales; las cuentas existentes quedan sin ellos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuentas_financieras', function (Blueprint $table) {
            $table->string('alias', 20)->nullable()->after('identificador');
            $table->string('cbu', 22)->nullable()->after('alias');
        });
    }

    public function down(): void
    {
        Schema::table('cuentas_financieras', function (Blueprint $table) {
            $table->dropColumn(['alias', 'cbu']);
        });
    }
};
