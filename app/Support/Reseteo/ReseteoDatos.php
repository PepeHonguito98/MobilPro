<?php

namespace App\Support\Reseteo;

use App\Models\Auditoria;
use App\Models\SimulacionMotor;
use App\Models\User;
use App\Support\Demo\Entorno;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\StockProveedores;
use App\Support\Inventario\Stock;
use App\Support\Numerador;
use App\Support\Permisos\Permisos;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reseteo selectivo de datos (Administración → Reseteo de datos), solo para admin_programador.
 *
 * Borra TODOS los registros de los conjuntos elegidos (ventas, órdenes, clientes) en la base
 * operativa del pedido —la demo con el modo simulación, la real si no— junto con lo que
 * esos registros generaron en otras tablas, para que no queden datos huérfanos:
 * - cuenta corriente (cliente_movimientos) y caja (caja_movimientos) originados en ellos;
 * - movimientos de stock: el stock vuelve a sumar lo que estas operaciones descontaron;
 * - asientos contables automáticos (origen_clave) y sus reversiones;
 * - numeradores de la serie (VT, OR-F, OR-M): la numeración vuelve a empezar;
 * - referencias del simulador (solo existen en la demo).
 *
 * Reglas de seguridad:
 * - Nunca TRUNCATE ni CASCADE: cada tabla se borra de forma explícita, hijas antes que madres,
 *   así ninguna clave foránea en cascada borra nada que no esté en la lista.
 * - No toca usuarios, roles, permisos, ajustes, catálogo, inventario (salvo la cantidad de stock),
 *   proveedores, gastos, auditoría ni el registro de actividad.
 * - La base real está bloqueada salvo config('reseteo.permitir_base_real').
 * - No borra asientos de períodos contables cerrados: en ese caso no hace nada y lo informa.
 * - cliente_movimientos e inventario_movimientos tienen triggers de inmutabilidad: se suspenden
 *   solo durante su borrado, dentro de la transacción, y se restauran (ver sinInmutabilidad).
 * - Todo ocurre en una transacción con un candado: o se borra todo o nada.
 */
final class ReseteoDatos
{
    public const ROL = 'admin_programador';

    public const PALABRA = 'RESETEAR';

    /** clave => [nombre, qué se borra, conjuntos que arrastra] */
    public const CONJUNTOS = [
        'ventas' => [
            'nombre' => 'Ventas',
            'borra' => 'Todas las ventas con sus productos, pagos, devoluciones y cambios, y los pedidos con sus señas. También sus cobros en caja y en cuenta corriente, sus asientos contables y sus movimientos de stock (el stock vuelve a sumar lo vendido). La numeración VT y PD vuelve a empezar.',
            'arrastra' => [],
        ],
        'ordenes' => [
            'nombre' => 'Órdenes de servicio',
            'borra' => 'Todas las órdenes de reparación con su recepción, diagnósticos, presupuestos, repuestos, pagos, entregas, notas, tiempos, solicitudes, credenciales e historial de estados. También sus cobros en caja y en cuenta corriente, sus asientos contables y el stock de repuestos (vuelve a sumar lo usado). La numeración OR-F/OR-M y los números reservados vuelven a empezar.',
            'arrastra' => [],
        ],
        'clientes' => [
            'nombre' => 'Clientes',
            'borra' => 'Todos los clientes con sus contactos, datos fiscales, cambios de categoría y toda su cuenta corriente (incluidos cargos y pagos manuales, con su caja y sus asientos). Como las órdenes y las ventas pertenecen a clientes, incluye también las dos opciones anteriores.',
            'arrastra' => ['ventas', 'ordenes'],
        ],
    ];

