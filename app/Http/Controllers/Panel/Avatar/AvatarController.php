<?php

namespace App\Http\Controllers\Panel\Avatar;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\ClienteMovimiento;
use App\Models\CliniCarga;
use App\Models\CostoLaboral;
use App\Models\CuentaFinanciera;
use App\Models\Divisa;
use App\Models\DivisaCotizacion;
use App\Models\EntidadFinanciera;
use App\Models\Gasto;
use App\Models\MedioPago;
use App\Models\OrdenCotizacion;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\PedidoImportador;
use App\Models\Personal;
use App\Models\PersonalHora;
use App\Models\Proveedor;
use App\Models\RecuentoStock;
use App\Models\RecuentoStockItem;
use App\Models\Socio;
use App\Models\User;
use App\Models\Venta;
use App\Support\Avatar\CliniCargas as CliniCargasAvatar;
use App\Support\Avatar\CuentasFinancieras;
use App\Support\Avatar\Divisas as DivisasAvatar;
use App\Support\Avatar\Edicion;
use App\Support\Avatar\Entidades;
use App\Support\Avatar\Gastos;
use App\Support\Avatar\Huerfanos;
use App\Support\Avatar\Importes;
use App\Support\Avatar\Intervencion;
use App\Support\Avatar\ModoAvatar;
use App\Support\Avatar\Modulos as ModulosAvatar;
use App\Support\Avatar\MovimientosCaja;
use App\Support\Avatar\Papelera;
use App\Support\Avatar\PedidosImportador as PedidosImportadorAvatar;
use App\Support\Avatar\Personas;
use App\Support\Avatar\Proveedores as ProveedoresAvatar;
use App\Support\Avatar\Recuentos as RecuentosAvatar;
use App\Support\Avatar\Socios as SociosAvatar;
use App\Support\Avatar\Usuarios as UsuariosAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Demo\ModoDemo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * MODO AVATAR (/panel/avatar): intervención extraordinaria de órdenes y ventas, exclusiva del
 * Programador con el interruptor encendido. Cada acción vuelve a controlarlo.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class AvatarController extends Controller
{
    /** Interruptor global (preferencia del Programador; vive siempre en la base real). */
    public function preferencia(Request $request): RedirectResponse
    {
        $usuario = $request->user();
        abort_unless(ModoAvatar::puede($usuario), 403, 'El MODO AVATAR es exclusivo del Programador.');
        $activo = (bool) $request->validate(['activo' => ['required', 'boolean']])['activo'];
        $anterior = ModoAvatar::encendido($usuario);
        if ($anterior !== $activo) {
            $usuario->forceFill(['preferencias' => array_merge((array) $usuario->preferencias, ['avatar' => $activo])])->save();
            Auditoria::registrar('avatar.modo', $usuario, ['activo' => $anterior], ['activo' => $activo, 'entorno_elegido' => Entorno::de($usuario)]);
        }

        return back()->with('success', $activo ? 'MODO AVATAR encendido.' : 'MODO AVATAR apagado.');
    }

    /** Papelera e historial de intervenciones de este entorno. */
    public function index(Request $request): Response
    {
        $this->exigir($request);
        $papelera = collect(ModoAvatar::MODULOS)->flatMap(fn ($clase, $modulo) => $clase::query()->withoutGlobalScope(Papelera::ALCANCE)
            ->whereNotNull('avatar_eliminada_at')->with('cliente')->orderByDesc('avatar_eliminada_at')->limit(200)->get()
            ->map(fn ($b) => ['modulo' => $modulo, 'id' => $b->id, 'numero' => $b->numero, 'cliente' => $b->cliente?->nombreCompleto(),
                'orden_fecha' => (string) $b->avatar_eliminada_at, 'eliminada' => self::hora($b->avatar_eliminada_at)]))
            ->sortByDesc('orden_fecha')->values();

        return Inertia::render('Avatar/Index', [
            'papelera' => $papelera,
            'huerfanos' => Huerfanos::listar(),
            'intervenciones' => AvatarIntervencion::query()->orderByDesc('id')->paginate(50)->through(fn ($x) => self::fila($x)),
        ]);
    }

    public function show(Request $request, string $modulo, int $id): Response
    {
        $this->exigir($request);
        $base = ModoAvatar::base($modulo, $id);
        $orden = $base instanceof OrdenReparacion;
        $movimientos = ClienteMovimiento::query()->where('origen_type', $base->getMorphClass())->where('origen_id', $base->id)
            ->with(['cliente', 'reversion:id,movimiento_revertido_id'])->orderBy('id')->get();
        $reversibles = Importes::reversibles($base)->pluck('id')->flip();

        return Inertia::render('Avatar/Registro', [
            'registro' => [
                'modulo' => $modulo, 'id' => $base->id, 'numero' => $base->numero, 'cliente' => $base->cliente?->nombreCompleto(),
                'detalle' => $orden ? $base->nombreEquipo() : null, 'estado' => $base->estado,
                'estado_texto' => $orden ? (OrdenReparacion::ESTADOS[$base->estado] ?? $base->estado) : (Venta::ESTADOS[$base->estado] ?? $base->estado),
                'eliminada' => $base->avatar_eliminada_at ? self::hora($base->avatar_eliminada_at) : null,
                'entregada' => $orden && $base->entrega()->exists(),
            ],
            'grupos' => Edicion::campos($base),
            'estados' => $orden ? OrdenReparacion::ESTADOS : null,
            'importes' => $this->importes($base),
            'bloqueo_importes' => $orden ? null : Importes::bloqueoVenta($base),
            'cobros' => $orden ? Importes::cobrosCorregibles($base)->map(fn ($p) => ['id' => $p->id, 'fecha' => $p->fecha->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'medio' => MedioPago::nombre($p->medio),
                'importe' => Dinero::normalizar($p->getRawOriginal('importe')), 'tipo' => OrdenPago::TIPOS[$p->tipo] ?? $p->tipo])->values() : [],
            'movimientos' => $movimientos->map(fn ($m) => [
                'id' => $m->id, 'fecha' => $m->fecha->format('d/m/Y H:i'), 'tipo' => ClienteMovimiento::textoTipo($m->tipo), 'concepto' => $m->concepto,
                'cliente' => $m->cliente?->nombreCompleto(), 'importe' => Dinero::normalizar($m->getRawOriginal('importe')), 'signo' => $m->signo,
                'revertido' => $m->reversion !== null, 'reversible' => isset($reversibles[$m->id]),
            ])->values(),
            'dependencias' => Papelera::dependencias($base),
            'historial' => AvatarIntervencion::query()->where('modulo', $modulo)->where('modulo_id', $base->id)->where('referencia', $base->numero)
                ->orderByDesc('id')->limit(200)->get()->map(fn ($x) => self::fila($x) + Edicion::situacion($x, $base))->values(),
        ]);
    }

    public function editar(Request $request, string $modulo, int $id): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:500'],
            'cambios' => ['required', 'array', 'min:1', 'max:200'],
            'cambios.*.entidad' => ['required', 'string', 'max:30'],
            'cambios.*.id' => ['required', 'integer'],
            'cambios.*.campo' => ['required', 'string', 'max:80'],
            'cambios.*.valor' => ['nullable'],
            'cambios.*.previo' => ['nullable'],
        ]);
        $cambios = array_map(fn ($c) => array_intersect_key($c, array_flip(['entidad', 'id', 'campo', 'valor', 'previo'])) + ['valor' => null], $datos['cambios']);
        $n = Edicion::aplicar($this->base($modulo, $id), $cambios, $this->intervencion($request));

        return back()->with('success', $n === 1 ? 'Se guardó 1 cambio.' : "Se guardaron {$n} cambios.");
    }

    public function estado(Request $request, int $id): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:450'],
            'estado' => ['required', 'string', Rule::in(array_keys(OrdenReparacion::ESTADOS))],
            'retirado_por' => ['nullable', 'string', 'max:150'],
        ]);
        Edicion::estado($this->base('orden', $id), $datos['estado'], $this->intervencion($request), $datos['retirado_por'] ?? null);

        return back()->with('success', 'Estado cambiado.');
    }

    public function importe(Request $request, string $modulo, int $id): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:450'],
            'documento' => ['required', 'integer'],
            'lineas' => ['required', 'array', 'max:200'],
            'lineas.*' => ['nullable', 'string', 'max:20'],
            'descuento' => ['nullable', 'string', 'max:20'],
        ]);
        $base = $this->base($modulo, $id);
        $doc = $base instanceof Venta ? $base : OrdenCotizacion::query()->where('orden_id', $base->id)->findOrFail($datos['documento']);
        Importes::cambiar($base, $doc, $datos['lineas'], $datos['descuento'] ?? '0', $this->intervencion($request));

        return back()->with('success', 'Importe corregido.');
    }

    /** Corrige el importe de un cobro de una orden: revierte el original y registra otro (nada se edita ni se borra). */
    public function cobro(Request $request, string $modulo, int $id): RedirectResponse
    {
        $this->exigir($request);
        abort_unless($modulo === 'orden', 404);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:450'],
            'pago' => ['required', 'integer'],
            'importe' => ['required', 'string', 'max:20'],
        ]);
        Importes::corregirCobro($this->base($modulo, $id), $datos['pago'], $datos['importe'], $this->intervencion($request));

        return back()->with('success', 'Cobro corregido: el saldo y el estado de pago se recalcularon.');
    }

    /** Corrige un gasto de la caja (revierte su salida y registra otra con los datos correctos). */
    public function gastoEditar(Request $request, Gasto $gasto): RedirectResponse
    {
        $this->exigir($request);
        $d = $request->validate([
            'motivo' => ['required', 'string', 'max:450'],
            'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'categoria_id' => ['required', 'integer'],
            'proveedor_id' => ['nullable', 'integer', Rule::exists('proveedores', 'id')],
            'descripcion' => ['required', 'string', 'min:3', 'max:255'],
            'importe' => ['required', 'string', 'max:20'],
            'medio' => ['required', 'string'],
            'comprobante_numero' => ['nullable', 'string', 'max:60'],
        ]);
        $nuevo = Gastos::editar($gasto, $d, $this->intervencion($request));

        return back()->with('success', "Gasto corregido: el original quedó anulado y se registró el gasto #{$nuevo->id}. La caja y la contabilidad quedaron al día.");
    }

    public function gastoAnular(Request $request, Gasto $gasto): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'max:450']]);
        Gastos::anular($gasto, $this->intervencion($request));

        return back()->with('success', 'Gasto anulado: el dinero volvió a la caja con una reversión. Se puede recuperar.');
    }

    public function gastoRecuperar(Request $request, Gasto $gasto): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'max:450']]);
        $nuevo = Gastos::recuperar($gasto, $this->intervencion($request));

        return back()->with('success', "Gasto recuperado: se registró el gasto #{$nuevo->id} y volvió a salir de la caja.");
    }

    public function gastoHistorial(Request $request, Gasto $gasto): JsonResponse
    {
        $this->exigir($request);

        return response()->json(['historial' => Gastos::historial($gasto)->values()]);
    }

    /** Reversión de UN movimiento: exige la palabra de confirmación. */
    public function revertir(Request $request, string $modulo, int $id): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:450'],
            'movimiento' => ['required', 'integer'],
            'confirmacion' => ['required', 'string', Rule::in(['REVERTIR'])],
        ], ['confirmacion.in' => 'Escribí REVERTIR para confirmar.', 'confirmacion.required' => 'Escribí REVERTIR para confirmar.']);
        Importes::revertir($this->base($modulo, $id), $datos['movimiento'], $this->intervencion($request));

        return back()->with('success', 'Movimiento revertido.');
    }

    /** Revierte un cobro de caja cuya orden está en la papelera o ya no existe (exige la palabra de confirmación). */
    public function revertirHuerfano(Request $request, int $caja): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:450'],
            'confirmacion' => ['required', 'string', Rule::in(['REVERTIR'])],
        ], ['confirmacion.in' => 'Escribí REVERTIR para confirmar.', 'confirmacion.required' => 'Escribí REVERTIR para confirmar.']);
        Huerfanos::revertir($caja, $this->intervencion($request));

        return back()->with('success', 'Ingreso revertido: la caja, la cuenta corriente y la contabilidad quedaron al día.');
    }

    /** Elimina un movimiento de caja: lo revierte por su módulo (exige la palabra de confirmación). */
    public function cajaEliminar(Request $request, CajaMovimiento $movimiento): RedirectResponse
    {
        $this->exigir($request);
        $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'confirmacion' => ['required', 'string', Rule::in(['ELIMINAR'])],
        ], ['confirmacion.in' => 'Escribí ELIMINAR para confirmar.', 'confirmacion.required' => 'Escribí ELIMINAR para confirmar.', 'motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        MovimientosCaja::eliminar($movimiento, $this->intervencion($request));

        return back()->with('success', "Movimiento #{$movimiento->id} eliminado: quedó su reversión y se puede recuperar.");
    }

    /** Recupera un movimiento de caja eliminado: registra otro igual por su módulo. */
    public function cajaRecuperar(Request $request, CajaMovimiento $movimiento): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        MovimientosCaja::recuperar($movimiento, $this->intervencion($request));

        return back()->with('success', "Movimiento #{$movimiento->id} recuperado.");
    }

    /** Mueve un cobro o una devolución a otra cuenta del mismo medio (revierte y registra uno igual). */
    public function cajaMover(Request $request, CajaMovimiento $movimiento): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'cuenta_financiera_id' => ['required', 'integer'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).', 'cuenta_financiera_id.required' => 'Elegí la cuenta.']);
        $nuevo = CuentasFinancieras::moverMovimiento($movimiento, (int) $datos['cuenta_financiera_id'], $this->intervencion($request));

        return back()->with('success', "Movimiento #{$movimiento->id} pasado a otra cuenta: quedó su reversión y el nuevo #{$nuevo->id}.");
    }

    /** Elimina una cuenta financiera y su cuenta contable; lo que la usa pasa a la cuenta destino (exige escribir su nombre). */
    public function cuentaEliminar(Request $request, CuentaFinanciera $cuenta): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'confirmacion' => ['required', 'string'],
            'destino_id' => ['nullable', 'integer'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).', 'confirmacion.required' => "Escribí {$cuenta->nombre} para confirmar."]);
        if (trim($datos['confirmacion']) !== $cuenta->nombre) {
            throw ValidationException::withMessages(['confirmacion' => "Escribí {$cuenta->nombre} para confirmar."]);
        }
        $pasados = array_sum(CuentasFinancieras::eliminar($cuenta, isset($datos['destino_id']) ? (int) $datos['destino_id'] : null, $this->intervencion($request)));

        return back()->with('success', "Cuenta «{$cuenta->nombre}» eliminada".($pasados > 0 ? " ({$pasados} registros pasados)." : '.'));
    }

    /** Elimina una entidad financiera; las cuentas que la tenían quedan sin entidad. */
    public function entidadEliminar(Request $request, EntidadFinanciera $entidad): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'confirmacion' => ['required', 'string'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).', 'confirmacion.required' => "Escribí {$entidad->nombre} para confirmar."]);
        if (trim($datos['confirmacion']) !== $entidad->nombre) {
            throw ValidationException::withMessages(['confirmacion' => "Escribí {$entidad->nombre} para confirmar."]);
        }
        $cuentas = Entidades::eliminar($entidad, $this->intervencion($request));

        return back()->with('success', "Entidad «{$entidad->nombre}» eliminada".($cuentas > 0 ? " ({$cuentas} cuentas quedaron sin entidad)." : '.'));
    }

    /** Deshace un conteo de un recuento de stock: revierte su ajuste y el artículo vuelve a estar sin contar. */
    public function conteoDeshacer(Request $request, RecuentoStockItem $conteo): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        RecuentosAvatar::deshacerConteo($conteo, $this->intervencion($request));

        return back()->with('success', 'Conteo deshecho: el producto vuelve a estar sin contar.');
    }

    /** Elimina un recuento de stock entero: revierte los ajustes de todos sus conteos. */
    public function recuentoEliminar(Request $request, RecuentoStock $recuento): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'confirmacion' => ['required', 'string'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).', 'confirmacion.required' => 'Escribí ELIMINAR para confirmar.']);
        if (mb_strtoupper(trim($datos['confirmacion'])) !== 'ELIMINAR') {
            throw ValidationException::withMessages(['confirmacion' => 'Escribí ELIMINAR para confirmar.']);
        }
        $n = RecuentosAvatar::eliminar($recuento, $this->intervencion($request));

        return back()->with('success', "Recuento eliminado ({$n} conteos deshechos).");
    }

    /** Elimina una divisa con todo su historial de valores (ningún otro registro la usa). */
    public function proveedorEliminar(Request $request, Proveedor $proveedor): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'confirmacion' => ['required', 'string'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).', 'confirmacion.required' => "Escribí {$proveedor->nombre} para confirmar."]);
        if (mb_strtoupper(trim($datos['confirmacion'])) !== mb_strtoupper($proveedor->nombre)) {
            throw ValidationException::withMessages(['confirmacion' => "Escribí {$proveedor->nombre} para confirmar."]);
        }
        $vinculos = ProveedoresAvatar::eliminar($proveedor, $this->intervencion($request));
        // Desde la ficha del proveedor se vuelve a la lista: la ficha ya no existe.
        $destino = $request->query('volver') === 'lista' ? redirect()->route('panel.proveedores.index') : back();

        return $destino->with('success', "Proveedor {$proveedor->nombre} eliminado".($vinculos > 0 ? " ({$vinculos} artículos quedaron sin ese proveedor)." : '.'));
    }

    /** Lo que tiene una cuenta en cada base, para el modal de «Eliminar usuario». */
    public function usuarioUsos(Request $request, int $usuario): JsonResponse
    {
        $this->exigir($request);
        $u = User::on(ModoDemo::conexionReal())->findOrFail($usuario);
        UsuariosAvatar::exigirPermitido($request->user(), $u);
        $nombres = ['pasar' => 'pasa a la otra cuenta', 'nulo' => 'queda en blanco', 'borrar' => 'se borra'];

        return response()->json(collect(UsuariosAvatar::usos($u))->map(fn (array $filas) => array_map(fn (array $f) => [
            'tabla' => $f['tabla'], 'columna' => $f['columna'], 'cantidad' => $f['cantidad'], 'regla' => $f['regla'], 'texto' => $nombres[$f['regla']],
        ], $filas))->all());
    }

    /** Elimina una cuenta de usuario: sus registros pasan a otra cuenta elegida (en la real, la demo y la prueba). */
    public function usuarioEliminar(Request $request, int $usuario): RedirectResponse
    {
        $this->exigir($request);
        $u = User::on(ModoDemo::conexionReal())->findOrFail($usuario);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'confirmacion' => ['required', 'string'],
            'destino_id' => ['nullable', 'integer'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).', 'confirmacion.required' => "Escribí {$u->name} para confirmar."]);
        if (mb_strtoupper(trim($datos['confirmacion'])) !== mb_strtoupper(trim($u->name))) {
            throw ValidationException::withMessages(['confirmacion' => "Escribí {$u->name} para confirmar."]);
        }
        $destino = ! empty($datos['destino_id']) ? User::on(ModoDemo::conexionReal())->find((int) $datos['destino_id']) : null;
        $pasados = UsuariosAvatar::eliminar($u, $destino, $this->intervencion($request));

        return redirect()->route('panel.usuarios.index')->with('success', "Usuario {$u->name} eliminado"
            .($pasados > 0 ? ": {$pasados} registros pasaron a {$destino?->name}." : '.'));
    }

    public function divisaEliminar(Request $request, Divisa $divisa): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'confirmacion' => ['required', 'string'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).', 'confirmacion.required' => "Escribí {$divisa->codigo} para confirmar."]);
        if (mb_strtoupper(trim($datos['confirmacion'])) !== $divisa->codigo) {
            throw ValidationException::withMessages(['confirmacion' => "Escribí {$divisa->codigo} para confirmar."]);
        }
        $valores = DivisasAvatar::eliminar($divisa, $this->intervencion($request));

        return back()->with('success', "Divisa {$divisa->codigo} eliminada".($valores > 0 ? " con {$valores} valores del historial." : '.'));
    }

    /** Elimina un valor del historial de una divisa (si era el actual, pasa a valer el anterior). */
    public function cotizacionEliminar(Request $request, DivisaCotizacion $cotizacion): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        DivisasAvatar::eliminarValor($cotizacion, $this->intervencion($request));

        return back()->with('success', 'Valor eliminado del historial.');
    }

    /** Elimina un socio; si tiene aportes o retiros, pasan antes al socio elegido. */
    public function socioEliminar(Request $request, Socio $socio): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'confirmacion' => ['required', 'string'],
            'destino_id' => ['nullable', 'integer'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).', 'confirmacion.required' => "Escribí {$socio->nombre} para confirmar."]);
        if (trim($datos['confirmacion']) !== $socio->nombre) {
            throw ValidationException::withMessages(['confirmacion' => "Escribí {$socio->nombre} para confirmar."]);
        }
        $pasados = SociosAvatar::eliminar($socio, isset($datos['destino_id']) ? (int) $datos['destino_id'] : null, $this->intervencion($request));

        return back()->with('success', "Socio «{$socio->nombre}» eliminado".($pasados > 0 ? " ({$pasados} aportes o retiros pasados)." : '.'));
    }

    public function personaEliminar(Request $request, Personal $persona): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'confirmacion' => ['required', 'string'],
            'destino_id' => ['nullable', 'integer'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).', 'confirmacion.required' => "Escribí {$persona->nombre} para confirmar."]);
        if (trim($datos['confirmacion']) !== $persona->nombre) {
            throw ValidationException::withMessages(['confirmacion' => "Escribí {$persona->nombre} para confirmar."]);
        }
        $pasados = Personas::eliminar($persona, isset($datos['destino_id']) ? (int) $datos['destino_id'] : null, $this->intervencion($request));

        return back()->with('success', "«{$persona->nombre}» se eliminó".($pasados > 0 ? " ({$pasados} costos u horas pasados)." : '.'));
    }

    public function horasEditar(Request $request, PersonalHora $hora): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        Personas::corregirHoras($hora, $request->only('fecha', 'horas', 'nota', 'precio_hora'), $this->intervencion($request));

        return back()->with('success', 'Horas corregidas.');
    }

    public function horasEliminar(Request $request, PersonalHora $hora): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        Personas::quitarHoras($hora, $this->intervencion($request));

        return back()->with('success', 'Horas eliminadas.');
    }

    public function costoEditar(Request $request, CostoLaboral $costo): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        Personas::corregirCosto($costo, $request->only('personal_id', 'periodo', 'concepto', 'importe'), $this->intervencion($request));

        return back()->with('success', 'Costo corregido: el anterior quedó anulado.');
    }

    public function moduloImporte(Request $request, OrdenRepuesto $repuesto): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450'], 'importe' => ['required', 'string', 'max:20']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        ModulosAvatar::corregir($repuesto, Dinero::desdeEntrada($request->input('importe')) ?? '0.00', $this->intervencion($request));

        return back()->with('success', 'Importe corregido.');
    }

    /** Corregir una carga de Clini: se revierte lo que movió y vuelve a ser un borrador. */
    public function cliniReabrir(Request $request, CliniCarga $carga): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        CliniCargasAvatar::reabrir($carga, $this->intervencion($request));

        return back()->with('success', 'La carga vuelve a ser un borrador: corregila y confirmala otra vez.');
    }

    public function cliniEliminar(Request $request, CliniCarga $carga): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        CliniCargasAvatar::eliminar($carga, $this->intervencion($request));

        return redirect()->route('panel.clini.index')->with('success', 'Carga eliminada.');
    }

    public function importadorReabrir(Request $request, PedidoImportador $pedido): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        PedidosImportadorAvatar::reabrir($pedido, $this->intervencion($request));

        return back()->with('success', 'El pedido vuelve a «Enviado»: lo que había llegado salió del stock.');
    }

    public function importadorEliminar(Request $request, PedidoImportador $pedido): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        PedidosImportadorAvatar::eliminar($pedido, $this->intervencion($request));

        return redirect()->route('panel.compras.importadores.index')->with('success', 'Pedido eliminado.');
    }

    public function cuentaTipo(Request $request, CuentaFinanciera $cuenta): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:450'],
            'tipo' => ['required', 'string'],
            'medio' => ['required', 'string'],
        ], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        CuentasFinancieras::cambiarTipo($cuenta, $datos['tipo'], $datos['medio'], $this->intervencion($request));

        return back()->with('success', "Cuenta «{$cuenta->nombre}»: tipo y medio cambiados.");
    }

    public function cuentaDesactivar(Request $request, CuentaFinanciera $cuenta): RedirectResponse
    {
        $this->exigir($request);
        $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:450']], ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).']);
        CuentasFinancieras::desactivar($cuenta, $this->intervencion($request));

        return back()->with('success', "Cuenta «{$cuenta->nombre}» desactivada con su saldo.");
    }

    public function eliminar(Request $request, string $modulo, int $id): RedirectResponse
    {
        $this->exigir($request);
        $base = $this->base($modulo, $id);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:500'], 'confirmacion' => ['required', 'string']]);
        if (trim($datos['confirmacion']) !== $base->numero) {
            throw ValidationException::withMessages(['confirmacion' => "Escribí {$base->numero} para confirmar."]);
        }
        Papelera::eliminar($base, $this->intervencion($request));

        return redirect()->route('panel.avatar.index')->with('success', "{$base->numero} quedó en la papelera.");
    }

    public function restaurar(Request $request, string $modulo, int $id): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        $base = ModoAvatar::base($modulo, $id);
        Papelera::restaurar($base, $this->intervencion($request));

        return back()->with('success', "{$base->numero} se recuperó de la papelera.");
    }

    public function deshacer(Request $request, int $intervencion): RedirectResponse
    {
        $this->exigir($request);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:450'], 'forzar' => ['boolean']]);
        $x = AvatarIntervencion::query()->findOrFail($intervencion);
        Edicion::deshacer($x, $this->intervencion($request, $x->id), (bool) ($datos['forzar'] ?? false));

        return back()->with('success', 'Se recuperó el valor anterior.');
    }

    private function exigir(Request $request): void
    {
        abort_unless(ModoAvatar::activo($request->user()), 403, 'El MODO AVATAR está apagado o no tenés acceso.');
    }

    /** Motivo y confirmaciones del pedido (el motivo ya está validado). */
    private function intervencion(Request $request, ?int $recuperaId = null): Intervencion
    {
        return new Intervencion($request->user(), (string) $request->input('motivo'), $recuperaId, $request->boolean('confirma_saldo'), $request->boolean('confirma_cargo'), $request->boolean('revertir_cobros'));
    }

    /** Solo lo que no está en la papelera. */
    private function base(string $modulo, int $id): OrdenReparacion|Venta
    {
        $base = ModoAvatar::base($modulo, $id);
        abort_if($base->avatar_eliminada_at !== null, 404);

        return $base;
    }

    /** @return list<array<string, mixed>> */
    private function importes(OrdenReparacion|Venta $base): array
    {
        $docs = $base instanceof Venta ? collect([$base]) : $base->cotizaciones()->whereNotIn('estado', ['reemplazada', 'rechazada'])->get();

        return $docs->map(fn ($d) => [
            'id' => $d->id,
            'titulo' => $d instanceof Venta ? 'Venta' : "Presupuesto v{$d->version} · ".(OrdenCotizacion::ESTADOS[$d->estado] ?? $d->estado),
            'descuento' => Dinero::normalizar($d->getRawOriginal('descuento')),
            'total' => Dinero::normalizar($d->getRawOriginal('total')),
            'lineas' => $d->detalles()->get()->map(fn ($l) => ['id' => $l->id, 'descripcion' => $l->descripcion, 'cantidad' => (string) +$l->cantidad,
                'precio' => Dinero::normalizar($l->getRawOriginal('precio_unitario'))])->values(),
        ])->values()->all();
    }

    private static function hora(mixed $fecha): string
    {
        return Carbon::parse($fecha, 'UTC')->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i');
    }

    /** @return array<string, mixed> */
    private static function fila(AvatarIntervencion $x): array
    {
        $texto = fn (?array $v) => match (true) {
            $v === null => null,
            isset($v['total']) => Dinero::formatear($v['total']),
            isset($v['importe']) => Dinero::formatear($v['importe']),
            array_key_exists('valor', $v) => $v['texto'] ?? null,
            isset($v['texto']) => $v['texto'],
            default => null,
        };

        return [
            'id' => $x->id, 'fecha' => self::hora($x->created_at), 'usuario' => $x->usuario, 'entorno' => $x->entorno, 'modulo' => $x->modulo, 'modulo_id' => $x->modulo_id,
            'referencia' => $x->referencia, 'operacion' => AvatarIntervencion::OPERACIONES[$x->operacion] ?? $x->operacion,
            'campo' => match ($x->operacion) {
                'editar' => Edicion::etiquetaDe($x->entidad, $x->campo), 'reversion', 'gasto_editar', 'cobro_huerfano', 'caja_eliminar', 'caja_recuperar', 'caja_cuenta',
                'cuenta_eliminar', 'cuenta_tipo', 'cuenta_desactivar', 'socio_eliminar', 'entidad_eliminar', 'divisa_eliminar', 'cotizacion_eliminar', 'conteo_deshacer', 'recuento_eliminar', 'proveedor_eliminar', 'usuario_eliminar',
                'persona_eliminar', 'horas_editar', 'horas_eliminar', 'costo_editar', 'modulo_importe' => $x->campo, default => null
            },
            'anterior' => $texto($x->anterior), 'nuevo' => $x->operacion === 'reversion' ? 'Revertido' : $texto($x->nuevo),
            'motivo' => $x->motivo, 'recupera_id' => $x->recupera_id,
        ];
    }
}
