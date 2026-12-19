<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proveedor elegido en cada artículo de un pedido (a quién se le encarga). Vacío = el preferido del artículo.
 * Sirve para el precio pactado y para abrir la compra con ese proveedor; no cambia el preferido.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pedido_items', 'proveedor_id')) {
            Schema::table('pedido_items', function (Blueprint $table) {
                $table->foreignId('proveedor_id')->nullable()->after('articulo_inventario_id')->constrained('proveedores')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pedido_items', 'proveedor_id')) {
            Schema::table('pedido_items', function (Blueprint $table) {
                $table->dropConstrainedForeignId('proveedor_id');
            });
        }
    }
};
