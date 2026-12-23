<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propuestas de Clini desde el chat: lo que Clini quiere cambiar (stock, unir artículos, datos de clientes) queda acá
 * hasta que la persona que le habló toca «Confirmar» o «Descartar». Nada cambia antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clini_propuestas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversacion_id')->constrained('clini_conversaciones')->cascadeOnDelete();
            $table->foreignId('mensaje_id')->nullable()->constrained('clini_mensajes')->nullOnDelete();
            $table->unsignedBigInteger('user_id')->index(); // quien le habló a Clini (usuarios viven en la base real)
            $table->string('tipo', 30); // ajuste_stock | unir_articulos | corregir_clientes
            $table->json('datos');
            $table->text('resumen');
            $table->string('estado', 12)->default('pendiente'); // pendiente | confirmada | descartada | fallida
            $table->text('resultado')->nullable();
            $table->timestamp('resuelta_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clini_propuestas');
    }
};
