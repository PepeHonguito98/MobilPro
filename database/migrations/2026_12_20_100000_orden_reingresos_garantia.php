<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reingreso por garantía sobre la MISMA orden (no se crea una orden nueva).
 *
 * Solo agrega una tabla: no cambia ni borra datos ni columnas existentes.
 * - Cada reingreso guarda fecha, motivo, quién reabrió, la entrega original que se reabre y la
 *   situación de la garantía en ese momento (días, vencimiento, si estaba vigente). La garantía
 *   vigente no implica que el reclamo esté aprobado: el motivo queda escrito para evaluarlo.
 * - Al volver a entregar el equipo, el cierre (quién retira, quién entrega, estado, trabajos,
 *   importes del momento y conformidad) queda en el MISMO registro del reingreso. La entrega
 *   original (orden_entregas, una por orden) no se toca, así no se duplican ingresos en la
 *   contabilidad ni en los informes, que cuentan una entrega por orden.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orden_reingresos')) {
            return;
        }
        Schema::create('orden_reingresos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $t->unsignedSmallInteger('numero'); // 1, 2… dentro de la orden
            $t->timestamp('fecha');
            $t->text('motivo');
            $t->string('estado_anterior', 30);
            $t->foreignId('entrega_id')->nullable()->constrained('orden_entregas')->nullOnDelete();
            $t->unsignedSmallInteger('garantia_dias')->nullable();
            $t->date('garantia_vence')->nullable();
            $t->boolean('en_garantia')->nullable(); // null: la entrega no tenía garantía cargada
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Cierre: nueva entrega del equipo.
            $t->timestamp('entregado_at')->nullable();
            $t->foreignId('entregado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->string('retirado_por', 150)->nullable();
            $t->string('retirado_documento', 30)->nullable();
            $t->text('estado_final')->nullable();
            $t->text('trabajos_realizados')->nullable();
            $t->decimal('importe_final', 14, 2)->nullable();
            $t->decimal('importe_pagado', 14, 2)->nullable();
            $t->decimal('saldo_pendiente', 14, 2)->nullable();
            $t->text('observaciones')->nullable();
            $t->boolean('conformidad')->default(false);
            $t->timestamps();

            $t->unique(['orden_id', 'numero']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_reingresos');
    }
};
