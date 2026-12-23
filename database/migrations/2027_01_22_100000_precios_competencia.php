<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Precios de la competencia: cada lista que se sube de un competidor queda guardada con su fecha (decisión del
 * propietario), con cada producto, su precio y el artículo del inventario con el que se compara.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competidores', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 100)->unique();
            $table->text('notas')->nullable();
            $table->timestamps();
        });

        Schema::create('listas_competencia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competidor_id')->constrained('competidores')->cascadeOnDelete();
            $table->date('fecha');
            $table->unsignedBigInteger('user_id')->index(); // quien la subió (usuarios viven en la base real)
            $table->string('archivo_nombre', 200)->nullable();
            $table->text('aviso')->nullable();
            $table->timestamps();
            $table->index(['competidor_id', 'fecha']);
        });

        Schema::create('precios_competencia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lista_id')->constrained('listas_competencia')->cascadeOnDelete();
            $table->string('descripcion', 200); // como figura en su lista
            $table->decimal('precio', 14, 2)->nullable(); // null: no se leyó
            $table->string('moneda', 3)->default('ARS');
            $table->foreignId('articulo_inventario_id')->nullable()->constrained('articulos_inventario')->nullOnDelete();
            $table->string('coincidencia', 12); // encontrado | dudoso | nuevo | manual
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('precios_competencia');
        Schema::dropIfExists('listas_competencia');
        Schema::dropIfExists('competidores');
    }
};
