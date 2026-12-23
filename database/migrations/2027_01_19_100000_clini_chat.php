<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chat de Clini (en cada base, como las cargas): conversaciones de cada persona y sus mensajes.
 *
 * - datos_personales: la conversación tiene datos de clientes; desde ahí solo responden servicios de IA que no entrenan
 *   con lo recibido (config/clini.php → chat.cadena).
 * - Los adjuntos no se guardan: el mensaje conserva solo sus nombres.
 * - servicio/modelo/tokens: quién respondió y cuánto usó (el uso del chat no cuenta para el cupo de lecturas).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clini_conversaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('titulo', 120)->nullable();
            $table->boolean('datos_personales')->default(false);
            $table->timestamps();
        });

        Schema::create('clini_mensajes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversacion_id')->constrained('clini_conversaciones')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('rol', 12); // usuario, clini, aviso
            $table->text('texto');
            $table->json('adjuntos')->nullable();
            $table->string('servicio', 30)->nullable();
            $table->string('modelo', 120)->nullable();
            $table->unsignedInteger('tokens_entrada')->default(0);
            $table->unsignedInteger('tokens_salida')->default(0);
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clini_mensajes');
        Schema::dropIfExists('clini_conversaciones');
    }
};
