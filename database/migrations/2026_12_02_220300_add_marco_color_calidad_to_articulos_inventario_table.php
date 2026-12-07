<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datos adicionales del artículo. Solo agrega columnas con valor por defecto:
 * los 489 artículos existentes quedan intactos.
 *
 * - con_marco: false por defecto ("sin marco" no se muestra).
 * - color:     NULL = negro (no se muestra).
 * - calidad:   NULL, ORIGINAL, OLED o INCELL (validado en Laravel).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articulos_inventario', function (Blueprint $table) {
            $table->boolean('con_marco')->default(false)->after('descripcion');
            $table->string('color', 50)->nullable()->after('con_marco');
            $table->string('calidad', 10)->nullable()->after('color');
        });
    }

    public function down(): void
    {
        Schema::table('articulos_inventario', function (Blueprint $table) {
            $table->dropColumn(['con_marco', 'color', 'calidad']);
        });
    }
};
