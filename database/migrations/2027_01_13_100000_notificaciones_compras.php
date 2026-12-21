<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notificaciones de las órdenes de compra («OC-… la tomó Juan»): la notificación deja de exigir una orden de reparación y
 * un cambio de estado, y puede apuntar a una orden de compra.
 *
 * Sin datos: las notificaciones existentes no cambian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('notificaciones', 'orden_compra_id')) {
            return;
        }
        Schema::table('notificaciones', function (Blueprint $table) {
            $table->unsignedBigInteger('orden_id')->nullable()->change();
            $table->unsignedBigInteger('historial_id')->nullable()->change();
            $table->foreignId('orden_compra_id')->nullable()->constrained('ordenes_compra')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('notificaciones', 'orden_compra_id')) {
            return;
        }
        Schema::table('notificaciones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('orden_compra_id');
        });
    }
};
