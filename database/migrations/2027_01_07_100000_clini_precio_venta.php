<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Precio de venta por renglón de una carga de Clini: al confirmarla como compra queda como el precio de ese
 * proveedor (ver IngresoProveedor). Vacío = no se cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('clini_renglones', 'precio_venta')) {
            Schema::table('clini_renglones', function (Blueprint $table) {
                $table->decimal('precio_venta', 12, 2)->nullable()->after('costo');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('clini_renglones', 'precio_venta')) {
            Schema::table('clini_renglones', function (Blueprint $table) {
                $table->dropColumn('precio_venta');
            });
        }
    }
};
