<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compra con un retiro de caja a un proveedor: queda también en la cuenta del proveedor como compra y pago por el mismo
 * importe (pagado con el dinero del retiro, sin otra salida de caja). La fila del retiro apunta a los dos movimientos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retiro_rendiciones', function (Blueprint $table) {
            $table->foreignId('proveedor_compra_id')->nullable()->after('proveedor_id')->constrained('proveedor_movimientos')->restrictOnDelete();
            $table->foreignId('proveedor_pago_id')->nullable()->after('proveedor_compra_id')->constrained('proveedor_movimientos')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('retiro_rendiciones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proveedor_pago_id');
            $table->dropConstrainedForeignId('proveedor_compra_id');
        });
    }
};
