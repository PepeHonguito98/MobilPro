<?php

use App\Support\Finanzas\HistoricoCaja;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 17A — Correcciones de seguridad e integridad operativa.
 *
 * - medios_pago: medios de pago configurables (efectivo, transferencia, tarjeta y otro
 *   vienen de fábrica y no se borran; se pueden agregar otros y desactivarlos).
 * - caja_movimientos: libro de movimientos de DINERO (entra o sale plata), con medio de
 *   pago estructurado. Es la fuente de "efectivamente cobrado" y la base de la caja de la
 *   etapa 19. Solo se agregan filas: una corrección es otra fila que revierte a la original.
 *   Las cuentas corrientes siguen siendo el registro de deudas y saldos de cada cliente.
 * - orden_asignaciones: historial de quién asignó, tomó o liberó cada orden, y cuándo.
 *
 * Los registros históricos se pasan a caja_movimientos sin inventar datos: el medio queda
 * vacío ("sin informar") cuando no se registró con exactitud, y cada fila queda marcada
 * como histórica. Es idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('medios_pago')) {
            Schema::create('medios_pago', function (Blueprint $table) {
                $table->id();
                $table->string('clave', 20)->unique();
                $table->string('nombre', 60);
                $table->boolean('activo')->default(true);
                $table->boolean('sistema')->default(false); // los de fábrica no se pueden desactivar
                $table->unsignedSmallInteger('orden')->default(0);
                $table->timestamps();
            });
            $ahora = now();
            foreach ([['efectivo', 'Efectivo'], ['transferencia', 'Transferencia'], ['tarjeta', 'Tarjeta'], ['otro', 'Otro']] as $i => [$clave, $nombre]) {
                Schema::getConnection()->table('medios_pago')->insert(['clave' => $clave, 'nombre' => $nombre, 'activo' => true, 'sistema' => true, 'orden' => $i, 'created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }

        if (! Schema::hasTable('caja_movimientos')) {
            Schema::create('caja_movimientos', function (Blueprint $table) {
                $table->id();
                $table->dateTime('fecha'); // hora de Argentina, como el resto de las operaciones
                // cobro_venta | cobro_orden | cobro_cuenta | devolucion_orden | devolucion_cuenta |
                // reintegro_venta | gasto | pago_proveedor | transferencia | ajuste | reversion
                $table->string('tipo', 24);
                $table->smallInteger('sentido'); // +1 entra dinero · −1 sale dinero
                $table->decimal('importe', 14, 2); // siempre positivo
                $table->string('medio', 20)->nullable(); // NULL = sin informar (solo registros históricos)
                $table->foreign('medio')->references('clave')->on('medios_pago')->restrictOnDelete();
                $table->string('concepto', 200);
                $table->text('observaciones')->nullable();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete(); // quién lo registró
                $table->foreignId('autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
                // Operación de negocio (venta, orden, cliente, gasto, proveedor…).
                $table->nullableMorphs('origen');
                // Registro puntual que lo generó (pago de venta, movimiento de cuenta…): evita duplicados.
                $table->string('referencia_type', 40)->nullable();
                $table->unsignedBigInteger('referencia_id')->nullable();
                $table->foreignId('cliente_movimiento_id')->nullable()->constrained('cliente_movimientos')->restrictOnDelete();
                $table->uuid('operacion')->nullable(); // agrupa un pago combinado (varios medios)
                $table->foreignId('revierte_id')->nullable()->unique()->constrained('caja_movimientos')->restrictOnDelete();
                $table->boolean('historico')->default(false); // importado de registros anteriores a la etapa 17A
                $table->timestamps();

                $table->unique(['referencia_type', 'referencia_id', 'tipo']);
                $table->index(['fecha', 'id']);
                $table->index(['tipo', 'fecha']);
                $table->index('medio');
                $table->index('user_id');
            });
        }

        if (! Schema::hasTable('orden_asignaciones')) {
            Schema::create('orden_asignaciones', function (Blueprint $table) {
                $table->id();
                $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
                $table->string('accion', 12); // asignar | tomar | liberar | quitar
                $table->foreignId('tecnico_id')->nullable()->constrained('users')->restrictOnDelete(); // técnico resultante (null al liberar)
                $table->foreignId('tecnico_anterior_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete(); // quién lo hizo
                $table->text('motivo')->nullable();
                $table->timestamp('created_at');
                $table->index(['orden_id', 'id']);
                $table->index(['tecnico_id', 'created_at']);
            });
        }

        HistoricoCaja::importar(Schema::getConnection());
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_asignaciones');
        Schema::dropIfExists('caja_movimientos');
        Schema::dropIfExists('medios_pago');
    }
};
