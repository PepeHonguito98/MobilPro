<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 13: credencial temporal de desbloqueo del equipo (PIN, patrón o contraseña).
 *
 * - "valor" se guarda CIFRADO por Laravel (AES-256 con la APP_KEY y firma MAC).
 *   Nunca en texto plano ni solo con hash: el técnico necesita el dato original.
 * - Al entregar, cancelar o cerrar sin reparación, "valor" se borra (queda NULL) y
 *   la fila sigue como constancia de que existió, quién la registró y cuándo se borró.
 * - orden_credencial_accesos registra quién vio, registró o borró la credencial.
 *   Nunca guarda el dato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orden_credenciales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->unique()->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->string('metodo', 15); // pin | patron | contrasena
            $table->text('valor')->nullable(); // cifrado; NULL = eliminado
            $table->boolean('consentimiento')->default(false);
            $table->foreignId('registrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('eliminada_at')->nullable();
            $table->foreignId('eliminada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_eliminacion', 120)->nullable();
            $table->timestamps();
        });

        Schema::create('orden_credencial_accesos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('accion', 20); // registrar | ver | eliminar | eliminar_auto | denegado
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_credencial_accesos');
        Schema::dropIfExists('orden_credenciales');
    }
};
