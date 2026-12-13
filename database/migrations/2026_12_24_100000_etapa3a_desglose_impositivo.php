<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan maestro económico — Etapa 3A: desglose neto / impuesto / total. Solo agrega; no toca datos.
 *
 * Estructura neutral: no cambia ningún total, asiento ni saldo existente. Un comprobante sin
 * desglose sigue siendo «no discriminado». El criterio fiscal (qué alícuotas existen, si los
 * precios las incluyen) lo carga el propietario o el contador; no se precarga nada.
 *
 * - alicuotas: alícuotas configurables (nombre y tasa). No se borran: se desactivan.
 * - comprobante_desgloses: líneas inmutables de neto/impuesto/total de un comprobante (venta,
 *   gasto o movimiento de proveedor). La tasa queda copiada para que un cambio posterior de la
 *   alícuota no altere lo ya registrado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alicuotas', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 60)->unique();
            $table->decimal('tasa', 5, 2);
            $table->boolean('activa')->default(true);
            $table->timestamps();
        });

        Schema::create('comprobante_desgloses', function (Blueprint $table) {
            $table->id();
            $table->string('origen_type', 40);
            $table->unsignedBigInteger('origen_id');
            $table->foreignId('alicuota_id')->constrained('alicuotas')->restrictOnDelete();
            $table->decimal('tasa', 5, 2);
            $table->decimal('neto', 14, 2);
            $table->decimal('impuesto', 14, 2);
            $table->decimal('total', 14, 2);
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['origen_type', 'origen_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comprobante_desgloses');
        Schema::dropIfExists('alicuotas');
    }
};