    /** Lo que nunca se toca (se muestra en la pantalla). */
    public const CONSERVA = [
        'Usuarios, roles, permisos y sesiones.',
        'Ajustes y configuración de la empresa, medios de pago, tipos de equipo, fallas y tipos de trabajo.',
        'Catálogo de dispositivos, marcas, inventario y equipos (solo se corrige la cantidad de stock).',
        'Proveedores, compras, gastos y movimientos de caja que no vienen de clientes, órdenes o ventas.',
        'Auditoría y registro de actividad.',
        'Archivos adjuntos guardados en el disco (fotos de órdenes): quedan en su carpeta.',
    ];

    /** Tablas de las órdenes, en un orden que respeta las claves foráneas (hijas primero). */
    private const TABLAS_ORDENES = [
        'notificaciones',
        'orden_control_items', 'orden_controles_calidad',
        'orden_autorizaciones', 'orden_cotizacion_detalles',
        'orden_pruebas', 'orden_estados_historial',
        'orden_cambios', 'orden_pacto_historial', 'orden_solicitudes',
        'orden_accesorios', 'orden_adjuntos', 'orden_asignaciones', 'orden_campo_autoria', 'orden_checklist', 'orden_checklist_tecnico',
        'orden_credencial_accesos', 'orden_credenciales', 'orden_diagnosticos', 'orden_entregas',
        'orden_equipo_cambios', 'orden_fallas', 'orden_notas', 'orden_pagos', 'orden_repuestos',
        'orden_tiempos', 'orden_tipo_trabajo', 'orden_reservas',
        // O3: equipos prestados al cliente (su stock se devuelve con los movimientos «prestamo_equipo»).
        'prestamos_equipo',
    ];

    /** Tablas de las órdenes con autorreferencia: se borran por capas (ver borrarEncadenados). */
    private const ENCADENADAS_ORDENES = ['orden_cotizaciones' => 'reemplaza_id', 'orden_costos' => 'revierte_id'];

    private const TABLAS_VENTAS = ['venta_devolucion_detalles', 'venta_devoluciones', 'venta_pagos', 'venta_detalles'];

    private const TABLAS_CLIENTES = ['avisos_ingreso', 'cliente_categoria_cambios', 'cliente_contactos', 'cliente_datos_fiscales'];

    /** Prefijos de origen_clave de los asientos automáticos de cada conjunto (Contabilidad::sincronizar). */
    private const ASIENTOS = [
        'ventas' => ['venta:', 'cmv_venta:', 'venta_anulada:', 'cmv_anulada:', 'venta_devolucion:', 'cmv_devolucion:', 'cmv_devolucion_detalle:', 'correccion_cmv_devolucion_detalle:', 'avatar_venta:', 'avatar_venta_anulada:'],
        'ordenes' => ['entrega:', 'cmv_orden:', 'avatar_orden:'],
        'clientes' => [],
    ];

    // ------------------------------------------------------------------ acceso y entorno

    /** Solo admin_programador, con la cuenta activa. */
    public static function autorizado(?User $usuario): bool
    {
        return $usuario !== null
            && $usuario->estaActivo()
            && Permisos::rol($usuario) === self::ROL;
    }

    /**
     * Entorno sobre el que operaría el reseteo en este pedido.
     *
     * @return array{tipo: string, nombre: string, base: string, app_env: string, permitido: bool, bloqueo: ?string}
     */
    public static function entorno(): array
    {
        $demo = ModoDemo::activo();
        $base = (string) DB::connection()->getDatabaseName();
        $bloqueo = null;
        $prueba = Entorno::actual() === Entorno::PRUEBA;
        if ($prueba) {
            $bloqueo = 'En la base PRUEBA no hace falta resetear: «Volver a copiar», en Preferencias, la deja igual a la real.';
        } elseif (! $demo && ! config('reseteo.permitir_base_real')) {
            $bloqueo = 'Estás trabajando sobre la BASE REAL. El reseteo está bloqueado: pasá al entorno DEMO (Preferencias) para resetear la base demo. (Para habilitarlo en la real hace falta RESETEO_PERMITIR_BASE_REAL=true en el .env.)';
        } elseif ($demo && config('simulacion.habilitada') && self::motorActivo()) {
            $bloqueo = 'La simulación está corriendo o en pausa sobre la base demo. Detenela antes de resetear.';
        }

        return [
            'tipo' => $demo ? 'demo' : ($prueba ? 'prueba' : 'real'),
            'nombre' => $demo ? 'DEMO (datos ficticios)' : ($prueba ? 'PRUEBA (copia de la real)' : 'Base real (datos del negocio)'),
            'base' => basename($base),
            'app_env' => (string) app()->environment(),
            'permitido' => $bloqueo === null,
            'bloqueo' => $bloqueo,
        ];
    }

