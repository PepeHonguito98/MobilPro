<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan maestro económico — Etapa 0: consolidación contable. Solo agrega; no toca datos.
 *
 * - asientos.diario: clasifica el asiento (ventas, compras, tesorería, varios, apertura).
 *   Los asientos anteriores quedan en NULL (son inmutables: no se reescriben); el diario se
 *   deduce de su origen al consultarlos.
 * - asiento_lineas.linea_negocio: dimensión analítica de la línea (venta | servicio).
 *   NULL = sin clasificar. Hoy se completa solo en ventas y servicios; el resto, más adelante.
 * - contabilidad_inicio: fecha de inicio de la contabilidad (una sola fila, inmutable).
 *   Mientras no exista, la contabilidad funciona como hasta ahora. Cuando exista, lo anterior
 *   a esa fecha queda «no contabilizado»: se conserva, pero no se asienta ni figura en libros.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asientos', function (Blueprint $table) {
            $table->string('diario', 12)->nullable()->after('tipo');
            $table->index('diario');
        });

        Schema::table('asiento_lineas', function (Blueprint $table) {
            $table->string('linea_negocio', 20)->nullable();
            $table->index('linea_negocio');
        });

        Schema::create('contabilidad_inicio', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('unica')->default(1)->unique(); // una sola fila por base
            $table->date('fecha');
            $table->foreignId('fijado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('observaciones')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contabilidad_inicio');
        Schema::table('asiento_lineas', function (Blueprint $table) {
            $table->dropIndex(['linea_negocio']);
            $table->dropColumn('linea_negocio');
        });
        Schema::table('asientos', function (Blueprint $table) {
            $table->dropIndex(['diario']);
            $table->dropColumn('diario');
        });
    }
};
