<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pagos mensuales (gastos recurrentes) con cuenta habitual y, si la cuenta es en divisa, la cantidad habitual en esa divisa.
 * La cotización no se guarda: se confirma en cada pago. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gastos_recurrentes', function (Blueprint $table) {
            $table->foreignId('cuenta_financiera_id')->nullable()->constrained('cuentas_financieras')->nullOnDelete();
            $table->string('moneda', 5)->nullable();
            $table->decimal('importe_moneda', 18, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gastos_recurrentes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cuenta_financiera_id');
            $table->dropColumn(['moneda', 'importe_moneda']);
        });
    }
};
