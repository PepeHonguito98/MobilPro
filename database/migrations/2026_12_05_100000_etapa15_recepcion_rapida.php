<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 15: recepción rápida de órdenes.
 *
 * - ordenes_reparacion: variante de conectividad (4G/5G) y código técnico elegidos,
 *   elementos recibidos (porta SIM, chip y memoria, funda: cada uno por separado),
 *   precio estimado (fijo, rango o máximo) y entrega estimada con hora. Las órdenes
 *   existentes quedan con estos datos vacíos (no se inventan) y su fecha estimada
 *   conserva el día (a las 00:00, que se muestra como «sin hora»).
 * - orden_tipo_trabajo.detalle: aclaración de un tipo (backup: toda la información o
 *   solo fotos; alcance del paso de información; observación de virus).
 * - tipos_trabajo: grupo (humedad, hardware, software, generales) y si pide detalle.
 *   Se reorganiza la lista: se renombran los equivalentes (las órdenes viejas los
 *   siguen teniendo), se agregan los nuevos y se desactivan los que ya no se ofrecen
 *   (no se borran; se pueden reactivar desde Ajustes).
 * - clientes.categoria: minorista (predeterminado) o mayorista. Sin reglas comerciales.
 * - orden_reservas: número de orden reservado al ver la vista previa. Si se cancela,
 *   queda libre y lo toma la próxima vista previa; confirmar es una sola vez.
 */
