<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenPactoHistorial;
use App\Models\OrdenReparacion;
use App\Models\OrdenSolicitud;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\Entorno;
use App\Support\Ordenes\DatosProtegidos;
use App\Support\Ordenes\Pactos;
use App\Support\Ordenes\TableroTaller;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Órdenes pactadas (/panel/pactadas, etapa 18): lista de lo acordado con los clientes,
 * cambios directos (ordenes.pactar) y solicitudes de cambio (ordenes.solicitar_cambio).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class PactadasController extends Controller
{
    public const VISTAS = ['pactadas' => 'Con fecha comprometida', 'vencidas' => 'Vencidas o próximas', 'todas' => 'Todas en el taller'];

    public function index(Request $request): Response
    {
        $usuario = $request->user();
        $vista = array_key_exists((string) $request->query('vista'), self::VISTAS) ? (string) $request->query('vista') : 'pactadas';
        $limite = Carbon::now(CuentaCorriente::ZONA)->addHours(Pactos::HORAS_PROXIMA)->format('Y-m-d H:i:s');

        $ordenes = TableroTaller::consulta()->with('responsable:id,name')
            ->whereNotIn('estado', ['entregado'])
            // Correcciones funcionales: fecha pactada o, si no hay, la entrega estimada acordada al recibir.
            ->when($vista === 'pactadas', fn ($q) => $q->whereRaw(Pactos::SQL_FECHA.' IS NOT NULL'))
            ->when($vista === 'vencidas', fn ($q) => $q->whereRaw(Pactos::SQL_FECHA.' IS NOT NULL')->whereRaw(Pactos::SQL_FECHA.' < ?', [$limite])
                ->whereNotIn('estado', ['listo_para_retirar', 'sin_reparacion', 'cancelado']))
            ->limit(TableroTaller::LIMITE)->get()
            ->map(fn (OrdenReparacion $o) => TableroTaller::tarjeta($o, $usuario) + [
                'responsable' => $o->responsable?->name, 'observaciones' => $o->pacto_observaciones,
            ]);

        $pactar = VistaPreviaRol::muestra($usuario, 'ordenes.pactar');
        $solicitudes = OrdenSolicitud::query()->operables()->with(['orden:id,numero', 'usuario:id,name', 'resolvio:id,name'])
            ->when(! $pactar, fn ($q) => $q->where('user_id', $usuario->id))
            ->where(fn ($q) => $q->whereIn('estado', ['pendiente', 'aclaracion'])->orWhere('updated_at', '>=', now()->subDays(7)))
            ->orderByRaw("CASE estado WHEN 'pendiente' THEN 0 WHEN 'aclaracion' THEN 1 ELSE 2 END")->orderByDesc('id')->limit(50)->get()
            ->map(fn (OrdenSolicitud $s) => self::solicitud($s, $usuario));

        return Inertia::render('Pactadas/Index', [
            'vista' => $vista,
            'vistas' => self::VISTAS,
            'ordenes' => TableroTaller::conEstrellas($ordenes->values()->all()),
            'solicitudes' => $solicitudes->values(),
            'opciones' => self::opciones($pactar),
            'demo' => Entorno::dePrueba(),
        ]);
    }

    public function update(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate([
            'fecha_pactada' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'fecha_estimada' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'prioridad' => ['required', Rule::in(array_keys(OrdenReparacion::PRIORIDADES))],
            'posicion' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'responsable_id' => ['nullable', 'integer'],
            'pacto_observaciones' => ['nullable', 'string', 'max:1000'],
            'motivo' => ['nullable', 'string', 'max:255'],
        ]);
        $fecha = fn (?string $v) => $v ? Carbon::createFromFormat('Y-m-d\TH:i', $v)->format('Y-m-d H:i:s') : null;
        $responsable = isset($d['responsable_id']) ? (int) $d['responsable_id'] : null;
        $cambios = DB::transaction(function () use ($orden, $d, $fecha, $responsable, $request) {
            $n = Pactos::actualizar($orden, [
                'fecha_pactada' => $fecha($d['fecha_pactada'] ?? null),
                'fecha_estimada' => $fecha($d['fecha_estimada'] ?? null),
                'prioridad' => $d['prioridad'],
                'posicion' => $d['posicion'] ?? null,
                'pacto_observaciones' => isset($d['pacto_observaciones']) && trim($d['pacto_observaciones']) !== '' ? trim($d['pacto_observaciones']) : null,
            ], $request->user(), null, $d['motivo'] ?? null);
            // Etapa 22: el responsable es un dato que requiere aprobación (y se asigna por nivel).
            $r = $responsable === $orden->fresh()->responsable_id ? ['resultado' => 'sin_cambios']
                : DatosProtegidos::cambiar($orden, 'responsable_id', $responsable, $request->user(), $d['motivo'] ?? null);

            return [$n, $r['resultado']];
        });
        [$n, $resp] = $cambios;
        $mensaje = $n > 0 || $resp === 'aplicado' ? "Pacto de {$orden->numero} actualizado." : 'No había cambios para guardar.';
        if ($resp === 'solicitud') {
            $mensaje = ($n > 0 ? "Pacto de {$orden->numero} actualizado. " : '').'El cambio de responsable quedó como solicitud de aprobación.';
        }

        return back()->with('success', $mensaje);
    }

    public function solicitar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(OrdenSolicitud::TIPOS))],
            'valor' => ['required', 'string', 'max:40'],
            'motivo' => ['nullable', 'string', 'max:500'], // P01d: opcional
        ]);
        Pactos::solicitar($orden, $d['tipo'], $d['valor'], $d['motivo'] ?? null, $request->user());

        return back()->with('success', 'Solicitud enviada: queda pendiente de aprobación.');
    }

    public function resolver(Request $request, OrdenSolicitud $solicitud): RedirectResponse
    {
        $d = $request->validate([
            'decision' => ['required', Rule::in(['aprobar', 'rechazar', 'aclaracion'])],
            'respuesta' => ['nullable', 'string', 'max:500'],
        ]);
        // Etapa 22: una sola bandeja. Pactos los resuelve quien pacta; datos protegidos, quien
        // resuelve solicitudes con nivel suficiente (lo controla DatosProtegidos).
        if (($solicitud->ambito ?? 'pacto') === 'dato') {
            DatosProtegidos::resolver($solicitud, $d['decision'], $d['respuesta'] ?? null, $request->user());
        } else {
            abort_unless($request->user()->can('ordenes.pactar'), 403);
            Pactos::resolver($solicitud, $d['decision'], $d['respuesta'] ?? null, $request->user());
        }

        return back()->with('success', match ($d['decision']) {
            'aprobar' => 'Solicitud aprobada: el cambio ya se aplicó.',
            'rechazar' => 'Solicitud rechazada.',
            default => 'Se pidió una aclaración a quien hizo la solicitud.',
        });
    }

    public function aclarar(Request $request, OrdenSolicitud $solicitud): RedirectResponse
    {
        $d = $request->validate(['aclaracion' => ['required', 'string', 'max:500']]);
        if (($solicitud->ambito ?? 'pacto') === 'dato') {
            DatosProtegidos::aclarar($solicitud, $d['aclaracion'], $request->user());
        } else {
            Pactos::aclarar($solicitud, $d['aclaracion'], $request->user());
        }

        return back()->with('success', 'Aclaración enviada: la solicitud vuelve a estar pendiente.');
    }

    /** @return array<string, mixed> */
    public static function solicitud(OrdenSolicitud $s, User $usuario): array
    {
        $dato = ($s->ambito ?? 'pacto') === 'dato';
        // Etapa 16B: el precio solo lo ve quien ve importes.
        $oculto = $dato && $s->campo === 'precio' && ! DatosEconomicos::mostrarImportes($usuario);

        return [
            'id' => $s->id, 'orden_id' => $s->orden_id, 'numero' => $s->orden?->numero,
            'ambito' => $dato ? 'dato' : 'pacto',
            'tipo' => $s->tipo,
            'tipo_texto' => $dato ? 'Cambiar «'.DatosProtegidos::etiqueta((string) $s->campo).'»' : (OrdenSolicitud::TIPOS[$s->tipo] ?? $s->tipo),
            'valor_texto' => $oculto ? 'Importe reservado' : ($dato ? (DatosProtegidos::propuestoTexto($s) ?? 'Vacío') : Pactos::textoValor($s->tipo, $s->valor)),
            'valor_anterior' => $dato ? ($oculto ? 'Importe reservado' : ($s->valor_anterior ?? 'Vacío')) : null,
            'clase' => $dato ? DatosProtegidos::CLASES[DatosProtegidos::clase((string) $s->campo)] : null,
            'autor_original' => $dato ? ($s->autor_original_id ? User::query()->whereKey($s->autor_original_id)->value('name') : null) : null,
            'autor_nivel' => $dato ? $s->autor_original_nivel : null,
            'solicitante_nivel' => $dato ? $s->solicitante_nivel : null,
            'motivo' => $s->motivo, 'estado' => $s->estado, 'estado_texto' => OrdenSolicitud::ESTADOS[$s->estado] ?? $s->estado,
            'respuesta' => $s->respuesta, 'aclaracion_respuesta' => $s->aclaracion_respuesta,
            'usuario' => $s->usuario?->name, 'resolvio' => $s->resolvio?->name, 'mia' => $s->user_id === $usuario->id,
            'puede_resolver' => $dato ? DatosProtegidos::puedeResolver($s, $usuario) : VistaPreviaRol::muestra($usuario, 'ordenes.pactar'),
            'fecha' => $s->created_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
            'resuelto' => $s->resuelto_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
        ];
    }

    /** Datos del pacto de una orden para su ficha. */
    public static function pacto(OrdenReparacion $o, User $usuario): array
    {
        return [
            'fecha_pactada' => $o->fecha_pactada?->format('Y-m-d\TH:i'),
            'fecha_pactada_texto' => $o->fecha_pactada?->format('d/m/Y H:i'),
            'fecha_estimada' => $o->fecha_estimada?->format('Y-m-d\TH:i'),
            'prioridad' => $o->prioridad ?? 'normal',
            'posicion' => $o->posicion,
            'responsable_id' => $o->responsable_id,
            'responsable' => $o->responsable?->name,
            'observaciones' => $o->pacto_observaciones,
            'estado' => Pactos::estado($o),
            'opciones' => self::opciones(VistaPreviaRol::muestra($usuario, 'ordenes.pactar')),
            'solicitudes' => $o->solicitudes()->with(['usuario:id,name', 'resolvio:id,name', 'orden:id,numero'])->limit(20)->get()
                ->map(fn (OrdenSolicitud $s) => self::solicitud($s, $usuario))->values(),
            'historial' => $o->pactoHistorial()->with('usuario:id,name')->limit(40)->get()->map(fn (OrdenPactoHistorial $h) => [
                'id' => $h->id, 'campo' => OrdenPactoHistorial::CAMPOS[$h->campo] ?? $h->campo, 'anterior' => $h->anterior, 'nuevo' => $h->nuevo,
                'motivo' => $h->motivo, 'usuario' => $h->usuario?->name, 'fecha' => $h->created_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    public static function opciones(bool $pactar): array
    {
        return [
            'prioridades' => OrdenReparacion::PRIORIDADES,
            'tipos' => OrdenSolicitud::TIPOS,
            // Responsables: cuentas activas con un rol del negocio (solo para quien pacta).
            'responsables' => $pactar ? User::query()->where('activo', true)->whereIn('id', UsuarioRol::query()->pluck('user_id'))->orderBy('name')
                ->get(['id', 'name'])->map(fn ($u) => ['valor' => (string) $u->id, 'texto' => $u->name])->values() : [],
        ];
    }
}
