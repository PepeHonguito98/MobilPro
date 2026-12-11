<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MODO AVATAR: historial inmutable de intervenciones del Programador y papelera recuperable
 * de órdenes y ventas. Solo agrega: no modifica ni borra datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('avatar_intervenciones', function (Blueprint $table) {
            $table->id();
            $table->uuid('lote')->index();
            $table->unsignedBigInteger('user_id');
            $table->string('usuario', 255);
            $table->string('entorno', 20);
            $table->string('modulo', 20);
            $table->unsignedBigInteger('modulo_id');
            $table->string('referencia', 30);
            $table->string('operacion', 20);
            $table->string('entidad', 30);
            $table->unsignedBigInteger('registro_id');
            $table->string('campo', 200)->nullable();
            $table->json('anterior')->nullable();
            $table->json('nuevo')->nullable();
            $table->string('motivo', 500);
            $table->unsignedBigInteger('recupera_id')->nullable()->index();
            $table->timestamp('created_at');
            $table->index(['modulo', 'modulo_id']);
        });

        foreach (['ordenes_reparacion', 'ventas'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->timestamp('avatar_eliminada_at')->nullable()->index();
                $table->unsignedBigInteger('avatar_eliminada_por')->nullable();
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE FUNCTION avatar_intervenciones_inmutables() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'Las intervenciones del MODO AVATAR no se modifican ni se borran.';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('CREATE TRIGGER avatar_intervenciones_inmutables BEFORE UPDATE OR DELETE ON avatar_intervenciones FOR EACH ROW EXECUTE FUNCTION avatar_intervenciones_inmutables()');
        }
    }

    public function down(): void
    {
        foreach (['ordenes_reparacion', 'ventas'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropIndex(['avatar_eliminada_at']);
                $table->dropColumn(['avatar_eliminada_at', 'avatar_eliminada_por']);
            });
        }
        Schema::dropIfExists('avatar_intervenciones');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS avatar_intervenciones_inmutables()');
        }
    }
};
