<?php

namespace App\Support\Ordenes;

use App\Models\OrdenMensajeCliente;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\P01v3;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * P01 v3 — Mensaje estructurado al cliente (pestaña Trabajo → Diagnóstico y precio).
 *
 * El navegador arma el texto, abre WhatsApp y lo guarda acá como «preparado». Recién cuando la
 * persona confirma que lo mandó pasa a «enviado» (con quién y cuándo): desde ahí no se modifica.
 * Ninguno de los dos pasos aprueba el presupuesto ni cambia el estado de la orden.
 *
 * Quién: el mismo permiso de ruta que «Diagnóstico y precio» (ordenes.ver) y, como ahí, poder
 * cargar el diagnóstico (ordenes.trabajar) o el presupuesto (cotizaciones.crear).
 */
final class MensajesCliente
{
    public static function puede(User $usuario): bool
    {
        return $usuario->can('ordenes.trabajar') || $usuario->can('cotizaciones.crear');
    }

    /**
     * Crea un mensaje «preparado» o actualiza el preparado indicado (de esta orden). Nunca toca uno enviado:
     * si $mensajeId es de un mensaje enviado (o de otra orden) se crea uno nuevo.
     *
     * @param  array<string, string|null>  $contenido
     */
    public static function guardar(OrdenReparacion $orden, array $contenido, string $texto, ?int $mensajeId, User $usuario): OrdenMensajeCliente
    {
        P01v3::exigir();
        self::exigirPermiso($usuario);
        $contenido = self::normalizar($contenido);

        return DB::transaction(function () use ($orden, $contenido, $texto, $mensajeId, $usuario) {
            $mensaje = $mensajeId === null ? null : OrdenMensajeCliente::query()->where('orden_id', $orden->id)->where('estado', 'preparado')
                ->lockForUpdate()->find($mensajeId);
            if ($mensaje !== null) {
                $mensaje->update(['contenido' => $contenido, 'texto' => $texto, 'user_id' => $usuario->id]);
            } else {
                $mensaje = OrdenMensajeCliente::create(['orden_id' => $orden->id, 'user_id' => $usuario->id, 'tipo' => 'diagnostico',
                    'contenido' => $contenido, 'texto' => $texto, 'estado' => 'preparado']);
            }
            RegistroActividad::registrar('ordenes', 'mensaje_cliente', 'info', "Mensaje al cliente preparado en {$orden->numero}", [
                'descripcion' => mb_substr($contenido['trabajo'], 0, 200), 'sujeto' => $orden, 'usuario' => $usuario,
            ]);

            return $mensaje;
        });
    }

    /** «¿Lo enviaste?» → enviado, con quién y cuándo. Un mensaje ya enviado no se vuelve a marcar. */
    public static function marcarEnviado(OrdenReparacion $orden, OrdenMensajeCliente $mensaje, User $usuario): OrdenMensajeCliente
    {
        P01v3::exigir();
        self::exigirPermiso($usuario);
        if ((int) $mensaje->orden_id !== (int) $orden->id) {
            abort(404);
        }

        return DB::transaction(function () use ($orden, $mensaje, $usuario) {
            $mensaje = OrdenMensajeCliente::query()->lockForUpdate()->findOrFail($mensaje->id);
            if ($mensaje->estado === 'enviado') {
                throw ValidationException::withMessages(['mensaje' => 'Ese mensaje ya figura como enviado.']);
            }
            $mensaje->update(['estado' => 'enviado', 'enviado_at' => now(), 'enviado_por' => $usuario->id]);
            RegistroActividad::registrar('ordenes', 'mensaje_cliente', 'info', "Mensaje al cliente enviado en {$orden->numero}", [
                'descripcion' => mb_substr((string) ($mensaje->contenido['trabajo'] ?? ''), 0, 200), 'sujeto' => $orden, 'usuario' => $usuario,
            ]);

            return $mensaje;
        });
    }

    /**
     * Para la ficha: más nuevo primero. Sin «ordenes.importes» no se envía el precio del contenido.
     *
     * @return list<array<string, mixed>>
     */
    public static function paraMostrar(OrdenReparacion $orden, User $usuario): array
    {
        if (! P01v3::migrada()) {
            return [];
        }
        $importes = DatosEconomicos::mostrarImportes($usuario);
        $fecha = fn ($v) => $v?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i');

        return OrdenMensajeCliente::query()->where('orden_id', $orden->id)->with(['usuario:id,name', 'enviadoPor:id,name'])
            ->orderByDesc('id')->get()
            ->map(fn (OrdenMensajeCliente $m) => [
                'id' => $m->id, 'estado' => $m->estado,
                'contenido' => self::normalizar($m->contenido ?? [], ! $importes),
                'texto' => $m->texto, 'autor' => $m->usuario?->name, 'fecha' => $fecha($m->created_at),
                'enviado_at' => $fecha($m->enviado_at), 'enviado_por' => $m->enviadoPor?->name,
            ])->values()->all();
    }

    /**
     * Mensaje de referencia para el trabajo realizado: el último enviado o, si no hay, el último preparado.
     */
    public static function referencia(OrdenReparacion $orden): ?OrdenMensajeCliente
    {
        if (! P01v3::migrada()) {
            return null;
        }
        $q = fn () => OrdenMensajeCliente::query()->where('orden_id', $orden->id)->orderByDesc('id');

        return $q()->where('estado', 'enviado')->first() ?? $q()->where('estado', 'preparado')->first();
    }

    /**
     * Las seis claves, siempre strings recortados.
     *
     * @param  array<string, mixed>  $contenido
     * @return array{equipo: string, falla: string, diagnostico: string, trabajo: string, precio: string, adicional: string}
     */
    public static function normalizar(array $contenido, bool $sinPrecio = false): array
    {
        $salida = [];
        foreach (OrdenMensajeCliente::CAMPOS as $campo) {
            $salida[$campo] = trim((string) ($contenido[$campo] ?? ''));
        }
        if ($sinPrecio) {
            $salida['precio'] = '';
        }

        return $salida;
    }

    private static function exigirPermiso(User $usuario): void
    {
        if (! self::puede($usuario)) {
            abort(403, 'No tenés permiso para preparar mensajes al cliente.');
        }
    }
}
