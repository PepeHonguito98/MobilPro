<?php

use App\Support\Catalogo\CatalogoEquipos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P01 v3 — catálogo por tipo de equipo, mensajes al cliente y trabajo informado.
 *
 * - dispositivos.tipo_equipo: tipo cargado (tablet, laptop, televisor…). NULL = se infiere del nombre
 *   (IdentidadEquipo::tipo), como hasta ahora.
 * - Carga database/data/p01v3/catalogo-equipos.json (si existe) sin duplicar marcas ni modelos
 *   (App\Support\Catalogo\CatalogoEquipos). En los tests no se carga (cada test arma su catálogo).
 * - «Reloj inteligente» deja de ofrecerse en la recepción (tipos_equipo.activo = false); las órdenes
 *   viejas lo siguen mostrando y en Ajustes se puede volver a activar.
 * - orden_mensajes_cliente: mensajes armados para el cliente (preparado → enviado). Un mensaje enviado
 *   no se modifica y ninguno se borra (sin cascada: protegen lo informado).
 * - ordenes_reparacion.reparacion_mensaje_id: mensaje con el que se informó el trabajo realizado.
 * - Repuestos externos: usan orden_repuestos tal cual (sin artículo, con costo_unitario). Sin cambios de esquema.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('dispositivos', 'tipo_equipo')) {
            Schema::table('dispositivos', function (Blueprint $t) {
                $t->string('tipo_equipo', 20)->nullable()->index();
            });
        }

        Schema::create('orden_mensajes_cliente', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->string('tipo', 20)->default('diagnostico');
            $t->json('contenido');
            $t->text('texto');
            $t->string('estado', 10)->default('preparado'); // preparado | enviado
            $t->timestamp('enviado_at')->nullable();
            $t->foreignId('enviado_por')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index(['orden_id', 'estado']);
        });

        Schema::table('ordenes_reparacion', function (Blueprint $t) {
            $t->foreignId('reparacion_mensaje_id')->nullable()->constrained('orden_mensajes_cliente')->nullOnDelete();
        });

        if (Schema::hasTable('tipos_equipo')) {
            DB::table('tipos_equipo')->where('clave', 'reloj')->update(['activo' => false, 'updated_at' => now()]);
        }

        if (! app()->runningUnitTests()) {
            CatalogoEquipos::cargar();
        }
    }

    public function down(): void
    {
        Schema::table('ordenes_reparacion', function (Blueprint $t) {
            $t->dropConstrainedForeignId('reparacion_mensaje_id');
        });
        Schema::dropIfExists('orden_mensajes_cliente');

        if (Schema::hasTable('tipos_equipo')) {
            DB::table('tipos_equipo')->where('clave', 'reloj')->update(['activo' => true, 'updated_at' => now()]);
        }

        if (Schema::hasColumn('dispositivos', 'tipo_equipo')) {
            CatalogoEquipos::revertir();
            Schema::table('dispositivos', function (Blueprint $t) {
                $t->dropIndex(['tipo_equipo']);
                $t->dropColumn('tipo_equipo');
            });
        }
    }
};
