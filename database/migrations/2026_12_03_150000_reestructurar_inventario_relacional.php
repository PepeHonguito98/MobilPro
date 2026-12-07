<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 8 — el inventario pasa a trabajar con relaciones reales del catálogo.
 *
 * Solo AGREGA estructura (incremental y reversible; no borra ni trunca nada):
 *
 * 1. compatibilidad_lotes: trazabilidad de cada carga masiva de compatibilidades
 *    (quién/cuándo/respaldo/totales/detalle) para poder auditarla y revertirla.
 * 2. articulos_inventario.marca_id: la marca del artículo sale de la tabla `marcas`.
 *    Las columnas de texto `marca` y `modelo` NO se borran: quedan como
 *    "texto original" de los 489 artículos migrados (lo protege la huella de
 *    integridad). Pasan a aceptar NULL porque los artículos nuevos ya no las usan.
 * 3. articulo_dispositivo:
 *    - principal: el modelo principal del artículo (uno por artículo; lo controla Laravel);
 *    - origen: de dónde salió la relación (formulario, nombre, descripcion, equivalencia);
 *    - lote_id: carga masiva que la creó (NULL = cargada a mano en el formulario).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compatibilidad_lotes', function (Blueprint $table) {
            $table->id();
            $table->string('estado', 20)->default('en_curso'); // en_curso | aplicado | revertido
            $table->string('descripcion', 200);
            $table->string('respaldo')->nullable();             // pg_dump verificado antes de aplicar
            $table->string('ejecutado_por', 100)->nullable();
            $table->json('totales')->nullable();
            $table->json('detalle')->nullable();                // valores anteriores (para revertir)
            $table->timestamp('revertido_at')->nullable();
            $table->timestamps();
        });

        Schema::table('articulos_inventario', function (Blueprint $table) {
            $table->foreignId('marca_id')->nullable()->after('id')->constrained('marcas')->restrictOnDelete();
            $table->string('marca', 100)->nullable()->change();
            $table->string('modelo', 150)->nullable()->change();
        });

        Schema::table('articulo_dispositivo', function (Blueprint $table) {
            $table->boolean('principal')->default(false)->after('dispositivo_id');
            $table->string('origen', 20)->nullable()->after('principal');
            $table->foreignId('lote_id')->nullable()->after('origen')->constrained('compatibilidad_lotes')->nullOnDelete();
            $table->index(['articulo_inventario_id', 'principal']);
        });
    }

    public function down(): void
    {
        Schema::table('articulo_dispositivo', function (Blueprint $table) {
            $table->dropIndex(['articulo_inventario_id', 'principal']);
            $table->dropConstrainedForeignId('lote_id');
            $table->dropColumn(['principal', 'origen']);
        });

        // Los artículos creados sin texto original vuelven a tener uno (la columna deja de aceptar NULL).
        DB::table('articulos_inventario')->whereNull('marca')->update(['marca' => '']);
        DB::table('articulos_inventario')->whereNull('modelo')->update(['modelo' => '']);

        Schema::table('articulos_inventario', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marca_id');
            $table->string('marca', 100)->nullable(false)->change();
            $table->string('modelo', 150)->nullable(false)->change();
        });

        Schema::dropIfExists('compatibilidad_lotes');
    }
};
