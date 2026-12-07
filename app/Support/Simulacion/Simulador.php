<?php

namespace App\Support\Simulacion;

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\EquipoVenta;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\SimulacionEstado;
use App\Models\SimulacionEvento;
use App\Models\User;
use App\Models\Venta;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Inventario\Stock;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\FlujoAutomatico;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\TallerOrden;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Tiempo\CalendarioLaboral;
use App\Support\Simulacion\Tiempo\ProgramadorEventos;
use App\Support\Ventas\RegistroVentas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Generador de operaciones del simulador (etapas 13-14; etapa R0: solo genera).
 *
 * Desde la etapa R0 esta clase ya no controla el motor ni decide cuándo hay un paso:
 * - el ciclo de vida y el proceso están en Motor\Motor, Motor\ControlMotor y
 *   Motor\SupervisorMotor;
 * - cada ciclo lo abre Motor\EjecutorCiclo (aislamiento, transacción, idempotencia);
 * - los eventos se escriben con Motor\RegistroEventos.
 *
 * Etapa R1: cada operación corre con la hora de negocio virtual congelada (las fechas de
 * órdenes, ventas, stock, caja y actividad son virtuales), la entrega estimada cuenta días
 * laborales del calendario de la corrida y se programan los vencimientos (entrega estimada,
 * cotización, garantía). Etapa R2: cada evento lleva un código estable para los resultados.
 *
 * Lo que sigue igual: cada operación es real y usa los mismos servicios de la aplicación
 * (numeración, estados, cotizaciones, stock, cuenta corriente). Si una regla de negocio
 * la impide, la operación se deshace y queda como «rechazada». La siguiente acción sobre
 * una orden depende de su estado actual (nunca salta pasos).
 */
final class Simulador
{
    public const ESCENARIOS = [
        'jornada' => ['texto' => 'Jornada completa', 'descripcion' => 'Recepción, taller, mostrador, mercadería y correcciones a la vez.',
            'pesos' => ['recepcion' => 22, 'taller' => 46, 'venta' => 20, 'mercaderia' => 6, 'ajuste' => 6]],
        'taller' => ['texto' => 'Taller', 'descripcion' => 'Ingresos y reparaciones: varios equipos avanzando en paralelo.',
            'pesos' => ['recepcion' => 30, 'taller' => 70]],
        'mostrador' => ['texto' => 'Mostrador', 'descripcion' => 'Ventas, ingreso de mercadería y ajustes de stock.',
            'pesos' => ['venta' => 70, 'mercaderia' => 18, 'ajuste' => 12]],
        'reparacion' => ['texto' => 'Una reparación de punta a punta', 'descripcion' => 'Sigue un solo equipo desde la recepción hasta la entrega.',
            'pesos' => ['seguimiento' => 100]],
    ];

    public const ROLES = [
        'administrador' => 'Administración',
        'tecnico' => 'Técnico',
        'vendedor' => 'Vendedor',
        'recepcion' => 'Recepción',
        'sistema' => 'Sistema',
    ];

    private GeneradorDemo $azar;

    public function __construct(private readonly SimulacionEstado $estado, private readonly RegistroEventos $eventos, private readonly ?CalendarioLaboral $calendario = null)
    {
        // Semilla por ciclo: el mismo número de ciclo da las mismas decisiones (reproducible).
        $this->azar = new GeneradorDemo(7919 * ($estado->pasos + 1) + $estado->id);
    }

    /**
     * Una operación del ciclo. Devuelve qué se intentó y cómo terminó:
     * exitoso | rechazado (una regla de negocio lo impidió; nada quedó a medias) | sin_operacion.
     *
     * @return array{operacion: ?string, resultado: string, motivo: ?string}
     */
    public function ejecutar(): array
    {
        // La hora de negocio ya está fijada (EjecutorCiclo congela la hora virtual del ciclo):
        // now() y Carbon::now() devuelven el instante virtual en todos los servicios.
        $pesos = self::ESCENARIOS[$this->estado->escenario]['pesos'] ?? self::ESCENARIOS['jornada']['pesos'];
        $accion = $this->azar->ponderado($pesos);
        // Si la acción elegida no tiene sobre qué trabajar, se prueba con las demás del escenario.
        foreach (array_unique([$accion, ...array_keys($pesos)]) as $a) {
            $r = $this->intentar($a);
            if ($r !== null) {
                return ['operacion' => $a, 'resultado' => $r['resultado'], 'motivo' => $r['motivo']];
            }
        }

        return ['operacion' => null, 'resultado' => 'sin_operacion', 'motivo' => null];
    }

