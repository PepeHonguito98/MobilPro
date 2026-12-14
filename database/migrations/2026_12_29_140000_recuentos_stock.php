<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recuentos de stock por categoría (módulos, baterías…). Mientras un recuento está abierto, cada artículo de la
 * categoría está «pendiente» (rojo) hasta que alguien carga cuántas unidades hay (verde): en el recorrido del
 * recuento o al venderlo. Si la cantidad difiere del sistema, el stock se ajusta con un movimiento «recuento»
 * (inventario_movimientos): el conteo guarda cuánto había en el sistema, cuánto se contó y la diferencia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recuentos_stock', function (Blueprint $table) {
            $table->id();
            $table->string('categoria', 20);
            $table->string('estado', 10)->default('abierto'); // abierto | cerrado
            $table->foreignId('iniciado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cerrado_at')->nullable();
            $table->timestamps();
            $table->index(['categoria', 'estado']);
        });

        Schema::create('recuento_stock_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recuento_id')->constrained('recuentos_stock')->cascadeOnDelete();
            $table->foreignId('articulo_inventario_id')->constrained('articulos_inventario')->cascadeOnDelete();
            $table->integer('stock_sistema');
            $table->integer('cantidad_contada');
            $table->integer('diferencia');
            $table->string('origen', 10); // recuento | venta
            $table->foreignId('venta_id')->nullable()->constrained('ventas')->nullOnDelete();
            $table->foreignId('movimiento_id')->nullable()->constrained('inventario_movimientos')->nullOnDelete();
            $table->foreignId('contado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['recuento_id', 'articulo_inventario_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recuento_stock_items');
        Schema::dropIfExists('recuentos_stock');
    }
};
