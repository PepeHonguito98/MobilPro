<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sueldos y horas trabajadas del personal, plata puesta por los socios de su bolsillo y plata de módulos apartada con
 * su movimiento de dinero. Aditiva: solo crea tablas, columnas opcionales y la cuenta contable «Deudas con socios».
 *
 * Los usuarios van sin FK: en la demo viven en la base real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal', function (Blueprint $table) {
            $table->string('tipo', 10)->default('empleado'); // empleado | socio
            $table->decimal('precio_hora', 14, 2)->nullable();
            $table->decimal('sueldo_mensual', 14, 2)->nullable();
        });

        Schema::table('costos_laborales', function (Blueprint $table) {
            $table->unsignedBigInteger('bolsillo_movimiento_id')->nullable()->comment('Entrada de caja del socio que lo pagó de su bolsillo (sin FK)');
        });

        Schema::table('orden_repuestos', function (Blueprint $table) {
            $table->unsignedBigInteger('apartado_id')->nullable()->comment('modulo_apartados: con qué movimiento se apartó su plata (sin FK)');
        });

        Schema::create('modulo_apartados', function (Blueprint $table) {
            $table->id();
            $table->string('origen', 10); // cuenta | aporte | devolver
            $table->unsignedBigInteger('cuenta_origen_id')->nullable(); // solo con origen «cuenta»
            $table->unsignedBigInteger('cuenta_destino_id');
            $table->unsignedBigInteger('socio_id')->nullable(); // solo si la puso un socio
            $table->decimal('importe', 14, 2);
            $table->uuid('operacion')->index(); // caja_movimientos.operacion
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });

        // Última tabla que crea la migración: es la que mira App\Support\Esquema\PersonalHoras.
        Schema::create('personal_horas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('personal_id')->constrained('personal')->restrictOnDelete();
            $table->date('fecha');
            $table->decimal('horas', 5, 2);
            $table->decimal('precio_hora', 14, 2); // el de la ficha al cargarlas
            $table->decimal('importe', 14, 2);
            $table->string('nota', 255)->nullable();
            $table->foreignId('costo_laboral_id')->nullable()->constrained('costos_laborales')->nullOnDelete(); // null = sin pagar
            $table->unsignedBigInteger('user_id');
            $table->timestamp('anulado_at')->nullable();
            $table->unsignedBigInteger('anulado_por')->nullable();
            $table->timestamps();
            $table->index(['personal_id', 'fecha']);
        });

        if (Schema::hasTable('cuentas_contables') && ! DB::table('cuentas_contables')->where('clave', 'deudas_socios')->exists()) {
            $usados = DB::table('cuentas_contables')->where('codigo', 'like', '2.1.%')->pluck('codigo')->all();
            $codigo = collect(range(2, 99))->map(fn ($n) => sprintf('2.1.%02d', $n))->first(fn ($c) => ! in_array($c, $usados, true));
            DB::table('cuentas_contables')->insert(['codigo' => $codigo, 'nombre' => 'Deudas con socios', 'tipo' => 'pasivo', 'imputable' => true,
                'activa' => true, 'sistema' => true, 'clave' => 'deudas_socios', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_horas');
        Schema::dropIfExists('modulo_apartados');
        Schema::table('orden_repuestos', fn (Blueprint $table) => $table->dropColumn('apartado_id'));
        Schema::table('costos_laborales', fn (Blueprint $table) => $table->dropColumn('bolsillo_movimiento_id'));
        Schema::table('personal', fn (Blueprint $table) => $table->dropColumn(['tipo', 'precio_hora', 'sueldo_mensual']));
        if (Schema::hasTable('cuentas_contables')) {
            DB::table('cuentas_contables')->where('clave', 'deudas_socios')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('asiento_lineas')->whereColumn('asiento_lineas.cuenta_id', 'cuentas_contables.id'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('movimientos_socios')->whereColumn('movimientos_socios.cuenta_contrapartida_id', 'cuentas_contables.id'))
                ->delete();
        }
    }
};
