<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenSolicitud;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Etapa22;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Etapa 22: bandeja única de solicitudes (pactos y datos protegidos). Se resuelven con las
 * acciones existentes de PactadasController (resolver / aclarar), que eligen el flujo según
 * el ámbito. Quien supervisa o resuelve ve todas; el resto, las propias.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class SolicitudesController extends Controller
{
    public const ESTADOS = ['pendientes' => 'Pendientes', 'aclaracion' => 'Aclaraciones', 'aprobada' => 'Aprobadas', 'rechazada' => 'Rechazadas', 'todas' => 'Todas'];

    public const AMBITOS = ['' => 'Todas', 'dato' => 'Datos protegidos', 'pacto' => 'Pactos'];

    public function index(Request $request): Response
    {
        $u = $request->user();
        $estado = array_key_exists((string) $request->query('estado'), self::ESTADOS) ? (string) $request->query('estado') : 'pendientes';
        $migrada = Etapa22::migrada();
        $ambito = $migrada && in_array($request->query('ambito'), ['dato', 'pacto'], true) ? (string) $request->query('ambito') : '';
        $todas = VistaPreviaRol::muestra($u, 'ordenes.pactar') || VistaPreviaRol::muestra($u, 'solicitudes.resolver') || VistaPreviaRol::muestra($u, 'ordenes.supervisar');

        $base = OrdenSolicitud::query()->operables()
            ->when(! $todas, fn ($q) => $q->where('user_id', $u->id))
            ->when($ambito !== '', fn ($q) => $q->where('ambito', $ambito));
        $conteos = [];
        foreach (array_keys(self::ESTADOS) as $e) {
            $conteos[$e] = self::filtrar(clone $base, $e)->count();
        }
        $solicitudes = self::filtrar($base, $estado)->with(['orden:id,numero', 'usuario:id,name', 'resolvio:id,name'])
            ->orderByRaw("CASE estado WHEN 'pendiente' THEN 0 WHEN 'aclaracion' THEN 1 ELSE 2 END")->orderByDesc('id')
            ->paginate(30)->withQueryString()
            ->through(fn (OrdenSolicitud $s) => PactadasController::solicitud($s, $u));

        return Inertia::render('Solicitudes/Index', [
            'solicitudes' => $solicitudes,
            'filtros' => ['estado' => $estado, 'ambito' => $ambito],
            'estados' => self::ESTADOS,
            'ambitos' => $migrada ? self::AMBITOS : [],
            'conteos' => $conteos,
            'todas' => $todas,
            'demo' => ModoDemo::activo(),
        ]);
    }

    private static function filtrar($q, string $estado)
    {
        return match ($estado) {
            'pendientes' => $q->whereIn('estado', ['pendiente', 'aclaracion']),
            'todas' => $q,
            default => $q->where('estado', $estado),
        };
    }
}
