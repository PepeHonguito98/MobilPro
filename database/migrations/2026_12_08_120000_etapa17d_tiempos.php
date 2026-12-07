<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 17D — Cronómetro por orden.
 *
 * orden_tiempos: cada tramo de trabajo efectivo de una persona sobre una orden (inicio y
 * fin en UTC). Un tramo abierto (fin vacío) es el cronómetro corriendo; pausar o finalizar
 * lo cierra («pausa» o «fin»); reanudar abre otro tramo. Una persona no puede tener dos
 * cronómetros corriendo a la vez (lo controla el servicio con la fila del usuario bloqueada).
 *
 * El tiempo calendario por etapa sale del historial de estados (ya existente): no se guarda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orden_tiempos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('estado_orden', 30); // estado de la orden al iniciar el tramo
            $table->timestamp('inicio');
            $table->timestamp('fin')->nullable();
            $table->string('cierre', 10)->nullable(); // pausa | fin | sistema
            $table->unsignedInteger('segundos')->nullable(); // al cerrar
            $table->timestamps();
            $table->index(['user_id', 'fin']);
            $table->index(['orden_id', 'inicio']);
            $table->index(['inicio']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_tiempos');
    }
};
