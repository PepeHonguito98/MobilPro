<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caja, etapa C: vínculo entre lo que reduce la deuda con un proveedor (pago, devolución, nota de crédito) y las
 * compras que cancela. Un pago puede cubrir varias compras y una compra pagarse en varios pagos. Solo se agregan
 * filas: si el pago o la compra se revierten, sus imputaciones dejan de contar (no se borran).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proveedor_imputaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_id')->constrained('proveedor_movimientos');
            $table->foreignId('aplicado_id')->constrained('proveedor_movimientos');
            $table->decimal('importe', 14, 2);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index('compra_id');
            $table->index('aplicado_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proveedor_imputaciones');
    }
};
