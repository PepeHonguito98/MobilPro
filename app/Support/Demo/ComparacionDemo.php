<?php

namespace App\Support\Demo;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Diferencias entre la base demo y la real que harían que la DEMO funcione distinto: migraciones sin aplicar, columnas
 * que faltan y datos de referencia que la real ya tiene. Solo lee las dos bases.
 */
final class ComparacionDemo
{
    /**
     * Tablas con datos propios de cada base: en la demo son ficticios y nunca se copian. Toda tabla nueva va acá, en
     * PreparadorDemo::TABLAS_REFERENCIA (se copia de la real) o en ReinicioDemo::CONSERVAR (técnica o del simulador).
     */
    public const PROPIAS = [
        // Clientes, órdenes y ventas.
        'clientes', 'cliente_contactos', 'cliente_datos_fiscales', 'cliente_movimientos', 'cliente_categoria_cambios',
        'ordenes_reparacion', 'ventas', 'venta_detalles', 'venta_pagos', 'venta_devoluciones', 'venta_devolucion_detalles', 'numeradores',
        'pedidos', 'pedido_items', 'orden_estrellas', 'avisos_ingreso',
        // O4: la lista de precios de reparaciones de cada base (en la demo se carga aparte).
        'precios_reparacion',
        // Dinero y contabilidad.
        'acreditaciones', 'asientos', 'asiento_lineas', 'caja_movimientos', 'cierres_caja', 'comprobante_desgloses', 'conciliacion_historial',
        'contabilidad_inicio', 'costos_historial', 'extractos', 'extracto_lineas', 'gastos', 'gastos_recurrentes', 'jornadas_caja',
        'jornada_caja_eventos', 'jornada_caja_medios', 'movimientos_socios', 'periodos_contables', 'proveedor_imputaciones', 'proveedor_movimientos',
        'retiros_caja', 'retiro_rendiciones', 'transferencias_confirmacion', 'modulo_apartados',
        // Personal y sueldos: datos verdaderos de los empleados.
        'personal', 'costos_laborales', 'personal_horas',
        // Stock.
        'inventario_movimientos', 'inventario_movimiento_proveedores', 'recuentos_stock', 'recuento_stock_items', 'faltantes', 'garantias_proveedor', 'prestamos_equipo', 'ordenes_compra', 'orden_compra_items', 'clini_cargas', 'clini_renglones', 'clini_usos', 'clini_conversaciones', 'clini_mensajes', 'clini_propuestas', 'pedidos_importador', 'pedido_importador_items', 'competidores', 'listas_competencia', 'precios_competencia',
        // Actividad, avisos e intervenciones.
        'actividades', 'actividad_lecturas', 'avatar_intervenciones', 'chat_mensajes', 'notificaciones', 'datos_demo',
        // Viven siempre en la real.
        'ajustes', 'auditoria', 'usuario_permisos', 'usuario_presencias', 'usuario_roles',
        // Del kit inicial de la aplicación, sin uso en el negocio.
        'agent_conversations', 'agent_conversation_messages', 'budgets', 'expenses', 'subscriptions', 'subscription_items',
    ];

    /** Familias enteras con datos propios de cada base. */
    private const PREFIJOS_PROPIOS = ['orden_', 'simulacion_'];

    /** @return list<string> */
    public static function copiadas(): array
    {
        return [...PreparadorDemo::TABLAS_REFERENCIA, 'tipos_trabajo'];
    }

    /** Tablas de la real que nadie decidió si se copian a la demo. @return list<string> */
    public static function sinClasificar(): array
    {
        $conocidas = [...self::copiadas(), ...self::PROPIAS, ...ReinicioDemo::CONSERVAR];

        return array_values(array_filter(
            array_diff(self::tablas(self::real()), $conocidas),
            fn (string $t) => array_filter(self::PREFIJOS_PROPIOS, fn (string $p) => str_starts_with($t, $p)) === [],
        ));
    }

    /** @return list<string> */
    public static function migracionesPendientes(string $conexion = ModoDemo::CONEXION): array
    {
        return self::real()->table('migrations')->orderBy('migration')->pluck('migration')
            ->diff(DB::connection($conexion)->table('migrations')->pluck('migration'))->values()->all();
    }

    /** Tablas y columnas de la real que la demo no tiene («tabla» o «tabla.columna»). @return list<string> */
    public static function estructuraFaltante(): array
    {
        $real = self::real()->getSchemaBuilder();
        $demo = self::demo()->getSchemaBuilder();
        $enDemo = self::tablas(self::demo());
        $faltan = [];
        foreach (self::tablas(self::real()) as $t) {
            if (! in_array($t, $enDemo, true)) {
                $faltan[] = $t;

                continue;
            }
            foreach (array_diff($real->getColumnListing($t), $demo->getColumnListing($t)) as $columna) {
                $faltan[] = "{$t}.{$columna}";
            }
        }

        return $faltan;
    }

    /**
     * Registros de referencia que la real tiene y la demo no, por tabla. Lo que se agrega o se cambia en la demo es
     * parte de su uso y no cuenta.
     *
     * @return array<string, int>
     */
    public static function referenciasFaltantes(): array
    {
        $enDemo = self::tablas(self::demo());
        $faltan = [];
        foreach (self::copiadas() as $t) {
            if (! in_array($t, $enDemo, true)) {
                continue; // ya la informa estructuraFaltante()
            }
            // Las tablas de vínculo no tienen id: se comparan por cantidad.
            $n = self::real()->getSchemaBuilder()->hasColumn($t, 'id')
                ? self::real()->table($t)->pluck('id')->diff(self::demo()->table($t)->pluck('id'))->count()
                : self::real()->table($t)->count() - self::demo()->table($t)->count();
            if ($n > 0) {
                $faltan[$t] = $n;
            }
        }

        return $faltan;
    }

    private static function real(): Connection
    {
        return DB::connection(ModoDemo::conexionReal());
    }

    private static function demo(): Connection
    {
        return DB::connection(ModoDemo::CONEXION);
    }

    /** @return list<string> */
    private static function tablas(Connection $db): array
    {
        return $db->getSchemaBuilder()->getTableListing(schemaQualified: false);
    }
}
