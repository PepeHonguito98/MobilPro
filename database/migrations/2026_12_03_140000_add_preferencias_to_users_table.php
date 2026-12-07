<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preferencias de pantalla de cada usuario (JSON), por ejemplo las columnas
 * visibles del listado de módulos:
 *   {"columnas": {"inventario": ["articulo", "modelos_tecnicos", "precio", ...]}}
 *
 * Se guardan en la base (y no en el navegador) para que valgan en cualquier
 * equipo con el que el usuario entre a MobilPro. Incremental y reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('preferencias')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('preferencias');
        });
    }
};
