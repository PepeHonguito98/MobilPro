<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 12 — Ventas. Solo tablas nuevas.
 *
 * Los productos NO se copian: cada línea apunta al artículo (articulos_inventario) o al
 * equipo (equipos_venta) y guarda la descripción y el precio del momento (históricos).
 * El stock se descuenta al confirmar, con un movimiento en inventario_movimientos por línea.
 * Con cliente: cargo y pagos en cliente_movimientos (origen = la venta).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ventas', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 20)->unique(); // V-2026-000001 (numeradores)
            $table->dateTime('fecha');
            $table->foreignId('cliente_id')->nullable()->constrained('clientes')->restrictOnDelete(); // NULL = sin cliente identificado
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('subtotal', 14, 2);
            $table->decimal('descuento', 14, 2)->default(0);
            $table->string('descuento_motivo', 255)->nullable();
            $table->string('descuento_autorizado_por', 100)->nullable();
            $table->decimal('total', 14, 2);
            $table->string('estado', 20); // pagada | pendiente | anulada
            $table->text('observaciones')->nullable();
            $table->foreignId('cargo_movimiento_id')->nullable()->unique()->constrained('cliente_movimientos')->restrictOnDelete();
            $table->dateTime('anulada_at')->nullable();
            $table->foreignId('anulada_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('anulacion_motivo')->nullable();
            $table->timestamps();

            $table->index('fecha');
            $table->index('estado');
        });

        Schema::create('venta_detalles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venta_id')->constrained('ventas')->cascadeOnDelete();
            $table->string('producto_tipo', 10); // articulo | equipo
            $table->unsignedBigInteger('producto_id');
            $table->string('descripcion', 255); // nombre al momento de la venta
            $table->string('condicion', 10)->nullable(); // nuevo | usado (equipos)
            $table->unsignedInteger('cantidad');
            $table->decimal('precio_unitario', 14, 2); // histórico
            $table->decimal('subtotal', 14, 2);
            $table->unsignedInteger('cantidad_devuelta')->default(0);

            $table->index(['producto_tipo', 'producto_id']);
        });

        Schema::create('venta_pagos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venta_id')->constrained('ventas')->cascadeOnDelete();
            $table->string('medio', 20); // efectivo | transferencia | tarjeta | otro
            $table->decimal('importe', 14, 2);
            $table->foreignId('movimiento_id')->nullable()->unique()->constrained('cliente_movimientos')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('venta_devoluciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venta_id')->constrained('ventas')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->text('motivo');
            $table->decimal('importe', 14, 2); // valor de lo devuelto (a precio histórico)
            $table->foreignId('movimiento_id')->nullable()->unique()->constrained('cliente_movimientos')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('venta_devolucion_detalles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('devolucion_id')->constrained('venta_devoluciones')->cascadeOnDelete();
            $table->foreignId('venta_detalle_id')->constrained('venta_detalles')->restrictOnDelete();
            $table->unsignedInteger('cantidad');
            $table->string('destino', 10); // stock (vuelve a la venta) | revision (queda separado)
            $table->decimal('importe', 14, 2);
        });
    }

    public function down(): void
    {
        foreach (['venta_devolucion_detalles', 'venta_devoluciones', 'venta_pagos', 'venta_detalles', 'ventas'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
