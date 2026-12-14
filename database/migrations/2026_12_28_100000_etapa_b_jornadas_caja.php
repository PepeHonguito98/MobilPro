<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Caja, etapa B: jornadas de la caja física (apertura, cierre único por día con bloqueo y desbloqueo),
 * retiros del personal con su rendición y la cuenta contable «Fondos a rendir». Aditiva: en una base
 * sin migrar todo funciona como antes (App\Support\Esquema\EtapaBCaja).
 *
 * - jornadas_caja: una fila por día. Su estado (abierta, cerrando, cerrada) es lo único que cambia.
 * - jornada_caja_medios: cierre de cada medio que no es efectivo (borrador hasta conciliarlo).
 * - jornada_caja_eventos: historial inmutable (quién abrió, inició, desbloqueó, cerró, reabrió, concilió).
 * - retiros_caja y retiro_rendiciones: retiros del personal y cómo se rindieron (devolución o gasto).
 *
 * Sin claves foráneas hacia caja_movimientos: el reseteo de datos borra movimientos de caja y no debe
 * chocar con estas tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jornadas_caja', function (Blueprint $table) {
            $table->id();
            $table->date('fecha')->unique();
            $table->string('estado', 10)->default('abierta'); // abierta | cerrando | cerrada
            $table->timestamp('apertura_at')->nullable();
            $table->foreignId('apertura_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->decimal('apertura_esperado', 14, 2)->nullable();
            $table->decimal('apertura_contado', 14, 2)->nullable();
            $table->decimal('apertura_diferencia', 14, 2)->nullable();
            $table->text('apertura_observaciones')->nullable();
            $table->timestamp('cierre_iniciado_at')->nullable();
            $table->foreignId('cierre_iniciado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('desbloqueado_at')->nullable();
            $table->foreignId('desbloqueado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cerrada_at')->nullable();
            $table->foreignId('cerrada_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->decimal('efectivo_esperado', 14, 2)->nullable();
            $table->decimal('efectivo_contado', 14, 2)->nullable();
            $table->decimal('efectivo_diferencia', 14, 2)->nullable();
            $table->text('cierre_observaciones')->nullable();
            $table->unsignedBigInteger('ajuste_movimiento_id')->nullable()->comment('Ajuste de caja del cierre (sin FK)');
            $table->timestamps();
        });

        Schema::create('jornada_caja_medios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jornada_id')->constrained('jornadas_caja')->restrictOnDelete();
            $table->string('medio', 30);
            $table->decimal('esperado', 14, 2);
            $table->decimal('contado', 14, 2)->nullable();
            $table->decimal('diferencia', 14, 2)->nullable();
            $table->string('estado', 12)->default('borrador'); // borrador | conciliado
            $table->text('observaciones')->nullable();
            $table->timestamp('conciliado_at')->nullable();
            $table->foreignId('conciliado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['jornada_id', 'medio']);
        });

        Schema::create('jornada_caja_eventos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jornada_id')->constrained('jornadas_caja')->restrictOnDelete();
            $table->string('accion', 20); // apertura | inicio_cierre | desbloqueo | cierre | reapertura | conciliacion
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->text('motivo')->nullable();
            $table->json('datos')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['jornada_id', 'id']);
        });

        Schema::create('retiros_caja', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('caja_movimiento_id')->nullable()->unique()->comment('Salida de caja del retiro (sin FK; se completa en la misma transacción)');
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete()->comment('Responsable: quien retiró');
            $table->timestamp('fecha');
            $table->decimal('importe', 14, 2);
            $table->string('motivo', 255);
            $table->string('comprobante', 255)->nullable();
            $table->timestamp('rendido_at')->nullable();
            $table->foreignId('rendido_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('anulado_at')->nullable();
            $table->foreignId('anulado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('anulacion_motivo', 255)->nullable();
            $table->timestamps();
            $table->index(['rendido_at', 'anulado_at']);
        });

        Schema::create('retiro_rendiciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retiro_id')->constrained('retiros_caja')->restrictOnDelete();
            $table->string('tipo', 12); // devolucion | gasto
            $table->decimal('importe', 14, 2);
            $table->foreignId('categoria_id')->nullable()->constrained('gasto_categorias')->restrictOnDelete();
            $table->unsignedBigInteger('caja_movimiento_id')->nullable()->comment('Devolución en caja (sin FK)');
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        // Cuenta contable de sistema: lo que el personal retiró de la caja y todavía no rindió.
        if (Schema::hasTable('cuentas_contables') && ! DB::table('cuentas_contables')->where('clave', 'fondos_a_rendir')->exists()) {
            $ahora = now();
            // 1.2.02 o el primer código libre del rubro Créditos (alguien pudo haber creado esa cuenta a mano).
            $usados = DB::table('cuentas_contables')->where('codigo', 'like', '1.2.%')->pluck('codigo')->all();
            $codigo = collect(range(2, 99))->map(fn ($n) => sprintf('1.2.%02d', $n))->first(fn ($c) => ! in_array($c, $usados, true));
            DB::table('cuentas_contables')->insert(['codigo' => $codigo, 'nombre' => 'Fondos a rendir (retiros del personal)', 'tipo' => 'activo',
                'imputable' => true, 'activa' => true, 'sistema' => true, 'clave' => 'fondos_a_rendir', 'created_at' => $ahora, 'updated_at' => $ahora]);
        }
    }

    public function down(): void
    {
        foreach (['retiro_rendiciones', 'retiros_caja', 'jornada_caja_eventos', 'jornada_caja_medios', 'jornadas_caja'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
        if (Schema::hasTable('cuentas_contables')) {
            DB::table('cuentas_contables')->where('clave', 'fondos_a_rendir')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('asiento_lineas')->whereColumn('asiento_lineas.cuenta_id', 'cuentas_contables.id'))
                ->delete();
        }
    }
};
