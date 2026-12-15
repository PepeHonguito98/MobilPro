<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fotos opcionales de los artículos del inventario (hasta 5, con una principal). Los archivos van al disco privado.
 * Aditiva: no toca articulos_inventario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('articulo_fotos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('articulo_inventario_id')->constrained('articulos_inventario')->cascadeOnDelete();
            $table->string('ruta');
            $table->string('nombre_original');
            $table->string('mime', 100);
            $table->unsignedInteger('tamano');
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('principal')->default(false);
            // Sin FK: en la demo los usuarios viven en la base real.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('articulo_fotos');
    }
};
