<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Color de cada cuenta financiera («#22c55e»), para las tarjetas y los gráficos de Cuentas, Balances e Informes. Sin
 * dato se usa un color de una paleta fija según el orden. No cambia movimientos ni saldos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuentas_financieras', function (Blueprint $table) {
            $table->string('color', 7)->nullable()->after('nombre');
        });
    }

    public function down(): void
    {
        Schema::table('cuentas_financieras', function (Blueprint $table) {
            $table->dropColumn('color');
        });
    }
};
