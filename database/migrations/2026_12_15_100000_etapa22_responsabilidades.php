<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 22: responsabilidades, jerarquías, dispositivos y devoluciones.
 *
 * Solo agrega tablas y columnas (nada se borra ni se reescribe):
 * - orden_cambios: historial de los datos de la orden que antes cambiaban sin registro
 *   (modelo vinculado, tipos de trabajo, datos protegidos), con autor y nivel.
 * - orden_campo_autoria: quién fijó el valor actual de cada dato protegido y con qué nivel.
 * - orden_notas: observaciones internas (solo se agregan).
 * - orden_solicitudes: ámbito «dato» (solicitudes de cambio de datos protegidos).
 * - tipos_equipo, fallas, orden_fallas: catálogo configurable.
 * - venta_devoluciones / venta_devolucion_detalles: modalidad, estado, token de
 *   idempotencia, venta del cambio y resolución de los ítems en revisión.
 *
 * Datos existentes: las devoluciones anteriores reciben su modalidad y estado DEDUCIDOS de
 * lo que ya registraron (con cuenta corriente = saldo a favor; sin cliente = reintegro). Los
 * ítems «en revisión» cuyo costo ya revirtió un asiento contable anterior quedan marcados
 * (costo_revertido_historico) para que la corrección contable sea trazable.
 */
