<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mejoras del taller: pausas de una orden, riesgo de apagado, cliente informado, plata apartada por cada módulo
 * usado y lista de faltantes para pedir al proveedor. Aditiva: solo crea tablas y columnas opcionales.
 *
 * Los usuarios van sin FK: en la demo viven en la base real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orden_pausas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->string('motivo', 20); // repuesto | cliente | desbloqueo | otro
            $table->string('detalle', 500)->nullable();
            $table->unsignedBigInteger('user_id');
            $table->timestamp('inicio');
            $table->timestamp('fin')->nullable(); // null = sigue en pausa
            $table->unsignedBigInteger('fin_por')->nullable();
            $table->timestamps();
            $table->index(['orden_id', 'fin']);
        });

        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->boolean('acepta_riesgo_apagado')->default(false);
            $table->timestamp('cliente_informado_at')->nullable();
            $table->unsignedBigInteger('cliente_informado_por')->nullable();
        });

        Schema::table('orden_repuestos', function (Blueprint $table) {
            $table->timestamp('apartado_at')->nullable();
            $table->unsignedBigInteger('apartado_por')->nullable();
            $table->decimal('apartado_importe', 14, 2)->nullable();
            $table->timestamp('repuesto_at')->nullable();
            $table->unsignedBigInteger('repuesto_por')->nullable();
            $table->decimal('repuesto_importe', 14, 2)->nullable();
        });

        Schema::create('faltantes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('articulo_inventario_id')->nullable()->constrained('articulos_inventario')->nullOnDelete();
            $table->string('descripcion', 200);
            $table->unsignedInteger('cantidad')->default(1);
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
            $table->foreignId('orden_id')->nullable()->constrained('ordenes_reparacion')->nullOnDelete();
            $table->string('nota', 500)->nullable();
            $table->string('estado', 12)->default('pendiente'); // pendiente | pedido | recibido | descartado
            $table->unsignedBigInteger('user_id');
            $table->timestamp('pedido_at')->nullable();
            $table->unsignedBigInteger('pedido_por')->nullable();
            $table->timestamp('cerrado_at')->nullable(); // recibido o descartado
            $table->unsignedBigInteger('cerrado_por')->nullable();
            $table->timestamps();
            $table->index(['estado', 'proveedor_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faltantes');
        Schema::table('orden_repuestos', fn (Blueprint $table) => $table->dropColumn(['apartado_at', 'apartado_por', 'apartado_importe', 'repuesto_at', 'repuesto_por', 'repuesto_importe']));
        Schema::table('ordenes_reparacion', fn (Blueprint $table) => $table->dropColumn(['acepta_riesgo_apagado', 'cliente_informado_at', 'cliente_informado_por']));
        Schema::dropIfExists('orden_pausas');
    }
};
