<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 19 — Finanzas y contabilidad de gestión.
 *
 * 19A Caja: reutiliza caja_movimientos (etapa 17A). Nada nuevo acá.
 * 19B gasto_categorias (configurables) y gastos (cada gasto es una salida de caja; se anula
 *     revirtiendo su movimiento, nunca se borra).
 * 19C costos_historial (costo en pesos de módulos, equipos e insumos/trabajos, con fecha:
 *     el actual es el último) y orden_costos (insumos/trabajos asignados a una reparación).
 *     venta_detalles y orden_repuestos guardan desde ahora el costo unitario al momento de
 *     la operación (las filas anteriores quedan sin costo: no se inventa).
 * 19D proveedor_movimientos: compras, pagos, devoluciones y notas de crédito. El saldo se
 *     calcula; no hay saldos editables. Una corrección es una reversión.
 * 19E cuentas_contables, periodos_contables, asientos y asiento_lineas: partida doble,
 *     asientos numerados e inmutables (corrección por reversión), asientos automáticos
 *     idempotentes (origen_clave único).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------------------------------------------------------------- 19E (primero: los gastos apuntan a una cuenta)
        Schema::create('cuentas_contables', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->string('nombre', 120);
            $table->string('tipo', 12); // activo | pasivo | patrimonio | ingreso | egreso
            $table->boolean('imputable')->default(true); // false = título (agrupa)
            $table->boolean('activa')->default(true);
            $table->boolean('sistema')->default(false); // la usan los asientos automáticos
            $table->string('clave', 30)->nullable()->unique(); // para los asientos automáticos
            $table->timestamps();
        });

        Schema::create('periodos_contables', function (Blueprint $table) {
            $table->id();
            $table->string('periodo', 7)->unique(); // AAAA-MM
            $table->string('estado', 10)->default('abierto'); // abierto | cerrado
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cerrado_at')->nullable();
            $table->text('observaciones')->nullable();
            $table->timestamps();
        });

        Schema::create('asientos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('numero')->unique();
            $table->date('fecha');
            $table->string('periodo', 7)->index();
            $table->string('descripcion', 255);
            $table->string('tipo', 12); // automatico | manual | reversion
            $table->string('origen_clave', 80)->nullable()->unique(); // idempotencia de los automáticos
            $table->foreignId('revierte_id')->nullable()->unique()->constrained('asientos')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->decimal('total', 14, 2);
            $table->timestamp('created_at');
            $table->index(['fecha', 'id']);
        });

        Schema::create('asiento_lineas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asiento_id')->constrained('asientos')->restrictOnDelete();
            $table->foreignId('cuenta_id')->constrained('cuentas_contables')->restrictOnDelete();
            $table->decimal('debe', 14, 2)->default(0);
            $table->decimal('haber', 14, 2)->default(0);
            $table->string('detalle', 255)->nullable();
            $table->index(['cuenta_id', 'asiento_id']);
        });

        // ---------------------------------------------------------------- 19B
        Schema::create('gasto_categorias', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 60)->unique();
            $table->boolean('activo')->default(true);
            $table->unsignedInteger('orden')->default(0);
            $table->foreignId('cuenta_id')->nullable()->constrained('cuentas_contables')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('gastos', function (Blueprint $table) {
            $table->id();
            $table->dateTime('fecha'); // hora de Argentina
            $table->foreignId('categoria_id')->constrained('gasto_categorias')->restrictOnDelete();
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->restrictOnDelete();
            $table->string('descripcion', 255);
            $table->decimal('importe', 14, 2);
            $table->string('medio', 20);
            $table->foreign('medio')->references('clave')->on('medios_pago')->restrictOnUpdate()->restrictOnDelete();
            $table->string('comprobante', 255)->nullable(); // ruta del archivo (disco local)
            $table->string('comprobante_numero', 60)->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('caja_movimiento_id')->nullable()->unique()->constrained('caja_movimientos')->restrictOnDelete();
            $table->timestamp('anulado_at')->nullable();
            $table->foreignId('anulado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('anulacion_motivo')->nullable();
            $table->timestamps();
            $table->index('fecha');
        });

        // ---------------------------------------------------------------- 19C
        Schema::create('costos_historial', function (Blueprint $table) {
            $table->id();
            $table->string('item_type', 20); // articulo | equipo | concepto
            $table->unsignedBigInteger('item_id')->nullable(); // null para conceptos libres
            $table->string('concepto', 120)->nullable(); // insumo o trabajo (sin artículo)
            $table->decimal('costo', 14, 2);
            $table->string('origen', 12); // manual | compra
            $table->unsignedBigInteger('referencia_id')->nullable(); // proveedor_movimientos.id si vino de una compra
            $table->text('observaciones')->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['item_type', 'item_id', 'id']);
        });

        Schema::create('orden_costos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $table->string('tipo', 10); // insumo | trabajo | otro
            $table->string('descripcion', 255);
            $table->decimal('importe', 14, 2);
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('revierte_id')->nullable()->unique()->constrained('orden_costos')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['orden_id', 'id']);
        });

        Schema::table('venta_detalles', function (Blueprint $table) {
            $table->decimal('costo_unitario', 14, 2)->nullable();
        });
        Schema::table('orden_repuestos', function (Blueprint $table) {
            $table->decimal('costo_unitario', 14, 2)->nullable();
        });

        // ---------------------------------------------------------------- 19D
        Schema::create('proveedor_movimientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proveedor_id')->constrained('proveedores')->restrictOnDelete();
            $table->string('tipo', 14); // compra | pago | devolucion | nota_credito | reversion
            $table->dateTime('fecha'); // hora de Argentina
            $table->date('vencimiento')->nullable(); // compras
            $table->string('comprobante_tipo', 12)->nullable(); // factura | remito | recibo | otro
            $table->string('comprobante_numero', 60)->nullable();
            $table->string('descripcion', 255);
            $table->decimal('importe', 14, 2); // siempre positivo
            $table->smallInteger('efecto'); // +1 aumenta la deuda, −1 la reduce
            $table->string('medio', 20)->nullable(); // pagos
            $table->foreign('medio')->references('clave')->on('medios_pago')->restrictOnUpdate()->restrictOnDelete();
            // El pago se vincula desde la caja (caja_movimientos.referencia = este movimiento).
            $table->foreignId('revierte_id')->nullable()->unique()->constrained('proveedor_movimientos')->restrictOnDelete();
            $table->json('lineas')->nullable(); // compras: [{articulo_id|equipo_id, descripcion, cantidad, costo_unitario}]
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['proveedor_id', 'fecha']);
        });

        $this->sembrar();
    }

    private function sembrar(): void
    {
        $ahora = now();
        $cuentas = [
            // codigo, nombre, tipo, imputable, clave
            ['1', 'ACTIVO', 'activo', false, null],
            ['1.1', 'Caja y bancos', 'activo', false, null],
            ['1.1.01', 'Caja: efectivo', 'activo', true, 'caja_efectivo'],
            ['1.1.02', 'Banco: transferencias', 'activo', true, 'caja_transferencia'],
            ['1.1.03', 'Tarjetas a acreditar', 'activo', true, 'caja_tarjeta'],
            ['1.1.09', 'Otros medios y sin informar', 'activo', true, 'caja_otros'],
            ['1.2', 'Créditos', 'activo', false, null],
            ['1.2.01', 'Clientes (cuentas corrientes)', 'activo', true, 'clientes'],
            ['1.3', 'Bienes de cambio', 'activo', false, null],
            ['1.3.01', 'Mercaderías (módulos, repuestos y equipos)', 'activo', true, 'mercaderias'],
            ['2', 'PASIVO', 'pasivo', false, null],
            ['2.1.01', 'Proveedores', 'pasivo', true, 'proveedores'],
            ['3', 'PATRIMONIO NETO', 'patrimonio', false, null],
            ['3.1.01', 'Capital', 'patrimonio', true, 'capital'],
            ['3.2.01', 'Resultados acumulados', 'patrimonio', true, 'resultados_acumulados'],
            ['4', 'INGRESOS', 'ingreso', false, null],
            ['4.1.01', 'Ventas de mercadería', 'ingreso', true, 'ventas'],
            ['4.1.02', 'Servicios de reparación', 'ingreso', true, 'servicios'],
            ['4.2.01', 'Otros ingresos', 'ingreso', true, 'otros_ingresos'],
            ['4.2.02', 'Sobrantes de caja', 'ingreso', true, 'sobrantes'],
            ['5', 'EGRESOS', 'egreso', false, null],
            ['5.1.01', 'Costo de mercadería vendida', 'egreso', true, 'cmv'],
            ['5.1.02', 'Costo de repuestos usados en reparaciones', 'egreso', true, 'cmv_reparaciones'],
            ['5.2', 'Gastos', 'egreso', false, null],
            ['5.3.01', 'Faltantes de caja', 'egreso', true, 'faltantes'],
        ];
        foreach ($cuentas as [$codigo, $nombre, $tipo, $imputable, $clave]) {
            DB::table('cuentas_contables')->insert(['codigo' => $codigo, 'nombre' => $nombre, 'tipo' => $tipo, 'imputable' => $imputable,
                'activa' => true, 'sistema' => true, 'clave' => $clave, 'created_at' => $ahora, 'updated_at' => $ahora]);
        }
        $categorias = ['Alquiler', 'Servicios (luz, agua, internet)', 'Sueldos y cargas', 'Impuestos y tasas', 'Insumos del taller',
            'Mantenimiento', 'Publicidad', 'Transporte y envíos', 'Comisiones bancarias', 'Otros gastos'];
        foreach ($categorias as $i => $nombre) {
            $cuenta = DB::table('cuentas_contables')->insertGetId(['codigo' => sprintf('5.2.%02d', $i + 1), 'nombre' => $nombre, 'tipo' => 'egreso',
                'imputable' => true, 'activa' => true, 'sistema' => true, 'clave' => null, 'created_at' => $ahora, 'updated_at' => $ahora]);
            DB::table('gasto_categorias')->insert(['nombre' => $nombre, 'activo' => true, 'orden' => ($i + 1) * 10, 'cuenta_id' => $cuenta,
                'created_at' => $ahora, 'updated_at' => $ahora]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('proveedor_movimientos');
        Schema::table('orden_repuestos', fn (Blueprint $t) => $t->dropColumn('costo_unitario'));
        Schema::table('venta_detalles', fn (Blueprint $t) => $t->dropColumn('costo_unitario'));
        Schema::dropIfExists('orden_costos');
        Schema::dropIfExists('costos_historial');
        Schema::dropIfExists('gastos');
        Schema::dropIfExists('gasto_categorias');
        Schema::dropIfExists('asiento_lineas');
        Schema::dropIfExists('asientos');
        Schema::dropIfExists('periodos_contables');
        Schema::dropIfExists('cuentas_contables');
    }
};
