<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simulador integral — bloque 2 (R3 empleados virtuales, R4 comportamiento, R5 nómina).
 *
 * Tablas propias de la simulación (se usan solo en la base de demostración):
 * - simulacion_personal: configuración general del personal virtual (una fila): modo
 *   empleados, pausa del comportamiento, reglas de nómina y hasta dónde se procesó la
 *   asistencia con el reloj virtual.
 * - simulacion_empleados: cada empleado virtual (NO es un usuario: opera con la identidad
 *   de un actor de la demo según su rol).
 * - simulacion_empleado_tareas: cada tarea que un empleado tomó (con clave activa única:
 *   la misma tarea nunca la hacen dos a la vez, ni un empleado hace dos cosas a la vez).
 * - simulacion_asignaciones: qué empleado es responsable de cada orden en la simulación.
 * - simulacion_clientes_espera: clientes que llegaron al local y esperan ser atendidos.
 * - simulacion_jornadas: asistencia y costo de cada jornada (reloj virtual).
 * - simulacion_comisiones: comisiones por operaciones efectivamente realizadas.
 * - simulacion_liquidaciones: liquidación cerrada de cada período.
 *
 * Solo crea tablas e índices: no borra ni modifica datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simulacion_personal', function (Blueprint $table) {
            $table->id();
            $table->string('entorno', 20)->default('demo')->unique();
            $table->boolean('activo')->default(false); // los empleados virtuales manejan la operación
            $table->boolean('pausado')->default(false);
            $table->timestamp('pausado_desde', 3)->nullable(); // hora virtual de la pausa
            $table->unsignedBigInteger('corrida_id')->nullable();
            $table->timestamp('procesado_hasta', 3)->nullable(); // asistencia procesada hasta (virtual)
            $table->json('config')->nullable();
            $table->timestamps();
        });

        Schema::create('simulacion_empleados', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('nombre', 60);
            $table->string('apellido', 60);
            $table->string('rol', 20); // tecnico | vendedor | recepcion | administrador
            $table->unsignedBigInteger('actor_id'); // actor de la demo con el que opera
            $table->json('capacidades');
            $table->json('especialidades');
            $table->json('habilidades');
            $table->unsignedSmallInteger('experiencia_meses')->default(0);
            $table->unsignedTinyInteger('autonomia')->default(3);
            $table->unsignedSmallInteger('productividad')->default(100);
            $table->unsignedTinyInteger('dificultad_maxima')->default(5);
            $table->unsignedSmallInteger('max_ordenes')->default(6);
            $table->json('horario');
            $table->unsignedTinyInteger('asistencia_pct')->default(100);
            $table->unsignedTinyInteger('puntualidad_pct')->default(100);
            $table->boolean('permite_extra')->default(false);
            $table->unsignedSmallInteger('max_extra_min')->default(0);
            $table->json('objetivos');
            $table->string('modalidad', 12); // mensual | jornal | por_hora
            $table->decimal('sueldo', 14, 2);
            $table->json('comisiones');
            $table->decimal('bono_presentismo', 14, 2)->default(0);
            $table->string('estado_laboral', 12)->default('activo'); // activo | licencia | vacaciones | suspendido | inactivo
            $table->string('notas', 500)->nullable();
            $table->timestamps();
            $table->index(['estado_laboral', 'rol']);
        });

        Schema::create('simulacion_empleado_tareas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id')->nullable()->index();
            $table->unsignedBigInteger('empleado_id');
            $table->string('tipo', 20);
            $table->string('clave', 80);
            $table->string('clave_activa', 80)->nullable()->unique(); // = clave mientras está en curso
            $table->unsignedBigInteger('empleado_activo')->nullable()->unique(); // = empleado mientras está en curso
            $table->string('sujeto_type', 30)->nullable();
            $table->unsignedBigInteger('sujeto_id')->nullable();
            $table->string('estado', 12); // en_curso | intervencion | completada | fallida | cancelada
            $table->unsignedTinyInteger('dificultad')->default(1);
            $table->string('especialidad', 60)->nullable();
            $table->timestamp('inicio', 3);
            $table->timestamp('fin_previsto', 3)->nullable();
            $table->timestamp('fin', 3)->nullable();
            $table->unsignedInteger('minutos_estimados')->default(0);
            $table->unsignedInteger('minutos_reales')->nullable();
            $table->boolean('con_error')->default(false);
            $table->boolean('error_detectado')->nullable();
            $table->boolean('requiere_intervencion')->default(false);
            $table->unsignedBigInteger('intervencion_por')->nullable();
            $table->timestamp('intervencion_resuelta', 3)->nullable();
            $table->string('resultado', 255)->nullable();
            $table->decimal('importe', 14, 2)->nullable();
            $table->unsignedBigInteger('ciclo_id')->nullable();
            $table->json('datos')->nullable();
            $table->timestamps();
            $table->index(['empleado_id', 'estado']);
            $table->index(['estado', 'fin_previsto']);
            $table->index(['sujeto_type', 'sujeto_id']);
        });

        Schema::create('simulacion_asignaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id')->nullable();
            $table->unsignedBigInteger('orden_id')->unique();
            $table->unsignedBigInteger('empleado_id')->index();
            $table->timestamp('desde', 3);
            $table->timestamps();
        });

        Schema::create('simulacion_clientes_espera', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id')->nullable()->index();
            $table->string('tipo', 12); // recepcion | venta
            $table->timestamp('llegada', 3);
            $table->string('estado', 12)->default('esperando'); // esperando | atendiendo | atendido | abandono
            $table->unsignedBigInteger('empleado_id')->nullable();
            $table->timestamp('atendido', 3)->nullable();
            $table->timestamps();
            $table->index(['estado', 'llegada']);
        });

        Schema::create('simulacion_jornadas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id');
            $table->unsignedBigInteger('empleado_id');
            $table->date('fecha');
            $table->string('estado', 10)->default('abierta'); // abierta | cerrada
            $table->string('asistencia', 12); // presente | tarde | ausente | feriado | licencia | vacaciones | suspendido
            $table->timestamp('entrada_prevista', 3)->nullable();
            $table->timestamp('salida_prevista', 3)->nullable();
            $table->timestamp('entrada', 3)->nullable();
            $table->timestamp('salida', 3)->nullable();
            $table->unsignedInteger('minutos_programados')->default(0);
            $table->unsignedInteger('minutos_trabajados')->default(0);
            $table->unsignedInteger('minutos_tarde')->default(0);
            $table->unsignedInteger('minutos_extra')->default(0);
            $table->unsignedInteger('minutos_descanso')->default(0);
            $table->unsignedInteger('tareas')->default(0);
            $table->unsignedInteger('errores')->default(0);
            $table->decimal('valor_hora', 14, 4)->default(0);
            $table->decimal('costo_base', 14, 2)->default(0);
            $table->decimal('descuento', 14, 2)->default(0);
            $table->decimal('costo_extra', 14, 2)->default(0);
            $table->decimal('cargas', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->timestamp('cerrada', 3)->nullable(); // hora virtual del cierre
            $table->timestamps();
            $table->unique(['corrida_id', 'empleado_id', 'fecha']);
            $table->index(['empleado_id', 'fecha']);
        });

        Schema::create('simulacion_comisiones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id');
            $table->unsignedBigInteger('empleado_id');
            $table->date('fecha');
            $table->timestamp('instante', 3);
            $table->string('concepto', 20); // venta | reparacion
            $table->string('sujeto_type', 30);
            $table->unsignedBigInteger('sujeto_id');
            $table->decimal('base', 14, 2);
            $table->decimal('porcentaje', 6, 2)->default(0);
            $table->decimal('fijo', 14, 2)->default(0);
            $table->decimal('importe', 14, 2);
            $table->unsignedBigInteger('tarea_id')->nullable();
            $table->timestamps();
            $table->unique(['empleado_id', 'concepto', 'sujeto_type', 'sujeto_id']);
            $table->index(['corrida_id', 'empleado_id', 'fecha']);
        });

        Schema::create('simulacion_liquidaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id');
            $table->unsignedBigInteger('empleado_id');
            $table->string('periodo', 7); // AAAA-MM
            $table->date('desde');
            $table->date('hasta');
            $table->string('estado', 10)->default('cerrada');
            $table->decimal('base', 14, 2)->default(0);
            $table->decimal('descuentos', 14, 2)->default(0);
            $table->decimal('extras', 14, 2)->default(0);
            $table->decimal('comisiones', 14, 2)->default(0);
            $table->decimal('bonificaciones', 14, 2)->default(0);
            $table->decimal('cargas', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->json('detalle')->nullable();
            $table->timestamp('cerrada', 3)->nullable();
            $table->timestamps();
            $table->unique(['corrida_id', 'empleado_id', 'periodo']);
        });
    }

    public function down(): void
    {
        foreach (['simulacion_liquidaciones', 'simulacion_comisiones', 'simulacion_jornadas', 'simulacion_clientes_espera', 'simulacion_asignaciones',
            'simulacion_empleado_tareas', 'simulacion_empleados', 'simulacion_personal'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
