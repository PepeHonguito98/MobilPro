<?php

namespace App\Support\Demo;

use App\Models\SimulacionEstado;
use App\Support\Finanzas\Contabilidad;
use App\Support\Simulacion\Personal\UsuariosVirtuales;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Reinicio limpio de la demo (etapa 14): deja la base demo como recién preparada y
 * cargada (100 clientes, 20 órdenes, 20 ventas, stock copiado de la base real), sin
 * duplicar nada.
 *
 * - Solo actúa sobre la conexión "demo" y se niega si la demo apunta a la misma base
 *   que la real.
 * - PostgreSQL: vacía las tablas de la demo (menos usuarios, migraciones, sesiones,
 *   caché y colas) y, sin la marca de "preparada", preparar() vuelve a copiar los datos
 *   de referencia desde la base real (que solo se lee). SQLite: rehace la demo.
 * - Después vuelve a cargar los datos de demostración.
 *
 * Etapa 21 (reinicio de simulación): antes de borrar se verifica la conexión (driver,
 * que no sea la misma base que la real por host, puerto y nombre, y que tenga la marca de
 * base demo) y resumen() informa qué se borra. Usuarios de la demo, migraciones, sesiones
 * y colas se conservan; numeradores, reloj, eventos y escenarios vuelven al inicio.
 */
final class ReinicioDemo
{
    // Bloque 1 (R2): las corridas y sus puntos de control son historia: el reinicio no los borra.
    private const CONSERVAR = ['migrations', 'users', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens',
        'simulacion_corridas', 'simulacion_puntos_control',
        // Bloque 3: configuración de la simulación (perfiles de clientes, escenarios) e historia de intervenciones.
        'simulacion_perfiles_cliente', 'simulacion_escenarios', 'simulacion_intervenciones',
        // Etapa 22: tipos de equipo y su catálogo de fallas son configuración (se siembran al
        // migrar y no se vuelven a crear): se conservan. Las fallas de cada orden sí se borran.
        'tipos_equipo', 'fallas',
        // Etapa 3A: las alícuotas son configuración (sin valores precargados): se conservan. Los desgloses de cada comprobante sí se borran.
        'alicuotas',
        // Divisas y su historial de valores: configuración (se conservan).
        'divisas', 'divisa_cotizaciones'];

    /** Nombres legibles de las tablas que se informan antes de reiniciar. */
    public const NOMBRES = [
        'clientes' => 'Clientes', 'ordenes_reparacion' => 'Órdenes de reparación', 'ventas' => 'Ventas', 'cliente_movimientos' => 'Movimientos de cuenta corriente',
        'caja_movimientos' => 'Movimientos de caja', 'asientos' => 'Asientos contables', 'inventario_movimientos' => 'Movimientos de stock',
        'gastos' => 'Gastos', 'proveedor_movimientos' => 'Movimientos de proveedores', 'simulacion_eventos' => 'Eventos de simulación', 'simulacion_ciclos' => 'Ciclos del motor de simulación',
        'simulacion_programados' => 'Vencimientos programados de la simulación',
        'numeradores' => 'Numeradores', 'articulos_inventario' => 'Artículos de inventario (copia de la real)', 'actividades' => 'Registro de actividad',
        'simulacion_empleado_tareas' => 'Tareas de los empleados virtuales', 'simulacion_jornadas' => 'Jornadas de los empleados virtuales',
        'simulacion_comisiones' => 'Comisiones de los empleados virtuales', 'simulacion_liquidaciones' => 'Liquidaciones de los empleados virtuales',
        'simulacion_clientes_espera' => 'Clientes en espera de la simulación', 'simulacion_asignaciones' => 'Responsables virtuales de órdenes',
        'simulacion_clientes_virtuales' => 'Clientes virtuales (se conservan los creados a mano, sin su historial)',
        'simulacion_cliente_historial' => 'Historial de los clientes virtuales', 'simulacion_reclamos' => 'Reclamos y garantías de la simulación',
        'simulacion_movimientos' => 'Compras y gastos de la economía simulada',
    ];

