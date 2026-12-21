<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Categoría del proveedor: local (se le compra saliendo con la lista de compras) o importador. Los que ya existen quedan
 * locales (decisión del propietario).
 *
 * Sin datos: no toca registros existentes más allá del valor por defecto de la columna nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('proveedores', 'categoria')) {
            Schema::table('proveedores', function (Blueprint $table) {
                $table->string('categoria', 12)->default('local'); // local | importador
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('proveedores', 'categoria')) {
            Schema::table('proveedores', fn (Blueprint $table) => $table->dropColumn('categoria'));
        }
    }
};