    private static function motorActivo(): bool
    {
        $db = DB::connection(ModoDemo::CONEXION);

        return $db->getSchemaBuilder()->hasTable('simulacion_motor')
            && $db->table('simulacion_motor')->whereIn('estado', SimulacionMotor::ACTIVOS)->exists();
    }

    /**
     * Agrega los conjuntos que arrastra cada elección (clientes ⇒ ventas y órdenes).
     *
     * @param  list<string>  $conjuntos
     * @return list<string>
     */
    public static function normalizar(array $conjuntos): array
    {
        $todos = [];
        foreach ($conjuntos as $c) {
            if (! isset(self::CONJUNTOS[$c])) {
                throw new RuntimeException("Conjunto de datos desconocido: {$c}.");
            }
            $todos[$c] = true;
            foreach (self::CONJUNTOS[$c]['arrastra'] as $a) {
                $todos[$a] = true;
            }
        }

        return array_values(array_filter(array_keys(self::CONJUNTOS), fn ($c) => isset($todos[$c])));
    }

    // ------------------------------------------------------------------ vista previa

    /**
     * Cuántos registros se borrarían, tabla por tabla (no borra nada).
     *
     * @param  list<string>  $conjuntos
     * @return list<array{tabla: string, cantidad: int}>
     */
    public static function vistaPrevia(array $conjuntos): array
    {
        $db = DB::connection();
        $plan = self::plan($db, self::normalizar($conjuntos));
        $filas = [];
        foreach ($plan['tablas'] as $t) {
            $filas[] = ['tabla' => $t, 'cantidad' => $db->table($t)->count()];
        }
        foreach (['caja_movimientos', 'cliente_movimientos', 'inventario_movimientos', 'asientos'] as $t) {
            if ($plan[$t] !== []) {
                $filas[] = ['tabla' => $t, 'cantidad' => count($plan[$t])];
            }
        }

        return array_values(array_filter($filas, fn ($f) => $f['cantidad'] > 0));
    }

    // ------------------------------------------------------------------ ejecución

