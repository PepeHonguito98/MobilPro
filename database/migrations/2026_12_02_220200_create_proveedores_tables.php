<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proveedores y su relación con los artículos (coste de compra en USDT por proveedor).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proveedores', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 100)->unique();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('articulo_proveedor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('articulo_inventario_id')->constrained('articulos_inventario')->cascadeOnDelete();
            $table->foreignId('proveedor_id')->constrained('proveedores')->restrictOnDelete();
            $table->decimal('coste_usdt', 12, 2)->nullable();
            $table->string('referencia', 100)->nullable();
            $table->text('observaciones')->nullable();
            $table->boolean('preferido')->default(false);
            $table->timestamps();

            $table->unique(['articulo_inventario_id', 'proveedor_id']);
            $table->index('proveedor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('articulo_proveedor');
        Schema::dropIfExists('proveedores');
    }
};
