<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 18 — Órdenes pactadas.
 *
 * - ordenes_reparacion: fecha_pactada (lo acordado con el cliente, hora de Argentina),
 *   posicion (orden de trabajo manual: 1 = primero), responsable_id (quién responde ante el
 *   cliente) y pacto_observaciones. La prioridad es de la etapa 17B y la fecha estimada ya
 *   existía. El «estado» del pacto (en término, próxima, vencida, cumplida) se calcula.
 *   Las órdenes que ya existen quedan sin pactar: no se inventa ningún acuerdo.
 * - orden_solicitudes: pedidos de cambio de técnico y asistente (prioridad, posición,
 *   adelantar, retrasar o cambiar la fecha), que se aprueban, rechazan o se devuelven
 *   pidiendo aclaración.
 * - orden_pacto_historial: cada cambio de un dato del pacto y cada paso de una solicitud
 *   (quién, cuándo, antes, después, por qué). Solo se agregan filas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->dateTime('fecha_pactada')->nullable();
            $table->unsignedInteger('posicion')->nullable();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('pacto_observaciones')->nullable();
            $table->index('fecha_pactada');
        });

        Schema::create('orden_solicitudes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete(); // quién pide
            $table->string('tipo', 12); // prioridad | posicion | adelantar | retrasar | fecha
            $table->string('valor', 40); // prioridad, posición o fecha (Y-m-d\TH:i) propuesta
            $table->text('motivo');
            $table->string('estado', 12)->default('pendiente'); // pendiente | aclaracion | aprobada | rechazada
            $table->text('respuesta')->nullable(); // motivo del rechazo o pregunta de aclaración
            $table->text('aclaracion_respuesta')->nullable(); // lo que contestó quien pidió
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('resuelto_at')->nullable();
            $table->timestamps();
            $table->index(['estado', 'id']);
            $table->index(['orden_id', 'id']);
        });

        Schema::create('orden_pacto_historial', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $table->string('campo', 24); // fecha_pactada | prioridad | posicion | responsable_id | pacto_observaciones | fecha_estimada | solicitud
            $table->string('anterior', 255)->nullable();
            $table->string('nuevo', 255)->nullable();
            $table->foreignId('solicitud_id')->nullable()->constrained('orden_solicitudes')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->text('motivo')->nullable();
            $table->timestamp('created_at');
            $table->index(['orden_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_pacto_historial');
        Schema::dropIfExists('orden_solicitudes');
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->dropIndex(['fecha_pactada']);
            $table->dropConstrainedForeignId('responsable_id');
            $table->dropColumn(['fecha_pactada', 'posicion', 'pacto_observaciones']);
        });
    }
};
