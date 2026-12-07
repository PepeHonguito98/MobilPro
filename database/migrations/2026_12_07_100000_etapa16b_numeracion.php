<?php

use App\Support\Numeracion\RenumeracionHistorica;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 16B — Numeración comercial definitiva, sin año.
 *
 * - ordenes_reparacion.categoria_cliente: minorista o mayorista, la del cliente al recibir
 *   la orden (dato histórico: no cambia si después cambia el cliente). Define la serie:
 *   OR-F-000001 (minorista) u OR-M-000001 (mayorista).
 * - ordenes_reparacion.numero_anterior y ventas.numero_anterior: el número que tenía antes
 *   de esta etapa (OR-2026-000001, V-2026-000001), para buscarlo y para auditoría.
 * - Renumera con RenumeracionHistorica las ventas (VT) y las órdenes que ya tengan la
 *   categoría guardada. Las órdenes viejas sin categoría quedan pendientes con su número:
 *   la categoría la confirma una persona con «ordenes:numeracion --clasificar». Es
 *   idempotente: repetirla no cambia nada.
 *
 * Los numeradores viejos (OR-2026, V-2026, OR-DEMO-2026…) no se borran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            if (! Schema::hasColumn('ordenes_reparacion', 'categoria_cliente')) {
                $table->string('categoria_cliente', 10)->nullable();
            }
            if (! Schema::hasColumn('ordenes_reparacion', 'numero_anterior')) {
                $table->string('numero_anterior', 30)->nullable()->unique();
            }
        });
        Schema::table('ventas', function (Blueprint $table) {
            if (! Schema::hasColumn('ventas', 'numero_anterior')) {
                $table->string('numero_anterior', 30)->nullable()->unique();
            }
        });

        RenumeracionHistorica::aplicar(Schema::getConnection());
    }

    /** Devuelve los números anteriores y quita las columnas (los contadores nuevos quedan). */
    public function down(): void
    {
        $db = Schema::getConnection();
        $db->transaction(function () use ($db) {
            $db->table('ordenes_reparacion')->whereNotNull('numero_anterior')->update(['numero' => $db->raw('numero_anterior')]);
            $db->table('ventas')->whereNotNull('numero_anterior')->update(['numero' => $db->raw('numero_anterior')]);
        });
        Schema::table('ordenes_reparacion', function (Blueprint $table) {
            $table->dropUnique(['numero_anterior']);
            $table->dropColumn(['categoria_cliente', 'numero_anterior']);
        });
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropUnique(['numero_anterior']);
            $table->dropColumn('numero_anterior');
        });
    }
};
