<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compatibilidades: un artículo puede ser compatible con varios dispositivos
 * y un dispositivo puede aparecer en varios artículos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('articulo_dispositivo', function (Blueprint $table) {
            $table->foreignId('articulo_inventario_id')->constrained('articulos_inventario')->cascadeOnDelete();
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->restrictOnDelete();
            $table->timestamps();

            $table->primary(['articulo_inventario_id', 'dispositivo_id']);
            $table->index('dispositivo_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('articulo_dispositivo');
    }
};