    /**
     * Ejecuta el reseteo. Lanza RuntimeException (sin borrar nada) si el entorno no lo
     * permite, si hay otro reseteo en curso o si tocaría un período contable cerrado.
     *
     * @param  list<string>  $conjuntos
     * @return array{base: string, conjuntos: list<string>, borrados: array<string, int>, stock: int}
     */
    public static function ejecutar(array $conjuntos, User $actor): array
    {
        if (! self::autorizado($actor)) {
            throw new RuntimeException('Solo el admin programador puede resetear datos.');
        }
        $entorno = self::entorno();
        if (! $entorno['permitido']) {
            throw new RuntimeException($entorno['bloqueo']);
        }
        $conjuntos = self::normalizar($conjuntos);
        if ($conjuntos === []) {
            throw new RuntimeException('Elegí al menos un conjunto de datos.');
        }

        $candado = Cache::lock('reseteo-datos', 600);
        if (! $candado->get()) {
            throw new RuntimeException('Ya hay un reseteo en curso. Esperá a que termine.');
        }
        try {
            $db = DB::connection();
            $resultado = $db->transaction(function () use ($db, $conjuntos) {
                $plan = self::plan($db, $conjuntos);
                self::verificarPeriodos($db, $plan['asientos']);
                $stock = self::devolverStock($db, $plan['inventario_movimientos']);

                $borrados = [];
                $contar = function (string $tabla, int $n) use (&$borrados) {
                    if ($n > 0) {
                        $borrados[$tabla] = ($borrados[$tabla] ?? 0) + $n;
                    }
                };

                foreach ($plan['simulacion'] as [$tabla, $columna]) {
                    $contar($tabla, $db->table($tabla)->whereNotNull($columna)->delete());
                }
                if (in_array('clientes', $conjuntos, true) && self::hay($db, 'simulacion_clientes_virtuales')) {
                    // Perfiles del simulador: se conservan, solo pierden el vínculo con el cliente borrado.
                    $db->table('simulacion_clientes_virtuales')->whereNotNull('cliente_id')->update(['cliente_id' => null]);
                }
                foreach ($plan['tablas'] as $tabla) {
                    $encadenada = self::ENCADENADAS_ORDENES[$tabla] ?? null;
                    $contar($tabla, $encadenada
                        ? self::borrarEncadenados($db, $tabla, $encadenada, $db->table($tabla)->pluck('id')->all())
                        : $db->table($tabla)->delete());
                }
                $contar('caja_movimientos', self::borrarEncadenados($db, 'caja_movimientos', 'revierte_id', $plan['caja_movimientos']));
                // Cuenta corriente y stock son historiales inmutables (trigger en la base): su
                // protección se suspende solo para este borrado y dentro de esta transacción.
                $contar('cliente_movimientos', self::sinInmutabilidad($db, 'cliente_movimientos',
                    fn () => self::borrarEncadenados($db, 'cliente_movimientos', 'movimiento_revertido_id', $plan['cliente_movimientos'])));
                $contar('inventario_movimientos', self::sinInmutabilidad($db, 'inventario_movimientos', function () use ($db, $plan) {
                    $n = 0;
                    foreach (array_chunk($plan['inventario_movimientos'], 500) as $lote) {
                        $n += $db->table('inventario_movimientos')->whereIn('id', $lote)->delete();
                    }

                    return $n;
                }));
                foreach (array_chunk($plan['asientos'], 500) as $lote) {
                    $contar('asiento_lineas', $db->table('asiento_lineas')->whereIn('asiento_id', $lote)->delete());
                }
                $contar('asientos', self::borrarEncadenados($db, 'asientos', 'revierte_id', $plan['asientos']));
                foreach ($plan['clientes'] as $tabla) {
                    $contar($tabla, $db->table($tabla)->delete());
                }
                $contar('numeradores', $db->table('numeradores')->whereIn('clave', $plan['numeradores'])->delete());
                if ($plan['datos_demo'] !== [] && self::hay($db, 'datos_demo')) {
                    $contar('datos_demo', $db->table('datos_demo')->whereIn('tipo', $plan['datos_demo'])->delete());
                }

                return ['borrados' => $borrados, 'stock' => $stock];
            });
        } finally {
            $candado->release();
        }

        $resultado = ['base' => $entorno['base'], 'conjuntos' => $conjuntos] + $resultado;
        // La auditoría vive siempre en la base real (Auditoria::getConnectionName), también cuando se resetea la demo.
        Auditoria::registrar('datos.reseteo', $actor, null, [
            'entorno' => $entorno['tipo'], 'base' => $entorno['base'], 'app_env' => $entorno['app_env'],
            'conjuntos' => $conjuntos, 'borrados' => $resultado['borrados'], 'stock_corregido' => $resultado['stock'],
        ], null, $actor);

        return $resultado;
    }

    // ------------------------------------------------------------------ plan