    /**
     * Verifica que la conexión «demo» sea de verdad la base de demostración antes de
     * cualquier borrado. Lanza una excepción (y no se borra nada) si hay dudas.
     */
    public static function verificarConexion(): void
    {
        $nombreDemo = ModoDemo::CONEXION;
        $nombreReal = ModoDemo::conexionReal();
        if ($nombreDemo === $nombreReal) {
            throw new RuntimeException('La conexión demo y la real son la misma: no se borra nada.');
        }
        $demo = DB::connection($nombreDemo);
        $real = DB::connection($nombreReal);
        if ($demo->getDriverName() === 'pgsql') {
            // Mismo nombre de base = se rechaza, aunque el host o el puerto difieran (criterio conservador).
            if ($demo->getDatabaseName() === $real->getDatabaseName()) {
                throw new RuntimeException('La base demo apunta a la base real: no se borra nada.');
            }
            if (! Schema::connection($nombreDemo)->hasTable('datos_demo')
                || ! $demo->table('datos_demo')->where('tipo', 'preparacion')->exists()) {
                throw new RuntimeException("La base {$demo->getDatabaseName()} no tiene la marca de base demo: no se borra nada (prepararla con demo:preparar).");
            }
        }
    }

    /**
     * Qué se borra al reiniciar: filas por tabla (solo las que tienen datos).
     *
     * @return array{base: string, tablas: list<array{tabla: string, nombre: string, filas: int}>, total: int}
     */
    public static function resumen(): array
    {
        self::verificarConexion();
        $demo = DB::connection(ModoDemo::CONEXION);
        $tablas = [];
        foreach (self::tablasABorrar() as $t) {
            $n = $demo->table($t)->count();
            if ($n > 0) {
                $tablas[] = ['tabla' => $t, 'nombre' => self::NOMBRES[$t] ?? $t, 'filas' => $n];
            }
        }
        usort($tablas, fn ($a, $b) => [isset(self::NOMBRES[$b['tabla']]), $b['filas']] <=> [isset(self::NOMBRES[$a['tabla']]), $a['filas']]);

        return ['base' => $demo->getDatabaseName(), 'tablas' => $tablas, 'total' => array_sum(array_column($tablas, 'filas'))];
    }

