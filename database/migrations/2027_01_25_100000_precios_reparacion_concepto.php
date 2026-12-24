<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lista de precios de reparaciones: además del total que paga el cliente (repuesto incluido), la mano de obra sola de
 * cada trabajo (decisión del propietario del 24/12/2026). Las filas que ya existen quedan como «total»: no cambia nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('precios_reparacion') || Schema::hasColumn('precios_reparacion', 'concepto')) {
            return;
        }
        Schema::table('precios_reparacion', function (Blueprint $t) {
            $t->string('concepto', 10)->default('total')->after('categoria'); // total | mano_obra
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('precios_reparacion', 'concepto')) {
            Schema::table('precios_reparacion', fn (Blueprint $t) => $t->dropColumn('concepto'));
        }
    }
};
