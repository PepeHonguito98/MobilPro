<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ficha del proveedor: dirección, localidad y notas, y sus contactos (WhatsApp, teléfono, correo…), igual que los de un
 * cliente. No toca compras, stock ni cuentas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proveedores', function (Blueprint $table) {
            if (! Schema::hasColumn('proveedores', 'direccion')) {
                $table->string('direccion', 200)->nullable();
            }
            if (! Schema::hasColumn('proveedores', 'localidad')) {
                $table->string('localidad', 100)->nullable();
            }
            if (! Schema::hasColumn('proveedores', 'notas')) {
                $table->text('notas')->nullable();
            }
        });

        if (! Schema::hasTable('proveedor_contactos')) {
            Schema::create('proveedor_contactos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('proveedor_id')->constrained('proveedores')->cascadeOnDelete();
                $table->string('tipo', 20);
                $table->string('valor', 255); // tal como se cargó (no se reescribe el número)
                $table->string('etiqueta', 80)->nullable(); // «ventas», «Juan»…
                $table->boolean('principal')->default(false);
                $table->string('observaciones', 500)->nullable();
                $table->string('valor_normalizado', 20)->nullable();
                $table->string('normalizacion', 20)->nullable();
                $table->timestamps();
                $table->index('proveedor_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('proveedor_contactos');
        Schema::table('proveedores', function (Blueprint $table) {
            foreach (['direccion', 'localidad', 'notas'] as $columna) {
                if (Schema::hasColumn('proveedores', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
};
