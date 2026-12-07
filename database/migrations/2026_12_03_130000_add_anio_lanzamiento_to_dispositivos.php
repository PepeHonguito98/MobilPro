<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Año de lanzamiento comercial de cada dispositivo (modelo comercial, no código técnico).
 *
 * Incremental: solo AGREGA tres columnas nullable a "dispositivos".
 * No modifica ni borra datos. down() las quita.
 *
 * - anio_lanzamiento:   año del lanzamiento comercial (NULL = sin dato confiable → "Unknown").
 * - anio_fuente:        de dónde salió el año (ej. "wikipedia:Samsung Galaxy A13#rev=123").
 * - anio_verificado_at: cuándo se verificó por última vez contra la fuente
 *                       (también se completa cuando se buscó y NO se encontró dato).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispositivos', function (Blueprint $table) {
            $table->unsignedSmallInteger('anio_lanzamiento')->nullable();
            $table->string('anio_fuente', 200)->nullable();
            $table->timestamp('anio_verificado_at')->nullable();

            $table->index('anio_lanzamiento'); // para el filtro "Año de lanzamiento desde"
        });
    }

    public function down(): void
    {
        Schema::table('dispositivos', function (Blueprint $table) {
            $table->dropIndex(['anio_lanzamiento']);
            $table->dropColumn(['anio_lanzamiento', 'anio_fuente', 'anio_verificado_at']);
        });
    }
};
