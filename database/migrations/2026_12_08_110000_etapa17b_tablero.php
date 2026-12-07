<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 17B — Tablero de trabajo para técnicos.
 *
 * - ordenes_reparacion.prioridad: urgente | alta | normal | baja. Todas las órdenes que ya
 *   existen quedan en «normal» (no se inventa una prioridad). La etapa 18 agrega cómo se
 *   cambia (directo o por solicitud).
 * - Índice (estado, tecnico_id) para el tablero y la vista de disponibles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->string('prioridad', 10)->default('normal');
            $table->index(['estado', 'tecnico_id']);
        });
    }

    public function down(): void
    {
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->dropIndex(['estado', 'tecnico_id']);
            $table->dropColumn('prioridad');
        });
    }
};
