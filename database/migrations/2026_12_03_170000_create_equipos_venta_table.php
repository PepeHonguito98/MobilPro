<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 10 — inventario COMERCIAL de equipos (teléfonos para la venta).
 *
 * Tabla nueva e independiente: no toca dispositivos (catálogo técnico),
 * articulos_inventario (módulos) ni articulo_dispositivo (compatibilidades).
 * Una fila = una variante comercial (ej. Galaxy A57 5G 128 GB / 8 GB nuevo).
 *
 * Casi todo admite NULL = "todavía no informado". En particular stock NULL
 * significa "sin cargar", que es distinto de stock 0 (sin unidades, confirmado).
 *
 * Reversible: down() solo elimina esta tabla nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipos_venta', function (Blueprint $table) {
            $table->id();
            // Modelo del catálogo técnico (marca y modelo salen de ahí). No se borra un dispositivo en uso.
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->restrictOnDelete();
            $table->string('condicion', 10)->nullable(); // nuevo | usado | NULL = sin informar
            $table->unsignedSmallInteger('ram_gb')->nullable();
            $table->unsignedInteger('almacenamiento_gb')->nullable();
            $table->decimal('precio_venta', 12, 2)->nullable(); // NULL = "A definir"
            $table->unsignedInteger('stock')->nullable(); // NULL = sin cargar (≠ 0)
            $table->unsignedInteger('stock_minimo')->nullable();
            $table->string('estado_fisico', 120)->nullable(); // condición física (usados)
            $table->unsignedTinyInteger('bateria_porcentaje')->nullable(); // salud de batería, si corresponde
            $table->string('accesorios', 255)->nullable(); // caja, cargador, funda…
            $table->text('descripcion')->nullable();
            $table->text('observaciones')->nullable();
            // Equipos con datos insuficientes o dudosos (ej. carga inicial): quedan marcados para revisión.
            $table->boolean('requiere_revision')->default(false);
            $table->string('motivo_revision', 255)->nullable();
            // Trazabilidad: de dónde salió el registro (formulario, carga inicial…).
            $table->string('origen', 60)->nullable();
            $table->timestamps();

            $table->index(['dispositivo_id', 'condicion', 'almacenamiento_gb', 'ram_gb'], 'equipos_venta_variante_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipos_venta');
    }
};
