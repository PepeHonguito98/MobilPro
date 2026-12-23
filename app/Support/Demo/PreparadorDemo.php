<?php

namespace App\Support\Demo;

use App\Support\Simulacion\Personal\UsuariosVirtuales;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Arma la base de demostración (conexión "demo"):
 *
 * 1. La crea si no existe (PostgreSQL) y le aplica las migraciones.
 * 2. Copia de la base real SOLO datos de referencia: catálogo de dispositivos, marcas,
 *    inventario (con su stock y sus fotos: la demo consume esta copia), compatibilidades,
 *    equipos comerciales, proveedores, tipos de trabajo y configuración de Finanzas (cuentas
 *    sin sus datos bancarios, divisas, socios). Nunca clientes, órdenes, ventas, personal ni
 *    movimientos reales.
 * 3. Copia los usuarios (id, nombre y correo) para que las referencias user_id
 *    funcionen, con una contraseña aleatoria imposible de usar: el login siempre se
 *    valida contra la base real.
 * 4. Crea los actores del simulador (Técnico 1, Vendedor 1…) con ids desde 1.000.001,
 *    lejos de los ids de usuarios reales. No son cuentas: no pueden iniciar sesión.
 *
 * La base real solo se lee.
 */
final class PreparadorDemo
{
    /**
     * Recargos de los medios de pago de la demo, guardados antes de vaciarla (ReinicioDemo)
     * para que el reinicio conserve la configuración propia de la demo.
     *
     * @var array<string, string>
     */
    public static array $recargosDemo = [];

    /** Tablas de referencia, en orden de dependencias. */
    public const TABLAS_REFERENCIA = [
        'catalogo_importaciones',
        'marcas',
        'dispositivos',
        'dispositivo_codigos',
        'compatibilidad_lotes',
        'proveedores',
        // Ficha del proveedor: sus contactos (2027_01_09).
        'proveedor_contactos',
        'proveedor_gastos',
        'articulos_inventario',
        'articulo_fotos',
        'articulo_dispositivo',
        'articulo_proveedor',
        // Stock por proveedor: va con el stock de los artículos (la suma de sus renglones es el stock copiado).
        'stock_proveedor',
        'equipos_venta',
        // Etapa 21: configuración que siembran las migraciones de las etapas 17-19. Se copia
        // de la real (así la demo usa los mismos medios de pago y plan de cuentas) y, sobre
        // todo, el reinicio de la simulación la recompone después de vaciar la demo.
        'medios_pago',
        'cuentas_contables',
        'gasto_categorias',
        // Las cuentas financieras van siempre con las contables: sin ellas, el primer cobro crearía
        // otra vez las cuentas del sistema (CuentaDesconocida), cuya clave contable es única.
        'entidades_financieras',
        'cuentas_financieras',
        'medio_cuenta',
        // Cuenta preferida por categoría para cobrar: configuración como medio_cuenta.
        'categoria_cuenta',
        'divisas',
        'divisa_cotizaciones',
        'alicuotas',
        'socios',
        'tipos_equipo',
        'fallas',
    ];

    /** Datos bancarios verdaderos: quedan solo en la base real. */
    private const DATOS_BANCARIOS = ['identificador' => null, 'alias' => null, 'cbu' => null, 'titular' => null];

    public const ID_ACTORES = 1_000_000;

    /** Actores del simulador: id => [nombre, rol]. */
    public const ACTORES = [
        1_000_001 => ['Administración', 'administrador'],
        1_000_002 => ['Técnico 1', 'tecnico'],
        1_000_003 => ['Técnico 2', 'tecnico'],
        1_000_004 => ['Vendedor 1', 'vendedor'],
        1_000_005 => ['Recepción', 'recepcion'],
    ];