    /**
     * Qué se borra, sin borrar nada: tablas completas (en orden) e ids de las tablas
     * compartidas (caja, cuenta corriente, stock y asientos) que pertenecen a los conjuntos.
     *
     * @param  list<string>  $conjuntos  ya normalizados
     * @return array{simulacion: list<array{0: string, 1: string}>, tablas: list<string>, clientes: list<string>, caja_movimientos: list<int>, cliente_movimientos: list<int>, inventario_movimientos: list<int>, asientos: list<int>, numeradores: list<string>, datos_demo: list<string>}
     */
    private static function plan(Connection $db, array $conjuntos): array
    {
        $ventas = in_array('ventas', $conjuntos, true);
        $ordenes = in_array('ordenes', $conjuntos, true);
        $clientes = in_array('clientes', $conjuntos, true);

        $tablas = [];
        $simulacion = [];
        $movimientos = [];   // cliente_movimientos
        $caja = $db->table('caja_movimientos')->whereRaw('1 = 0');
        $inventario = [];
        $prefijos = [];
        $numeradores = [];
        $datosDemo = [];

        if ($ventas) {
            // Pedidos (seña y venta al entregar): antes que las ventas, porque apuntan a ellas.
            $tablas = array_merge($tablas, ['pedido_items', 'pedidos'], self::TABLAS_VENTAS, ['ventas']);
            $movimientos = array_merge($movimientos,
                $db->table('cliente_movimientos')->whereIn('origen_type', ['venta', 'pedido'])->pluck('id')->all(),
                $db->table('ventas')->whereNotNull('cargo_movimiento_id')->pluck('cargo_movimiento_id')->all(),
                $db->table('venta_pagos')->whereNotNull('movimiento_id')->pluck('movimiento_id')->all(),
                $db->table('venta_devoluciones')->whereNotNull('movimiento_id')->pluck('movimiento_id')->all(),
            );
            $caja->orWhereIn('origen_type', ['venta', 'pedido'])->orWhere('referencia_type', 'venta_pago');
            $inventario = array_merge($inventario, ['venta', 'venta_devolucion']);
            $prefijos = array_merge($prefijos, self::ASIENTOS['ventas']);
            array_push($numeradores, Numerador::VENTA, Numerador::PEDIDO);
            $datosDemo[] = 'venta';
            if (self::hay($db, 'simulacion_reclamos')) {
                $simulacion[] = ['simulacion_reclamos', 'venta_id'];
            }
        }
        if ($ordenes) {
            // P01 v3: mensajes al cliente (sin cascada: protegen lo informado), solo si la base los tiene.
            $tablas = array_merge($tablas, self::hay($db, 'orden_mensajes_cliente') ? ['orden_mensajes_cliente'] : [],
                self::hay($db, 'orden_pausas') ? ['orden_pausas'] : [],
                self::hay($db, 'orden_reingresos') ? ['orden_reingresos'] : [], // reingresos por garantía (antes que las entregas)
                self::hay($db, 'orden_estrellas') ? ['orden_estrellas'] : [], // estrellas del taller
                self::TABLAS_ORDENES, array_keys(self::ENCADENADAS_ORDENES), ['ordenes_reparacion']);
            $movimientos = array_merge($movimientos,
                $db->table('cliente_movimientos')->where('origen_type', 'orden')->pluck('id')->all(),
                $db->table('orden_pagos')->whereNotNull('cliente_movimiento_id')->pluck('cliente_movimiento_id')->all(),
                self::columnaSiExiste($db, 'orden_pagos', 'recargo_movimiento_id'),
                self::columnaSiExiste($db, 'orden_cotizaciones', 'cargo_movimiento_id'),
            );
            $caja->orWhere('origen_type', 'orden');
            array_push($inventario, 'orden_repuesto', 'prestamo_equipo');
            $prefijos = array_merge($prefijos, self::ASIENTOS['ordenes']);
            array_push($numeradores, Numerador::ORDEN_MINORISTA, Numerador::ORDEN_MAYORISTA);
            $datosDemo[] = 'orden';
            foreach (['simulacion_asignaciones', 'simulacion_reclamos'] as $t) {
                if (self::hay($db, $t)) {
                    $simulacion[] = [$t, 'orden_id'];
                }
            }
        }
        if ($clientes) {
            // Toda la cuenta corriente (también cargos, pagos y ajustes manuales).
            $movimientos = $db->table('cliente_movimientos')->pluck('id')->all();
            $caja->orWhereIn('origen_type', ['cliente', 'cliente_movimiento'])->orWhereIn('referencia_type', ['cliente', 'cliente_movimiento']);
            $datosDemo[] = 'cliente';
        }

        $tablas = array_values(array_filter(array_unique($tablas), fn ($t) => self::hay($db, $t)));
        $movimientos = self::cerrar($db, 'cliente_movimientos', 'movimiento_revertido_id', $movimientos);
        $idsCaja = array_merge($caja->pluck('id')->all(), self::idsPorColumna($db, 'caja_movimientos', 'cliente_movimiento_id', $movimientos));
        $idsCaja = self::cerrar($db, 'caja_movimientos', 'revierte_id', $idsCaja);

        $idsInventario = $inventario === [] ? [] : $db->table('inventario_movimientos')->whereIn('origen_type', $inventario)->pluck('id')->all();

        $asientos = [];
        if (self::hay($db, 'asientos')) {
            $claves = array_merge(
                array_map(fn ($id) => "caja:{$id}", $idsCaja),
                $clientes ? array_map(fn ($id) => "cc_manual:{$id}", $movimientos) : [],
            );
            $q = $db->table('asientos')->where(function ($q) use ($prefijos) {
                $q->whereRaw('1 = 0');
                foreach ($prefijos as $p) {
                    $q->orWhere('origen_clave', 'like', $p.'%');
                }
            });
            $asientos = $q->pluck('id')->all();
            foreach (array_chunk($claves, 500) as $lote) {
                $asientos = array_merge($asientos, $db->table('asientos')->whereIn('origen_clave', $lote)->pluck('id')->all());
            }
            $asientos = self::cerrar($db, 'asientos', 'revierte_id', $asientos);
        }

        return [
            'simulacion' => $simulacion,
            'tablas' => $tablas,
            'clientes' => $clientes ? array_values(array_filter([...self::TABLAS_CLIENTES, 'clientes'], fn ($t) => self::hay($db, $t))) : [],
            'caja_movimientos' => $idsCaja,
            'cliente_movimientos' => $movimientos,
            'inventario_movimientos' => array_map('intval', $idsInventario),
            'asientos' => $asientos,
            'numeradores' => $numeradores,
            'datos_demo' => $datosDemo,
        ];
    }

