<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras con un retiro de caja: a qué proveedor se le compró (opcional). Se pagó con el efectivo del retiro: no genera
 * deuda con el proveedor ni cambia la ficha del artículo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retiro_rendiciones', function (Blueprint $table) {
            $table->foreignId('proveedor_id')->nullable()->after('cantidad')->constrained('proveedores')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('retiro_rendiciones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proveedor_id');
        });
    }
};
