<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Complemento de P01 — inventario, ventas y proveedores. Solo estructura: no carga ni cambia datos.
 *
 * - articulos_inventario.categoria: módulo (todo lo existente), hojas de glass, baterías, subplacas
 *   o tapas, en la MISMA tabla (sin catálogos aparte). Los artículos que ya existen quedan como «modulo».
 * - venta_detalles.producto_id pasa a admitir NULL: la línea «Otro» (producto_tipo = 'otro') guarda
 *   solo la descripción escrita, sin producto del inventario ni movimiento de stock.
 * - orden_repuestos.proveedor_id (opcional): proveedor del repuesto usado en la orden, del registro
 *   general de proveedores. Los proveedores no se borran (se desactivan); igual, si se borrara uno,
 *   el repuesto queda sin proveedor en lugar de borrarse.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('articulos_inventario', 'categoria')) {
            Schema::table('articulos_inventario', function (Blueprint $t) {
                $t->string('categoria', 20)->default('modulo')->index();
            });
        }

        Schema::table('venta_detalles', function (Blueprint $t) {
            $t->unsignedBigInteger('producto_id')->nullable()->change();
        });

        if (! Schema::hasColumn('orden_repuestos', 'proveedor_id')) {
            Schema::table('orden_repuestos', function (Blueprint $t) {
                $t->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Sin borrar datos: si ya hay líneas «Otro», la columna no puede volver a ser obligatoria.
        if (DB::table('venta_detalles')->whereNull('producto_id')->exists()) {
            throw new RuntimeException('Hay líneas de venta «Otro» (sin producto): no se revierte para no perder ventas registradas.');
        }

        Schema::table('orden_repuestos', function (Blueprint $t) {
            $t->dropConstrainedForeignId('proveedor_id');
        });

        Schema::table('venta_detalles', function (Blueprint $t) {
            $t->unsignedBigInteger('producto_id')->nullable(false)->change();
        });

        Schema::table('articulos_inventario', function (Blueprint $t) {
            $t->dropIndex(['categoria']);
            $t->dropColumn('categoria');
        });
    }
};