    // ------------------------------------------------------------------ ayudas

    private static function hay(Connection $db, string $tabla): bool
    {
        return $db->getSchemaBuilder()->hasTable($tabla);
    }

    /** @return list<int> */
    private static function columnaSiExiste(Connection $db, string $tabla, string $columna): array
    {
        return $db->getSchemaBuilder()->hasColumn($tabla, $columna)
            ? $db->table($tabla)->whereNotNull($columna)->pluck($columna)->all()
            : [];
    }

    /**
     * @param  list<int|string>  $valores
     * @return list<int>
     */
    private static function idsPorColumna(Connection $db, string $tabla, string $columna, array $valores): array
    {
        $ids = [];
        foreach (array_chunk(array_values(array_unique($valores)), 500) as $lote) {
            $ids = array_merge($ids, $db->table($tabla)->whereIn($columna, $lote)->pluck('id')->all());
        }

        return $ids;
    }

    /**
     * Agrega al conjunto las filas que lo referencian por $columna (reversiones de
     * reversiones…), para que ninguna fila que queda apunte a una borrada.
     *
     * @param  list<int|string>  $ids
     * @return list<int>
     */
    private static function cerrar(Connection $db, string $tabla, string $columna, array $ids): array
    {
        $todos = array_fill_keys(array_map('intval', $ids), true);
        $nuevos = array_keys($todos);
        while ($nuevos !== []) {
            $siguientes = [];
            foreach (self::idsPorColumna($db, $tabla, $columna, $nuevos) as $id) {
                if (! isset($todos[(int) $id])) {
                    $todos[(int) $id] = true;
                    $siguientes[] = (int) $id;
                }
            }
            $nuevos = $siguientes;
        }

        return array_keys($todos);
    }