    /** @return array{resultado: string, motivo: ?string}|null null = no había sobre qué trabajar */
    private function intentar(string $accion): ?array
    {
        try {
            // Transacción anidada: si la operación falla, se deshace solo lo suyo.
            $hecho = DB::transaction(fn () => match ($accion) {
                'recepcion' => $this->recepcion(),
                'taller' => $this->avanzarTaller(),
                'seguimiento' => $this->seguimiento(),
                'venta' => $this->venta(),
                'mercaderia' => $this->mercaderia(),
                'ajuste' => $this->ajuste(),
                default => false,
            });

            return $hecho ? ['resultado' => 'exitoso', 'motivo' => null] : null;
        } catch (ValidationException $e) {
            // Una regla de negocio lo impidió: no se fuerza nada y queda registrado como rechazo.
            $motivo = Str::limit(collect($e->errors())->flatten()->first() ?? 'Operación no válida.', 190);
            $admin = $this->actor('administrador');
            $this->eventos->registrar($admin, 'administrador', 'correccion', 'El sistema rechazó una operación', null, null, $motivo, null, 'rechazo', $motivo, null, 'operacion.rechazada');
            RegistroActividad::registrar('sistema', 'operacion_rechazada', 'error', 'Error en una operación', ['descripcion' => $motivo, 'usuario' => $admin]);

            return ['resultado' => 'rechazado', 'motivo' => $motivo];
        }
    }

    // ---------------------------------------------------------------- Recepción

    private function recepcion(): bool
    {
        $dispositivo = $this->azar->dispositivoConModulos();
        if ($dispositivo === null) {
            return false;
        }
        $recepcion = $this->actor('recepcion');
        $cliente = $this->clienteParaOperacion(60);
        $plantilla = $this->azar->probabilidad(50) ? 'Cambio de módulo / pantalla' : $this->azar->elegir(array_keys(GeneradorDemo::TRABAJOS));
        $tipo = GeneradorDemo::tipoTrabajo($plantilla);
        $falla = $this->azar->elegir(GeneradorDemo::TRABAJOS[$plantilla]['fallas']);
        $tecnico = $this->actor('tecnico');

        $orden = RegistroOrden::crear([
            'cliente_id' => $cliente->id,
            // Correcciones funcionales: la categoría es la de la ficha del cliente (RegistroOrden la aplica).
            'dispositivo_id' => $dispositivo->id,
            'tipo_dispositivo' => 'celular',
            'color' => $this->azar->elegir(GeneradorDemo::COLORES),
            'como_se_dano' => $this->azar->elegir(FlujoAutomatico::COMO_SE_DANO),
            'estado_encendido' => str_contains($falla, 'no enciende') ? 'no_enciende' : 'enciende',
            'desbloqueo' => 'no_informado',
            'fecha_ingreso' => Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d H:i:s'),
            'falla_declarada' => $falla,
            // Etapa R1: la entrega estimada cuenta días LABORALES del calendario de la corrida.
            'fecha_estimada' => $this->fechaEstimada($this->azar->entero(1, 4)),
            'medio_comunicacion' => 'whatsapp',
            'checklist' => [['item' => 'enciende', 'resultado' => str_contains($falla, 'no enciende') ? 'falla' : 'funciona']],
            'accesorios' => $this->azar->probabilidad(30) ? [['nombre' => 'Funda', 'cantidad' => 1]] : [],
            'observaciones_recepcion' => 'Ingreso simulado.',
            'tipos_trabajo' => $tipo ? [$tipo->id] : [],
            'tecnico_id' => $tecnico->id,
        ], $recepcion);

        $equipo = $dispositivo->nombreCompleto();
        $this->evento($recepcion, 'recepcion', 'recepcion', 'Recibió un equipo y creó la orden', "{$equipo} — {$cliente->nombreCompleto()}", $orden->numero,
            "Falla declarada: {$falla}", $orden, 'orden.recibida');
        $this->evento($recepcion, 'recepcion', 'recepcion', "Asignó la orden a {$tecnico->name}", $equipo, $orden->numero,
            'Trabajo: '.($tipo->nombre ?? 'sin clasificar'), $orden, 'orden.asignada');
        // Vencimiento: si al cierre de la fecha estimada no está lista, queda como atraso.
        $estimada = $orden->fresh()->fecha_estimada;
        if ($estimada !== null) {
            $dia = Carbon::parse($estimada, CuentaCorriente::ZONA);
            $cierre = $this->calendario?->franja($dia)['cierre'] ?? $dia->copy()->setTime(19, 0);
            ProgramadorEventos::programar('entrega_estimada', 'entrega:'.$orden->id, $cierre, $orden, ['numero' => $orden->numero]);
        }

        return true;
    }

