<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuenta preferida para cobrar cada categoría del inventario con cada medio de pago (por ejemplo, Módulos en efectivo →
 * «Efectivo módulos»). Como medio_cuenta: configuración de cada base (las cuentas son de cada base) y se copia a la demo.
 * Sin fila, el cobro va a la cuenta por defecto del medio, como hasta ahora.
 *
 * Tabla nueva, sin datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('categoria_cuenta')) {
            return;
        }
        Schema::create('categoria_cuenta', function (Blueprint $t) {
            $t->id();
            $t->string('categoria', 20);
            $t->string('medio', 30);
            $t->foreignId('cuenta_financiera_id')->constrained('cuentas_financieras')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['categoria', 'medio']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categoria_cuenta');
    }
};
