<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Correcciones funcionales (órdenes, clientes, catálogo, taller, pagos y control de calidad).
 *
 * Solo AGREGA: columnas nuevas (todas con valor nulo o predeterminado que no cambia el
 * comportamiento de los registros existentes), tablas nuevas y el tipo de trabajo
 * «Cambio de glass» si no hay uno equivalente. No modifica ni borra datos existentes.
 *
 * - medios_pago.recargo_porcentaje: recargo por medio de pago (0 = sin recargo).
 * - orden_pagos: libro de pagos de cada orden (seña / pago, medio, recargo, quién lo recibió).
 *   El dinero sigue en la cuenta corriente y la caja; esta tabla enlaza esos movimientos.
 * - cliente_categoria_cambios: historial de la clasificación minorista / mayorista.
 * - cliente_contactos: número normalizado (internacional) sin tocar el valor original.
 * - ordenes_reparacion: «¿cómo se dañó?», primera toma y verificación de los datos del equipo.
 * - orden_equipo_cambios: confirmaciones y correcciones de los datos del equipo (anterior/nuevo).
 * - orden_controles_calidad + orden_control_items: checklist real de control de calidad.
 * - orden_tiempos.origen: tramos automáticos (al tomar la orden) frente a los manuales anteriores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('medios_pago', function (Blueprint $t) {
            $t->decimal('recargo_porcentaje', 5, 2)->default(0);
        });

        Schema::create('orden_pagos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->string('tipo', 10); // sena | pago
            $t->string('medio', 30);
            $t->decimal('importe', 14, 2); // lo que se descuenta del saldo de la orden
            $t->decimal('recargo_porcentaje', 5, 2)->default(0);
            $t->decimal('recargo_importe', 14, 2)->default(0);
            $t->decimal('total_cobrado', 14, 2); // importe + recargo (lo que entró a la caja)
            $t->string('operacion', 40)->nullable();
            $t->foreignId('cliente_movimiento_id')->nullable()->constrained('cliente_movimientos')->restrictOnDelete();
            $t->foreignId('recargo_movimiento_id')->nullable()->constrained('cliente_movimientos')->restrictOnDelete();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete(); // quién recibió el pago
            $t->timestamp('fecha');
            $t->string('observaciones', 255)->nullable();
            $t->string('token', 40)->nullable()->unique(); // evita registrar dos veces el mismo envío
            $t->timestamps();
            $t->index(['orden_id', 'fecha']);
        });

        Schema::create('cliente_categoria_cambios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $t->string('anterior', 15)->nullable();
            $t->string('nueva', 15);
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->string('motivo', 255)->nullable();
            $t->timestamp('created_at');
            $t->index(['cliente_id', 'id']);
        });

        Schema::table('cliente_contactos', function (Blueprint $t) {
            $t->string('valor_normalizado', 20)->nullable();
            $t->string('normalizacion', 15)->nullable(); // valido | incompleto | invalido | manual
        });

        Schema::table('ordenes_reparacion', function (Blueprint $t) {
            $t->text('como_se_dano')->nullable();
            $t->timestamp('toma_at')->nullable(); // primera vez que un técnico la tomó (el reloj no se reinicia)
            $t->foreignId('equipo_verificado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('equipo_verificado_at')->nullable();
            $t->string('equipo_verificado_modo', 12)->nullable(); // verificado | modificado
            $t->string('equipo_verificado_huella', 64)->nullable(); // datos tal como se verificaron
        });

        Schema::create('orden_equipo_cambios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->string('accion', 12); // confirmar | modificar
            $t->string('campo', 40)->nullable();
            $t->text('anterior')->nullable();
            $t->text('nuevo')->nullable();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->string('lote', 40)->nullable(); // un envío del formulario (varios campos)
            $t->timestamp('created_at');
            $t->index(['orden_id', 'id']);
        });

        Schema::create('orden_controles_calidad', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->unsignedBigInteger('historial_id')->nullable(); // vuelta a control de calidad
            $t->unsignedSmallInteger('numero'); // 1 = primer control de la vuelta, 2 = segundo…
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->string('rol', 30)->nullable();
            $t->string('resultado', 12); // aprobado | rechazado
            $t->text('observaciones')->nullable();
            $t->string('token', 40)->nullable()->unique();
            $t->timestamp('created_at');
            $t->index(['orden_id', 'historial_id']);
        });

        Schema::create('orden_control_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('control_id')->constrained('orden_controles_calidad')->restrictOnDelete();
            $t->string('item', 40);
            $t->string('resultado', 15); // verificado | no_verificado | no_corresponde
            $t->string('observacion', 255)->nullable();
            $t->unique(['control_id', 'item']);
        });

        Schema::table('orden_tiempos', function (Blueprint $t) {
            $t->string('origen', 12)->default('manual'); // manual (etapa 17D) | automatico
        });

        // «Cambio de glass»: solo si no hay un tipo equivalente (glass / vidrio frontal).
        $existe = DB::table('tipos_trabajo')->whereRaw("LOWER(nombre) LIKE '%glass%' OR LOWER(nombre) LIKE '%vidrio frontal%'")->exists();
        if (! $existe) {
            DB::table('tipos_trabajo')->insert([
                'nombre' => 'Cambio de glass', 'grupo' => 'hardware', 'detalle' => null, 'activo' => true, 'orden' => 115,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('tipos_trabajo')->where('nombre', 'Cambio de glass')
            ->whereNotExists(fn ($q) => $q->from('orden_tipo_trabajo')->whereColumn('orden_tipo_trabajo.tipo_trabajo_id', 'tipos_trabajo.id'))->delete();
        Schema::table('orden_tiempos', fn (Blueprint $t) => $t->dropColumn('origen'));
        Schema::dropIfExists('orden_control_items');
        Schema::dropIfExists('orden_controles_calidad');
        Schema::dropIfExists('orden_equipo_cambios');
        Schema::table('ordenes_reparacion', function (Blueprint $t) {
            $t->dropConstrainedForeignId('equipo_verificado_por');
            $t->dropColumn(['como_se_dano', 'toma_at', 'equipo_verificado_at', 'equipo_verificado_modo', 'equipo_verificado_huella']);
        });
        Schema::table('cliente_contactos', fn (Blueprint $t) => $t->dropColumn(['valor_normalizado', 'normalizacion']));
        Schema::dropIfExists('cliente_categoria_cambios');
        Schema::dropIfExists('orden_pagos');
        Schema::table('medios_pago', fn (Blueprint $t) => $t->dropColumn('recargo_porcentaje'));
    }
};
