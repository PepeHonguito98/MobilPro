<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan maestro económico — Etapa 1: tesorería. Solo agrega; no toca datos ni precarga nada
 * (ninguna entidad, cuenta, saldo ni socio: lo carga el propietario).
 *
 * - entidades_financieras / cuentas_financieras: cualquier banco, billetera, procesador o caja
 *   física, configurables. Cada cuenta financiera tiene su cuenta contable (hija de «Caja y bancos»).
 * - medio_cuenta: a qué cuenta va por defecto cada medio de pago (opcional).
 * - caja_movimientos.cuenta_financiera_id: cuenta del movimiento (NULL en lo anterior, que no se reescribe).
 * - acreditaciones: pasaje de una cuenta a otra con comisión y retenciones (p. ej. tarjetas a acreditar).
 * - socios / movimientos_socios: aportes y retiros de propietarios; la contrapartida contable se elige a mano.
 * - extractos / extracto_lineas / conciliacion_historial: importación CSV genérica y conciliación bancaria.
 * - cierres_caja: arqueo de una cuenta (saldo del sistema contra lo contado).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entidades_financieras', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80)->unique();
            $table->string('tipo', 20)->default('banco'); // banco | billetera | procesador | otra
            $table->boolean('activa')->default(true);
            $table->timestamps();
        });

        Schema::create('cuentas_financieras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entidad_id')->nullable()->constrained('entidades_financieras')->restrictOnDelete();
            $table->string('nombre', 80)->unique();
            $table->string('tipo', 20); // efectivo | banco | billetera | procesador
            $table->string('medio', 30); // medio de pago con el que opera (clave de medios_pago)
            $table->foreignId('cuenta_contable_id')->constrained('cuentas_contables')->restrictOnDelete();
            $table->string('identificador', 80)->nullable(); // CBU, alias, n.º de cuenta: libre
            $table->string('moneda', 3)->default('ARS');
            $table->boolean('activa')->default(true);
            $table->smallInteger('orden')->default(0);
            $table->timestamps();
        });

        Schema::create('medio_cuenta', function (Blueprint $table) {
            $table->id();
            $table->string('medio', 30)->unique();
            $table->foreignId('cuenta_financiera_id')->constrained('cuentas_financieras')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->foreignId('cuenta_financiera_id')->nullable()->constrained('cuentas_financieras')->restrictOnDelete();
        });

        Schema::create('acreditaciones', function (Blueprint $table) {
            $table->id();
            $table->uuid('operacion')->unique();
            $table->timestamp('fecha');
            $table->foreignId('cuenta_origen_id')->constrained('cuentas_financieras')->restrictOnDelete();
            $table->foreignId('cuenta_destino_id')->constrained('cuentas_financieras')->restrictOnDelete();
            $table->decimal('bruto', 14, 2);
            $table->decimal('comision', 14, 2)->default(0);
            $table->decimal('retenciones', 14, 2)->default(0);
            $table->decimal('neto', 14, 2);
            $table->foreignId('cuenta_comision_id')->nullable()->constrained('cuentas_contables')->restrictOnDelete();
            $table->foreignId('cuenta_retencion_id')->nullable()->constrained('cuentas_contables')->restrictOnDelete();
            $table->text('observaciones')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('socios', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80)->unique();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('movimientos_socios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('caja_movimiento_id')->unique()->constrained('caja_movimientos')->cascadeOnDelete();
            $table->foreignId('socio_id')->constrained('socios')->restrictOnDelete();
            $table->foreignId('cuenta_contrapartida_id')->constrained('cuentas_contables')->restrictOnDelete();
            $table->string('tipo', 10); // aporte | retiro
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('extractos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuenta_financiera_id')->constrained('cuentas_financieras')->restrictOnDelete();
            $table->string('nombre_archivo', 190);
            $table->string('sha256', 64);
            $table->unsignedInteger('lineas');
            $table->date('desde')->nullable();
            $table->date('hasta')->nullable();
            $table->text('observaciones')->nullable();
            $table->foreignId('importado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['cuenta_financiera_id', 'sha256']);
        });

        Schema::create('extracto_lineas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('extracto_id')->constrained('extractos')->cascadeOnDelete();
            $table->foreignId('cuenta_financiera_id')->constrained('cuentas_financieras')->restrictOnDelete();
            $table->date('fecha');
            $table->string('descripcion', 255);
            $table->string('referencia', 80)->nullable();
            $table->decimal('importe', 14, 2); // con signo: + entra, − sale
            $table->decimal('saldo', 14, 2)->nullable();
            $table->string('huella', 64);
            $table->foreignId('caja_movimiento_id')->nullable()->unique()->constrained('caja_movimientos')->nullOnDelete();
            $table->timestamp('conciliada_at')->nullable();
            $table->foreignId('conciliada_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->unique(['cuenta_financiera_id', 'huella']);
            $table->index(['cuenta_financiera_id', 'fecha']);
        });

        Schema::create('conciliacion_historial', function (Blueprint $table) {
            $table->id();
            $table->foreignId('extracto_linea_id')->constrained('extracto_lineas')->cascadeOnDelete();
            $table->unsignedBigInteger('caja_movimiento_id')->nullable();
            $table->string('accion', 15); // conciliada | deshecha
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('cierres_caja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuenta_financiera_id')->constrained('cuentas_financieras')->restrictOnDelete();
            $table->timestamp('fecha');
            $table->decimal('saldo_sistema', 14, 2);
            $table->decimal('saldo_contado', 14, 2);
            $table->decimal('diferencia', 14, 2);
            $table->text('observaciones')->nullable();
            $table->foreignId('ajuste_movimiento_id')->nullable()->constrained('caja_movimientos')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['cierres_caja', 'conciliacion_historial', 'extracto_lineas', 'extractos', 'movimientos_socios', 'socios', 'acreditaciones'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cuenta_financiera_id');
        });
        foreach (['medio_cuenta', 'cuentas_financieras', 'entidades_financieras'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
