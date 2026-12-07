<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 13: tipo de trabajo / falla principal de una orden, como lista configurable
 * (se amplía desde Ajustes, sin tocar código). Una orden puede tener varios.
 * No reemplaza la falla declarada (texto del cliente) ni el diagnóstico.
 * Las órdenes existentes quedan sin clasificar: no se adivina su tipo.
 */
return new class extends Migration
{
    public const INICIALES = [
        'Cambio de módulo / pantalla',
        'Cambio de batería',
        'Reparación de pin de carga',
        'Reparación de cámaras',
        'Reparación de audio',
        'Reparación de botones',
        'Problema de señal o conectividad',
        'Diagnóstico electrónico',
        'Reparación de placa',
        'Daño por humedad',
        'Problema de software',
        'Desbloqueo o configuración',
        'Mantenimiento',
        'Otro',
    ];

    public function up(): void
    {
        Schema::create('tipos_trabajo', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80)->unique();
            $table->boolean('activo')->default(true);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestamps();
        });

        Schema::create('orden_tipo_trabajo', function (Blueprint $table) {
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->foreignId('tipo_trabajo_id')->constrained('tipos_trabajo')->restrictOnDelete();
            $table->primary(['orden_id', 'tipo_trabajo_id']);
        });

        $ahora = now();
        foreach (self::INICIALES as $i => $nombre) {
            DB::table('tipos_trabajo')->insert(['nombre' => $nombre, 'orden' => ($i + 1) * 10, 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_tipo_trabajo');
        Schema::dropIfExists('tipos_trabajo');
    }
};
