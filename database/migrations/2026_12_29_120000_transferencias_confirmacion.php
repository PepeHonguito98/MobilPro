<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transferencias recibidas al cobrar una venta o una orden: si ya se vio el dinero en la cuenta («llego») o si llega
 * más tarde («pendiente», hasta que alguien la confirme o informe que no llegó). Es un registro aparte: el movimiento
 * de caja no se edita. Se borra con su movimiento (reseteo, demo, papelera del MODO AVATAR).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transferencias_confirmacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('caja_movimiento_id')->unique()->constrained('caja_movimientos')->cascadeOnDelete();
            $table->string('estado', 12); // llego | pendiente | confirmada | no_llego
            $table->foreignId('registrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmada_at')->nullable();
            $table->string('motivo', 255)->nullable();
            $table->timestamps();
            $table->index('estado');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transferencias_confirmacion');
    }
};
