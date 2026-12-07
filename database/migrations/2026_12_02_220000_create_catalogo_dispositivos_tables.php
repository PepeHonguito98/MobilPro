<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de dispositivos (celulares): marcas, dispositivos y sus códigos técnicos.
 * Solo crea tablas nuevas; no toca articulos_inventario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marcas', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 100)->unique();
            $table->timestamps();
        });

        Schema::create('dispositivos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marca_id')->constrained('marcas')->restrictOnDelete();
            $table->string('modelo', 150); // nombre comercial, ej. "A13" o "Galaxy A13"
            $table->boolean('activo')->default(true);
            $table->text('observaciones')->nullable();
            $table->timestamps();

            $table->unique(['marca_id', 'modelo']);
            $table->index('modelo');
            $table->index('activo');
        });

        Schema::create('dispositivo_codigos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->cascadeOnDelete();
            $table->string('codigo', 50)->unique(); // código técnico, ej. "SM-A135F"
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispositivo_codigos');
        Schema::dropIfExists('dispositivos');
        Schema::dropIfExists('marcas');
    }
};