    /**
     * Borra filas de una tabla con autorreferencia por capas: primero las que ninguna otra
     * fila del conjunto referencia (las reversiones), después las originales.
     *
     * @param  list<int|string>  $ids
     */
    private static function borrarEncadenados(Connection $db, string $tabla, string $columna, array $ids): int
    {
        $pendientes = array_values(array_unique(array_map('intval', $ids)));
        $total = 0;
        while ($pendientes !== []) {
            $referenciados = [];
            foreach (array_chunk($pendientes, 500) as $lote) {
                foreach ($db->table($tabla)->whereIn('id', $lote)->whereNotNull($columna)->pluck($columna) as $r) {
                    $referenciados[(int) $r] = true;
                }
            }
            $hojas = array_values(array_filter($pendientes, fn ($id) => ! isset($referenciados[$id])));
            if ($hojas === []) {
                throw new RuntimeException("No se pudo ordenar el borrado de {$tabla} (referencia circular).");
            }
            foreach (array_chunk($hojas, 500) as $lote) {
                $total += $db->table($tabla)->whereIn('id', $lote)->delete();
            }
            $pendientes = array_values(array_diff($pendientes, $hojas));
        }

        return $total;
    }

    /**
     * Ejecuta $borrar con los triggers de inmutabilidad de $tabla suspendidos, y los vuelve a
     * poner antes de seguir. Debe llamarse dentro de la transacción del reseteo:
     * - PostgreSQL: ALTER TABLE … DISABLE/ENABLE TRIGGER es transaccional y toma un candado
     *   exclusivo de la tabla (nadie más escribe sin protección mientras tanto); si algo
     *   falla, el rollback deja los triggers como estaban. Requiere ser dueño de la tabla.
     * - SQLite (tests): se borran y se recrean con su misma definición.
     * Si no hay nada que borrar, no toca los triggers.
     *
     * @param  callable(): int  $borrar
     */
    private static function sinInmutabilidad(Connection $db, string $tabla, callable $borrar): int
    {
        $driver = $db->getDriverName();
        if ($driver === 'pgsql') {
            $triggers = array_map(fn ($r) => $r->tgname, $db->select('SELECT tgname FROM pg_trigger WHERE tgrelid = ?::regclass AND NOT tgisinternal', [$tabla]));
            foreach ($triggers as $t) {
                $db->statement("ALTER TABLE \"{$tabla}\" DISABLE TRIGGER \"{$t}\"");
            }
            $n = $borrar();
            foreach ($triggers as $t) {
                $db->statement("ALTER TABLE \"{$tabla}\" ENABLE TRIGGER \"{$t}\"");
            }

            return $n;
        }
        if ($driver === 'sqlite') {
            $triggers = $db->select("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ?", [$tabla]);
            foreach ($triggers as $t) {
                $db->statement("DROP TRIGGER \"{$t->name}\"");
            }
            $n = $borrar();
            foreach ($triggers as $t) {
                $db->statement($t->sql);
            }

            return $n;
        }

        throw new RuntimeException("El reseteo no está soportado con el motor de base {$driver}.");
    }

    /** @param  list<int>  $asientos */
    private static function verificarPeriodos(Connection $db, array $asientos): void
    {
        if ($asientos === [] || ! self::hay($db, 'periodos_contables')) {
            return;
        }
        $cerrados = $db->table('periodos_contables')->where('estado', 'cerrado')->pluck('periodo')->all();
        if ($cerrados === []) {
            return;
        }
        $afectados = [];
        foreach (array_chunk($asientos, 500) as $lote) {
            $afectados = array_merge($afectados, $db->table('asientos')->whereIn('id', $lote)->whereIn('periodo', $cerrados)->distinct()->pluck('periodo')->all());
        }
        if ($afectados !== []) {
            sort($afectados);
            throw new RuntimeException('Hay asientos de estos datos en períodos contables cerrados ('.implode(', ', array_unique($afectados)).'). Reabrí esos períodos en Contabilidad antes de resetear. No se borró nada.');
        }
    }

