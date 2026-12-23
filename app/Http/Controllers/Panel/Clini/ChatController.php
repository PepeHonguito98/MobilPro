<?php

namespace App\Http\Controllers\Panel\Clini;

use App\Http\Controllers\Controller;
use App\Models\CliniConversacion;
use App\Models\CliniMensaje;
use App\Models\CliniPropuesta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clini\Cargas;
use App\Support\Clini\Chat;
use App\Support\Clini\Propuestas;
use App\Support\Esquema\CliniChat;
use App\Support\Esquema\CliniPropuestas;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Chat flotante de Clini (JSON, fuera de las props de Inertia). Cada persona ve solo sus conversaciones. */
class ChatController extends Controller
{
    /** Muestra u oculta el chat flotante para esta persona (preferencia propia; no cambia permisos). */
    public function preferencia(Request $request): RedirectResponse
    {
        $activo = (bool) $request->validate(['activo' => ['required', 'boolean']])['activo'];
        $u = $request->user();
        $u->forceFill(['preferencias' => array_merge((array) $u->preferencias, ['clini_chat' => $activo])])->save();

        return back()->with('success', $activo ? 'Chat de Clini encendido: está abajo a la derecha, en todas las páginas.' : 'Chat de Clini apagado.');
    }

    public function estado(Request $request): JsonResponse
    {
        if (! CliniChat::migrada()) {
            return response()->json(['disponible' => false]);
        }
        $u = $request->user();
        $c = Chat::actual($u);

        return response()->json([
            'disponible' => true,
            'conversacion' => $c === null ? null : self::conversacion($c),
            'mensajes' => $c === null ? [] : self::conPropuestas($c->mensajes()->orderByDesc('id')->limit(60)->get())->reverse()->map(self::mensaje(...))->values(),
            'cupo' => Chat::cupo($u),
            'limites' => ['texto' => (int) config('clini.chat.texto_maximo'), 'archivos' => (int) config('clini.chat.archivos'),
                'archivo_mb' => intdiv((int) config('clini.chat.archivo_kb'), 1024)],
        ]);
    }

    public function enviar(Request $request): JsonResponse
    {
        self::exigir();
        $max = (int) config('clini.chat.archivo_kb');
        $d = $request->validate([
            'conversacion_id' => ['nullable', 'integer'],
            'texto' => ['nullable', 'required_without:archivos', 'string', 'max:'.config('clini.chat.texto_maximo')],
            'archivos' => ['nullable', 'array', 'max:'.config('clini.chat.archivos')],
            'archivos.*' => ['file', 'max:'.$max, 'mimes:jpg,jpeg,png,webp,pdf,csv,txt'],
            'datos_personales' => ['boolean'],
        ], [
            'texto.required_without' => 'Escribí un mensaje o adjuntá un archivo.',
            'texto.max' => 'El mensaje es demasiado largo.',
            'archivos.max' => 'Podés adjuntar hasta '.config('clini.chat.archivos').' archivos por mensaje.',
            'archivos.*.mimes' => 'Clini lee fotos (JPG, PNG, WEBP), PDF y planillas en CSV o TXT. Una planilla de Excel guardala como CSV.',
            'archivos.*.max' => 'Cada archivo puede pesar hasta '.intdiv($max, 1024).' MB.',
            'archivos.*.uploaded' => 'No se pudo subir el archivo: cada uno puede pesar hasta '.intdiv($max, 1024).' MB.',
        ]);
        $u = $request->user();
        $c = ($d['conversacion_id'] ?? null) === null ? Chat::nueva($u)
            : CliniConversacion::query()->where('user_id', $u->id)->find($d['conversacion_id']) ?? throw ValidationException::withMessages(['conversacion_id' => 'Esa conversación no existe.']);
        // Marcar datos de clientes no tiene vuelta atrás: el historial ya los contiene.
        if (($d['datos_personales'] ?? false) && ! $c->datos_personales) {
            $c->update(['datos_personales' => true]);
        }
        $nuevos = Chat::enviar($c, (string) ($d['texto'] ?? ''), array_values($request->file('archivos', [])), $u);

        return response()->json(['conversacion' => self::conversacion($c->fresh()), 'mensajes' => self::conPropuestas(new Collection($nuevos))->map(self::mensaje(...))->values(), 'cupo' => Chat::cupo($u)]);
    }

    public function nueva(Request $request): JsonResponse
    {
        self::exigir();
        $c = Chat::nueva($request->user(), $request->boolean('datos_personales'));

        return response()->json(['conversacion' => self::conversacion($c), 'mensajes' => []]);
    }

    /** Confirma una propuesta de Clini: recién acá cambia algo (con el permiso de quien confirma). */
    public function confirmar(Request $request, CliniPropuesta $propuesta): JsonResponse
    {
        abort_unless($propuesta->user_id === $request->user()->id, 404);

        return response()->json(['propuesta' => Propuestas::paraMostrar(Propuestas::confirmar($propuesta, $request->user()))]);
    }

    public function descartar(Request $request, CliniPropuesta $propuesta): JsonResponse
    {
        abort_unless($propuesta->user_id === $request->user()->id, 404);

        return response()->json(['propuesta' => Propuestas::paraMostrar(Propuestas::descartar($propuesta, $request->user()))]);
    }

    /** Programador: vuelve a probar los servicios en pausa (después de cargar una clave o saldo). */
    public function reanudar(Request $request): RedirectResponse
    {
        abort_unless(Cargas::supervisa($request->user()), 403);
        Chat::quitarPausas();

        return back()->with('success', 'Clini vuelve a probar todos los servicios de IA.');
    }

    private static function exigir(): void
    {
        if (! CliniChat::migrada()) {
            throw ValidationException::withMessages(['texto' => 'El chat de Clini necesita una actualización de la base de datos que todavía no se aplicó.']);
        }
    }

    /** @return array<string, mixed> */
    private static function conversacion(CliniConversacion $c): array
    {
        return ['id' => $c->id, 'titulo' => $c->titulo, 'datos_personales' => $c->datos_personales];
    }

    /**
     * @param  Collection<int, CliniMensaje>  $mensajes
     * @return Collection<int, CliniMensaje>
     */
    private static function conPropuestas(Collection $mensajes): Collection
    {
        return CliniPropuestas::migrada() ? $mensajes->load('propuestas') : $mensajes;
    }

    /** @return array<string, mixed> */
    private static function mensaje(CliniMensaje $m): array
    {
        return ['id' => $m->id, 'rol' => $m->rol, 'texto' => $m->texto, 'adjuntos' => $m->adjuntos ?? [],
            'propuestas' => $m->relationLoaded('propuestas') ? $m->propuestas->map(Propuestas::paraMostrar(...))->values() : [],
            'servicio' => $m->servicio, 'hora' => $m->created_at?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m H:i')];
    }
}