    /** @param  callable(string): void|null  $informar */
    public static function preparar(bool $reiniciar = false, ?callable $informar = null): void
    {
        $informar ??= fn () => null;
        $real = ModoDemo::conexionReal();
        $demo = ModoDemo::CONEXION;
        if ($real === $demo) {
            throw new RuntimeException('La conexión real y la demo no pueden ser la misma.');
        }
        $driver = config("database.connections.{$demo}.driver");

        if ($driver === 'pgsql') {
            self::crearBaseSiFalta($reiniciar, $informar);
        } elseif ($reiniciar) {
            Artisan::call('migrate:fresh', ['--database' => $demo, '--force' => true]);
        }

        $informar('Aplicando migraciones en la base demo…');
        Artisan::call('migrate', ['--database' => $demo, '--force' => true]);

        $db = DB::connection($demo);
        if ($db->table('datos_demo')->where('tipo', 'preparacion')->exists()) {
            $informar('La base demo ya estaba preparada: se sincronizan usuarios y tipos de trabajo.');
            self::sincronizar();

            return;
        }

        $db->transaction(function () use ($db, $real, $informar) {
            self::copiarUsuarios();
            // Lo que insertaron las migraciones (proveedores iniciales, tipos de trabajo) se
            // reemplaza por la copia de la base real. La demo todavía no tiene operaciones.
            foreach (array_reverse([...self::TABLAS_REFERENCIA, 'tipos_trabajo']) as $tabla) {
                $db->table($tabla)->delete();
            }
            foreach (self::TABLAS_REFERENCIA as $tabla) {
                $n = self::copiarTabla($real, $tabla);
                $informar("  {$tabla}: {$n} filas copiadas");
            }
            // Tipos de trabajo: los de la base real (con sus cambios).
            $n = self::copiarTabla($real, 'tipos_trabajo');
            $informar("  tipos_trabajo: {$n} filas copiadas");

            $db->table('datos_demo')->insert([
                'tipo' => 'preparacion', 'ref' => 'base', 'registro_id' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        self::ajustarSecuencias();
        $informar('Base demo preparada.');
    }

    /**
     * Pone al día los usuarios y los tipos de trabajo de la demo con los reales (se
     * llama al activar la simulación). Solo inserta o actualiza: nunca borra.
     */
    public static function sincronizar(): void
    {
        $db = DB::connection(ModoDemo::CONEXION);
        $db->transaction(function () use ($db) {
            self::copiarUsuarios();
            foreach (DB::connection(ModoDemo::conexionReal())->table('tipos_trabajo')->get() as $t) {
                $db->table('tipos_trabajo')->updateOrInsert(['id' => $t->id], (array) $t);
            }
        });
        self::ajustarSecuencias();
    }

    private static function crearBaseSiFalta(bool $reiniciar, callable $informar): void
    {
        $nombre = (string) config('database.connections.'.ModoDemo::CONEXION.'.database');
        if (! preg_match('/^[a-z][a-z0-9_]{2,62}$/', $nombre)) {
            throw new RuntimeException('Nombre de base demo no válido.');
        }
        if ($nombre === config('database.connections.'.ModoDemo::conexionReal().'.database')) {
            throw new RuntimeException('La base demo no puede ser la base real.');
        }
        $admin = DB::connection(ModoDemo::conexionReal());
        $existe = $admin->selectOne('SELECT 1 AS ok FROM pg_database WHERE datname = ?', [$nombre]) !== null;

        if ($existe && $reiniciar) {
            $informar("Borrando la base demo {$nombre}…");
            DB::purge(ModoDemo::CONEXION);
            $admin->statement("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$nombre}' AND pid <> pg_backend_pid()");
            $admin->statement("DROP DATABASE \"{$nombre}\"");
            $existe = false;
        }
        if (! $existe) {
            $informar("Creando la base demo {$nombre}…");
            $admin->statement("CREATE DATABASE \"{$nombre}\"");
            DB::purge(ModoDemo::CONEXION);
        }
    }

    /** Borra la base demo entera (PostgreSQL). La base real no se toca. */
    public static function eliminar(): void
    {
        $nombre = (string) config('database.connections.'.ModoDemo::CONEXION.'.database');
        if (! preg_match('/^[a-z][a-z0-9_]{2,62}$/', $nombre) || $nombre === config('database.connections.'.ModoDemo::conexionReal().'.database')) {
            throw new RuntimeException('Nombre de base demo no válido.');
        }
        DB::purge(ModoDemo::CONEXION);
        $admin = DB::connection(ModoDemo::conexionReal());
        $admin->statement("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$nombre}' AND pid <> pg_backend_pid()");
        $admin->statement("DROP DATABASE IF EXISTS \"{$nombre}\"");
    }

    private static function copiarUsuarios(): void
    {
        $db = DB::connection(ModoDemo::CONEXION);
        $ahora = now();
        foreach (DB::connection(ModoDemo::conexionReal())->table('users')->where('id', '<', self::ID_ACTORES)->get(['id', 'name', 'email']) as $u) {
            $existe = $db->table('users')->where('id', $u->id)->exists();
            $datos = ['name' => $u->name, 'email' => $u->email, 'updated_at' => $ahora];
            if ($existe) {
                $db->table('users')->where('id', $u->id)->update($datos);
            } else {
                $db->table('users')->insert($datos + ['id' => $u->id, 'password' => Hash::make(Str::random(64)), 'created_at' => $ahora]);
            }
        }
        foreach (self::ACTORES as $id => [$nombre, $rol]) {
            if (! $db->table('users')->where('id', $id)->exists()) {
                $db->table('users')->insert([
                    'id' => $id, 'name' => $nombre, 'email' => "actor{$id}@simulacion.invalid",
                    'password' => Hash::make(Str::random(64)), 'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
            }
        }
        // S6: los actores compartidos tienen su rol de MobilPro en la demo (sus permisos se controlan como los de cualquier usuario).
        UsuariosVirtuales::rolesActores();
    }

    private static function copiarTabla(string $real, string $tabla): int
    {
        $origen = DB::connection($real)->table($tabla);
        $destino = DB::connection(ModoDemo::CONEXION)->table($tabla);
        $conId = DB::connection($real)->getSchemaBuilder()->hasColumn($tabla, 'id');
        $total = 0;
        // Aislamiento: la demo no toma los recargos de la base real; conserva los suyos
        // (si los tenía antes de reiniciar) o arranca sin recargo.
        $recargoDemo = $tabla === 'medios_pago' && DB::connection(ModoDemo::CONEXION)->getSchemaBuilder()->hasColumn('medios_pago', 'recargo_porcentaje');
        $copiar = function ($filas) use ($destino, &$total, $recargoDemo, $tabla) {
            $lote = $filas->map(function ($f) use ($recargoDemo, $tabla) {
                $f = (array) $f;
                if ($tabla === 'cuentas_financieras') {
                    $f = array_merge($f, array_intersect_key(self::DATOS_BANCARIOS, $f));
                }
                if ($tabla === 'articulo_fotos') {
                    $f['ruta'] = self::copiarFoto($f['ruta']);
                }
                if ($recargoDemo) {
                    $f['recargo_porcentaje'] = self::$recargosDemo[$f['clave']] ?? '0.00';
                }

                return $f;
            })->reject(fn (array $f) => $tabla === 'articulo_fotos' && $f['ruta'] === null)->values()->all();
            if ($lote !== []) {
                $destino->insert($lote);
                $total += count($lote);
            }
        };
        if ($conId) {
            $origen->orderBy('id')->chunk(500, $copiar);
        } else {
            $copiar($origen->get());
        }

        return $total;
    }

    /** La demo usa su propia copia del archivo: quitar una foto en la demo no borra la real. Null si el archivo no está. */
    private static function copiarFoto(string $ruta): ?string
    {
        $disco = Storage::disk('local');

        return $disco->exists($ruta) && $disco->copy($ruta, "demo/{$ruta}") ? "demo/{$ruta}" : null;
    }

    /** Después de insertar con ids explícitos, las secuencias de PostgreSQL siguen desde el mayor id. */
    private static function ajustarSecuencias(): void
    {
        $db = DB::connection(ModoDemo::CONEXION);
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }
        foreach ([...self::TABLAS_REFERENCIA, 'tipos_trabajo'] as $tabla) {
            if (! $db->getSchemaBuilder()->hasColumn($tabla, 'id')) {
                continue;
            }
            $db->statement("SELECT setval(pg_get_serial_sequence('{$tabla}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$tabla}), 0), 1))");
        }
        // Usuarios: la secuencia sigue desde el mayor id REAL, no desde los actores.
        $db->statement("SELECT setval(pg_get_serial_sequence('users', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM users WHERE id < ".self::ID_ACTORES.'), 0), 1))');
    }
}
