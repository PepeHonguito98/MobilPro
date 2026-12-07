<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trazabilidad del catálogo importado (fuente, fecha, lote).
 *
 * Solo AGREGA una tabla y columnas nullable: no modifica ni borra datos existentes,
 * no toca articulos_inventario ni articulo_dispositivo. Los dispositivos cargados
 * a mano quedan con fuente/clave/importacion_id en NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogo_importaciones', function (Blueprint $table) {
            $table->id();
            $table->string('estado', 20)->default('en_curso'); // en_curso | completa | revertida
            $table->json('fuentes');                            // checksums.json de los originales
            $table->string('sha256_modelos', 64);               // catalogo-modelos.csv usado
            $table->string('sha256_codigos', 64);               // catalogo-codigos.csv usado
            $table->string('respaldo')->nullable();             // ruta del pg_dump verificado antes de importar
            $table->string('ejecutado_por', 100)->nullable();
            $table->json('totales')->nullable();
            $table->json('detalle')->nullable();                // valores anteriores de lo actualizado (para revertir)
            $table->timestamp('revertida_at')->nullable();
            $table->timestamps();
        });

        Schema::table('marcas', function (Blueprint $table) {
            $table->foreignId('importacion_id')->nullable()->constrained('catalogo_importaciones')->nullOnDelete();
        });

        Schema::table('dispositivos', function (Blueprint $table) {
            $table->string('clave', 150)->nullable();           // clave normalizada del catálogo (ej. "a13")
            $table->string('fuente', 30)->nullable();           // google_play | wikipedia | NULL = carga manual
            $table->string('fuente_ref', 100)->nullable();      // sha256 o revid del original
            $table->string('fecha_fuente', 50)->nullable();     // fecha de publicación de la fuente
            $table->timestamp('verificado_at')->nullable();     // revisado por una persona
            $table->foreignId('importacion_id')->nullable()->constrained('catalogo_importaciones')->nullOnDelete();

            $table->unique(['marca_id', 'clave']); // NULL no choca: los manuales no se ven afectados
        });

        Schema::table('dispositivo_codigos', function (Blueprint $table) {
            $table->string('tipo', 20)->default('tecnico');     // tecnico | codename
            $table->string('region', 50)->nullable();           // solo si la fuente la informa
            $table->string('fuente', 30)->nullable();
            $table->string('fuente_ref', 100)->nullable();      // fila u origen dentro de la fuente
            $table->string('fecha_fuente', 50)->nullable();
            $table->foreignId('importacion_id')->nullable()->constrained('catalogo_importaciones')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dispositivo_codigos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('importacion_id');
            $table->dropColumn(['tipo', 'region', 'fuente', 'fuente_ref', 'fecha_fuente']);
        });

        Schema::table('dispositivos', function (Blueprint $table) {
            $table->dropUnique(['marca_id', 'clave']);
            $table->dropConstrainedForeignId('importacion_id');
            $table->dropColumn(['clave', 'fuente', 'fuente_ref', 'fecha_fuente', 'verificado_at']);
        });

        Schema::table('marcas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('importacion_id');
        });

        Schema::dropIfExists('catalogo_importaciones');
    }
};
