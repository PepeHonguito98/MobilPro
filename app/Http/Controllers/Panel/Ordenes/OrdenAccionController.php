<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\Dispositivo;
use App\Models\MedioPago;
use App\Models\OrdenAdjunto;
use App\Models\OrdenCotizacion;
use App\Models\OrdenNota;
use App\Models\OrdenPago;
use App\Models\OrdenPrueba;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\TipoTrabajo;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Excedente;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Finanzas\Transferencias;
use App\Support\Ordenes\CierreSinReparacion;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\DatosProtegidos;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\Pactos;
use App\Support\Ordenes\Reingresos;
use App\Support\Ordenes\RelojOrden;
use App\Support\Ordenes\TallerOrden;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\TiposEquipo;
use App\Support\Ordenes\VerificacionEquipo;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Ventas\RegistroVentas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Acciones sobre una orden desde su ficha. Valida el formulario y delega las reglas en
 * App\Support\Ordenes. Todo lo que cuelga de una orden (cotización, repuesto, foto) se
 * comprueba contra la orden de la URL: uno de otra orden da 404.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class OrdenAccionController extends Controller
{
    public function estado(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'estado' => ['required', Rule::in(array_keys(OrdenReparacion::ESTADOS))],
            'observacion' => ['nullable', 'string', 'max:2000'],
            'excepcion' => ['boolean'],
        ]);
        FlujoOrden::cambiar($orden, $datos['estado'], $datos['observacion'] ?? null, $request->user(), (bool) ($datos['excepcion'] ?? false));

        return back()->with('success', 'Estado actualizado: '.OrdenReparacion::ESTADOS[$datos['estado']].'.');
    }

    /**
     * Técnico asignado y fecha estimada de entrega. Etapa 17A: cambiar el técnico exige
     * «ordenes.asignar» y solo acepta técnicos activos (Tecnicos::asignar, con historial).
     */
    public function datos(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'tecnico_id' => ['nullable', 'integer'],
            // Etapa 15: con hora (o solo el día, como antes).
            'fecha_estimada' => ['nullable', 'regex:/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);
        if ($request->exists('tecnico_id')) {
            $nuevo = isset($datos['tecnico_id']) ? (int) $datos['tecnico_id'] : null;
            if ($nuevo !== $orden->tecnico_id) {
                abort_unless($request->user()->can('ordenes.asignar'), 403);
                Tecnicos::asignar($orden, $nuevo, $request->user(), $datos['motivo'] ?? null);
            }
        }
        if ($request->exists('fecha_estimada')) {
            // Etapa 22: con historial (el del pacto, que ya registra la fecha estimada).
            $valor = $datos['fecha_estimada'] ?? null;
            $valor = $valor === null ? null : (strlen($valor) === 10 ? $valor.' 00:00:00' : str_replace('T', ' ', $valor).':00');
            Pactos::actualizar($orden, ['fecha_estimada' => $valor], $request->user(), null, $datos['motivo'] ?? null);
        }

        return back()->with('success', 'Datos de la orden actualizados.');
    }

    /** Tipos de trabajo / falla principal (etapa 13). No toca la falla declarada ni el diagnóstico. */
    public function tiposTrabajo(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'tipos_trabajo' => ['array', 'max:6'],
            'tipos_trabajo.*' => ['integer', 'exists:tipos_trabajo,id'],
            'tipos_detalle' => ['nullable', 'array'],
            'tipos_detalle.*' => ['nullable', 'string', 'max:255'],
        ]);
        $actuales = $orden->tiposTrabajo()->pluck('tipos_trabajo.id');
        // P01d: se conserva la aclaración de cada tipo (antes se perdía al cambiar); «Otro» se edita.
        $previos = $orden->tiposTrabajo()->get()->mapWithKeys(fn ($t) => [$t->id => $t->pivot->detalle])->all();
        $nuevos = collect($datos['tipos_detalle'] ?? [])->map(fn ($v) => is_string($v) && trim($v) !== '' ? trim($v) : null)->all();
        // Se pueden quitar tipos inactivos que ya tenía, pero no agregar nuevos inactivos.
        $validos = TipoTrabajo::query()->whereIn('id', $datos['tipos_trabajo'] ?? [])
            ->where(fn ($q) => $q->where('activo', true)->orWhereIn('id', $actuales))->pluck('id');
        // Etapa 22: el cambio queda en el historial (antes no dejaba registro).
        $texto = fn ($ids) => TipoTrabajo::query()->whereIn('id', $ids)->orderBy('orden')->pluck('nombre')->implode(', ') ?: null;
        $antes = $texto($actuales);
        $orden->tiposTrabajo()->sync($validos->mapWithKeys(fn ($id) => [$id => [
            'detalle' => array_key_exists($id, $nuevos) || array_key_exists((string) $id, $nuevos) ? ($nuevos[$id] ?? $nuevos[(string) $id] ?? null) : ($previos[$id] ?? null),
        ]])->all());
        DatosProtegidos::registrarCambio($orden, 'tipos_trabajo', $antes, $texto($validos), $request->user());

        return back()->with('success', 'Tipo de trabajo actualizado.');
    }

    /** Vincula un modelo del catálogo a una orden recibida como «no catalogado». */
    public function dispositivo(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'dispositivo_id' => ['required', 'integer', 'exists:dispositivos,id'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);
        $d = Dispositivo::with('marca')->findOrFail($datos['dispositivo_id']);
        // Etapa 22: con historial y respetando quién fijó el modelo (si tiene más nivel, se pide).
        $r = DatosProtegidos::cambiar($orden, 'dispositivo_id', $d->id, $request->user(), $datos['motivo'] ?? null);

        return back()->with('success', match ($r['resultado']) {
            'solicitud' => 'El modelo lo fijó alguien con más autoridad: tu cambio quedó como solicitud de aprobación.',
            'sin_cambios' => 'La orden ya tenía ese modelo.',
            default => 'Modelo vinculado: '.Dispositivo::nombreVisible($d->marca->nombre, $d->modelo).'.',
        });
    }

    /** Etapa 22: cambio de un dato protegido (se aplica o se pide aprobación según la autoría). */
    public function datoProtegido(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'campo' => ['required', 'string', Rule::in(array_keys(DatosProtegidos::CAMPOS))],
            'valor' => ['nullable'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);
        $r = DatosProtegidos::cambiar($orden, $datos['campo'], $request->input('valor'), $request->user(), $datos['motivo'] ?? null);
        $etiqueta = DatosProtegidos::etiqueta($datos['campo']);

        return back()->with('success', match ($r['resultado']) {
            'solicitud' => "«{$etiqueta}» requiere aprobación: tu cambio quedó como solicitud pendiente.",
            'sin_cambios' => 'No había cambios para guardar.',
            default => "«{$etiqueta}» actualizado.",
        });
    }

    /** Etapa 22: fallas del catálogo de la orden (dato con historial; el texto del cliente no se toca). */
    public function fallas(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        Etapa22::exigir();
        abort_unless($request->user()->can('ordenes.editar') || $request->user()->can('ordenes.trabajar'), 403);
        if (in_array($orden->estado, ['entregado', 'cancelado'], true)) {
            return back()->withErrors(['fallas' => 'La orden está cerrada.']);
        }
        $datos = $request->validate(['fallas' => ['present', 'array', 'max:10'], 'fallas.*' => ['integer']]);
        TiposEquipo::guardarFallas($orden, $datos['fallas'], $request->user());

        return back()->with('success', 'Fallas actualizadas.');
    }

    /** Etapa 22: observación interna (solo se agregan; quedan con autor y fecha). */
    public function nota(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        Etapa22::exigir();
        abort_unless($request->user()->can('ordenes.editar') || $request->user()->can('ordenes.trabajar'), 403);
        $datos = $request->validate(['texto' => ['required', 'string', 'min:2', 'max:2000']], ['texto.required' => 'Escribí la observación.']);
        OrdenNota::create(['orden_id' => $orden->id, 'user_id' => $request->user()->id, 'texto' => trim($datos['texto']), 'created_at' => now()]);

        return back()->with('success', 'Observación agregada.');
    }

    public function diagnostico(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'diagnostico' => ['required', 'string', 'min:3', 'max:5000'],
            'falla_encontrada' => ['nullable', 'string', 'max:5000'],
            'causa_probable' => ['nullable', 'string', 'max:5000'],
            'mediciones' => ['nullable', 'string', 'max:5000'],
            'procedimiento' => ['nullable', 'string', 'max:5000'],
            'repuestos_necesarios' => ['nullable', 'string', 'max:5000'],
            'observaciones' => ['nullable', 'string', 'max:5000'],
            'tecnico_id' => ['nullable', 'integer'],
            'confirmar_equipo' => ['nullable', 'boolean'],
        ]);
        $confirmar = (bool) ($datos['confirmar_equipo'] ?? false);
        unset($datos['confirmar_equipo']);
        TallerOrden::diagnosticar($orden, array_filter($datos, fn ($v) => $v !== null && $v !== ''), $request->user());
        // P01b: quien diagnostica tiene el equipo en la mano: puede confirmar sus datos en el mismo
        // paso (antes era un paso aparte, requisito para enviar la cotización). Un modelo «a
        // confirmar» no se confirma así: se elige primero el modelo.
        $orden->refresh();
        if ($confirmar && Correcciones::migrada() && $request->user()->can('ordenes.trabajar') && ! VerificacionEquipo::verificado($orden)
            && ! ($orden->dispositivo_id === null && $orden->equipo_no_catalogado === OrdenReparacion::MODELO_A_CONFIRMAR)) {
            VerificacionEquipo::confirmar($orden, $request->user());
        }

        return back()->with('success', 'Diagnóstico guardado.');
    }

    public function reparacion(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'reparacion_trabajo' => ['nullable', 'string', 'max:5000'],
            'reparacion_inicio' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'reparacion_fin' => ['nullable', 'date_format:Y-m-d\TH:i', 'after_or_equal:reparacion_inicio'],
            // Correcciones funcionales: los minutos se calculan con el reloj automático (no se cargan a mano).
            'reparacion_minutos' => Correcciones::migrada() ? ['prohibited'] : ['nullable', 'integer', 'min:0', 'max:100000'],
            'reparacion_observaciones' => ['nullable', 'string', 'max:5000'],
            'reparacion_tecnico_id' => ['nullable', 'integer'],
        ]);
        // Etapa 17A: quien figura como autor de la reparación tiene que ser un técnico activo.
        if (isset($datos['reparacion_tecnico_id']) && (int) $datos['reparacion_tecnico_id'] !== $orden->reparacion_tecnico_id) {
            Tecnicos::exigirTecnico((int) $datos['reparacion_tecnico_id'], 'reparacion_tecnico_id');
        }
        if (($minutos = RelojOrden::minutosTrabajados($orden)) !== null) {
            $datos['reparacion_minutos'] = $minutos;
        }
        // P01b: el formulario básico solo pide el trabajo. Inicio y técnico salen de lo que el
        // sistema ya sabe (la toma de la orden y su responsable); el fin lo pone «Cerrar orden».
        // Si se envían (sección «Corregir datos»), valen los enviados.
        if (filled($datos['reparacion_trabajo'] ?? null)) {
            if (! array_key_exists('reparacion_inicio', $datos) && $orden->reparacion_inicio === null) {
                $datos['reparacion_inicio'] = $orden->toma_at ?? now();
            }
            if (! array_key_exists('reparacion_tecnico_id', $datos) && $orden->reparacion_tecnico_id === null) {
                $autor = $orden->tecnico_id ?? (Tecnicos::puedeTomar($request->user()) ? $request->user()->id : null);
                if ($autor !== null) {
                    $datos['reparacion_tecnico_id'] = $autor;
                }
            }
        }
        TallerOrden::guardarReparacion($orden, $datos);

        return back()->with('success', 'Datos de la reparación guardados.');
    }

    public function cotizacion(Request $request, OrdenReparacion $orden, ?OrdenCotizacion $cotizacion = null): RedirectResponse
    {
        if ($cotizacion) {
            self::pertenece($cotizacion, $orden);
        }
        $request->merge([
            'descuento' => Dinero::desdeEntrada($request->input('descuento') ?: '0') ?? $request->input('descuento'),
            'sena' => Dinero::desdeEntrada($request->input('sena') ?: '0') ?? $request->input('sena'),
            'lineas' => collect((array) $request->input('lineas', []))->map(fn ($l) => is_array($l) ? [
                'tipo' => $l['tipo'] ?? null,
                'descripcion' => is_string($l['descripcion'] ?? null) ? trim($l['descripcion']) : null,
                'cantidad' => Dinero::desdeEntrada($l['cantidad'] ?? '') ?? ($l['cantidad'] ?? null),
                'precio_unitario' => Dinero::desdeEntrada($l['precio_unitario'] ?? '') ?? ($l['precio_unitario'] ?? null),
            ] : $l)->all(),
        ]);
        $datos = $request->validate([
            'lineas' => ['required', 'array', 'min:1', 'max:50'],
            'lineas.*.tipo' => ['required', Rule::in(array_keys(OrdenCotizacion::TIPOS_LINEA))],
            'lineas.*.descripcion' => ['required', 'string', 'max:200'],
            'lineas.*.cantidad' => ['required', 'regex:/^\d{1,8}\.\d{2}$/', 'not_in:0.00'],
            'lineas.*.precio_unitario' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
            'descuento' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
            'sena' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
            'fecha' => ['required', 'date_format:Y-m-d'],
            'vencimiento' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ], [
            'lineas.required' => 'Agregá al menos un concepto.',
            'lineas.*.cantidad.regex' => 'Cantidad no válida.',
            'lineas.*.cantidad.not_in' => 'La cantidad no puede ser cero.',
            'lineas.*.precio_unitario.regex' => 'Precio no válido (ej.: 15000 o 15000,50).',
        ]);
        Cotizaciones::guardarBorrador($orden, $cotizacion, $datos, $request->user());

        return back()->with('success', $cotizacion ? 'Cotización actualizada.' : 'Cotización creada (borrador).');
    }

    public function marcarCotizacion(Request $request, OrdenReparacion $orden, OrdenCotizacion $cotizacion): RedirectResponse
    {
        self::pertenece($cotizacion, $orden);
        $datos = $request->validate(['estado' => ['required', Rule::in(['enviada', 'pendiente'])]]);
        Cotizaciones::marcar($cotizacion, $datos['estado'], $request->user());

        return back()->with('success', 'Cotización: '.OrdenCotizacion::ESTADOS[$datos['estado']].'.');
    }

    public function decidirCotizacion(Request $request, OrdenReparacion $orden, OrdenCotizacion $cotizacion): RedirectResponse
    {
        self::pertenece($cotizacion, $orden);
        $importe = $request->input('importe_autorizado');
        $request->merge(['importe_autorizado' => $importe === null || $importe === '' ? null : (Dinero::desdeEntrada($importe) ?? $importe)]);
        $datos = $request->validate([
            'decision' => ['required', Rule::in(['aprobada', 'rechazada'])],
            'fecha' => ['required', 'date_format:Y-m-d\TH:i'],
            'medio' => ['required', Rule::in(array_keys(OrdenCotizacion::MEDIOS_AUTORIZACION))],
            'importe_autorizado' => ['nullable', 'regex:/^\d{1,12}\.\d{2}$/'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);
        Cotizaciones::decidir($cotizacion, $datos, $request->user());

        return back()->with('success', $datos['decision'] === 'aprobada' ? 'Cotización aprobada: se registró el cargo en la cuenta corriente.' : 'Cotización rechazada.');
    }

    public function nuevaVersion(Request $request, OrdenReparacion $orden, OrdenCotizacion $cotizacion): RedirectResponse
    {
        self::pertenece($cotizacion, $orden);
        $nueva = Cotizaciones::nuevaVersion($cotizacion, $request->user());

        return back()->with('success', "Se creó la versión v{$nueva->version} (borrador). Al aprobarla, reemplaza a la v{$cotizacion->version}.");
    }

    public function repuesto(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'articulo_inventario_id' => ['nullable', 'integer', 'exists:articulos_inventario,id'],
            'descripcion' => ['nullable', 'required_without:articulo_inventario_id', 'string', 'max:200'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:100'],
            // Complemento P01: proveedor opcional.
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id'],
            // Pedido para pruebas: sale del stock, pero no cuenta en el costo de la orden hasta confirmarlo.
            'prueba' => ['nullable', 'boolean'],
            // Costo del repuesto que no está en el inventario (solo quien ve importes o costos).
            'costo' => ['nullable', 'string', 'max:20'],
        ], ['descripcion.required_without' => 'Elegí un artículo del inventario o describí el repuesto.',
            'proveedor_id.exists' => 'El proveedor elegido ya no existe: elegí otro o dejalo vacío.']);
        $datos['prueba'] = (bool) ($datos['prueba'] ?? false);
        $puedeCosto = DatosEconomicos::mostrarImportes($request->user()) || $request->user()->can('finanzas.costos');
        $costo = $datos['costo'] ?? null;
        unset($datos['costo']);
        if ($puedeCosto && $costo !== null && $costo !== '' && empty($datos['articulo_inventario_id'])) {
            $datos['costo'] = Dinero::desdeEntrada($costo)
                ?? throw ValidationException::withMessages(['costo' => 'Escribí el costo con números, por ejemplo 15000 o 15000,50.']);
            if (Dinero::comparar($datos['costo'], '0') < 0) {
                throw ValidationException::withMessages(['costo' => 'El costo no puede ser negativo.']);
            }
        }
        TallerOrden::usarRepuesto($orden, $datos, $request->user());

        $stock = ! empty($datos['articulo_inventario_id']) ? ' y descontado del stock' : '';

        return back()->with('success', $datos['prueba'] ? "Repuesto pedido para pruebas{$stock}. Si funciona, confirmalo desde la orden." : "Repuesto registrado{$stock}.");
    }

    /** Repuesto en prueba que funcionó: queda registrado y cuenta en el costo de la orden. */
    public function confirmarRepuesto(Request $request, OrdenReparacion $orden, OrdenRepuesto $repuesto): RedirectResponse
    {
        self::pertenece($repuesto, $orden);
        TallerOrden::confirmarRepuesto($repuesto, $request->user());

        return back()->with('success', 'Repuesto registrado en la orden: su costo cuenta en la reparación.');
    }

    /** Repuesto que falló o quedó dañado: se da de baja (no vuelve al stock). */
    public function bajaRepuesto(Request $request, OrdenReparacion $orden, OrdenRepuesto $repuesto): RedirectResponse
    {
        self::pertenece($repuesto, $orden);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:255'], 'al_proveedor' => ['boolean']],
            ['motivo.required' => 'Explicá por qué se da de baja.', 'motivo.min' => 'Explicá por qué se da de baja (mínimo 5 caracteres).']);
        TallerOrden::bajaRepuesto($repuesto, $datos['motivo'], $request->user(), (bool) ($datos['al_proveedor'] ?? false));

        return back()->with('success', ($datos['al_proveedor'] ?? false)
            ? 'Repuesto dado de baja y apartado para devolver al proveedor (se ve en Faltantes).'
            : 'Repuesto dado de baja: no vuelve al stock y no cuenta en el costo de la orden.');
    }

    public function devolverRepuesto(Request $request, OrdenReparacion $orden, OrdenRepuesto $repuesto): RedirectResponse
    {
        self::pertenece($repuesto, $orden);
        $datos = $request->validate(['motivo' => ['nullable', 'string', 'max:255']]);
        TallerOrden::devolverRepuesto($repuesto, $datos['motivo'] ?? null, $request->user());

        return back()->with('success', 'Repuesto devuelto'.($repuesto->articulo_inventario_id ? ': el stock se reintegró.' : '.'));
    }

    public function pruebas(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'pruebas' => ['required', 'array', 'min:1', 'max:40'],
            'pruebas.*.prueba' => ['required', 'string', 'max:120'],
            'pruebas.*.resultado' => ['required', Rule::in(array_keys(OrdenPrueba::RESULTADOS))],
            'pruebas.*.observacion' => ['nullable', 'string', 'max:255'],
        ]);
        TallerOrden::registrarPruebas($orden, $datos['pruebas'], $request->user());

        return back()->with('success', 'Control de calidad registrado.');
    }

    public function adjuntos(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'fotos' => ['required', 'array', 'min:1', 'max:10'],
            'fotos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'etapa' => ['required', Rule::in(['ingreso', 'reparacion', 'entrega'])],
        ], ['fotos.*.image' => 'Solo se aceptan fotos (JPG, PNG o WEBP).', 'fotos.*.max' => 'Cada foto puede pesar hasta 8 MB.']);
        TallerOrden::adjuntar($orden, $datos['fotos'], $datos['etapa'], $request->user());

        return back()->with('success', count($datos['fotos']) === 1 ? 'Foto agregada.' : count($datos['fotos']).' fotos agregadas.');
    }

    /** Sirve una foto del disco privado (solo con sesión y solo si es de esta orden). */
    public function verAdjunto(OrdenReparacion $orden, OrdenAdjunto $adjunto): StreamedResponse
    {
        self::pertenece($adjunto, $orden);
        abort_unless(Storage::disk('local')->exists($adjunto->ruta), 404);

        return Storage::disk('local')->response($adjunto->ruta, $adjunto->nombre_original, ['Cache-Control' => 'private, no-cache']);
    }

    public function pago(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        // Etapa 17A: un pago puede combinar medios (pagos[]) o ser uno solo (importe + medio).
        // Correcciones funcionales: seña o pago, con recargo del medio y sin superar el saldo.
        $datos = $request->validate([
            'tipo' => ['nullable', Rule::in(array_keys(OrdenPago::TIPOS))],
            'token' => ['nullable', 'string', 'size:40'],
            'observaciones' => ['nullable', 'string', 'max:255'],
            // Pago mayor que el saldo: vuelto en efectivo o a cuenta del cliente (Excedente).
            'excedente' => ['nullable', Rule::in(array_keys(Excedente::DESTINOS))],
        ]);
        $pagos = self::pagos($request, 'importe', 'medio', true);
        TallerOrden::registrarPagos($orden, $pagos, $request->user(), $datos['tipo'] ?? null, $datos['token'] ?? null, $datos['observaciones'] ?? null, $datos['excedente'] ?? null);
        $tipo = ($datos['tipo'] ?? null) === 'sena' ? 'Seña registrada' : 'Pago registrado';

        return back()->with('success', count($pagos) > 1 ? "{$tipo} (combinado)." : "{$tipo}: ya se ve en la caja y en la cuenta corriente del cliente.");
    }

    public function devolucionDinero(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $request->merge(['importe' => Dinero::desdeEntrada($request->input('importe')) ?? $request->input('importe')]);
        $datos = $request->validate([
            'importe' => ['required', 'regex:/^\d{1,12}\.\d{2}$/', 'not_in:0.00'],
            'motivo' => ['nullable', 'string', 'max:255'],
            // Etapa 17A: por dónde sale el dinero (efectivo, transferencia…).
            'medio' => ['required', Rule::in(MedioPago::claves())],
            // D1: de qué cuenta sale (vacío = la por defecto del medio). Caja controla que sea del medio.
            'cuenta_financiera_id' => ['nullable', 'integer'],
        ], ['medio.required' => 'Elegí por qué medio se devuelve el dinero.']);
        TallerOrden::devolverDinero($orden, $datos['importe'], $datos['motivo'] ?? null, $request->user(), $datos['medio'],
            isset($datos['cuenta_financiera_id']) ? (int) $datos['cuenta_financiera_id'] : null);

        return back()->with('success', 'Devolución registrada.');
    }

    /**
     * Reingreso por garantía: reabre la MISMA orden entregada (no crea otra), con el motivo que
     * informa el cliente. El historial anterior se conserva (Support\Ordenes\Reingresos).
     */
    public function reingreso(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:2000']], [
            'motivo.required' => 'Escribí el motivo del reingreso (qué informa el cliente).',
            'motivo.min' => 'Escribí el motivo del reingreso (qué informa el cliente).',
        ]);
        $reingreso = Reingresos::reabrir($orden, $datos['motivo'], $request->user());

        return back()->with('success', "Orden {$orden->numero} reabierta: reingreso por garantía N.º {$reingreso->numero}. Queda pendiente para el técnico.");
    }

    public function entrega(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $pago = $request->input('pago_importe');
        $cobrar = $request->input('cobrar_cierre');
        $request->merge([
            'pago_importe' => $pago === null || $pago === '' ? null : (Dinero::desdeEntrada($pago) ?? $pago),
            'cobrar_cierre' => $cobrar === null || $cobrar === '' ? null : (Dinero::desdeEntrada((string) $cobrar) ?? $cobrar),
        ]);
        $datos = $request->validate([
            'retirado_por' => ['required', 'string', 'max:150'],
            'retirado_documento' => ['nullable', 'string', 'max:30'],
            // P01 v2: el estado al entregar es opcional; lo único obligatorio (además de quién retira) es la conformidad.
            'estado_final' => ['nullable', 'string', 'max:5000'],
            'trabajos_realizados' => ['nullable', 'string', 'max:5000'],
            'garantia_dias' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'garantia_alcance' => ['nullable', 'string', 'max:2000'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'conformidad' => ['accepted'],
            // Además de vuelto o a cuenta, al entregar se puede corregir el precio de la orden.
            'excedente' => ['nullable', Rule::in([...array_keys(Excedente::DESTINOS), Excedente::CORREGIR_PRECIO])],
            // O2: orden cancelada o sin reparación. Cuánto se cobra (si tenía precio aprobado) y qué se hace con lo a favor.
            'cobrar_cierre' => ['nullable', 'regex:/^\d{1,12}\.\d{2}$/'],
            'favor' => ['nullable', Rule::in(array_keys(CierreSinReparacion::DESTINOS))],
            'favor_medio' => ['nullable', Rule::in(MedioPago::claves())],
            'favor_cuenta_id' => ['nullable', 'integer'],
        ], [
            'cobrar_cierre.regex' => 'Escribí un importe válido.',
            'retirado_por.required' => 'Indicá quién retira el equipo.',
            'conformidad.accepted' => 'Confirmá que el cliente revisó el equipo y está conforme.',
        ]);
        // P01 v2: los trabajos realizados son los que registró el técnico (TallerOrden toma reparacion_trabajo).
        if (filled($orden->reparacion_trabajo)) {
            $datos['trabajos_realizados'] = null;
        }
        $datos['pagos'] = self::pagos($request, 'pago_importe', 'pago_medio', false);
        // Etapa 16A: entregar y cobrar son permisos distintos (el asistente entrega sin cobrar).
        if ($datos['pagos'] !== [] && ! $request->user()->can('ordenes.cobrar')) {
            throw ValidationException::withMessages(['pago_importe' => 'No tenés permiso para registrar cobros. Entregá sin cobro o pedile a quien cobra que lo registre.']);
        }
        TallerOrden::entregar($orden, $datos, $request->user());

        return back()->with('success', 'Equipo entregado. Ya podés imprimir el comprobante de entrega.');
    }

    /**
     * Pagos de una orden (etapa 17A): lista «pagos» [{medio, importe}] para combinar medios,
     * o un solo pago con los campos de siempre. Sin medio válido no se registra nada.
     *
     * @return list<array{medio: string, importe: string}>
     */
    private static function pagos(Request $request, string $campoImporte, string $campoMedio, bool $obligatorio): array
    {
        $lista = $request->input('pagos');
        if (! is_array($lista)) {
            $importe = $request->input($campoImporte);
            $lista = $importe === null || $importe === '' ? [] : [['importe' => $importe, 'medio' => $request->input($campoMedio, 'efectivo')]];
            $prefijo = null;
        } else {
            $prefijo = 'pagos';
        }
        $lista = collect($lista)->map(fn ($p) => is_array($p) ? [
            'medio' => $p['medio'] ?? null,
            'importe' => Dinero::desdeEntrada($p['importe'] ?? null) ?? ($p['importe'] ?? null),
            // Cuenta financiera donde entra el dinero (opcional; Caja la valida contra el medio).
            'cuenta_financiera_id' => filter_var($p['cuenta_financiera_id'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
            // Con transferencia: «llego» o «despues» (Transferencias, obligatorio).
            'llegada' => isset(Transferencias::LLEGADAS[$p['llegada'] ?? '']) ? $p['llegada'] : null,
        ] : ['medio' => null, 'importe' => null, 'cuenta_financiera_id' => null, 'llegada' => null])->filter(fn ($p) => $p['importe'] !== null && $p['importe'] !== '' && $p['importe'] !== '0.00');
        // El error de la elección va a la línea que se ve (índice original, antes de quitar las vacías).
        if ($prefijo === null) {
            $llegada = $request->input('llegada');
            $lista = $lista->map(fn ($p) => ['llegada' => isset(Transferencias::LLEGADAS[$llegada ?? '']) ? $llegada : null] + $p);
        }
        Transferencias::exigirEleccion($lista, $prefijo ?? 'pagos');
        $lista = $lista->values();

        if ($lista->isEmpty() && $obligatorio) {
            throw ValidationException::withMessages([$campoImporte => 'Escribí el importe del pago.']);
        }
        // La billetera del cliente («saldo») también paga una orden (PagosOrden la valida).
        $claves = [...MedioPago::claves(), RegistroVentas::MEDIO_SALDO];
        foreach ($lista as $i => $p) {
            [$campoI, $campoM] = $prefijo ? ["pagos.{$i}.importe", "pagos.{$i}.medio"] : [$campoImporte, $campoMedio];
            if (! is_string($p['importe']) || ! preg_match('/^\d{1,12}\.\d{2}$/', $p['importe'])) {
                throw ValidationException::withMessages([$campoI => 'Escribí un importe válido.']);
            }
            if (! in_array($p['medio'], $claves, true)) {
                throw ValidationException::withMessages([$campoM => 'Elegí un medio de pago válido.']);
            }
        }
        if ($lista->count() > 6) {
            throw ValidationException::withMessages(['pagos' => 'Un pago combina como máximo 6 medios.']);
        }

        return $lista->all();
    }

    /** Un registro de otra orden no se puede usar desde esta URL. */
    private static function pertenece(Model $hijo, OrdenReparacion $orden): void
    {
        abort_unless((int) $hijo->getAttribute('orden_id') === $orden->id, 404);
    }
}
