<?php

namespace App\Support\Notificaciones;

use App\Models\AvisoIngreso;
use App\Models\Notificacion;
use App\Models\OrdenCompra;
use App\Models\OrdenCotizacion;
use App\Models\OrdenEstadoHistorial;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Chat\ChatInterno;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\PreparadorDemo;
use App\Support\Esquema\OrdenesCompra as OrdenesCompraEsquema;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Simulacion\Motor\AislamientoViolado;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginador;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Notificaciones internas (tarea 23): avisos de los cambios de estado de una orden y de la
 * respuesta del cliente al presupuesto. Cuáles se
 * generan y qué roles los reciben se configura en Administración (ver TiposNotificacion).
 *
 * - Lo llaman FlujoOrden, RegistroOrden, Reingresos y Cotizaciones, dentro de la transacción del cambio de estado: si el cambio se
 *   revierte, el aviso también. Va en un punto de guardado propio: si el aviso falla, se
 *   informa en el log y la orden sigue su curso.
 * - Un aviso por persona y por cambio de estado (restricción única de la tabla).
 * - Usa la conexión por defecto: en modo simulación los avisos quedan en la base demo.
 *
 * Necesita la tabla notificaciones (migración 2026_12_21_100000); sin ella no hace nada.
 */
final class Notificaciones
{
    private const PROGRAMADOR = TiposNotificacion::PROGRAMADOR;

    /** Un aviso más viejo que esto ya no suena (por ejemplo, al volver a un equipo que estaba suspendido). */
    private const MINUTOS_SONIDO = 10;

    private const POR_PAGINA = 20;

    /** @var array<string, true> bases con la tabla creada */
    private static array $migradas = [];

    public static function migrada(): bool
    {
        $clave = DB::getDefaultConnection().'|'.DB::connection()->getDatabaseName();
        if (! isset(self::$migradas[$clave]) && DB::getSchemaBuilder()->hasTable('notificaciones')) {
            self::$migradas[$clave] = true;
        }

        return isset(self::$migradas[$clave]);
    }

    public static function olvidar(): void
    {
        self::$migradas = [];
    }

    // ------------------------------------------------------------------ generación

    /** Cambio de estado de una orden (dentro de su transacción). Un fallo del aviso no lo interrumpe. */
    public static function alCambiarEstado(OrdenReparacion $orden, ?string $anterior, OrdenEstadoHistorial $cambio, User $autor): void
    {
        $tipo = TiposNotificacion::deEstado($cambio->estado_nuevo);
        $caduca = $anterior !== $cambio->estado_nuevo ? TiposNotificacion::queCaduca($anterior) : null;
        self::sinInterrumpir(function () use ($orden, $cambio, $autor, $tipo, $caduca) {
            if ($caduca !== null) {
                self::descartar($orden, $caduca);
            }
            if ($tipo !== null) {
                self::avisar($tipo, $orden, $cambio, $autor);
            }
        });
    }

    /** Orden recién recibida (dentro de la transacción del alta). */
    public static function alRecibir(OrdenReparacion $orden, OrdenEstadoHistorial $cambio, User $autor): void
    {
        self::sinInterrumpir(fn () => self::avisar(TiposNotificacion::ORDEN_NUEVA, $orden, $cambio, $autor));
    }

    /** Equipo que vuelve por garantía (dentro de la transacción del reingreso). */
    public static function alReingresar(OrdenReparacion $orden, OrdenEstadoHistorial $cambio, User $autor): void
    {
        self::sinInterrumpir(fn () => self::avisar(TiposNotificacion::REINGRESO, $orden, $cambio, $autor));
    }

    /**
     * El cliente aceptó o rechazó el presupuesto (dentro de la transacción de la respuesta): notificación y mensaje en
     * el Chat Global, que lo lee todo el equipo y por eso no lleva el importe. La respuesta nueva reemplaza a la anterior
     * de esa orden. No siempre cambia el estado: se guarda contra el último cambio que tenga la orden.
     */
    public static function alResponderPresupuesto(OrdenReparacion $orden, bool $aprobada, string $medio, User $autor): void
    {
        $tipo = $aprobada ? TiposNotificacion::PRESUPUESTO_APROBADO : TiposNotificacion::PRESUPUESTO_RECHAZADO;
        self::sinInterrumpir(function () use ($orden, $tipo, $autor) {
            $cambio = $orden->historial()->reorder()->latest('id')->first();
            if ($cambio === null) {
                return;
            }
            foreach (TiposNotificacion::RESPUESTAS as $anterior) {
                self::descartar($orden, $anterior);
            }
            // Mismo tipo y mismo cambio de estado: la restricción única no dejaría entrar el aviso nuevo.
            Notificacion::query()->where('orden_id', $orden->id)->where('historial_id', $cambio->id)->where('tipo', $tipo)->delete();
            self::avisar($tipo, $orden, $cambio, $autor);
        });
        if (RegistroActividad::silenciado()) {
            return;
        }
        self::protegido(fn () => ChatInterno::avisoAutomatico($autor, "{$orden->numero} · {$orden->nombreEquipoActual()}: el cliente "
            .($aprobada ? 'APROBÓ' : 'RECHAZÓ').' el presupuesto ('.(OrdenCotizacion::MEDIOS_AUTORIZACION[$medio] ?? $medio).').'));
    }

