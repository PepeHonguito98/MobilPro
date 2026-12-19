<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Precios, costos y stock por proveedor (un mismo artículo, sin duplicarlo).
 *
 * - articulo_proveedor.precio_venta: precio de venta de ese proveedor. El del preferido se copia a
 *   articulos_inventario.precio_venta (el precio «normal» del artículo).
 * - stock_proveedor: cuántas unidades hay de cada proveedor (proveedor_id NULL = «Sin proveedor»). El total sigue en
 *   articulos_inventario.stock y es siempre la suma (lo mantiene Stock::mover).
 * - inventario_movimiento_proveedores: de qué proveedores salió o entró cada movimiento de stock (el reparto).
 * - venta_detalles.proveedor_id: el proveedor elegido en la venta (orden_repuestos.proveedor_id ya existe, P01).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articulo_proveedor', function (Blueprint $table) {
            $table->decimal('precio_venta', 12, 2)->nullable()->after('coste_usdt')->comment('Precio de venta con este proveedor');
        });

        Schema::create('stock_proveedor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('articulo_inventario_id')->constrained('articulos_inventario')->cascadeOnDelete();
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->restrictOnDelete()->comment('NULL = sin proveedor');
            $table->unsignedInteger('cantidad')->default(0);
            $table->timestamps();
            $table->unique(['articulo_inventario_id', 'proveedor_id']);
        });
        // Un solo renglón «Sin proveedor» por artículo (el índice único no compara los NULL).
        DB::statement('CREATE UNIQUE INDEX stock_proveedor_sin_proveedor_unique ON stock_proveedor (articulo_inventario_id) WHERE proveedor_id IS NULL');

        Schema::create('inventario_movimiento_proveedores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('movimiento_id')->constrained('inventario_movimientos')->cascadeOnDelete();
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->restrictOnDelete();
            $table->integer('cantidad')->comment('Con signo, como el movimiento');
            $table->foreignId('revierte_id')->nullable()->constrained('inventario_movimientos')->cascadeOnDelete()
                ->comment('Movimiento original que este reparto deshace (devoluciones, anulaciones, reversiones)');
            $table->index(['revierte_id']);
        });

        Schema::table('venta_detalles', function (Blueprint $table) {
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('venta_detalles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proveedor_id');
        });
        Schema::dropIfExists('inventario_movimiento_proveedores');
        Schema::dropIfExists('stock_proveedor');
        Schema::table('articulo_proveedor', function (Blueprint $table) {
            $table->dropColumn('precio_venta');
        });
    }
};