    /**
     * El stock vuelve a sumar lo que estos movimientos descontaron (y a restar lo que
     * devolvieron). Se actualiza directo, sin el observador que registra cambios manuales.
     *
     * @param  list<int>  $ids  inventario_movimientos a borrar
     * @return int productos corregidos
     */
    private static function devolverStock(Connection $db, array $ids): int
    {
        $netos = [];
        foreach (array_chunk($ids, 500) as $lote) {
            foreach ($db->table('inventario_movimientos')->whereIn('id', $lote)->get(['inventariable_type', 'inventariable_id', 'cantidad']) as $m) {
                $netos[$m->inventariable_type][(int) $m->inventariable_id] = ($netos[$m->inventariable_type][(int) $m->inventariable_id] ?? 0) + (int) $m->cantidad;
            }
        }
        $tablas = ['articulo' => 'articulos_inventario', 'equipo' => 'equipos_venta'];
        $corregidos = 0;
        foreach ($netos as $tipo => $items) {
            $tabla = $tablas[$tipo] ?? null;
            if ($tabla === null) {
                throw new RuntimeException("Movimiento de stock de un tipo desconocido ({$tipo}). No se borró nada.");
            }
            foreach ($items as $id => $neto) {
                if ($neto === 0) {
                    continue;
                }
                $fila = $db->table($tabla)->where('id', $id)->lockForUpdate()->first(['id', 'stock']);
                if ($fila === null || $fila->stock === null) {
                    continue; // producto borrado o con stock sin cargar: no hay cantidad que corregir
                }
                $nuevo = (int) $fila->stock - $neto;
                if ($nuevo < 0) {
                    throw new RuntimeException("El stock del producto {$tipo} #{$id} quedaría negativo ({$nuevo}). Revisalo antes de resetear. No se borró nada.");
                }
                $db->table($tabla)->where('id', $id)->update(['stock' => $nuevo, 'updated_at' => now()]);
                $corregidos++;
                // Stock por proveedor: los renglones vuelven a sumar el total nuevo.
                if ($tipo === 'articulo') {
                    self::devolverRenglones($db, $ids, $id);
                }
            }
        }

        return $corregidos;
    }

    /**
     * Deshace en stock_proveedor el reparto de los movimientos que se borran y deja la suma igual al total.
     *
     * @param  list<int>  $ids
     */
    private static function devolverRenglones(Connection $db, array $ids, int $articuloId): void
    {
        if (! StockProveedores::migrada($db->getName())) {
            return;
        }
        $movimientos = $db->table('inventario_movimientos')->where('inventariable_type', 'articulo')->where('inventariable_id', $articuloId)->pluck('id')
            ->intersect($ids)->all();
        foreach (array_chunk($movimientos, 500) as $lote) {
            foreach ($db->table('inventario_movimiento_proveedores')->whereIn('movimiento_id', $lote)->get(['proveedor_id', 'cantidad']) as $r) {
                $db->table('stock_proveedor')->where('articulo_inventario_id', $articuloId)
                    ->when($r->proveedor_id === null, fn ($q) => $q->whereNull('proveedor_id'), fn ($q) => $q->where('proveedor_id', $r->proveedor_id))
                    ->update(['cantidad' => $db->raw('CASE WHEN cantidad - ('.(int) $r->cantidad.') < 0 THEN 0 ELSE cantidad - ('.(int) $r->cantidad.') END')]);
            }
        }
        Stock::cuadrar($articuloId);
    }
}
