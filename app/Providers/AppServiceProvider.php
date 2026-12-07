<?php

namespace App\Providers;

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\EquipoVenta;
use App\Models\Gasto;
use App\Models\InventarioMovimiento;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaDevolucion;
use App\Models\VentaPago;
use App\Observers\RegistroActividadObserver;
use App\Observers\RegistroStockManual;
use App\Support\Actividad\Presencia;
use App\Support\Actividad\RegistroActividad;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Cashier\Cashier;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Cashier::keepPastDueSubscriptionsActive();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configurarInventarioYOperaciones();
        $this->protegerCredenciales();
        $this->parametrosNumericos();
        $this->registrarPermisos();
    }

    /**
     * Etapa 16A: cada capacidad de Permisos::CAPACIDADES es un Gate ("can:ventas.crear"
     * en las rutas, $user->can() o @can). El superadministrador protegido pasa todos los
     * controles; el resto, solo lo que da su rol (denegación por defecto).
     */
    protected function registrarPermisos(): void
    {
        Gate::before(function (User $usuario, string $habilidad) {
            if (! $usuario->esSuperadmin()) {
                return null;
            }
            // Vista previa de roles: el programador queda limitado a lo que puede ese rol (solo restringe).
            $previa = VistaPreviaRol::de($usuario);

            return $previa !== null && isset(Permisos::CAPACIDADES[$habilidad]) ? VistaPreviaRol::permite($previa, $habilidad) : true;
        });
        foreach (array_keys(Permisos::CAPACIDADES) as $capacidad) {
            Gate::define($capacidad, fn (User $usuario) => Permisos::tiene($usuario, $capacidad));
        }
    }

    /**
     * Etapa 14: los ids de las rutas del panel solo aceptan números. Sin esto, en
     * PostgreSQL una URL como /panel/clientes/abc llegaba a la consulta (id = 'abc') y
     * terminaba en error 500; ahora la ruta no coincide y responde 404.
     */
    protected function parametrosNumericos(): void
    {
        foreach (['cliente', 'contacto', 'movimiento', 'orden', 'cotizacion', 'repuesto', 'adjunto', 'venta', 'articulo', 'equipo', 'dispositivo', 'proveedor', 'gasto', 'categoria', 'costo', 'asiento', 'cuenta'] as $parametro) {
            Route::pattern($parametro, '[0-9]+');
        }
    }

    /**
     * Etapa 12: nombres cortos para las referencias polimórficas (origen de los movimientos
     * de cuenta corriente y de stock) y registro automático de los cambios manuales de stock
     * hechos desde los formularios de Módulos y Equipos (todo cambio de stock queda en
     * inventario_movimientos).
     */
    protected function configurarInventarioYOperaciones(): void
    {
        Relation::morphMap([
            'articulo' => ArticuloInventario::class,
            'equipo' => EquipoVenta::class,
            'orden' => OrdenReparacion::class,
            'orden_repuesto' => OrdenRepuesto::class,
            'venta' => Venta::class,
            'venta_devolucion' => VentaDevolucion::class,
            'proveedor' => Proveedor::class,
            // Etapa 17A: referencias del libro de caja.
            'cliente' => Cliente::class,
            'cliente_movimiento' => ClienteMovimiento::class,
            'venta_pago' => VentaPago::class,
            // Etapa 19: gastos y cuentas de proveedores.
            'gasto' => Gasto::class,
            'proveedor_movimiento' => ProveedorMovimiento::class,
        ]);

        ArticuloInventario::observe(RegistroStockManual::class);
        EquipoVenta::observe(RegistroStockManual::class);

        // Etapa 14: actividad y alertas (stock, clientes nuevos) e inicio/cierre de sesión.
        InventarioMovimiento::observe(RegistroActividadObserver::class);
        Cliente::observe(RegistroActividadObserver::class);
        Event::listen(Login::class, function (Login $evento) {
            if ($evento->user instanceof User) {
                RegistroActividad::registrar('sesion', 'inicio_sesion', 'info', 'Inició sesión', ['usuario' => $evento->user, 'solo_admin' => true]);
            }
        });
        Event::listen(Logout::class, function (Logout $evento) {
            if ($evento->user instanceof User) {
                Presencia::cerrarSesion($evento->user);
                RegistroActividad::registrar('sesion', 'cierre_sesion', 'info', 'Cerró sesión', ['usuario' => $evento->user, 'solo_admin' => true]);
            }
        });
    }

    /**
     * Etapa 13: las credenciales de desbloqueo de equipos no quedan en las herramientas de
     * desarrollo de Inertia (que en local guardan cada pedido en storage/inertia-devtools).
     */
    protected function protegerCredenciales(): void
    {
        config([
            'inertia.devtools.redact.keys' => [...config('inertia.devtools.redact.keys', []), 'credencial_valor'],
            'inertia.devtools.except' => [...config('inertia.devtools.except', []), 'panel/ordenes/*/credencial*'],
        ]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
