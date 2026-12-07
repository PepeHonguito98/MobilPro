<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 12 — base común de órdenes y ventas. Solo tablas nuevas.
 *
 * - numeradores: último número usado por serie y año ("OR-2026", "V-2026"). Se toma con
 *   SELECT … FOR UPDATE dentro de la transacción: dos operaciones simultáneas nunca reciben
 *   el mismo número y no depende del id de PostgreSQL.
 * - inventario_movimientos: libro de stock de módulos (articulos_inventario) y equipos
 *   (equipos_venta). Cada cambio de stock queda acá con stock anterior y posterior, el
 *   usuario y la operación de origen (venta, devolución, repuesto de una orden…).
 *   Inmutable (trigger): los errores se corrigen con un movimiento inverso.
 *
 * No modifica articulos_inventario ni equipos_venta. Reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('numeradores', function (Blueprint $table) {
            $table->string('clave', 30)->primary(); // "OR-2026", "V-2026"
            $table->unsignedBigInteger('ultimo')->default(0);
            $table->timestamps();
        });

        Schema::create('inventario_movimientos', function (Blueprint $table) {
            $table->id();
            $table->morphs('inventariable'); // articulo (articulos_inventario) | equipo (equipos_venta)
            $table->string('tipo', 30); // venta | anulacion_venta | devolucion_venta | uso_reparacion | devolucion_reparacion | ajuste_manual
            $table->integer('cantidad'); // con signo: negativo = sale del stock
            $table->integer('stock_anterior')->nullable(); // NULL = stock "sin cargar" (equipos)
            $table->integer('stock_posterior');
            $table->nullableMorphs('origen'); // venta, venta_devolucion, orden_repuesto…
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('observaciones', 255)->nullable();
            $table->timestamps();

            $table->index('created_at');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE inventario_movimientos ADD CONSTRAINT inventario_movimientos_cantidad_no_cero CHECK (cantidad <> 0)');
            DB::statement('ALTER TABLE inventario_movimientos ADD CONSTRAINT inventario_movimientos_stock_no_negativo CHECK (stock_posterior >= 0)');
            DB::statement(<<<'SQL'
                CREATE FUNCTION inventario_movimientos_inmutables() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'Los movimientos de inventario no se modifican ni se borran: registrá un movimiento inverso.';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('CREATE TRIGGER inventario_movimientos_inmutables BEFORE UPDATE OR DELETE ON inventario_movimientos FOR EACH ROW EXECUTE FUNCTION inventario_movimientos_inmutables()');
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['UPDATE', 'DELETE'] as $operacion) {
                DB::statement('CREATE TRIGGER inventario_movimientos_no_'.strtolower($operacion)." BEFORE {$operacion} ON inventario_movimientos
                    BEGIN SELECT RAISE(ABORT, 'Los movimientos de inventario no se modifican ni se borran'); END");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventario_movimientos');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS inventario_movimientos_inmutables()');
        }
        Schema::dropIfExists('numeradores');
    }
};
