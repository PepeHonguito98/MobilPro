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
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\DatosProtegidos;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\Pactos;
use App\Support\Ordenes\RelojOrden;
use App\Support\Ordenes\TallerOrden;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\TiposEquipo;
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
        ]);
        $actuales = $orden->tiposTrabajo()->pluck('tipos_trabajo.id');
        // Se pueden quitar tipos inactivos que ya tenía, pero no agregar nuevos inactivos.
        $validos = TipoTrabajo::query()->whereIn('id', $datos['tipos_trabajo'] ?? [])
            ->where(fn ($q) => $q->where('activo', true)->orWhereIn('id', $actuales))->pluck('id');
        // Etapa 22: el cambio queda en el historial (antes no dejaba registro).
        $texto = fn ($ids) => TipoTrabajo::query()->whereIn('id', $ids)->orderBy('orden')->pluck('nombre')->implode(', ') ?: null;
        $antes = $texto($actuales);
        $orden->tiposTrabajo()->sync($validos);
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

    /** Etapa 22: observación interna (solo se agregan; quedan con autor y fecha). */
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
        ]);
        TallerOrden::diagnosticar($orden, array_filter($datos, fn ($v) => $v !== null && $v !== ''), $request->user());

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
        ], ['descripcion.required_without' => 'Elegí un artículo del inventario o describí el repuesto.']);
        TallerOrden::usarRepuesto($orden, $datos, $request->user());

        return back()->with('success', 'Repuesto registrado'.(! empty($datos['articulo_inventario_id']) ? ' y descontado del stock.' : '.'));
    }

    public function devolverRepuesto(Request $request, OrdenReparacion $orden, OrdenRepuesto $repuesto): RedirectResponse
    {
        self::pertenece($repuesto, $orden);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:255']]);
        TallerOrden::devolverRepuesto($repuesto, $datos['motivo'], $request->user());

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

        return Storage::disk('local')->response($adjunto->ruta, $adjunto->nombre_original, ['Cache-Control' => 'private, max-age=3600']);
    }

    public function pago(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        // Etapa 17A: un pago puede combinar medios (pagos[]) o ser uno solo (importe + medio).
        // Correcciones funcionales: seña o pago, con recargo del medio y sin superar el saldo.
        $datos = $request->validate([
            'tipo' => ['nullable', Rule::in(array_keys(OrdenPago::TIPOS))],
            'token' => ['nullable', 'string', 'size:40'],
            'observaciones' => ['nullable', 'string', 'max:255'],
        ]);
        $pagos = self::pagos($request, 'importe', 'medio', true);
        TallerOrden::registrarPagos($orden, $pagos, $request->user(), $datos['tipo'] ?? null, $datos['token'] ?? null, $datos['observaciones'] ?? null);
        $tipo = ($datos['tipo'] ?? null) === 'sena' ? 'Seña registrada' : 'Pago registrado';

        return back()->with('success', count($pagos) > 1 ? "{$tipo} (combinado)." : "{$tipo}: ya se ve en la caja y en la cuenta corriente del cliente.");
    }

    public function devolucionDinero(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $request->merge(['importe' => Dinero::desdeEntrada($request->input('importe')) ?? $request->input('importe')]);
        $datos = $request->validate([
            'importe' => ['required', 'regex:/^\d{1,12}\.\d{2}$/', 'not_in:0.00'],
            'motivo' => ['required', 'string', 'min:3', 'max:255'],
            // Etapa 17A: por dónde sale el dinero (efectivo, transferencia…).
            'medio' => ['required', Rule::in(MedioPago::claves())],
        ], ['medio.required' => 'Elegí por qué medio se devuelve el dinero.']);
        TallerOrden::devolverDinero($orden, $datos['importe'], $datos['motivo'], $request->user(), $datos['medio']);

        return back()->with('success', 'Devolución registrada.');
    }

    public function entrega(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $pago = $request->input('pago_importe');
        $request->merge(['pago_importe' => $pago === null || $pago === '' ? null : (Dinero::desdeEntrada($pago) ?? $pago)]);
        $datos = $request->validate([
            'retirado_por' => ['required', 'string', 'max:150'],
            'retirado_documento' => ['nullable', 'string', 'max:30'],
            'estado_final' => ['required', 'string', 'max:5000'],
            'trabajos_realizados' => ['nullable', 'string', 'max:5000'],
            'garantia_dias' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'garantia_alcance' => ['nullable', 'string', 'max:2000'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'conformidad' => ['boolean'],
        ], ['retirado_por.required' => 'Indicá quién retira el equipo.', 'estado_final.required' => 'Describí el estado en que se entrega.']);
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
        ] : ['medio' => null, 'importe' => null])->filter(fn ($p) => $p['importe'] !== null && $p['importe'] !== '' && $p['importe'] !== '0.00')->values();

        if ($lista->isEmpty() && $obligatorio) {
            throw ValidationException::withMessages([$campoImporte => 'Escribí el importe del pago.']);
        }
        $claves = MedioPago::claves();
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
