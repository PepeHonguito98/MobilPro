<?php

namespace App\Support\Ordenes;

use App\Models\OrdenPactoHistorial;
use App\Models\OrdenReparacion;
use App\Models\OrdenSolicitud;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Órdenes pactadas (etapa 18).
 *
 * - Admin, socio y vendedor («ordenes.pactar») cambian directamente fecha pactada,
 *   prioridad, posición, responsable, observaciones y fecha estimada.
 * - Técnico y asistente («ordenes.solicitar_cambio») solo piden: prioridad, posición,
 *   adelantar, retrasar o cambiar la fecha. Quien pacta aprueba (se aplica el cambio),
 *   rechaza (con motivo) o pide aclaración (con una pregunta); quien pidió contesta y la
 *   solicitud vuelve a quedar pendiente.
 * - Todo queda en orden_pacto_historial y se avisa en el Centro de operaciones existente
 *   (RegistroActividad), sin un sistema de notificaciones aparte.
 */
final class Pactos
{
    public const CAMPOS = ['fecha_pactada', 'prioridad', 'posicion', 'responsable_id', 'pacto_observaciones', 'fecha_estimada'];

    /** Horas antes de la fecha pactada en las que el pacto se marca «próximo». */
    public const HORAS_PROXIMA = 24;

    /** Estado del pacto: sin_pactar | en_termino | proxima | vencida | cumplida. */
    /**
     * Correcciones funcionales: fecha comprometida con el cliente. Es la fecha pactada; si no
     * se cargó, la entrega estimada acordada al recibir el equipo (la que se le informa al
     * cliente). Antes solo contaba fecha_pactada, que el alta nunca completa, y por eso la
     * vista «Pactadas» quedaba vacía. No se copia ni se cambia ningún dato: se calcula.
     *
     * SQL equivalente para filtrar y ordenar: self::SQL_FECHA.
     */
    public const SQL_FECHA = 'COALESCE(ordenes_reparacion.fecha_pactada, ordenes_reparacion.fecha_estimada)';

    /** @return array{0: ?Carbon, 1: ?string} fecha y origen («pactada» / «estimada») */
    public static function fechaEfectiva(OrdenReparacion $o): array
    {
        return match (true) {
            $o->fecha_pactada !== null => [$o->fecha_pactada, 'pactada'],
            $o->fecha_estimada !== null => [$o->fecha_estimada, 'estimada'],
            default => [null, null],
        };
    }

    public static function estado(OrdenReparacion $o): string
    {
        [$fecha] = self::fechaEfectiva($o);
        if ($fecha === null) {
            return 'sin_pactar';
        }
        if (in_array($o->estado, ['listo_para_retirar', 'entregado', 'sin_reparacion', 'cancelado', 'abandonada'], true)) {
            return 'cumplida';
        }
        $pactada = Carbon::parse($fecha->format('Y-m-d H:i:s'), CuentaCorriente::ZONA);
        // Entrega estimada guardada solo con el día (00:00): vale hasta el final del día.
        if ($o->fecha_pactada === null && $pactada->format('H:i') === '00:00') {
            $pactada = $pactada->endOfDay();
        }
        $ahora = Carbon::now(CuentaCorriente::ZONA);

        return match (true) {
            $pactada->lt($ahora) => 'vencida',
            $pactada->lt($ahora->copy()->addHours(self::HORAS_PROXIMA)) => 'proxima',
            default => 'en_termino',
        };
    }

