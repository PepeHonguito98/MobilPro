<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proveedor de cada equipo a la venta (decisión del propietario, diciembre de 2026: uno por equipo). Opcional; si se
 * borra el proveedor, el equipo queda sin proveedor. Los equipos existentes quedan sin proveedor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('equipos_venta', 'proveedor_id')) {
            return;
        }
        Schema::table('equipos_venta', function (Blueprint $table) {
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('equipos_venta', 'proveedor_id')) {
            return;
        }
        Schema::table('equipos_venta', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proveedor_id');
        });
    }
};