return new class extends Migration
{
    public const TIPOS = [
        // clave => [nombre, identificación, orden]
        'celular' => ['Celular', 'imei', 10],
        'tablet' => ['Tablet', 'imei', 20],
        'reloj' => ['Reloj inteligente', 'serie', 30],
        'laptop' => ['Laptop', 'serie', 40],
        'consola' => ['Consola', 'serie', 50],
        'televisor' => ['Televisor', 'serie', 60],
        'otro' => ['Otro', 'serie', 70],
    ];

    public const FALLAS = [
        'celular' => ['No enciende', 'No carga', 'Pantalla rota', 'Falla táctil', 'Problemas de señal', 'Problemas de Wi-Fi', 'Falla de audio',
            'Daño por humedad', 'Falla de placa', 'Problemas de software'],
        'tablet' => ['No enciende', 'No carga', 'Pantalla rota', 'Falla táctil', 'Problemas de Wi-Fi', 'Falla de audio', 'Daño por humedad',
            'Falla de placa', 'Problemas de software'],
        'reloj' => ['No enciende', 'No carga', 'Pantalla rota', 'Falla táctil', 'No sincroniza', 'Daño por humedad', 'Problemas de software'],
        'laptop' => ['No enciende', 'No carga', 'Falla de pantalla', 'Problemas de teclado', 'Problemas de batería', 'Falla de almacenamiento',
            'Problemas de temperatura', 'Daño por líquido', 'Falla de placa'],
        'consola' => ['No enciende', 'No da imagen', 'Problemas de HDMI', 'Sobrecalentamiento', 'Falla de lector', 'Problemas de alimentación',
            'Falla de almacenamiento'],
        'televisor' => ['No enciende', 'Sin imagen', 'Sin sonido', 'Pantalla dañada', 'Problemas de retroiluminación', 'Falla de fuente',
            'Falla de placa'],
        'otro' => ['No enciende', 'No funciona correctamente', 'Daño físico'],
    ];

    public function up(): void
    {
        Schema::create('orden_cambios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->string('campo', 40);
            $t->text('anterior')->nullable();
            $t->text('nuevo')->nullable();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->unsignedSmallInteger('nivel')->nullable(); // nivel de autoridad del autor en ese momento
            $t->foreignId('solicitud_id')->nullable()->constrained('orden_solicitudes')->restrictOnDelete();
            $t->text('motivo')->nullable();
            $t->string('lote', 40)->nullable();
            $t->timestamp('created_at');
            $t->index(['orden_id', 'id']);
            $t->index('user_id');
        });

        Schema::create('orden_campo_autoria', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->string('campo', 40);
            $t->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->unsignedSmallInteger('nivel');
            $t->timestamp('updated_at');
            $t->unique(['orden_id', 'campo']);
        });

        Schema::create('orden_notas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->text('texto');
            $t->timestamp('created_at');
            $t->index(['orden_id', 'id']);
        });

        Schema::table('orden_solicitudes', function (Blueprint $t) {
            $t->string('ambito', 10)->default('pacto'); // pacto | dato
            $t->string('campo', 40)->nullable();
            $t->text('valor_anterior')->nullable();
            $t->text('valor_propuesto')->nullable();
            $t->foreignId('autor_original_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->unsignedSmallInteger('autor_original_nivel')->nullable();
            $t->unsignedSmallInteger('solicitante_nivel')->nullable();
            $t->index(['ambito', 'estado']);
        });

        Schema::create('tipos_equipo', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 20)->unique();
            $t->string('nombre', 60);
            $t->string('identificacion', 10)->default('serie'); // imei | serie
            $t->boolean('activo')->default(true);
            $t->unsignedSmallInteger('orden')->default(0);
            $t->timestamps();
        });

        Schema::create('fallas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tipo_equipo_id')->constrained('tipos_equipo')->restrictOnDelete();
            $t->string('nombre', 80);
            $t->boolean('activo')->default(true);
            $t->unsignedSmallInteger('orden')->default(0);
            $t->timestamps();
            $t->unique(['tipo_equipo_id', 'nombre']);
        });

        Schema::create('orden_fallas', function (Blueprint $t) {
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->foreignId('falla_id')->constrained('fallas')->restrictOnDelete();
            $t->primary(['orden_id', 'falla_id']);
        });

        Schema::table('venta_devoluciones', function (Blueprint $t) {
            $t->string('modalidad', 12)->nullable(); // saldo | reintegro | cambio
            $t->string('estado', 20)->nullable();
            $t->string('token', 40)->nullable()->unique(); // idempotencia del formulario
            $t->foreignId('venta_cambio_id')->nullable()->constrained('ventas')->restrictOnDelete();
        });

        Schema::table('venta_devolucion_detalles', function (Blueprint $t) {
            $t->string('estado', 20)->nullable();
            $t->foreignId('resuelto_por')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('resuelto_at')->nullable();
            $t->string('resolucion', 255)->nullable();
            $t->boolean('costo_revertido_historico')->default(false);
        });

        $ahora = now();
        foreach (self::TIPOS as $clave => [$nombre, $identificacion, $orden]) {
            $id = DB::table('tipos_equipo')->insertGetId([
                'clave' => $clave, 'nombre' => $nombre, 'identificacion' => $identificacion, 'activo' => true, 'orden' => $orden,
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            foreach (self::FALLAS[$clave] as $i => $falla) {
                DB::table('fallas')->insert(['tipo_equipo_id' => $id, 'nombre' => $falla, 'activo' => true, 'orden' => ($i + 1) * 10,
                    'created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }

        // Devoluciones anteriores: modalidad y estado deducidos de lo que ya registraron.
        $asentadas = Schema::hasTable('asientos')
            ? DB::table('asientos')->where('origen_clave', 'like', 'cmv_devolucion:%')->pluck('origen_clave')
                ->map(fn ($c) => (int) substr($c, strlen('cmv_devolucion:')))->flip()
            : collect();
        foreach (DB::table('venta_devoluciones')->orderBy('id')->get(['id', 'movimiento_id']) as $d) {
            $detalles = DB::table('venta_devolucion_detalles')->where('devolucion_id', $d->id)->get(['id', 'destino']);
            $pendiente = $detalles->contains(fn ($x) => $x->destino !== 'stock');
            DB::table('venta_devoluciones')->where('id', $d->id)->update([
                'modalidad' => $d->movimiento_id ? 'saldo' : 'reintegro',
                'estado' => $pendiente ? 'pendiente_revision' : 'aceptada',
            ]);
            foreach ($detalles as $x) {
                DB::table('venta_devolucion_detalles')->where('id', $x->id)->update([
                    'estado' => $x->destino === 'stock' ? 'aceptado' : 'pendiente_revision',
                    // El asiento anterior revirtió el costo de todas las líneas, también de las separadas.
                    'costo_revertido_historico' => $x->destino !== 'stock' && $asentadas->has($d->id),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('venta_devolucion_detalles', function (Blueprint $t) {
            $t->dropConstrainedForeignId('resuelto_por');
            $t->dropColumn(['estado', 'resuelto_at', 'resolucion', 'costo_revertido_historico']);
        });
        Schema::table('venta_devoluciones', function (Blueprint $t) {
            $t->dropUnique(['token']);
            $t->dropConstrainedForeignId('venta_cambio_id');
            $t->dropColumn(['modalidad', 'estado', 'token']);
        });
        Schema::dropIfExists('orden_fallas');
        Schema::dropIfExists('fallas');
        Schema::dropIfExists('tipos_equipo');
        Schema::table('orden_solicitudes', function (Blueprint $t) {
            $t->dropIndex(['ambito', 'estado']);
            $t->dropConstrainedForeignId('autor_original_id');
            $t->dropColumn(['ambito', 'campo', 'valor_anterior', 'valor_propuesto', 'autor_original_nivel', 'solicitante_nivel']);
        });
        Schema::dropIfExists('orden_notas');
        Schema::dropIfExists('orden_campo_autoria');
        Schema::dropIfExists('orden_cambios');
    }
};
