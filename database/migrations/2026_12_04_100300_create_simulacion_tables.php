<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 13: estado y eventos del simulador operativo. Solo se usan en la base de
 * demostración (conexión "demo"); en la base real quedan vacías.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simulacion_estado', function (Blueprint $table) {
            $table->id();
            $table->string('escenario', 30)->default('jornada');
            $table->string('estado', 15)->default('detenida'); // detenida | corriendo | pausada
            $table->unsignedTinyInteger('velocidad')->default(1); // 1, 2 o 4
            $table->timestamp('reloj')->nullable(); // hora simulada
            $table->unsignedInteger('pasos')->default(0);
            $table->timestamp('ultimo_paso_at')->nullable();
            $table->timestamps();
        });

        Schema::create('simulacion_eventos', function (Blueprint $table) {
            $table->id();
            $table->timestamp('hora'); // hora simulada
            $table->string('actor', 40);
            $table->string('rol', 20); // administrador | tecnico | vendedor | recepcion
            $table->string('categoria', 20); // recepcion | reparacion | venta | mercaderia | correccion
            $table->string('accion', 160);
            $table->string('entidad', 160)->nullable();
            $table->string('referencia', 40)->nullable(); // número de orden o venta
            $table->string('resultado', 200)->nullable();
            $table->nullableMorphs('sujeto');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('simulacion_eventos');
        Schema::dropIfExists('simulacion_estado');
    }
};
