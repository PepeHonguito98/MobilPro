<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras con un retiro de caja: la rendición de un retiro puede ser mercadería que entra al inventario (tipo
 * «mercaderia»: artículo y cantidad) y, si se usa en una orden, el repuesto de esa orden. Una compra cargada por error
 * se revierte con otra fila que la referencia (revierte_id, importe negativo): nada se modifica ni se borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retiro_rendiciones', function (Blueprint $table) {
            $table->foreignId('articulo_inventario_id')->nullable()->after('categoria_id')->constrained('articulos_inventario')->restrictOnDelete();
            $table->unsignedInteger('cantidad')->nullable()->after('articulo_inventario_id');
            $table->unsignedBigInteger('orden_repuesto_id')->nullable()->after('cantidad')->comment('Repuesto de la orden donde se usó (sin FK)');
            $table->unsignedBigInteger('revierte_id')->nullable()->after('orden_repuesto_id')->comment('Compra que esta fila revierte (sin FK)');
        });
    }

    public function down(): void
    {
        Schema::table('retiro_rendiciones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('articulo_inventario_id');
            $table->dropColumn(['cantidad', 'orden_repuesto_id', 'revierte_id']);
        });
    }
};
