<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Códigos de caja de los módulos (SAM-001, SAM-001/OM): dicen en qué caja del estante está cada artículo.
 * Aditiva: dos columnas que pueden quedar vacías. No toca datos.
 *
 * - articulos_inventario.codigo_caja: código del artículo (único). La columna `codigo` no se usa: es texto original.
 * - marcas.prefijo_caja: prefijo de la marca en el código (SAM, MOT…), único.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articulos_inventario', function (Blueprint $table) {
            $table->string('codigo_caja', 20)->nullable()->unique();
        });

        Schema::table('marcas', function (Blueprint $table) {
            $table->string('prefijo_caja', 5)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('articulos_inventario', function (Blueprint $table) {
            $table->dropUnique(['codigo_caja']);
            $table->dropColumn('codigo_caja');
        });

        Schema::table('marcas', function (Blueprint $table) {
            $table->dropUnique(['prefijo_caja']);
            $table->dropColumn('prefijo_caja');
        });
    }
};
