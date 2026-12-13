<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan maestro económico, etapa 4: costo laboral de gestión (NO es una liquidación de sueldos).
 * `personal` es la ficha de gestión de cada persona (puede o no tener usuario). `costos_laborales`
 * son registros inmutables del costo de un período; cada uno apunta al gasto que lo pagó, así
 * caja y contabilidad siguen el circuito normal. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 120)->unique();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('puesto', 80)->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('costos_laborales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('personal_id')->constrained('personal')->restrictOnDelete();
            $table->string('periodo', 7)->comment('AAAA-MM al que corresponde el costo');
            $table->string('concepto', 80)->comment('Texto libre: sueldo, cargas, aguinaldo, adicional…');
            $table->decimal('importe', 14, 2);
            $table->unsignedBigInteger('gasto_id')->nullable()->unique()->comment('Gasto que lo pagó (sin FK: no se enlaza con la tabla de gastos)');
            $table->text('observaciones')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('anulado_at')->nullable();
            $table->string('anulacion_motivo', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['periodo', 'personal_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('costos_laborales');
        Schema::dropIfExists('personal');
    }
};
