<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estrellas del taller: cada socio, vendedor o Programador marca las órdenes que quiere priorizar, con una fecha
 * interna opcional (no es la fecha que se le informó al cliente). Una estrella por persona y orden.
 * user_id sin FK: los usuarios viven en la base real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orden_estrellas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->index();
            $table->date('fecha')->nullable()->comment('Para cuándo la necesita quien la marcó (interna)');
            $table->timestamps();
            $table->unique(['orden_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_estrellas');
    }
};