    /**
     * Cambio directo (o al aprobar una solicitud). Solo registra lo que cambió.
     *
     * @param  array<string, mixed>  $datos  campos de CAMPOS (fechas como «Y-m-d\TH:i», hora local)
     */
    public static function actualizar(OrdenReparacion $orden, array $datos, User $usuario, ?OrdenSolicitud $solicitud = null, ?string $motivo = null): int
    {
        return DB::transaction(function () use ($orden, $datos, $usuario, $solicitud, $motivo) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if ($orden->estado === 'entregado') {
                throw ValidationException::withMessages(['pacto' => 'La orden ya fue entregada: el pacto no se cambia.']);
            }
            if (array_key_exists('responsable_id', $datos) && $datos['responsable_id'] !== null
                && ! User::query()->whereKey($datos['responsable_id'])->where('activo', true)->exists()) {
                throw ValidationException::withMessages(['responsable_id' => 'Elegí un usuario activo como responsable.']);
            }
            $cambios = 0;
            foreach (self::CAMPOS as $campo) {
                if (! array_key_exists($campo, $datos)) {
                    continue;
                }
                $antes = self::texto($orden, $campo);
                $orden->{$campo} = $datos[$campo];
                $despues = self::texto($orden, $campo);
                if ($antes === $despues) {
                    continue;
                }
                $cambios++;
                OrdenPactoHistorial::create([
                    'orden_id' => $orden->id, 'campo' => $campo, 'anterior' => $antes, 'nuevo' => $despues,
                    'solicitud_id' => $solicitud?->id, 'user_id' => $usuario->id, 'motivo' => $motivo, 'created_at' => now(),
                ]);
            }
            if ($cambios > 0) {
                $orden->save();
                RegistroActividad::registrar('ordenes', 'pacto', 'info', "Pacto de la orden {$orden->numero} actualizado", [
                    'descripcion' => $solicitud ? 'Por una solicitud aprobada' : $motivo, 'sujeto' => $orden, 'usuario' => $usuario,
                ]);
            }

            return $cambios;
        });
    }

    public static function solicitar(OrdenReparacion $orden, string $tipo, string $valor, ?string $motivo, User $usuario): OrdenSolicitud
    {
        return DB::transaction(function () use ($orden, $tipo, $valor, $motivo, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if (in_array($orden->estado, ['entregado', 'cancelado', 'sin_reparacion', 'abandonada'], true)) {
                throw ValidationException::withMessages(['tipo' => 'La orden está cerrada: no se piden cambios.']);
            }
            $valor = self::validarValor($orden, $tipo, $valor);
            if (OrdenSolicitud::query()->where('orden_id', $orden->id)->where('user_id', $usuario->id)->where('tipo', $tipo)
                ->whereIn('estado', ['pendiente', 'aclaracion'])->exists()) {
                throw ValidationException::withMessages(['tipo' => 'Ya tenés una solicitud de este tipo sin resolver para esta orden.']);
            }
            $s = OrdenSolicitud::create(['orden_id' => $orden->id, 'user_id' => $usuario->id, 'tipo' => $tipo, 'valor' => $valor, 'motivo' => trim((string) $motivo)]);
            $motivo = trim((string) $motivo);
            self::evento($s, $usuario, 'pendiente', null, $motivo !== '' ? $motivo : null);
            RegistroActividad::registrar('ordenes', 'solicitud_cambio', 'atencion', "{$usuario->name} pide: ".mb_strtolower(OrdenSolicitud::TIPOS[$tipo])." en {$orden->numero}", [
                'descripcion' => self::textoValor($tipo, $valor).($motivo !== '' ? ' · '.$motivo : ''), 'sujeto' => $orden, 'usuario' => $usuario,
            ]);

            return $s;
        });
    }

    /** decision: aprobar | rechazar | aclaracion. */
    public static function resolver(OrdenSolicitud $solicitud, string $decision, ?string $respuesta, User $usuario): void
    {
        DB::transaction(function () use ($solicitud, $decision, $respuesta, $usuario) {
            $s = OrdenSolicitud::query()->lockForUpdate()->findOrFail($solicitud->id);
            if ($s->estado !== 'pendiente') {
                throw ValidationException::withMessages(['decision' => $s->estado === 'aclaracion'
                    ? 'La solicitud espera la aclaración de quien la pidió.' : 'La solicitud ya fue resuelta.']);
            }
            $respuesta = trim((string) $respuesta);
            // P01d: rechazar no exige motivo; pedir una aclaración sí necesita la pregunta.
            if ($decision === 'aclaracion' && mb_strlen($respuesta) < 5) {
                throw ValidationException::withMessages(['respuesta' => 'Escribí qué necesitás que te aclaren.']);
            }
            $orden = $s->orden;
            if ($decision === 'aprobar') {
                self::actualizar($orden, self::cambioDe($s), $usuario, $s, $respuesta !== '' ? $respuesta : 'Solicitud aprobada');
            }
            $nuevo = ['aprobar' => 'aprobada', 'rechazar' => 'rechazada', 'aclaracion' => 'aclaracion'][$decision];
            $s->forceFill(['estado' => $nuevo, 'respuesta' => $respuesta !== '' ? $respuesta : null]
                + ($decision === 'aclaracion' ? [] : ['resuelto_por' => $usuario->id, 'resuelto_at' => now()]))->save();
            self::evento($s, $usuario, $nuevo, 'pendiente', $respuesta !== '' ? $respuesta : null);
            RegistroActividad::registrar('ordenes', 'solicitud_resuelta', $decision === 'rechazar' ? 'atencion' : 'info', match ($decision) {
                'aprobar' => "Aprobada la solicitud de {$s->usuario?->name} en {$orden->numero}",
                'rechazar' => "Rechazada la solicitud de {$s->usuario?->name} en {$orden->numero}",
                default => "{$usuario->name} pide una aclaración a {$s->usuario?->name} en {$orden->numero}",
            }, ['descripcion' => $respuesta !== '' ? $respuesta : null, 'sujeto' => $orden, 'usuario' => $usuario]);
        });
    }

    /** Quien pidió contesta la aclaración: la solicitud vuelve a pendiente. */
    public static function aclarar(OrdenSolicitud $solicitud, string $texto, User $usuario): void
    {
        DB::transaction(function () use ($solicitud, $texto, $usuario) {
            $s = OrdenSolicitud::query()->lockForUpdate()->findOrFail($solicitud->id);
            if ($s->user_id !== $usuario->id) {
                throw ValidationException::withMessages(['aclaracion' => 'Solo quien pidió el cambio contesta la aclaración.']);
            }
            if ($s->estado !== 'aclaracion') {
                throw ValidationException::withMessages(['aclaracion' => 'Esta solicitud no espera una aclaración.']);
            }
            if (mb_strlen(trim($texto)) < 3) {
                throw ValidationException::withMessages(['aclaracion' => 'Escribí la aclaración.']);
            }
            $s->forceFill(['estado' => 'pendiente', 'aclaracion_respuesta' => trim($texto)])->save();
            self::evento($s, $usuario, 'pendiente', 'aclaracion', trim($texto));
            RegistroActividad::registrar('ordenes', 'solicitud_cambio', 'atencion', "{$usuario->name} aclaró su solicitud en {$s->orden->numero}", [
                'descripcion' => trim($texto), 'sujeto' => $s->orden, 'usuario' => $usuario,
            ]);
        });
    }

    /** @return array<string, mixed> cambio que produce una solicitud aprobada */
    public static function cambioDe(OrdenSolicitud $s): array
    {
        return match ($s->tipo) {
            'prioridad' => ['prioridad' => $s->valor],
            'posicion' => ['posicion' => (int) $s->valor],
            default => ['fecha_pactada' => Carbon::createFromFormat('Y-m-d\TH:i', $s->valor, CuentaCorriente::ZONA)->format('Y-m-d H:i:s')],
        };
    }

    public static function textoValor(string $tipo, string $valor): string
    {
        return match ($tipo) {
            'prioridad' => 'Prioridad '.(OrdenReparacion::PRIORIDADES[$valor] ?? $valor),
            'posicion' => "Posición {$valor}",
            default => 'Fecha '.Carbon::createFromFormat('Y-m-d\TH:i', $valor)->format('d/m/Y H:i'),
        };
    }

    private static function validarValor(OrdenReparacion $orden, string $tipo, string $valor): string
    {
        $valor = trim($valor);
        if (! array_key_exists($tipo, OrdenSolicitud::TIPOS)) {
            throw ValidationException::withMessages(['tipo' => 'Elegí qué querés cambiar.']);
        }
        if ($tipo === 'prioridad') {
            if (! array_key_exists($valor, OrdenReparacion::PRIORIDADES) || $valor === $orden->prioridad) {
                throw ValidationException::withMessages(['valor' => 'Elegí una prioridad distinta de la actual.']);
            }

            return $valor;
        }
        if ($tipo === 'posicion') {
            if (! ctype_digit($valor) || (int) $valor < 1 || (int) $valor > 9999) {
                throw ValidationException::withMessages(['valor' => 'La posición es un número desde 1.']);
            }

            return (string) (int) $valor;
        }
        try {
            $fecha = Carbon::createFromFormat('Y-m-d\TH:i', $valor, CuentaCorriente::ZONA);
        } catch (\Throwable) {
            $fecha = null;
        }
        if (! $fecha || $fecha->format('Y-m-d\TH:i') !== $valor) {
            throw ValidationException::withMessages(['valor' => 'Indicá la fecha y hora propuestas.']);
        }
        if (in_array($tipo, ['adelantar', 'retrasar'], true)) {
            if ($orden->fecha_pactada === null) {
                throw ValidationException::withMessages(['tipo' => 'La orden no tiene fecha pactada: pedí «Cambiar la fecha pactada».']);
            }
            $actual = Carbon::parse($orden->fecha_pactada->format('Y-m-d H:i:s'), CuentaCorriente::ZONA);
            if ($tipo === 'adelantar' ? ! $fecha->lt($actual) : ! $fecha->gt($actual)) {
                throw ValidationException::withMessages(['valor' => $tipo === 'adelantar'
                    ? 'Para adelantar, la fecha tiene que ser anterior a la pactada.' : 'Para retrasar, la fecha tiene que ser posterior a la pactada.']);
            }
        }

        return $valor;
    }

    private static function evento(OrdenSolicitud $s, User $usuario, string $nuevo, ?string $anterior, ?string $motivo): void
    {
        OrdenPactoHistorial::create([
            'orden_id' => $s->orden_id, 'campo' => 'solicitud', 'anterior' => $anterior,
            'nuevo' => OrdenSolicitud::ESTADOS[$nuevo].' · '.OrdenSolicitud::TIPOS[$s->tipo].': '.self::textoValor($s->tipo, $s->valor),
            'solicitud_id' => $s->id, 'user_id' => $usuario->id, 'motivo' => $motivo, 'created_at' => now(),
        ]);
    }

    /** Valor legible de un campo para el historial. */
    private static function texto(OrdenReparacion $o, string $campo): ?string
    {
        $v = $o->{$campo};
        if ($v === null || $v === '') {
            return null;
        }

        return match ($campo) {
            'fecha_pactada', 'fecha_estimada' => Carbon::parse($v)->format('d/m/Y H:i'),
            'prioridad' => OrdenReparacion::PRIORIDADES[$v] ?? (string) $v,
            'responsable_id' => User::query()->whereKey($v)->value('name') ?? "Usuario #{$v}",
            default => mb_substr((string) $v, 0, 255),
        };
    }
}
