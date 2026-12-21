<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Órdenes de compra (la listita de lo que hay que salir a comprar) y el WhatsApp de cada usuario.
 *
 * - ordenes_compra: la lista que alguien toma o recibe por WhatsApp (en curso) y que se cierra al volver.
 * - orden_compra_items: la foto de cada faltante en esa lista y lo que pasó con él (comprado o no comprado).
 * - users.whatsapp: para mandarle la lista. Usuarios vive siempre en la base real; la columna se agrega en todas las
 *   bases para que tengan el mismo esquema.
 *
 * Sin datos: no toca registros existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'whatsapp')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('whatsapp', 30)->nullable();
            });
        }

        Schema::create('ordenes_compra', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 20)->unique();
            $table->string('estado', 12)->default('en_curso'); // en_curso | cerrada | anulada
            $table->foreignId('tomada_por')->constrained('users')->restrictOnDelete(); // quien sale a comprar
            $table->timestamp('tomada_at');
            $table->foreignId('enviada_por')->nullable()->constrained('users')->restrictOnDelete(); // quien la mandó por WhatsApp
            $table->foreignId('retiro_caja_id')->nullable()->constrained('retiros_caja')->restrictOnDelete(); // efectivo que sacó
            $table->string('pago', 12)->nullable(); // retiro | cuentas (al cerrar)
            $table->foreignId('cerrada_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cerrada_at')->nullable();
            $table->string('motivo_anulacion', 500)->nullable();
            $table->string('observaciones', 500)->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete(); // quien la puso en curso
            $table->timestamps();
            $table->index(['estado', 'id']);
        });

        Schema::create('orden_compra_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_compra_id')->constrained('ordenes_compra')->cascadeOnDelete();
            $table->foreignId('faltante_id')->constrained('faltantes')->restrictOnDelete();
            $table->foreignId('orden_id')->nullable()->constrained('ordenes_reparacion')->nullOnDelete(); // orden de reparación
            $table->string('descripcion', 200);
            $table->unsignedInteger('cantidad_pedida');
            $table->string('nota', 500)->nullable();
            $table->string('resultado', 12)->default('pendiente'); // pendiente | comprado | no_comprado
            $table->foreignId('articulo_inventario_id')->nullable()->constrained('articulos_inventario')->nullOnDelete();
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
            $table->unsignedInteger('cantidad')->nullable();
            $table->decimal('costo_unitario', 14, 2)->nullable();
            $table->decimal('precio_venta', 14, 2)->nullable();
            $table->string('destino', 12)->nullable(); // orden | inventario
            $table->foreignId('proveedor_movimiento_id')->nullable()->constrained('proveedor_movimientos')->nullOnDelete();
            $table->timestamps();
            $table->index(['orden_compra_id', 'id']);
            $table->index('orden_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_compra_items');
        Schema::dropIfExists('ordenes_compra');
        if (Schema::hasColumn('users', 'whatsapp')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('whatsapp'));
        }
    }
};
