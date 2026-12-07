<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 16A: usuarios activos o desactivados, auditoría y roles reales.
 *
 * No borra nada:
 * - users: activo (todas las cuentas existentes quedan activas), desactivado_at y
 *   desactivado_por.
 * - auditoria: registro de solo agregado (no se modifica ni se borra desde la app).
 * - usuario_roles: los 4 roles informativos de la etapa 14 pasan a los nuevos nombres
 *   cuando la equivalencia es directa (recepcion → asistente, ventas → vendedor,
 *   tecnico → tecnico). "administracion" pasa a "socio" (solo consulta) para no elevar
 *   privilegios: nadie queda como admin_programador por la migración. En la base real
 *   no hay filas en usuario_roles al 05/12/2026; en la demo son usuarios simulados.
 *
 * La asignación de Pablo (admin_programador) y Lourdes (socio) NO está acá: se hace con
 * el comando usuarios:rol, que verifica id y nombre y deja auditoría.
 */
return new class extends Migration
{
    private const EQUIVALENCIAS = ['recepcion' => 'asistente', 'ventas' => 'vendedor', 'administracion' => 'socio'];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('activo')->default(true);
            $table->timestamp('desactivado_at')->nullable();
            $table->foreignId('desactivado_por')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('auditoria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete(); // null = consola
            $table->string('actor', 150)->nullable(); // nombre al momento (o "Consola")
            $table->string('accion', 60); // usuario.crear, usuario.rol, usuario.desactivar…
            $table->string('entidad_tipo', 40);
            $table->unsignedBigInteger('entidad_id')->nullable();
            $table->json('antes')->nullable();
            $table->json('despues')->nullable();
            $table->text('motivo')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at');
            $table->index(['entidad_tipo', 'entidad_id']);
            $table->index('created_at');
        });

        foreach (self::EQUIVALENCIAS as $viejo => $nuevo) {
            DB::table('usuario_roles')->where('rol', $viejo)->update(['rol' => $nuevo, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::EQUIVALENCIAS as $viejo => $nuevo) {
            DB::table('usuario_roles')->where('rol', $nuevo)->update(['rol' => $viejo]);
        }
        // Los roles nuevos sin equivalente vuelven a no tener rol informativo.
        DB::table('usuario_roles')->whereIn('rol', ['admin_programador'])->delete();
        Schema::dropIfExists('auditoria');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('desactivado_por');
            $table->dropColumn(['activo', 'desactivado_at']);
        });
    }
};
