<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Divisas (USD, USDT, EUR…) y su valor en pesos argentinos, la moneda principal. Cada valor nuevo es una fila del
 * historial (con fecha y usuario): el valor actual es el último. Es configuración: se conserva al reiniciar la demo.
 * Por ahora nada del sistema convierte con estos valores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('divisas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 5)->unique();
            $table->string('nombre', 60)->unique();
            $table->string('simbolo', 6)->nullable();
            $table->boolean('activa')->default(true);
            $table->timestamps();
        });

        Schema::create('divisa_cotizaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('divisa_id')->constrained('divisas')->cascadeOnDelete();
            $table->decimal('valor', 14, 2); // pesos por 1 unidad de la divisa
            $table->date('vigente_desde');
            $table->foreignId('registrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nota', 255)->nullable();
            $table->timestamps();
            $table->index(['divisa_id', 'vigente_desde']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('divisa_cotizaciones');
        Schema::dropIfExists('divisas');
    }
};