    // ---------------------------------------------------------------- Taller

    /** Avanza la orden abierta que lleva más tiempo sin novedades. */
    private function avanzarTaller(): bool
    {
        $orden = OrdenReparacion::query()->where('estado', '!=', 'entregado')->orderBy('updated_at')->orderBy('id')->first();

        return $orden !== null && $this->avanzar($orden);
    }

    /** Escenario "una reparación de punta a punta": siempre la última orden simulada. */
    private function seguimiento(): bool
    {
        $id = SimulacionEvento::query()->where('categoria', 'recepcion')->where('sujeto_type', 'orden')->orderByDesc('id')->value('sujeto_id');
        $orden = $id ? OrdenReparacion::find($id) : null;
        if ($orden === null || $orden->estado === 'entregado') {
            return $this->recepcion();
        }

        return $this->avanzar($orden);
    }

    private function avanzar(OrdenReparacion $orden): bool
    {
        $orden->loadMissing('dispositivo.marca', 'tiposTrabajo');
        $tecnico = $orden->tecnico_id && $orden->tecnico_id > PreparadorDemo::ID_ACTORES ? User::find($orden->tecnico_id) : $this->actor('tecnico');
        $equipo = $orden->dispositivo ? $orden->dispositivo->nombreCompleto() : $orden->nombreEquipo();
        $plantilla = $this->plantilla($orden);
        $pasar = fn (string $nuevo, ?string $obs = null) => $orden->fresh()->estado === $nuevo ? null : FlujoOrden::cambiar($orden->fresh(), $nuevo, $obs, $tecnico);

        switch ($orden->estado) {
            case 'recibido':
            case 'pendiente_diagnostico':
                if ($orden->tecnico_id === null) {
                    $orden->update(['tecnico_id' => $tecnico->id]);
                }
                $pasar('en_diagnostico', 'Tomó la orden');
                $this->evento($tecnico, 'tecnico', 'reparacion', 'Tomó la orden y comenzó el diagnóstico', $equipo, $orden->numero, 'Estado: En diagnóstico', $orden, 'orden.tomada');
                break;

            case 'en_diagnostico':
                if ($orden->diagnosticos()->doesntExist()) {
                    TallerOrden::diagnosticar($orden, ['diagnostico' => GeneradorDemo::TRABAJOS[$plantilla]['diagnostico'], 'procedimiento' => 'Según diagnóstico.'], $tecnico);
                    $this->evento($tecnico, 'tecnico', 'reparacion', 'Registró el diagnóstico', $equipo, $orden->numero, GeneradorDemo::TRABAJOS[$plantilla]['diagnostico'], $orden, 'orden.diagnosticada');
                    break;
                }
                if (FlujoOrden::tieneAutorizacion($orden)) {
                    $pasar('en_reparacion', 'Autorizado');
                    $this->evento($tecnico, 'tecnico', 'reparacion', 'Comenzó la reparación', $equipo, $orden->numero, 'Ya estaba autorizada', $orden, 'orden.en_reparacion');
                    break;
                }
                // Correcciones funcionales: para cotizar, el técnico verifica el equipo.
                FlujoAutomatico::verificarEquipo($orden, $tecnico);
                $cotizacion = $this->cotizar($orden, $plantilla, $tecnico);
                $pasar('esperando_aprobacion', 'Cotización enviada');
                $this->evento($tecnico, 'tecnico', 'reparacion', 'Generó la cotización y la envió al cliente', $equipo, $orden->numero,
                    'Total: '.Dinero::formatear(Dinero::normalizar($cotizacion->getRawOriginal('total'))), $orden, 'cotizacion.enviada');
                break;

            case 'esperando_aprobacion':
                $pendiente = $orden->cotizaciones()->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->first();
                $recepcion = $this->actor('recepcion');
                if ($pendiente === null) {
                    $pasar('en_reparacion');
                    $this->evento($tecnico, 'tecnico', 'reparacion', 'Comenzó la reparación', $equipo, $orden->numero, null, $orden, 'orden.en_reparacion');
                    break;
                }
                if ($pendiente->estado === 'borrador') {
                    Cotizaciones::marcar($pendiente, 'pendiente');
                }
                if ($this->azar->probabilidad(85)) {
                    Cotizaciones::decidir($pendiente->fresh(), ['decision' => 'aprobada', 'fecha' => Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'whatsapp'], $recepcion);
                    $pasar('en_reparacion', 'Cotización aprobada');
                    $this->evento($recepcion, 'recepcion', 'reparacion', 'El cliente aprobó la cotización (WhatsApp)', $equipo, $orden->numero,
                        'Cargo en cuenta corriente: '.Dinero::formatear(Dinero::normalizar($pendiente->getRawOriginal('total'))), $orden, 'cotizacion.aprobada');
                } else {
                    Cotizaciones::decidir($pendiente->fresh(), ['decision' => 'rechazada', 'fecha' => Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'telefono'], $recepcion);
                    $pasar('sin_reparacion', 'El cliente no aceptó el presupuesto');
                    $this->evento($recepcion, 'recepcion', 'reparacion', 'El cliente rechazó la cotización', $equipo, $orden->numero, 'La orden queda sin reparación', $orden, 'cotizacion.rechazada');
                }
                break;

            case 'esperando_repuesto':
            case 'pendiente_reparacion':
                $pasar('en_reparacion', $orden->estado === 'esperando_repuesto' ? 'Llegó el repuesto' : null);
                $this->evento($tecnico, 'tecnico', 'reparacion', 'Comenzó la reparación', $equipo, $orden->numero, null, $orden, 'orden.en_reparacion');
                break;

            case 'en_reparacion':
                $modulo = GeneradorDemo::TRABAJOS[$plantilla]['repuesto'] && $orden->repuestos()->doesntExist() ? GeneradorDemo::moduloPara($orden->dispositivo_id) : null;
                if ($modulo !== null) {
                    $antes = (int) $modulo->stock;
                    TallerOrden::usarRepuesto($orden, ['articulo_inventario_id' => $modulo->id, 'cantidad' => 1], $tecnico);
                    $this->evento($tecnico, 'tecnico', 'reparacion', 'Utilizó un módulo del inventario', Stock::nombre($modulo), $orden->numero,
                        'Stock de demostración: '.$antes.' → '.($antes - 1), $orden, 'stock.repuesto');
                    break;
                }
                TallerOrden::guardarReparacion($orden, ['reparacion_trabajo' => 'Trabajo realizado: '.mb_strtolower($plantilla).'.', 'reparacion_fin' => now()]);
                $pasar('en_control_calidad', 'Reparación terminada');
                $this->evento($tecnico, 'tecnico', 'reparacion', 'Terminó la reparación', $equipo, $orden->numero, 'Pasa a control de calidad', $orden, 'orden.reparada');
                break;

            case 'en_control_calidad':
                // Correcciones funcionales: checklist de control de calidad (y equipo verificado).
                FlujoAutomatico::controlAprobado($orden, $tecnico);
                $pasar('listo_para_retirar', 'Control de calidad aprobado');
                $this->evento($tecnico, 'tecnico', 'reparacion', 'Hizo el control de calidad: equipo listo para retirar', $equipo, $orden->numero, 'Checklist aprobado', $orden, 'orden.control_calidad');
                break;

            case 'listo_para_retirar':
            case 'sin_reparacion':
            case 'cancelado':
                $recepcion = $this->actor('recepcion');
                $pendiente = CuentaCorriente::totalesDeOrigen($orden)['pendiente'];
                TallerOrden::entregar($orden->fresh(), [
                    'retirado_por' => $orden->cliente?->nombreCompleto() ?? 'Cliente',
                    'estado_final' => $orden->estado === 'listo_para_retirar' ? 'Funciona correctamente.' : 'Se devuelve sin reparar.',
                    'pago_importe' => Dinero::esPositivo($pendiente) ? $pendiente : null,
                    'pago_medio' => $this->azar->elegir(['efectivo', 'transferencia', 'tarjeta']),
                    'garantia_dias' => $orden->estado === 'listo_para_retirar' ? 30 : null,
                    'conformidad' => true,
                ], $recepcion);
                $this->evento($recepcion, 'recepcion', 'reparacion', 'Entregó el equipo al cliente', $equipo, $orden->numero,
                    Dinero::esPositivo($pendiente) ? 'Cobró '.Dinero::formatear($pendiente) : 'Sin saldo pendiente', $orden, 'orden.entregada');
                if ($orden->estado === 'listo_para_retirar') {
                    ProgramadorEventos::programar('garantia_vence', 'garantia:'.$orden->id, Carbon::now()->addDays(30), $orden, ['numero' => $orden->numero, 'dias' => 30]);
                }
                break;

            default:
                return false;
        }

        // La próxima vez se elige otra orden (la que lleva más tiempo sin novedades).
        $orden->touch();

        return true;
    }