    /**
     * Alguien tomó la lista de compras: se avisa a todo el personal activo quién salió a comprar (sin importes: lo ven
     * también técnicos y asistentes). El autor no se avisa a sí mismo, salvo el programador.
     */
    public static function alTomarCompra(OrdenCompra $ordenCompra, User $autor): void
    {
        self::sinInterrumpir(function () use ($ordenCompra, $autor) {
            if (! OrdenesCompraEsquema::notificacionesCompras() || RegistroActividad::silenciado()) {
                return;
            }
            $config = TiposNotificacion::configuracion()[TiposNotificacion::COMPRA_TOMADA];
            if (! $config['activa']) {
                return;
            }
            $datos = json_encode([
                'numero' => $ordenCompra->numero,
                'tiene' => $ordenCompra->tomadaPor?->name,
                'medio' => $ordenCompra->getAttribute('medio'),
                'renglones' => $ordenCompra->items()->count(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $ids = User::on(config('database.real'))->where('id', '<=', PreparadorDemo::ID_ACTORES)->where('activo', true)->get()
                ->filter(fn (User $u) => Permisos::rol($u) === self::PROGRAMADOR
                    || ($u->id !== $autor->id && in_array(Permisos::rol($u), $config['roles'], true)))
                ->pluck('id');
            $filas = DB::table('users')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => [
                'user_id' => (int) $id, 'tipo' => TiposNotificacion::COMPRA_TOMADA, 'orden_compra_id' => $ordenCompra->id,
                'datos' => $datos, 'created_at' => now(),
            ])->all();
            if ($filas !== []) {
                DB::table('notificaciones')->insert($filas);
            }
        });
    }

    /**
     * K1: entró lo que un cliente esperaba. Se avisa a quienes ven clientes (vendedores, socios…), para que le escriban.
     * El aviso lleva al Inicio («Clientes para avisar»).
     */
    public static function alLlegarIngreso(AvisoIngreso $aviso): void
    {
        self::sinInterrumpir(function () use ($aviso) {
            if (! OrdenesCompraEsquema::notificacionesCompras() || RegistroActividad::silenciado()) {
                return;
            }
            $config = TiposNotificacion::configuracion()[TiposNotificacion::INGRESO_ESPERADO];
            if (! $config['activa']) {
                return;
            }
            $datos = json_encode([
                'numero' => $aviso->cliente?->nombreCompleto(),
                'aviso_ingreso_id' => $aviso->id,
                'detalle' => $aviso->llego_detalle,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $ids = User::on(config('database.real'))->where('id', '<=', PreparadorDemo::ID_ACTORES)->where('activo', true)->get()
                ->filter(fn (User $u) => Permisos::rol($u) === self::PROGRAMADOR
                    || (Permisos::tiene($u, 'clientes.ver') && in_array(Permisos::rol($u), $config['roles'], true)))
                ->pluck('id');
            $filas = DB::table('users')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => [
                'user_id' => (int) $id, 'tipo' => TiposNotificacion::INGRESO_ESPERADO, 'datos' => $datos, 'created_at' => now(),
            ])->all();
            if ($filas !== []) {
                DB::table('notificaciones')->insert($filas);
            }
        });
    }

    /** @param  callable(): void  $accion */
    private static function sinInterrumpir(callable $accion): void
    {
        self::protegido(function () use ($accion) {
            if (self::migrada()) {
                $accion();
            }
        });
    }

    /** @param  callable(): void  $accion */
    private static function protegido(callable $accion): void
    {
        $nivel = DB::transactionLevel();
        try {
            DB::transaction(function () use ($accion) {
                $accion();
            });
        } catch (DeadlockException|AislamientoViolado $e) {
            throw $e; // conflicto de bloqueos (no es seguro seguir) o control del simulador
        } catch (Throwable $e) {
            // Si no se pudo volver al punto de guardado (por ejemplo, se cortó la conexión), la
            // transacción de la orden ya no existe: callarlo mostraría como guardado algo perdido.
            if (DB::transactionLevel() !== $nivel || self::esInterbloqueo($e)) {
                throw $e;
            }
            report($e);
        }
    }

    /**
     * Interbloqueo o conflicto de serialización por código SQLSTATE: Laravel los reconoce por el
     * texto en inglés, y con PostgreSQL en español no llega a lanzar DeadlockException.
     */
    private static function esInterbloqueo(Throwable $e): bool
    {
        return in_array((string) $e->getCode(), ['40P01', '40001'], true);
    }

    private static function avisar(string $tipo, OrdenReparacion $orden, OrdenEstadoHistorial $cambio, User $autor): void
    {
        if (RegistroActividad::silenciado()) {
            return;
        }
        $config = TiposNotificacion::configuracion()[$tipo];
        if (! $config['activa']) {
            return;
        }
        // El técnico recibe los avisos de sus órdenes; una orden nueva sin técnico, la puede tomar cualquiera.
        $soloSuyas = $tipo !== TiposNotificacion::ORDEN_NUEVA || $orden->tecnico_id !== null;
        $datos = json_encode([
            'numero' => $orden->numero,
            'cliente' => $orden->cliente?->nombreCompleto(),
            'equipo' => $orden->nombreEquipoActual(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $filas = self::destinatarios($orden, $autor, $config['roles'], $soloSuyas)->map(fn (int $id) => [
            'user_id' => $id,
            'tipo' => $tipo,
            'orden_id' => $orden->id,
            'historial_id' => $cambio->id,
            'datos' => $datos,
            'created_at' => now(),
        ])->all();

        if ($filas !== []) {
            DB::table('notificaciones')->insertOrIgnore($filas);
        }
    }

    /** La orden salió del estado que se avisaba: los avisos sin leer ya no sirven. */
    private static function descartar(OrdenReparacion $orden, string $tipo): void
    {
        Notificacion::query()->where('orden_id', $orden->id)->where('tipo', $tipo)
            ->whereNull('leida_at')->update(['leida_at' => now()]);
    }

    /**
     * Quiénes reciben el aviso. Las cuentas y los roles son siempre los de la base real; en la
     * demo se exige además que la cuenta esté copiada (clave foránea). El autor del cambio no se
     * avisa a sí mismo, salvo el programador. Cuenta el rol real, nunca la vista de trabajo elegida.
     *
     * @param  list<string>  $roles
     * @return Collection<int, int> ids de usuario
     */
    private static function destinatarios(OrdenReparacion $orden, User $autor, array $roles, bool $soloSuyas): Collection
    {
        $relacionados = array_map('intval', array_filter([
            $orden->tecnico_id, $orden->reparacion_tecnico_id, $orden->responsable_id, $orden->recibido_por,
        ]));
        $ids = User::on(config('database.real'))->where('id', '<=', PreparadorDemo::ID_ACTORES)->where('activo', true)->get()
            ->filter(function (User $u) use ($autor, $relacionados, $roles, $soloSuyas) {
                $rol = Permisos::rol($u);
                if ($rol === self::PROGRAMADOR) {
                    return true;
                }

                return $u->id !== $autor->id
                    && Permisos::tiene($u, 'ordenes.ver')
                    && in_array($rol, $roles, true)
                    && ($rol !== 'tecnico' || ! $soloSuyas || in_array($u->id, $relacionados, true));
            })->pluck('id');

        return DB::table('users')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id);
    }

    // ------------------------------------------------------------------ consulta

    /** El programador consulta las de todos. */
    public static function veTodas(User $usuario): bool
    {
        return $usuario->estaActivo() && Permisos::rol($usuario) === self::PROGRAMADOR;
    }

    /** ¿Se le ofrece «Todas» en pantalla? Con la vista de otro rol elegida, no. */
    public static function ofreceTodas(User $usuario): bool
    {
        return self::veTodas($usuario) && VistaPreviaRol::de($usuario) === null;
    }

    public static function sinLeer(User $usuario): int
    {
        return $usuario->can('ordenes.ver') && self::migrada()
            ? self::propias($usuario)->whereNull('leida_at')->count()
            : 0;
    }

    /**
     * Id del aviso propio más nuevo que tiene que sonar (0 si no hay): sin leer, reciente y de un
     * tipo configurado con sonido. El navegador suena solo cuando este número aumenta.
     */
    public static function ultimaSonora(User $usuario): int
    {
        return $usuario->can('ordenes.ver') && self::migrada()
            ? (int) self::sonoras($usuario)->max('id')
            : 0;
    }

    /**
     * La respuesta de un cliente más nueva que tiene que sonar, con las mismas reglas: tiene su propio sonido y prevalece
     * sobre los otros avisos que lleguen junto con ella.
     *
     * @return array{id: int, aprobada: bool}|null
     */
    public static function ultimaRespuesta(User $usuario): ?array
    {
        $n = self::ultimaSonora($usuario) > 0
            ? self::sonoras($usuario)->whereIn('tipo', TiposNotificacion::RESPUESTAS)->orderByDesc('id')->first(['id', 'tipo'])
            : null;

        return $n === null ? null : ['id' => $n->id, 'aprobada' => $n->tipo === TiposNotificacion::PRESUPUESTO_APROBADO];
    }

    /** @return Builder<Notificacion> */
    private static function sonoras(User $usuario): Builder
    {
        return self::propias($usuario)->whereNull('leida_at')->where('created_at', '>=', now()->subMinutes(self::MINUTOS_SONIDO))
            ->whereIn('tipo', TiposNotificacion::conSonido());
    }

    /** @return array<int, array<string, mixed>> */
    public static function recientes(User $usuario, int $cantidad = 8): array
    {
        return self::migrada()
            ? self::propias($usuario)->orderByDesc('id')->limit($cantidad)->get()->map(fn (Notificacion $n) => self::fila($n, $usuario))->all()
            : [];
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public static function historial(User $usuario, bool $todas): LengthAwarePaginator
    {
        if (! self::migrada()) {
            return new Paginador([], 0, self::POR_PAGINA);
        }

        return ($todas && self::veTodas($usuario) ? Notificacion::query()->with('usuario:id,name') : self::propias($usuario))
            ->orderByDesc('id')->paginate(self::POR_PAGINA)->withQueryString()
            ->through(fn (Notificacion $n) => self::fila($n, $usuario));
    }

    // ------------------------------------------------------------------ lectura

    /** Marca una como leída. Una ajena no existe (404), salvo para el programador. */
    public static function marcar(User $usuario, int $id): void
    {
        abort_unless(self::migrada(), 404);
        $n = (self::veTodas($usuario) ? Notificacion::query() : self::propias($usuario))->findOrFail($id);
        if ($n->leida_at === null) {
            $n->update(['leida_at' => now()]);
        }
    }

    /** Marca todas las propias (nunca las de otra persona). */
    public static function marcarTodas(User $usuario): void
    {
        if (self::migrada()) {
            self::propias($usuario)->whereNull('leida_at')->update(['leida_at' => now()]);
        }
    }

    /** @return Builder<Notificacion> */
    private static function propias(User $usuario): Builder
    {
        return Notificacion::query()->where('user_id', $usuario->id);
    }

    /** @return array<string, mixed> */
    private static function fila(Notificacion $n, User $usuario): array
    {
        $propia = $n->user_id === $usuario->id;

        return [
            'id' => $n->id,
            'orden_id' => $n->orden_id,
            'numero' => $n->datos['numero'] ?? null,
            'texto' => match ($n->tipo) {
                TiposNotificacion::COMPRA_TOMADA => 'la tomó '.($n->datos['tiene'] ?? 'alguien').' para salir a comprar'.(isset($n->datos['renglones']) ? " · {$n->datos['renglones']} renglones" : ''),
                TiposNotificacion::INGRESO_ESPERADO => 'espera un aviso: entró '.($n->datos['detalle'] ?? 'lo que pidió').'. Avisale.',
                default => TiposNotificacion::TIPOS[$n->tipo][2] ?? 'actualizada',
            },
            'cliente' => $n->datos['cliente'] ?? null,
            'equipo' => $n->datos['equipo'] ?? null,
            'leida' => $n->leida_at !== null,
            'fecha' => $n->created_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
            'propia' => $propia,
            'destinatario' => $propia ? null : $n->usuario?->name,
        ] + ($n->getAttribute('orden_compra_id') !== null ? ['orden_compra_id' => (int) $n->getAttribute('orden_compra_id')] : [])
            + ($n->tipo === TiposNotificacion::INGRESO_ESPERADO ? ['aviso_ingreso' => true] : []);
    }
}
