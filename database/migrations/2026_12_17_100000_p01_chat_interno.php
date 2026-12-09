<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P01 v2 — chat interno del taller.
 *
 * El chat de cada orden usa las observaciones internas que ya existen (orden_notas): no se
 * duplican. Esta tabla guarda solo los mensajes y avisos del chat GLOBAL. Como las notas,
 * los mensajes no se modifican ni se borran (historial).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_mensajes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->string('tipo', 10)->default('mensaje'); // mensaje | aviso
            $t->text('texto');
            $t->timestamp('created_at');
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_mensajes');
    }
};
