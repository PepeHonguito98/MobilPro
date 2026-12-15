<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Divisas en el dinero (etapa A): cuentas en una divisa, movimientos de caja y gastos en divisa.
 *
 * - caja_movimientos: moneda (null = pesos), cantidad en la divisa, cotización usada y, al salir de una cuenta en divisa,
 *   los pesos que salen de su libro (al promedio). `importe` sigue siendo el equivalente en pesos.
 * - gastos: moneda, cantidad y cotización.
 * - cuentas_financieras.moneda pasa a 5 letras (USDT).
 * - Cuenta contable de sistema «Diferencia de cambio» (ganancia o pérdida al salir divisa a otra cotización).
 */
return new class extends Migration
{
    public function up(): void
    {
        // La moneda de una cuenta financiera admite los códigos de las divisas (3 a 5 letras, como USDT).
        Schema::table('cuentas_financieras', function (Blueprint $table) {
            $table->string('moneda', 5)->default('ARS')->change();
        });
        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->string('moneda', 5)->nullable();
            $table->decimal('importe_moneda', 18, 2)->nullable();
            $table->decimal('cotizacion', 14, 2)->nullable();
            $table->decimal('importe_libro', 14, 2)->nullable();
        });
        Schema::table('gastos', function (Blueprint $table) {
            $table->string('moneda', 5)->nullable();
            $table->decimal('importe_moneda', 18, 2)->nullable();
            $table->decimal('cotizacion', 14, 2)->nullable();
        });
        if (! DB::table('cuentas_contables')->where('clave', 'diferencia_cambio')->exists()) {
            $codigo = DB::table('cuentas_contables')->where('codigo', '4.2.90')->exists() ? '4.2.91' : '4.2.90';
            DB::table('cuentas_contables')->insert(['codigo' => $codigo, 'nombre' => 'Diferencia de cambio', 'tipo' => 'ingreso', 'imputable' => true,
                'activa' => true, 'sistema' => true, 'clave' => 'diferencia_cambio', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $id = DB::table('cuentas_contables')->where('clave', 'diferencia_cambio')->value('id');
        if ($id !== null && ! DB::table('asiento_lineas')->where('cuenta_id', $id)->exists()) {
            DB::table('cuentas_contables')->where('id', $id)->delete();
        }
        Schema::table('gastos', function (Blueprint $table) {
            $table->dropColumn(['moneda', 'importe_moneda', 'cotizacion']);
        });
        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->dropColumn(['moneda', 'importe_moneda', 'cotizacion', 'importe_libro']);
        });
    }
};
