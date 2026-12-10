<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tarea 23: notificaciones internas por usuario (orden lista para retirar).
 *
 * Solo agrega una tabla: no cambia ni borra datos ni columnas existentes, y no genera avisos
 * para las órdenes que ya estaban listas. Cada fila es el aviso de UNA persona por UN cambio de
 * estado (historial_id): la restricción única impide duplicarlo, y si la orden vuelve a quedar
 * lista hay un cambio nuevo y, por lo tanto, un aviso nuevo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notificaciones')) {
            return;
        }
        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('tipo', 40);
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $t->foreignId('historial_id')->constrained('orden_estados_historial')->cascadeOnDelete();
            $t->json('datos'); // número, cliente y equipo en el momento del aviso
            $t->timestamp('leida_at')->nullable();
            $t->timestamp('created_at')->nullable();

            $t->unique(['user_id', 'tipo', 'historial_id']);
            $t->index(['user_id', 'leida_at', 'id']);
            $t->index('orden_id');
            $t->index('historial_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificaciones');
    }
};