    private function plantilla(OrdenReparacion $orden): string
    {
        foreach ($orden->tiposTrabajo as $t) {
            if (isset(GeneradorDemo::TRABAJOS[$t->nombre])) {
                return $t->nombre;
            }
        }

        return 'Cambio de módulo / pantalla';
    }

    private function cotizar(OrdenReparacion $orden, string $plantilla, User $tecnico): OrdenCotizacion
    {
        $datos = GeneradorDemo::TRABAJOS[$plantilla];
        $modulo = $datos['repuesto'] ? GeneradorDemo::moduloPara($orden->dispositivo_id) : null;
        $lineas = [['tipo' => 'mano_obra', 'descripcion' => 'Mano de obra', 'cantidad' => '1.00', 'precio_unitario' => $datos['mano_obra']]];
        $precioRepuesto = $modulo?->getRawOriginal('precio_venta') !== null ? Dinero::normalizar($modulo->getRawOriginal('precio_venta')) : $datos['precio_repuesto'];
        if (Dinero::esPositivo($precioRepuesto)) {
            $lineas[] = ['tipo' => 'repuesto', 'descripcion' => $modulo ? Stock::nombre($modulo) : 'Repuesto', 'cantidad' => '1.00', 'precio_unitario' => $precioRepuesto];
        }
        // Etapa R1: la cotización vence a los 5 días (dato que el servicio ya admite).
        $vence = Carbon::now(CuentaCorriente::ZONA)->addDays(5);
        $c = Cotizaciones::guardarBorrador($orden->fresh(), null, ['lineas' => $lineas, 'descuento' => '0.00', 'sena' => '0.00',
            'fecha' => Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d'), 'vencimiento' => $vence->format('Y-m-d')], $tecnico);
        Cotizaciones::marcar($c, 'pendiente');
        ProgramadorEventos::programar('cotizacion_vence', 'cotizacion:'.$c->id, $vence->copy()->endOfDay(), $c, ['orden' => $orden->numero]);

        return $c->fresh();
    }

    // ---------------------------------------------------------------- Ventas

    private function venta(): bool
    {
        $articulos = ArticuloInventario::query()->where('activo', true)->where('stock', '>', 0)->where('precio_venta', '>', 0)
            ->orderBy('id')->limit(200)->get();
        if ($articulos->isEmpty()) {
            return false;
        }
        $vendedor = $this->actor('vendedor');
        $lineas = [];
        foreach (range(1, $this->azar->entero(1, 2)) as $_) {
            $a = $this->azar->elegir($articulos->all());
            $lineas[$a->id] = ['tipo' => 'articulo', 'id' => $a->id, 'cantidad' => 1, 'modelo' => $a];
        }
        $equipos = $this->azar->probabilidad(25)
            ? EquipoVenta::query()->where('stock', '>', 0)->where('precio_venta', '>', 0)->orderBy('id')->limit(100)->get()
            : collect();
        $equipo = $equipos->isEmpty() ? null : $this->azar->elegir($equipos->all());
        if ($equipo) {
            $lineas['e'.$equipo->id] = ['tipo' => 'equipo', 'id' => $equipo->id, 'cantidad' => 1, 'modelo' => $equipo];
        }
        $cliente = $this->azar->probabilidad(70) ? $this->clienteParaOperacion(85) : null;

        $total = collect($lineas)->reduce(fn ($s, $l) => Dinero::sumar($s, Dinero::normalizar($l['modelo']->getRawOriginal('precio_venta'))), '0.00');
        $medio = $this->azar->elegir(['efectivo', 'transferencia', 'tarjeta']);
        $aCuenta = $cliente !== null && $this->azar->probabilidad(25);
        $pago = $aCuenta ? Dinero::normalizar(bcdiv($total, '2', 0)) : $total;
        $stockAntes = collect($lineas)->map(fn ($l) => [Stock::nombre($l['modelo']), (int) $l['modelo']->stock])->values();

        $this->evento($vendedor, 'vendedor', 'venta', 'Inició una venta', $cliente?->nombreCompleto() ?? 'Consumidor final', null,
            count($lineas).' '.(count($lineas) === 1 ? 'producto' : 'productos').' en el carrito', null, 'venta.iniciada');
        $venta = RegistroVentas::confirmar([
            'cliente_id' => $cliente?->id,
            'lineas' => collect($lineas)->map(fn ($l) => ['tipo' => $l['tipo'], 'id' => $l['id'], 'cantidad' => 1])->values()->all(),
            'pagos' => Dinero::esPositivo($pago) ? [['medio' => $medio, 'importe' => $pago]] : [],
            'observaciones' => 'Venta simulada.',
        ], $vendedor);

        $this->evento($vendedor, 'vendedor', 'venta', 'Confirmó la venta', $stockAntes->map(fn ($s) => $s[0])->implode(' + '), $venta->numero,
            'Total: '.Dinero::formatear($total).' — Stock: '.$stockAntes->map(fn ($s) => $s[1].' → '.($s[1] - 1))->implode(', '), $venta, 'venta.confirmada');
        $this->evento($vendedor, 'vendedor', 'venta', 'Registró el pago ('.(Venta::MEDIOS_PAGO[$medio] ?? $medio).')', $cliente?->nombreCompleto() ?? 'Consumidor final', $venta->numero,
            $aCuenta ? 'Pagó '.Dinero::formatear($pago).'; el resto queda en su cuenta corriente' : 'Venta pagada: '.Dinero::formatear($pago), $venta, 'venta.pago');

        return true;
    }

    // ---------------------------------------------------------------- Mercadería y correcciones

    private function mercaderia(): bool
    {
        $articulo = ArticuloInventario::query()->where('activo', true)->whereNotNull('stock')->orderBy('stock')->orderBy('id')->first();
        if ($articulo === null) {
            return false;
        }
        $proveedor = Proveedor::query()->orderBy('id')->first() ?? Proveedor::query()->create(['nombre' => 'Distribuidora Demo']);
        $admin = $this->actor('administrador');
        $cantidad = $this->azar->entero(3, 10);
        $antes = (int) $articulo->stock;
        Stock::mover($articulo, $cantidad, 'ingreso_mercaderia', $proveedor, $admin, "Ingreso de mercadería — {$proveedor->nombre}");
        $this->evento($admin, 'administrador', 'mercaderia', 'Registró un ingreso de mercadería', Stock::nombre($articulo), null,
            "Proveedor: {$proveedor->nombre} — +{$cantidad} u. — Stock: {$antes} → ".($antes + $cantidad), $articulo, 'stock.ingreso');

        return true;
    }

    private function ajuste(): bool
    {
        $articulos = ArticuloInventario::query()->where('activo', true)->where('stock', '>', 0)->orderBy('id')->limit(200)->get();
        if ($articulos->isEmpty()) {
            return false;
        }
        $articulo = $this->azar->elegir($articulos->all());
        $admin = $this->actor('administrador');
        [$cantidad, $motivo] = $this->azar->probabilidad(60)
            ? [-1, 'Unidad dañada al revisarla']
            : [1, 'Conteo físico: había una unidad más'];
        $antes = (int) $articulo->stock;
        Stock::mover($articulo, $cantidad, 'ajuste_manual', null, $admin, "Corrección: {$motivo}");
        $this->evento($admin, 'administrador', 'correccion', 'Ajustó el stock', Stock::nombre($articulo), null,
            "Motivo: {$motivo} — Stock: {$antes} → ".($antes + $cantidad), $articulo, 'stock.ajuste');

        return true;
    }

    // ---------------------------------------------------------------- Ayudas

    /** Un actor del simulador (usuario de la base demo, sin acceso al sistema). */
    private function actor(string $rol): User
    {
        $ids = collect(PreparadorDemo::ACTORES)->filter(fn ($a) => $a[1] === $rol)->keys()->all();
        $usuario = User::find($this->azar->elegir($ids));
        if ($usuario === null) {
            throw new RuntimeException('Faltan los actores del simulador: ejecutá php artisan demo:preparar.');
        }

        return $usuario;
    }

    /** Un cliente demo existente o, a veces, uno nuevo (como si entrara alguien por primera vez). */
    private function clienteParaOperacion(int $probabilidadExistente): Cliente
    {
        if ($this->azar->probabilidad($probabilidadExistente)) {
            $ids = Cliente::query()->orderBy('id')->limit(500)->pluck('id')->all();
            if ($ids !== []) {
                return Cliente::findOrFail($this->azar->elegir($ids));
            }
        }

        return GeneradorDemo::crearCliente(Cliente::withTrashed()->count() + 1);
    }

    private function evento(User $actor, string $rol, string $categoria, string $accion, ?string $entidad, ?string $referencia, ?string $resultado, ?Model $sujeto = null,
        ?string $codigo = null): void
    {
        $this->eventos->registrar($actor, $rol, $categoria, $accion, $entidad, $referencia, $resultado, $sujeto, 'operacion', null, null, $codigo);
    }

    /** Fecha estimada de entrega: N días laborales según el calendario de la corrida. */
    private function fechaEstimada(int $dias): string
    {
        $hoy = Carbon::now(CuentaCorriente::ZONA);

        return $this->calendario !== null
            ? $this->calendario->sumarDiasLaborales($hoy, $dias)->setTimezone(CuentaCorriente::ZONA)->format('Y-m-d')
            : $hoy->addDays($dias)->format('Y-m-d');
    }

    /** Un evento para el panel. */
    public static function paraMostrar(SimulacionEvento $e): array
    {
        return [
            'id' => $e->id,
            'hora' => $e->hora->format('H:i'),
            'dia' => $e->hora->format('d/m'),
            'actor' => $e->actor,
            'rol' => $e->rol,
            'rol_texto' => self::ROLES[$e->rol] ?? $e->rol,
            'categoria' => $e->categoria,
            'accion' => $e->accion,
            'entidad' => $e->entidad,
            'referencia' => $e->referencia,
            'resultado' => $e->resultado,
            'tipo' => $e->tipo ?? 'operacion',
            'codigo' => $e->codigo,
            'corrida_id' => $e->corrida_id,
            'ciclo_id' => $e->ciclo_id,
            'duracion_ms' => $e->duracion_ms,
            'error' => $e->error,
            'registrado' => $e->created_at?->format('d/m H:i:s'),
            'enlace' => match ($e->sujeto_type) {
                'orden' => route('panel.ordenes.show', $e->sujeto_id),
                'venta' => route('panel.ventas.show', $e->sujeto_id),
                default => null,
            },
        ];
    }
}
