<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simulador integral — bloque 1 (R0 estabilización, R1 reloj virtual, R2 corridas).
 *
 * - simulacion_motor: datos del último lanzamiento desde el panel (PID del proceso lanzado,
 *   momento y error de lanzamiento) para confirmar el arranque y distinguir «error de
 *   lanzamiento» de «no arrancó».
 * - simulacion_reloj: el reloj virtual (una fila): instante, zona, estado, velocidad,
 *   tiempos real y virtual acumulados. Lo hace avanzar el motor con su reloj monótono,
 *   no la hora de Windows.
 * - simulacion_corridas: cada corrida (configuración, calendario laboral, estado,
 *   duraciones y resultados). Una sola activa a la vez (columna «activa» única).
 * - simulacion_puntos_control: puntos de control (archivo con los datos de la demo en un
 *   instante consistente + estado del reloj, del motor y de la corrida).
 * - simulacion_programados: eventos de negocio programados en tiempo virtual
 *   (vencimientos), cada uno con clave única para no procesarse dos veces.
 * - simulacion_eventos.codigo y simulacion_ciclos.instante_virtual: trazabilidad para los
 *   resultados de cada corrida y la fecha de negocio de cada ciclo.
 *
 * Solo agrega tablas, columnas e índices: no borra ni modifica datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simulacion_motor', function (Blueprint $table) {
            $table->unsignedInteger('lanzamiento_pid')->nullable();
            $table->timestamp('lanzamiento_at', 3)->nullable();
            $table->text('lanzamiento_error')->nullable();
            $table->string('lanzamiento_salida', 120)->nullable(); // archivos de salida del proceso lanzado
        });

        Schema::create('simulacion_reloj', function (Blueprint $table) {
            $table->id();
            $table->string('entorno', 20)->default('demo')->unique();
            $table->unsignedBigInteger('corrida_id')->nullable();
            $table->string('estado', 12)->default('detenido'); // detenido | corriendo | pausado
            $table->unsignedSmallInteger('velocidad')->default(1);
            $table->string('zona', 64)->default('America/Argentina/Buenos_Aires');
            $table->timestamp('instante', 3)->nullable(); // hora virtual actual (UTC)
            $table->timestamp('inicio', 3)->nullable(); // hora virtual de inicio de la corrida
            $table->timestamp('ultimo_paso', 3)->nullable(); // hasta dónde se generaron operaciones
            $table->unsignedBigInteger('real_ms')->default(0); // tiempo real con el reloj en marcha
            $table->unsignedBigInteger('virtual_ms')->default(0); // tiempo virtual por avance normal
            $table->unsignedBigInteger('avance_manual_ms')->default(0); // tiempo virtual por avances manuales
            $table->decimal('credito', 10, 4)->default(0); // operaciones acumuladas aún no ejecutadas
            $table->timestamp('actualizado_at', 3)->nullable(); // última actualización (hora real)
            $table->timestamps();
        });

        Schema::create('simulacion_corridas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('codigo', 20)->unique(); // C-0001
            $table->string('nombre', 120);
            $table->text('descripcion')->nullable();
            $table->string('estado', 12)->default('preparada'); // preparada | en_curso | pausada | finalizada | cancelada
            $table->boolean('activa')->nullable()->unique(); // true solo en la corrida activa (una a la vez)
            $table->boolean('automatica')->default(false); // creada sola al iniciar el motor sin corrida
            $table->string('escenario', 30)->default('jornada');
            $table->unsignedSmallInteger('velocidad')->default(1);
            $table->unsignedSmallInteger('operaciones_por_hora')->default(30);
            $table->string('ritmo', 10)->default('tiempo'); // tiempo: según horas virtuales abiertas | ciclo: una por ciclo técnico
            $table->boolean('fuera_de_horario')->default(false); // el escenario permite operar con el local cerrado
            $table->json('calendario');
            $table->timestamp('inicio_virtual', 3);
            $table->unsignedInteger('duracion_prevista_min')->nullable(); // en tiempo virtual
            $table->timestamp('fin_previsto_virtual', 3)->nullable();
            $table->timestamp('fin_virtual', 3)->nullable();
            $table->unsignedBigInteger('real_ms')->default(0);
            $table->unsignedBigInteger('virtual_ms')->default(0);
            $table->json('resultados')->nullable(); // foto al cerrar (se conserva aunque se reinicie la demo)
            $table->unsignedBigInteger('punto_origen_id')->nullable(); // continúa desde este punto de control
            $table->unsignedBigInteger('corrida_origen_id')->nullable();
            $table->unsignedBigInteger('creada_por')->nullable();
            $table->timestamp('iniciada_at', 3)->nullable();
            $table->timestamp('finalizada_at', 3)->nullable();
            $table->string('motivo_fin', 255)->nullable();
            $table->timestamps();
            $table->index(['estado', 'id']);
        });

        Schema::create('simulacion_puntos_control', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('corrida_id')->index();
            $table->string('nombre', 120);
            $table->text('descripcion')->nullable();
            $table->string('tipo', 12); // manual | automatico | seguridad
            $table->string('estado', 12)->default('disponible'); // disponible | invalido
            $table->timestamp('instante_virtual', 3);
            $table->json('reloj');
            $table->json('corrida');
            $table->json('motor');
            $table->json('resumen'); // filas por tabla e indicadores en ese instante
            $table->string('formato', 12); // pg_dump | json
            $table->string('archivo', 255);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->string('sha256', 64);
            $table->string('esquema', 255); // última migración aplicada al crearlo
            $table->unsignedBigInteger('creado_por')->nullable();
            $table->unsignedInteger('restauraciones')->default(0);
            $table->timestamp('ultima_restauracion_at', 3)->nullable();
            $table->timestamps();
        });

        Schema::create('simulacion_programados', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id')->nullable()->index();
            $table->string('tipo', 40); // entrega_estimada | garantia_vence | cotizacion_vence
            $table->string('clave', 120)->unique(); // idempotencia: el mismo hecho no se programa dos veces
            $table->timestamp('fecha', 3); // hora virtual en la que vence (UTC)
            $table->string('estado', 12)->default('pendiente'); // pendiente | procesado | descartado
            $table->string('sujeto_type', 30)->nullable();
            $table->unsignedBigInteger('sujeto_id')->nullable();
            $table->json('datos')->nullable();
            $table->string('resultado', 255)->nullable();
            $table->timestamp('procesado_at', 3)->nullable();
            $table->timestamps();
            $table->index(['estado', 'fecha']);
        });

        Schema::table('simulacion_eventos', function (Blueprint $table) {
            $table->string('codigo', 60)->nullable();
            $table->index(['corrida_id', 'id']);
            $table->index(['corrida_id', 'codigo']);
        });

        Schema::table('simulacion_ciclos', function (Blueprint $table) {
            $table->timestamp('instante_virtual', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('simulacion_ciclos', fn (Blueprint $table) => $table->dropColumn('instante_virtual'));
        Schema::table('simulacion_eventos', function (Blueprint $table) {
            $table->dropIndex(['corrida_id', 'id']);
            $table->dropIndex(['corrida_id', 'codigo']);
            $table->dropColumn('codigo');
        });
        Schema::dropIfExists('simulacion_programados');
        Schema::dropIfExists('simulacion_puntos_control');
        Schema::dropIfExists('simulacion_corridas');
        Schema::dropIfExists('simulacion_reloj');
        Schema::table('simulacion_motor', fn (Blueprint $table) => $table->dropColumn(['lanzamiento_pid', 'lanzamiento_at', 'lanzamiento_error', 'lanzamiento_salida']));
    }
};
