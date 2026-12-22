<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O3: equipo de «Equipos en venta» prestado al cliente mientras se repara el suyo. Sale del stock al prestarlo y vuelve
 * al devolverlo (movimientos de stock propios); sin depósito. La orden no se entrega con un préstamo abierto.
 *
 * Tabla nueva, sin datos. La orden no borra en cascada sus préstamos (se limpian en el retiro de datos demo y el reseteo).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('prestamos_equipo')) {
            return;
        }
        Schema::create('prestamos_equipo', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->foreignId('equipo_venta_id')->constrained('equipos_venta')->restrictOnDelete();
            $t->string('estado', 10)->default('prestado')->index(); // prestado | devuelto
            $t->string('nota', 300)->nullable();
            $t->string('nota_devolucion', 300)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('devuelto_por')->nullable();
            $t->timestamp('devuelto_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prestamos_equipo');
    }
};