return new class extends Migration
{
    /** [nombre anterior (si se renombra) o null, nombre, grupo, detalle, activo]. */
    private const TIPOS = [
        ['Daño por humedad', 'Mojado / Daño por humedad', 'humedad', null, true],
        ['Cambio de módulo / pantalla', 'Cambio de módulo', 'hardware', null, true],
        ['Reparación de pin de carga', 'Cambio de pin de carga', 'hardware', null, true],
        [null, 'Cambio de batería', 'hardware', null, true],
        [null, 'Falla de parlante', 'hardware', null, true],
        [null, 'Falla de micrófono', 'hardware', null, true],
        [null, 'Falla de Wi-Fi', 'hardware', null, true],
        ['Problema de señal o conectividad', 'Falla de señal', 'hardware', null, true],
        [null, 'Reparación de placa', 'hardware', null, true],
        ['Mantenimiento', 'Mantenimiento de hardware', 'hardware', null, true],
        [null, 'FRP', 'software', null, true],
        [null, 'F4', 'software', null, true],
        [null, 'Flasheo', 'software', null, true],
        [null, 'KG', 'software', null, true],
        [null, 'Claro', 'software', null, true],
        [null, 'MDM', 'software', null, true],
        [null, 'Mantenimiento de software', 'software', null, true],
        [null, 'Virus con información', 'generales', 'virus', true],
        [null, 'Backup de información', 'generales', 'backup', true],
        [null, 'Paso de información', 'generales', 'paso', true],
        [null, 'Otro', 'generales', null, true],
        // Ya no se ofrecen (quedan en las órdenes que los tienen).
        [null, 'Reparación de cámaras', 'hardware', null, false],
        [null, 'Reparación de audio', 'hardware', null, false],
        [null, 'Reparación de botones', 'hardware', null, false],
        [null, 'Diagnóstico electrónico', 'hardware', null, false],
        [null, 'Problema de software', 'software', null, false],
        [null, 'Desbloqueo o configuración', 'software', null, false],
    ];

    public function up(): void
    {
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->string('variante', 4)->nullable()->after('dispositivo_id'); // 4G | 5G | null (sin confirmar)
            $table->string('codigo_tecnico', 50)->nullable()->after('variante');
            $table->boolean('porta_sim')->nullable();
            $table->boolean('chip_memoria')->nullable();
            $table->boolean('funda')->nullable();
            $table->string('precio_modalidad', 8)->nullable(); // fijo | rango | maximo
            $table->decimal('precio_desde', 12, 2)->nullable();
            $table->decimal('precio_hasta', 12, 2)->nullable();
        });
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->dateTime('fecha_estimada')->nullable()->change();
        });

        Schema::table('orden_tipo_trabajo', function (Blueprint $table) {
            $table->string('detalle', 255)->nullable();
        });

        Schema::table('tipos_trabajo', function (Blueprint $table) {
            $table->string('grupo', 12)->nullable();
            $table->string('detalle', 10)->nullable(); // backup | paso | virus
        });

        Schema::table('clientes', function (Blueprint $table) {
            $table->string('categoria', 10)->default('minorista');
        });

        Schema::create('orden_reservas', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 30)->unique();
            $table->string('token', 40)->nullable()->unique();
            $table->string('estado', 10); // reservada | liberada | usada
            $table->unsignedBigInteger('user_id')->nullable(); // sin FK: en la demo los usuarios son los de la base real
            $table->unsignedBigInteger('orden_id')->nullable();
            $table->timestamps();
            $table->index(['estado', 'numero']);
        });

        $this->reorganizarTipos();
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_reservas');
        Schema::table('clientes', fn (Blueprint $t) => $t->dropColumn('categoria'));

        // Nombres anteriores y tipos agregados que nadie usó.
        foreach (self::TIPOS as [$anterior, $nombre]) {
            if ($anterior !== null && DB::table('tipos_trabajo')->where('nombre', $anterior)->doesntExist()) {
                DB::table('tipos_trabajo')->where('nombre', $nombre)->update(['nombre' => $anterior]);
            }
        }
        $usados = DB::table('orden_tipo_trabajo')->pluck('tipo_trabajo_id')->unique();
        DB::table('tipos_trabajo')->whereNotNull('grupo')->whereNotIn('id', $usados)
            ->whereIn('nombre', ['Falla de parlante', 'Falla de micrófono', 'Falla de Wi-Fi', 'FRP', 'F4', 'Flasheo', 'KG', 'Claro', 'MDM',
                'Mantenimiento de software', 'Virus con información', 'Backup de información', 'Paso de información'])->delete();
        DB::table('tipos_trabajo')->update(['activo' => true]);

        Schema::table('tipos_trabajo', fn (Blueprint $t) => $t->dropColumn(['grupo', 'detalle']));
        Schema::table('orden_tipo_trabajo', fn (Blueprint $t) => $t->dropColumn('detalle'));
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->date('fecha_estimada')->nullable()->change();
        });
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->dropColumn(['variante', 'codigo_tecnico', 'porta_sim', 'chip_memoria', 'funda', 'precio_modalidad', 'precio_desde', 'precio_hasta']);
        });
    }

    private function reorganizarTipos(): void
    {
        $ahora = now();
        $orden = ['humedad' => 10, 'hardware' => 100, 'software' => 200, 'generales' => 300];
        foreach (self::TIPOS as [$anterior, $nombre, $grupo, $detalle, $activo]) {
            $posicion = $nombre === 'Otro' ? 990 : ($orden[$grupo] += 10); // «Otro», siempre al final
            // Renombrar solo si sigue el nombre original y el nuevo no existe (respeta lo que se haya cambiado en Ajustes).
            if ($anterior !== null && DB::table('tipos_trabajo')->where('nombre', $nombre)->doesntExist()) {
                DB::table('tipos_trabajo')->where('nombre', $anterior)->update(['nombre' => $nombre, 'updated_at' => $ahora]);
            }
            $datos = ['grupo' => $grupo, 'detalle' => $detalle, 'orden' => $posicion, 'updated_at' => $ahora];
            if (DB::table('tipos_trabajo')->where('nombre', $nombre)->exists()) {
                DB::table('tipos_trabajo')->where('nombre', $nombre)->update($datos + ($activo ? [] : ['activo' => false]));
            } elseif ($activo) {
                DB::table('tipos_trabajo')->insert($datos + ['nombre' => $nombre, 'activo' => true, 'created_at' => $ahora]);
            }
        }
        // Los que se hayan creado en Ajustes con otro nombre quedan en «Generales», al final.
        DB::table('tipos_trabajo')->whereNull('grupo')->update(['grupo' => 'generales', 'orden' => 900]);
    }
};
