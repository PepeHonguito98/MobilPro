<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 11 — Clientes y cuentas corrientes.
 *
 * Solo crea tablas nuevas: no toca módulos, compatibilidades, catálogo, equipos ni proveedores.
 *
 * - clientes: datos personales. Baja lógica (deleted_at): un cliente dado de baja conserva todo.
 * - cliente_contactos: varios medios de contacto; como máximo UN principal por cliente
 *   (índice único parcial).
 * - cliente_datos_fiscales: datos de facturación opcionales (0 o 1 por cliente).
 * - cliente_movimientos: libro de la cuenta corriente. El saldo NO se guarda: es la suma de
 *   importe × signo (+1 a favor del cliente, −1 deuda). Importes en decimal(14,2), nunca float.
 *   El historial no se edita ni se borra (triggers): los errores se corrigen con una reversión
 *   (movimiento_revertido_id) o un ajuste. "origen" queda listo para ventas o reparaciones.
 *
 * Reversible: down() elimina solo estas tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clientes', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80);
            $table->string('apellido', 80);
            $table->date('fecha_nacimiento')->nullable();
            $table->text('observaciones')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['apellido', 'nombre']);
        });

        Schema::create('cliente_contactos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $table->string('tipo', 20); // telefono | whatsapp | email | instagram | facebook | red_social | otro
            $table->string('valor', 255); // tal como se cargó (no se reescribe el número)
            $table->string('etiqueta', 80)->nullable(); // "personal", "trabajo"…
            $table->boolean('principal')->default(false);
            $table->text('observaciones')->nullable();
            $table->timestamps();

            $table->index('valor');
        });
        // Un solo contacto principal por cliente.
        DB::statement('CREATE UNIQUE INDEX cliente_contactos_un_principal ON cliente_contactos (cliente_id) WHERE principal = true');

        Schema::create('cliente_datos_fiscales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->unique()->constrained('clientes')->cascadeOnDelete();
            $table->string('tipo_identificacion', 10)->nullable(); // DNI | CUIT | CUIL | OTRO
            $table->string('numero_identificacion', 30)->nullable();
            $table->string('razon_social', 150)->nullable();
            $table->string('nombre_fiscal', 150)->nullable();
            $table->string('domicilio_fiscal', 200)->nullable();
            $table->string('localidad', 100)->nullable();
            $table->string('provincia', 100)->nullable();
            $table->string('codigo_postal', 12)->nullable();
            $table->string('pais', 60)->nullable();
            $table->string('condicion_iva', 40)->nullable();
            $table->string('email_facturacion', 150)->nullable();
            $table->timestamps();

            $table->index('numero_identificacion');
        });

        Schema::create('cliente_movimientos', function (Blueprint $table) {
            $table->id();
            // restrict: un cliente con movimientos no se puede borrar físicamente.
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->string('tipo', 20); // credito | cargo | pago | devolucion | ajuste | reversion
            $table->decimal('importe', 14, 2); // siempre positivo
            $table->smallInteger('signo'); // +1 a favor del cliente · −1 deuda
            $table->dateTime('fecha'); // cuándo ocurrió la operación
            $table->string('concepto', 160);
            $table->text('observaciones')->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete(); // quién lo registró
            // Reversión: apunta al movimiento que anula (cada uno se revierte una sola vez).
            $table->foreignId('movimiento_revertido_id')->nullable()->unique()->constrained('cliente_movimientos')->restrictOnDelete();
            // Operación de origen (futuras ventas, reparaciones…). NULL = registro manual.
            $table->nullableMorphs('origen');
            $table->timestamps();

            $table->index(['cliente_id', 'fecha', 'id']);
            $table->index(['cliente_id', 'tipo']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE cliente_movimientos ADD CONSTRAINT cliente_movimientos_importe_positivo CHECK (importe > 0)');
            DB::statement('ALTER TABLE cliente_movimientos ADD CONSTRAINT cliente_movimientos_signo_valido CHECK (signo IN (-1, 1))');
            DB::statement(<<<'SQL'
                CREATE FUNCTION cliente_movimientos_inmutables() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'Los movimientos de cuenta corriente no se modifican ni se borran: registrá una reversión o un ajuste.';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('CREATE TRIGGER cliente_movimientos_inmutables BEFORE UPDATE OR DELETE ON cliente_movimientos FOR EACH ROW EXECUTE FUNCTION cliente_movimientos_inmutables()');
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['UPDATE', 'DELETE'] as $operacion) {
                DB::statement('CREATE TRIGGER cliente_movimientos_no_'.strtolower($operacion)." BEFORE {$operacion} ON cliente_movimientos
                    BEGIN SELECT RAISE(ABORT, 'Los movimientos de cuenta corriente no se modifican ni se borran'); END");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cliente_movimientos');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS cliente_movimientos_inmutables()');
        }
        Schema::dropIfExists('cliente_datos_fiscales');
        Schema::dropIfExists('cliente_contactos');
        Schema::dropIfExists('clientes');
    }
};
