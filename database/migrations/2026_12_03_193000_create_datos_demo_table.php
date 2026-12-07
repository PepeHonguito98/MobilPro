<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de los datos de demostración (ClientesYOrdenesDemoSeeder).
 *
 * Cada fila dice qué registro creó la demo y con qué clave estable ("cliente-03",
 * "orden-12"): así el seeder no duplica al volver a ejecutarse y `demo:retirar` borra
 * SOLO lo que creó la demo, sin agregar columnas a las tablas reales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('datos_demo', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 20); // cliente | orden
            $table->string('ref', 40);
            $table->unsignedBigInteger('registro_id');
            $table->timestamps();

            $table->unique(['tipo', 'ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('datos_demo');
    }
};
