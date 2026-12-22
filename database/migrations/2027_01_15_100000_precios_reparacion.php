<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O4: lista de precios estándar de reparaciones. Por tipo de trabajo y categoría del cliente (minorista o mayorista):
 * un precio general (dispositivo_id null) y, si hace falta, uno específico para un modelo, que manda sobre el general.
 * Es lo que paga el cliente (repuesto incluido) y se propone al cargar la orden; se puede cambiar.
 *
 * Tabla nueva, sin datos: no cambia nada de lo existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('precios_reparacion')) {
            return;
        }
        Schema::create('precios_reparacion', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tipo_trabajo_id')->constrained('tipos_trabajo')->cascadeOnDelete();
            $t->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->cascadeOnDelete();
            $t->string('categoria', 10); // minorista | mayorista
            $t->decimal('precio', 12, 2);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
            $t->index(['tipo_trabajo_id', 'categoria']);
            $t->index('dispositivo_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('precios_reparacion');
    }
};
