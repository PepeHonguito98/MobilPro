<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D2: repuestos que se devuelven al proveedor por garantía. Se apartan desde el inventario (salen del stock), desde un
 * repuesto usado en una orden o desde una devolución de venta (esos ya no estaban en el stock). Se ven en Faltantes
 * hasta que el proveedor responde: repone (vuelve al stock), da una nota de crédito (baja la deuda con él) o rechaza.
 *
 * Tabla nueva, sin datos. Las cuentas viven en la base real: sin clave foránea a usuarios.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('garantias_proveedor')) {
            return;
        }
        Schema::create('garantias_proveedor', function (Blueprint $t) {
            $t->id();
            $t->foreignId('articulo_inventario_id')->constrained('articulos_inventario')->restrictOnDelete();
            $t->unsignedInteger('cantidad');
            $t->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
            $t->string('origen', 10); // inventario | orden | venta
            $t->foreignId('orden_id')->nullable()->constrained('ordenes_reparacion')->nullOnDelete();
            $t->foreignId('venta_devolucion_detalle_id')->nullable()->constrained('venta_devolucion_detalles')->nullOnDelete();
            $t->string('motivo', 300);
            $t->string('estado', 12)->default('apartado')->index(); // apartado | repuesto | nota_credito | rechazado
            $t->string('resolucion', 300)->nullable();
            $t->foreignId('proveedor_movimiento_id')->nullable()->constrained('proveedor_movimientos')->nullOnDelete();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('resuelto_por')->nullable();
            $t->timestamp('resuelto_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('garantias_proveedor');
    }
};
