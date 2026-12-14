<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moneda de cada proveedor (null = peso argentino, la principal; si no, el código de una divisa) y sus gastos en
 * porcentaje (envío, comisiones…), que se encadenan en orden sobre el precio del proveedor. El precio de cada artículo
 * sigue en articulo_proveedor.coste_usdt, que pasa a ser «costo en la moneda del proveedor».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proveedores', function (Blueprint $table) {
            $table->string('moneda', 5)->nullable()->after('nombre');
        });

        Schema::create('proveedor_gastos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proveedor_id')->constrained('proveedores')->cascadeOnDelete();
            $table->string('nombre', 100);
            $table->decimal('porcentaje', 8, 4);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proveedor_gastos');
        Schema::table('proveedores', function (Blueprint $table) {
            $table->dropColumn('moneda');
        });
    }
};
