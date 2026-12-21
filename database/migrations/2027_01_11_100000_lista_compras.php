<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lista de compras (Nueva compra pasa a ser la listita):
 *
 * - faltantes.pedido_item_id y orden_compra_items.pedido_item_id: renglón pedido para un pedido de cliente (al comprarlo
 *   entra al stock y queda apartado para ese pedido).
 * - ordenes_compra.medio: cómo se va a pagar, elegido al tomarla (efectivo: se le da plata de la caja y/o de cuentas;
 *   transferencia: se anota al volver).
 *
 * Sin datos: no toca registros existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faltantes', function (Blueprint $table) {
            $table->foreignId('pedido_item_id')->nullable()->constrained('pedido_items')->nullOnDelete();
        });
        Schema::table('orden_compra_items', function (Blueprint $table) {
            $table->foreignId('pedido_item_id')->nullable()->constrained('pedido_items')->nullOnDelete();
        });
        Schema::table('ordenes_compra', function (Blueprint $table) {
            $table->string('medio', 15)->nullable(); // efectivo | transferencia
        });
    }

    public function down(): void
    {
        Schema::table('ordenes_compra', fn (Blueprint $table) => $table->dropColumn('medio'));
        Schema::table('orden_compra_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('pedido_item_id'));
        Schema::table('faltantes', fn (Blueprint $table) => $table->dropConstrainedForeignId('pedido_item_id'));
    }
};
