<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan maestro económico, etapa 2: gastos recurrentes. Es una plantilla que avisa cuándo toca
 * registrar un gasto; NUNCA registra nada sola: cada gasto lo confirma una persona. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gastos_recurrentes', function (Blueprint $table) {
            $table->id();
            $table->string('descripcion', 255);
            $table->foreignId('categoria_id')->constrained('gasto_categorias')->restrictOnDelete();
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
            $table->decimal('importe', 14, 2)->nullable()->comment('Importe habitual; se confirma al registrar');
            $table->string('medio', 30)->nullable();
            $table->string('periodicidad', 12)->comment('semanal|mensual|bimestral|trimestral|anual');
            $table->date('proxima_fecha');
            $table->boolean('activo')->default(true);
            $table->unsignedBigInteger('ultimo_gasto_id')->nullable()->comment('Sin FK a propósito: no se enlaza con gastos');
            $table->date('ultima_fecha')->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['activo', 'proxima_fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gastos_recurrentes');
    }
};
