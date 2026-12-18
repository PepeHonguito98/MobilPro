<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos: el cliente encarga algo que no hay, deja (o no) una seña y se lo lleva cuando llega. Aditiva: solo crea
 * tablas. La venta VT se crea recién al entregar (App\Support\Ventas\Pedidos).
 *
 * Los usuarios van sin FK: en la demo y en la prueba viven en la base real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedidos', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 20)->unique();
            $table->foreignId('cliente_id')->constrained('clientes');
            $table->string('estado', 12)->default('abierto')->index(); // abierto | entregado | cancelado
            $table->timestamp('fecha');
            $table->text('observaciones')->nullable();
            $table->foreignId('venta_id')->nullable()->constrained('ventas');
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('cerrado_por')->nullable();
            $table->timestamp('cerrado_at')->nullable();
            $table->string('motivo_cancelacion', 500)->nullable();
            $table->timestamps();
        });

        // Última tabla que crea la migración: es la que mira App\Support\Esquema\Pedidos.
        Schema::create('pedido_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_id')->constrained('pedidos')->cascadeOnDelete();
            $table->foreignId('articulo_inventario_id')->constrained('articulos_inventario');
            $table->string('descripcion', 255);
            $table->unsignedInteger('cantidad');
            $table->decimal('precio', 14, 2)->nullable()->comment('Precio unitario pactado; null = a definir');
            $table->unsignedInteger('reservado')->default(0)->comment('Unidades del stock apartadas para este pedido');
            $table->unsignedBigInteger('compra_id')->nullable()->comment('proveedor_movimientos (sin FK): la compra que lo trajo');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_items');
        Schema::dropIfExists('pedidos');
    }
};
