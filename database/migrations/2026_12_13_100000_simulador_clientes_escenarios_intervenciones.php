<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simulador integral — bloque 3 (R6 clientes virtuales, R7 escenarios combinables, R8
 * intervención manual). Se usa solo en la base de demostración.
 *
 * Tablas nuevas:
 * - simulacion_perfiles_cliente: perfiles de consumo (configuración) con su peso entre los
 *   clientes nuevos y los rangos de cada rasgo.
 * - simulacion_clientes_virtuales: cada cliente virtual (identidad ficticia, rasgos,
 *   presupuesto, satisfacción, fidelidad, contadores y próxima visita prevista).
 * - simulacion_cliente_historial: todo lo que le pasó a cada cliente en cada corrida.
 * - simulacion_reclamos: quejas, reclamos y pedidos de garantía (el negocio real no tiene
 *   esta entidad: es propia de la simulación).
 * - simulacion_escenarios: escenarios configurables (condiciones con intensidad,
 *   prioridad, ventana de tiempo virtual).
 * - simulacion_intervenciones: intervenciones manuales (inmediatas, programadas o
 *   repetidas), con usuario, motivo, resultado y efecto. Es historia: el reinicio de la
 *   demo y los puntos de control no la borran.
 * - simulacion_movimientos: costos propios de la economía simulada (compras a
 *   proveedores y gastos operativos), con la operación que los originó.
 *
 * Columnas nuevas (nullable o con valor por defecto):
 * - simulacion_corridas.semilla: semilla de la corrida (reproducibilidad).
 * - simulacion_puntos_control.pendientes: intervenciones pendientes al crear el punto.
 * - simulacion_clientes_espera.cliente_virtual_id, motivo, prioridad, paciencia_min.
 *
 * Solo agrega tablas, columnas e índices: no borra ni modifica datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simulacion_corridas', function (Blueprint $table) {
            $table->unsignedBigInteger('semilla')->nullable();
        });
        Schema::table('simulacion_puntos_control', function (Blueprint $table) {
            $table->json('pendientes')->nullable();
        });
        Schema::table('simulacion_clientes_espera', function (Blueprint $table) {
            $table->unsignedBigInteger('cliente_virtual_id')->nullable()->index();
            $table->string('motivo', 20)->nullable(); // compra | reparacion | reclamo
            $table->smallInteger('prioridad')->default(0);
            $table->unsignedSmallInteger('paciencia_min')->nullable();
        });

        Schema::create('simulacion_perfiles_cliente', function (Blueprint $table) {
            $table->id();
            $table->string('clave', 30)->unique();
            $table->string('nombre', 60);
            $table->string('descripcion', 255)->nullable();
            $table->unsignedSmallInteger('peso')->default(10); // participación entre los clientes nuevos
            $table->boolean('activo')->default(true);
            $table->json('rasgos'); // rangos [min, max] de cada rasgo
            $table->timestamps();
        });

        Schema::create('simulacion_clientes_virtuales', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 12)->unique(); // V-00001
            $table->string('nombre', 60);
            $table->string('apellido', 60);
            $table->unsignedSmallInteger('edad')->nullable();
            $table->unsignedBigInteger('perfil_id')->nullable()->index();
            $table->string('origen', 12)->default('generado'); // generado | manual
            $table->unsignedBigInteger('corrida_id')->nullable()->index(); // corrida en la que apareció
            $table->unsignedBigInteger('cliente_id')->nullable()->index(); // cliente de la demo que lo representa
            $table->decimal('presupuesto', 14, 2)->default(0);
            $table->unsignedTinyInteger('exigencia')->default(3);
            $table->unsignedSmallInteger('paciencia_min')->default(30);
            $table->unsignedTinyInteger('sensibilidad_precio')->default(3);
            $table->unsignedTinyInteger('sensibilidad_espera')->default(3);
            $table->unsignedTinyInteger('urgencia')->default(3);
            $table->unsignedSmallInteger('frecuencia_dias')->default(30);
            $table->unsignedTinyInteger('fidelidad')->default(50);
            $table->unsignedTinyInteger('prob_regreso')->default(50);
            $table->unsignedTinyInteger('prob_abandono')->default(10);
            $table->unsignedTinyInteger('satisfaccion')->default(60);
            $table->json('preferencias')->nullable();
            $table->string('estado', 12)->default('activo'); // activo | en_local | perdido | retirado
            $table->unsignedInteger('visitas')->default(0);
            $table->unsignedInteger('compras')->default(0);
            $table->unsignedInteger('reparaciones')->default(0);
            $table->unsignedInteger('cotizaciones_aceptadas')->default(0);
            $table->unsignedInteger('cotizaciones_rechazadas')->default(0);
            $table->unsignedInteger('reclamos')->default(0);
            $table->unsignedInteger('garantias')->default(0);
            $table->unsignedInteger('abandonos')->default(0);
            $table->unsignedInteger('regresos')->default(0);
            $table->decimal('gasto_total', 14, 2)->default(0);
            $table->timestamp('ultima_visita', 3)->nullable();
            $table->timestamp('proxima_visita', 3)->nullable()->index();
            $table->string('notas', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('simulacion_cliente_historial', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id')->nullable()->index();
            $table->unsignedBigInteger('cliente_virtual_id')->index();
            $table->timestamp('instante', 3);
            $table->string('tipo', 30);
            $table->string('detalle', 255)->nullable();
            $table->decimal('importe', 14, 2)->nullable();
            $table->smallInteger('satisfaccion_delta')->default(0);
            $table->unsignedTinyInteger('satisfaccion')->nullable(); // satisfacción después del hecho
            $table->string('sujeto_type', 30)->nullable();
            $table->unsignedBigInteger('sujeto_id')->nullable();
            $table->json('datos')->nullable();
            $table->timestamps();
            $table->index(['corrida_id', 'tipo']);
        });

        Schema::create('simulacion_reclamos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id')->nullable()->index();
            $table->unsignedBigInteger('cliente_virtual_id')->index();
            $table->string('tipo', 12); // queja | reclamo | garantia
            $table->string('motivo', 255);
            $table->string('estado', 12)->default('abierto'); // abierto | atendiendo | resuelto | rechazado
            $table->unsignedBigInteger('orden_id')->nullable();
            $table->unsignedBigInteger('venta_id')->nullable();
            $table->unsignedBigInteger('orden_garantia_id')->nullable(); // reingreso creado por la garantía
            $table->unsignedBigInteger('empleado_id')->nullable();
            $table->unsignedBigInteger('intervencion_id')->nullable();
            $table->timestamp('creado', 3);
            $table->timestamp('resuelto', 3)->nullable();
            $table->string('resultado', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('simulacion_escenarios', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80);
            $table->string('descripcion', 255)->nullable();
            $table->json('condiciones'); // [{tipo, intensidad}]
            $table->smallInteger('prioridad')->default(50); // en un conflicto prevalece la mayor
            $table->boolean('activo')->default(false);
            $table->timestamp('inicio', 3)->nullable(); // hora virtual (null = desde que se activa)
            $table->timestamp('fin', 3)->nullable(); // hora virtual (null = sin fin)
            $table->unsignedInteger('duracion_min')->nullable();
            $table->string('origen', 12)->default('manual'); // manual | intervencion
            $table->unsignedBigInteger('corrida_id')->nullable()->index(); // null = vale para cualquier corrida
            $table->unsignedBigInteger('intervencion_id')->nullable();
            $table->unsignedBigInteger('creado_por')->nullable();
            $table->timestamp('anunciado_inicio', 3)->nullable(); // ya se registró que empezó / terminó
            $table->timestamp('anunciado_fin', 3)->nullable();
            $table->timestamps();
        });

        Schema::create('simulacion_intervenciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id')->nullable()->index();
            $table->string('tipo', 30);
            $table->json('parametros')->nullable();
            $table->string('motivo', 255)->nullable();
            $table->string('estado', 12)->default('programada'); // programada | ejecutada | cancelada | fallida
            $table->timestamp('ejecutar_en', 3); // hora virtual
            $table->timestamp('ejecutada_en', 3)->nullable(); // hora virtual de ejecución
            $table->json('repeticion')->nullable(); // {cada_min, veces}
            $table->unsignedSmallInteger('numero')->default(1); // número de repetición
            $table->unsignedBigInteger('origen_id')->nullable(); // primera de la serie o la de la corrida anterior
            $table->unsignedBigInteger('usuario_id')->nullable();
            $table->string('usuario_nombre', 120)->nullable();
            $table->string('resultado', 500)->nullable();
            $table->json('efecto')->nullable(); // qué cambió (antes / después)
            $table->timestamp('cancelada_at', 3)->nullable();
            $table->string('clave', 80)->nullable()->unique(); // evita duplicar una repetición
            $table->timestamps();
            $table->index(['estado', 'ejecutar_en']);
        });

        Schema::create('simulacion_movimientos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('corrida_id')->nullable()->index();
            $table->timestamp('instante', 3);
            $table->string('tipo', 20); // compra | gasto
            $table->string('concepto', 255);
            $table->decimal('importe', 14, 2);
            $table->string('sujeto_type', 30)->nullable();
            $table->unsignedBigInteger('sujeto_id')->nullable();
            $table->string('clave', 80)->nullable()->unique();
            $table->json('datos')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('simulacion_movimientos');
        Schema::dropIfExists('simulacion_intervenciones');
        Schema::dropIfExists('simulacion_escenarios');
        Schema::dropIfExists('simulacion_reclamos');
        Schema::dropIfExists('simulacion_cliente_historial');
        Schema::dropIfExists('simulacion_clientes_virtuales');
        Schema::dropIfExists('simulacion_perfiles_cliente');
        Schema::table('simulacion_clientes_espera', function (Blueprint $table) {
            $table->dropIndex(['cliente_virtual_id']);
            $table->dropColumn(['cliente_virtual_id', 'motivo', 'prioridad', 'paciencia_min']);
        });
        Schema::table('simulacion_puntos_control', fn (Blueprint $table) => $table->dropColumn('pendientes'));
        Schema::table('simulacion_corridas', fn (Blueprint $table) => $table->dropColumn('semilla'));
    }
};