    /** @return list<string> */
    private static function tablasABorrar(): array
    {
        return array_values(array_diff(
            array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::connection(ModoDemo::CONEXION)->getTableListing(schemaQualified: false)),
            self::CONSERVAR,
        ));
    }

    /** @return array{clientes: int, ordenes: int, ventas: int} */
    public static function restaurar(): array
    {
        self::verificarConexion();
        $demo = DB::connection(ModoDemo::CONEXION);
        @set_time_limit(300);

        if ($demo->getDriverName() === 'pgsql') {
            // TRUNCATE no dispara los triggers por fila que hacen inmutables los
            // movimientos (de stock y de cuenta corriente): en la demo se pueden vaciar.
            $tablas = self::tablasABorrar();
            self::guardarRecargosDemo($demo);
            $personal = self::guardarPersonal($demo);
            $lista = implode(', ', array_map(fn ($t) => '"'.str_replace('"', '', $t).'"', $tablas));
            $demo->statement("TRUNCATE TABLE {$lista} RESTART IDENTITY CASCADE");
            PreparadorDemo::preparar();
        } else {
            // SQLite (pruebas): se rehace la base demo entera.
            self::guardarRecargosDemo($demo);
            $personal = self::guardarPersonal($demo);
            PreparadorDemo::preparar(reiniciar: true);
        }

        PreparadorDemo::$recargosDemo = [];
        self::restaurarPersonal(DB::connection(ModoDemo::CONEXION), $personal);
        $r = ModoDemo::usar(fn () => CargaDemo::cargar());
        ModoDemo::usar(fn () => SimulacionEstado::actual());
        // Etapa 21: los datos iniciales se cargan sin pasar por el panel; se asientan acá
        // para que la demo arranque con la contabilidad al día (estado reproducible).
        ModoDemo::usar(fn () => Contabilidad::sincronizarConCandado());

        return ['clientes' => $r['clientes'], 'ordenes' => $r['ordenes'], 'ventas' => $r['ventas']];
    }

    /**
     * Bloque 2: el plantel virtual y la configuración del personal son configuración de la
     * simulación: el reinicio los conserva. Tareas, jornadas, comisiones y liquidaciones
     * se borran con el resto de los datos (vuelven al inicio).
     *
     * @return array{empleados: list<array>, personal: list<array>}
     */
    private static function guardarPersonal(Connection $demo): array
    {
        if (! $demo->getSchemaBuilder()->hasTable('simulacion_empleados')) {
            return ['empleados' => [], 'personal' => [], 'clientes' => []];
        }

        return [
            'empleados' => $demo->table('simulacion_empleados')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'personal' => $demo->table('simulacion_personal')->get()->map(fn ($r) => (array) $r)->all(),
            // S6: el rol de MobilPro elegido para cada empleado virtual (sus usuarios se rehacen al restaurar).
            'roles' => $demo->getSchemaBuilder()->hasTable('usuario_roles')
                ? $demo->table('usuario_roles')->where('user_id', '>=', UsuariosVirtuales::ID_BASE)->pluck('rol', 'user_id')->all() : [],
            // Bloque 3: los clientes virtuales creados a mano se conservan (sin historial ni vínculo con la demo).
            'clientes' => $demo->getSchemaBuilder()->hasTable('simulacion_clientes_virtuales')
                ? $demo->table('simulacion_clientes_virtuales')->where('origen', 'manual')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all() : [],
        ];
    }

    private static function restaurarPersonal(Connection $demo, array $guardado): void
    {
        if ($guardado['empleados'] === [] && $guardado['personal'] === [] && ($guardado['clientes'] ?? []) === []) {
            return;
        }
        if ($demo->table('simulacion_empleados')->doesntExist()) {
            foreach (array_chunk($guardado['empleados'], 100) as $lote) {
                $demo->table('simulacion_empleados')->insert($lote);
            }
            if ($demo->getDriverName() === 'pgsql' && $guardado['empleados'] !== []) {
                $demo->statement("SELECT setval(pg_get_serial_sequence('simulacion_empleados', 'id'), (SELECT MAX(id) FROM simulacion_empleados))");
            }
            // S6: cada empleado conservado vuelve a tener su usuario y su rol en la demo nueva.
            ModoDemo::usar(fn () => UsuariosVirtuales::asegurarTodos($guardado['roles'] ?? []));
        }
        if ($demo->table('simulacion_personal')->doesntExist()) {
            foreach ($guardado['personal'] as $fila) {
                // La asistencia vuelve a empezar con la próxima corrida; la pausa no se arrastra.
                unset($fila['id']);
                $demo->table('simulacion_personal')->insert(array_merge($fila, ['corrida_id' => null, 'procesado_hasta' => null, 'pausado' => false, 'pausado_desde' => null]));
            }
        }
        $clientes = $guardado['clientes'] ?? [];
        if ($clientes !== [] && $demo->table('simulacion_clientes_virtuales')->doesntExist()) {
            $cero = array_fill_keys(['visitas', 'compras', 'reparaciones', 'cotizaciones_aceptadas', 'cotizaciones_rechazadas', 'reclamos', 'garantias', 'abandonos', 'regresos'], 0);
            foreach (array_chunk($clientes, 100) as $lote) {
                $demo->table('simulacion_clientes_virtuales')->insert(array_map(fn ($c) => array_merge($c, $cero, ['estado' => 'activo', 'cliente_id' => null, 'corrida_id' => null,
                    'gasto_total' => 0, 'satisfaccion' => 60, 'ultima_visita' => null, 'proxima_visita' => null]), $lote));
            }
            if ($demo->getDriverName() === 'pgsql') {
                $demo->statement("SELECT setval(pg_get_serial_sequence('simulacion_clientes_virtuales', 'id'), (SELECT MAX(id) FROM simulacion_clientes_virtuales))");
            }
        }
    }

    /** Los recargos propios de la demo se conservan al reiniciarla (no se copian los de la real). */
    private static function guardarRecargosDemo(Connection $demo): void
    {
        PreparadorDemo::$recargosDemo = $demo->getSchemaBuilder()->hasColumn('medios_pago', 'recargo_porcentaje')
            ? $demo->table('medios_pago')->pluck('recargo_porcentaje', 'clave')->map(fn ($v) => (string) $v)->all()
            : [];
    }
}
