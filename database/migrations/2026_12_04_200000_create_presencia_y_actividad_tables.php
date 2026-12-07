<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 14: roles informativos, presencia de usuarios y registro de actividad.
 *
 * Solo crea tablas nuevas; no modifica las existentes.
 *
 * - usuario_roles: el rol que se muestra en el centro de operaciones (Recepción,
 *   Técnico…). Es informativo: los permisos siguen en usuario_permisos.
 * - usuario_presencias: una fila por pestaña abierta (latido periódico). Las filas
 *   viejas se borran solas.
 * - actividades: eventos relevantes del negocio (órdenes, ventas, pagos, stock,
 *   sesiones) y alertas. "clave" evita duplicar alertas mientras siguen vigentes.
 * - actividad_lecturas: qué alertas marcó como leídas cada usuario.
 *
 * Roles y presencias se usan siempre en la base real (como usuarios y permisos).
 * Actividades existen en las dos bases: la demo tiene la suya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usuario_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('rol', 20); // administracion | recepcion | tecnico | ventas
            $table->timestamps();
        });

        Schema::create('usuario_presencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('pestana', 40); // id aleatorio de la pestaña del navegador
            $table->string('sesion', 64)->nullable(); // hash del id de sesión (para cerrar al salir)
            $table->string('ruta', 80)->nullable(); // nombre de la ruta de Laravel
            $table->boolean('en_simulacion')->default(false);
            $table->timestamp('interaccion_at')->nullable(); // último uso real (teclado, mouse, toque)
            $table->timestamp('latido_at');
            $table->timestamp('cerrada_at')->nullable(); // pestaña cerrada o sesión terminada
            $table->timestamps();
            $table->unique(['user_id', 'pestana']);
            $table->index('latido_at');
        });

        Schema::create('actividades', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index(); // sin FK: la demo tiene actores propios
            $table->string('actor', 120)->nullable(); // nombre al momento del evento
            $table->string('modulo', 20); // ordenes | ventas | inventario | clientes | sesion | sistema
            $table->string('accion', 40); // código: orden_creada, venta_registrada, stock_bajo…
            $table->string('nivel', 12); // info | comercial | atencion | advertencia | error
            $table->string('titulo', 160);
            $table->string('descripcion', 255)->nullable();
            $table->string('sujeto_type', 30)->nullable();
            $table->unsignedBigInteger('sujeto_id')->nullable();
            $table->string('clave', 120)->nullable()->unique(); // alerta vigente (no se duplica)
            $table->boolean('simulada')->default(false); // la generó el simulador
            $table->boolean('solo_admin')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['nivel', 'id']);
            $table->index(['sujeto_type', 'sujeto_id']);
        });

        Schema::create('actividad_lecturas', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->foreignId('actividad_id')->constrained('actividades')->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['user_id', 'actividad_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('actividad_lecturas');
        Schema::dropIfExists('actividades');
        Schema::dropIfExists('usuario_presencias');
        Schema::dropIfExists('usuario_roles');
    }
};
