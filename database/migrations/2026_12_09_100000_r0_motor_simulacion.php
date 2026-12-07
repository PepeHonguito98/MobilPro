<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa R0 del simulador integral: motor de simulación en el servidor.
 *
 * - simulacion_motor: una fila por entorno con el ciclo de vida del motor (detenida,
 *   iniciando, corriendo, pausada, deteniendo, error) y su supervisión (proceso, latido,
 *   contadores, último error).
 * - simulacion_ciclos: un registro por ciclo, con número único (idempotencia) y su
 *   resultado. Un ciclo que falla queda registrado como fallido, nunca como exitoso.
 * - simulacion_eventos: se agregan ciclo, tipo, detalle, duración y error, y columnas
 *   vacías para las próximas etapas (corridas, empleados y clientes virtuales, tareas,
 *   escenarios). El historial existente se conserva tal cual (tipo «operacion»).
 *
 * Solo agrega tablas y columnas: no borra ni modifica datos. Se usan en la base de
 * demostración; en la real quedan vacías, como las demás tablas del simulador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simulacion_motor', function (Blueprint $table) {
            $table->id();
            $table->string('entorno', 20)->default('demo')->unique();
            $table->string('estado', 15)->default('detenida'); // detenida | iniciando | corriendo | pausada | deteniendo | error
            $table->unsignedInteger('intervalo_ms')->default(5000);
            $table->uuid('token')->nullable(); // instancia del proceso que tiene el motor
            $table->unsignedInteger('pid')->nullable();
            $table->string('host', 100)->nullable();
            $table->string('version', 20)->nullable();
            $table->timestamp('iniciado_at', 3)->nullable();
            $table->timestamp('latido_at', 3)->nullable();
            $table->unsignedBigInteger('ultimo_ciclo_numero')->nullable();
            $table->timestamp('ultimo_ciclo_at', 3)->nullable();
            $table->string('ultimo_ciclo_resultado', 15)->nullable();
            $table->unsignedBigInteger('ciclos')->default(0);
            $table->unsignedBigInteger('exitosas')->default(0);
            $table->unsignedBigInteger('fallidas')->default(0);
            $table->unsignedBigInteger('sin_operacion')->default(0);
            $table->unsignedInteger('fallos_consecutivos')->default(0);
            $table->text('ultimo_error')->nullable();
            $table->timestamp('ultimo_error_at', 3)->nullable();
            $table->unsignedInteger('memoria_kb')->nullable();
            $table->unsignedBigInteger('solicitado_por')->nullable(); // usuario que pidió el último cambio
            $table->timestamp('solicitado_at', 3)->nullable();
            $table->timestamp('detenido_at', 3)->nullable();
            $table->string('motivo_detencion', 200)->nullable();
            $table->timestamps();
        });

        Schema::create('simulacion_ciclos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('numero')->unique(); // un ciclo no se ejecuta dos veces
            $table->uuid('uuid')->unique();
            $table->uuid('motor_token')->nullable();
            $table->string('estado', 15); // exitoso | rechazado | fallido | sin_operacion
            $table->string('operacion', 30)->nullable();
            $table->timestamp('inicio', 3);
            $table->timestamp('fin', 3)->nullable();
            $table->unsignedInteger('duracion_ms')->nullable();
            $table->text('error')->nullable();
            $table->unsignedBigInteger('corrida_id')->nullable()->index(); // etapa R2
            $table->timestamps();
        });

        Schema::table('simulacion_eventos', function (Blueprint $table) {
            $table->unsignedBigInteger('ciclo_id')->nullable()->index();
            $table->string('tipo', 15)->default('operacion'); // operacion | rechazo | error | motor
            $table->text('detalle')->nullable();
            $table->unsignedInteger('duracion_ms')->nullable();
            $table->text('error')->nullable();
            // Próximas etapas (sin claves foráneas hasta que existan las entidades).
            $table->unsignedBigInteger('corrida_id')->nullable();
            $table->unsignedBigInteger('empleado_virtual_id')->nullable();
            $table->unsignedBigInteger('cliente_virtual_id')->nullable();
            $table->unsignedBigInteger('tarea_id')->nullable();
            $table->unsignedBigInteger('escenario_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('simulacion_eventos', function (Blueprint $table) {
            $table->dropIndex(['ciclo_id']);
            $table->dropColumn(['ciclo_id', 'tipo', 'detalle', 'duracion_ms', 'error', 'corrida_id', 'empleado_virtual_id', 'cliente_virtual_id', 'tarea_id', 'escenario_id']);
        });
        Schema::dropIfExists('simulacion_ciclos');
        Schema::dropIfExists('simulacion_motor');
    }
};
