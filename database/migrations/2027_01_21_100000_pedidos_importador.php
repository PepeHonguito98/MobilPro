<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos a importadores: lo que se le pidió a un proveedor que manda la mercadería días después, a veces en partes.
 * No registra deuda (decisión del propietario): controla qué llegó, suma el stock al llegar y lleva «En camino».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedidos_importador', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proveedor_id')->constrained('proveedores')->restrictOnDelete();
            $table->unsignedBigInteger('user_id')->index(); // quien lo cargó (usuarios viven en la base real)
            $table->string('estado', 12)->default('enviado'); // enviado | parcial | recibido | cancelado
            $table->date('fecha');
            $table->text('nota')->nullable();
            $table->text('motivo_cancelacion')->nullable();
            $table->timestamps();
            $table->index('estado');
        });

        Schema::create('pedido_importador_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_id')->constrained('pedidos_importador')->cascadeOnDelete();
            $table->foreignId('articulo_inventario_id')->nullable()->constrained('articulos_inventario')->restrictOnDelete();
            $table->string('descripcion', 255); // lo que se pidió, como se escribió
            $table->unsignedInteger('cantidad');
            $table->unsignedInteger('recibida')->default(0);
            $table->unsignedInteger('cancelada')->default(0); // lo que ya no va a llegar
            $table->decimal('costo', 14, 2)->nullable(); // informativo, en la moneda del proveedor
            // Cuántas unidades de este renglón se sumaron a «En camino» del artículo (para restar lo mismo).
            $table->unsignedInteger('en_camino')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_importador_items');
        Schema::dropIfExists('pedidos_importador');
    }
};
