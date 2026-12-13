<?php

namespace App\Support\Impuestos;

use App\Models\Alicuota;
use App\Models\ComprobanteDesglose;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa3A;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Desglose neto / impuesto / total de un comprobante (plan maestro económico, etapa 3A).
 *
 * Es información adicional: no cambia el total del comprobante, ni asientos, ni saldos. Un
 * comprobante sin desglose es «no discriminado». Contabilidad de gestión: no es un libro de IVA
 * (eso es la etapa 3B, con el contador).
 */
final class Desglose
{
    /**
     * Parte un importe en neto e impuesto.
     *
     * @param  bool  $incluido  true: el importe ya incluye el impuesto (total); false: es el neto.
     * @return array{neto: string, impuesto: string, total: string}
     */
    public static function partir(string $importe, string $tasa, bool $incluido): array
    {
        $importe = Dinero::normalizar($importe);
        if (bccomp($tasa, '0', 2) < 0 || bccomp($tasa, '100', 2) > 0) {
            throw new \InvalidArgumentException('La tasa tiene que estar entre 0 y 100.');
        }
        if ($incluido) {
            $neto = Dinero::prorratear($importe, '100', bcadd('100', $tasa, 2));

            return ['neto' => $neto, 'impuesto' => Dinero::restar($importe, $neto), 'total' => $importe];
        }
        $impuesto = Dinero::prorratear($importe, $tasa, '100');

        return ['neto' => $importe, 'impuesto' => $impuesto, 'total' => Dinero::sumar($importe, $impuesto)];
    }

    public const MODOS = ['neto' => 'El importe es el neto (se le suma el impuesto)', 'incluido' => 'El importe ya incluye el impuesto'];

    /**
     * Plan de desglose a partir de lo que se ingresó en el formulario: la alícuota elegida a mano
     * y si el importe es neto o ya incluye el impuesto. Sin alícuota no hay desglose (null).
     * Con modo «neto» el total del comprobante es el neto más el impuesto; con «incluido», el
     * importe ingresado. No se aplica ningún valor por defecto.
     *
     * @return array{total: string, lineas: list<array{alicuota_id: int, importe: string, incluido: bool}>}|null
     */
    public static function plan(string $importe, mixed $alicuotaId, mixed $modo): ?array
    {
        if ($alicuotaId === null || $alicuotaId === '') {
            return null;
        }
        if (! Etapa3A::migrada()) {
            throw ValidationException::withMessages(['alicuota_id' => 'Esta base todavía no tiene el desglose impositivo.']);
        }
        if (! is_string($modo) || ! isset(self::MODOS[$modo])) {
            throw ValidationException::withMessages(['importe_modo' => 'Indicá si el importe es neto o incluye el impuesto.']);
        }
        $alicuota = Alicuota::query()->where('activa', true)->find((int) $alicuotaId);
        if ($alicuota === null) {
            throw ValidationException::withMessages(['alicuota_id' => 'Elegí una alícuota activa.']);
        }
        $importe = Dinero::normalizar($importe);
        $incluido = $modo === 'incluido';
        $partes = self::partir($importe, Dinero::normalizar($alicuota->getRawOriginal('tasa')), $incluido);

        return ['total' => $partes['total'], 'lineas' => [['alicuota_id' => $alicuota->id, 'importe' => $incluido ? $partes['total'] : $partes['neto'], 'incluido' => $incluido]]];
    }

    /**
     * Alícuotas activas para los formularios (vacío en una base sin migrar).
     *
     * @return list<array{id: int, nombre: string, tasa: string}>
     */
    public static function opciones(): array
    {
        if (! Etapa3A::migrada()) {
            return [];
        }

        return Alicuota::query()->where('activa', true)->orderBy('nombre')->get()
            ->map(fn (Alicuota $a) => ['id' => $a->id, 'nombre' => $a->nombre, 'tasa' => Dinero::normalizar($a->getRawOriginal('tasa'))])->values()->all();
    }

    /** Reglas de validación de los formularios que discriminan. */
    public const REGLAS = [
        'alicuota_id' => ['nullable', 'integer'],
        'importe_modo' => ['nullable', 'in:neto,incluido'],
    ];

    /**
     * Líneas del desglose de un comprobante, para mostrarlas (vacío si no se discriminó).
     *
     * @return list<array{alicuota: string, tasa: string, neto: string, impuesto: string, total: string}>
     */
    public static function deComprobante(Model $origen): array
    {
        if (! Etapa3A::migrada()) {
            return [];
        }

        return ComprobanteDesglose::query()->with('alicuota:id,nombre')->where('origen_type', $origen->getMorphClass())->where('origen_id', $origen->getKey())
            ->orderBy('id')->get()->map(fn (ComprobanteDesglose $l) => [
                'alicuota' => $l->alicuota?->nombre ?? '', 'tasa' => Dinero::normalizar($l->getRawOriginal('tasa')),
                'neto' => Dinero::normalizar($l->getRawOriginal('neto')), 'impuesto' => Dinero::normalizar($l->getRawOriginal('impuesto')),
                'total' => Dinero::normalizar($l->getRawOriginal('total')),
            ])->all();
    }

    /** ¿El comprobante ya tiene su desglose? (false en una base sin migrar.) */
    public static function tiene(Model $origen): bool
    {
        return Etapa3A::migrada()
            && ComprobanteDesglose::query()->where('origen_type', $origen->getMorphClass())->where('origen_id', $origen->getKey())->exists();
    }

    /**
     * Registra el desglose de un comprobante. Una sola vez: no se edita ni se borra.
     *
     * @param  array<int, array{alicuota_id: int, importe: string, incluido: bool}>  $lineas
     * @param  string  $totalComprobante  Total del comprobante; los totales de las líneas tienen que sumarlo.
     * @return Collection<int, ComprobanteDesglose>
     */
    public static function registrar(Model $origen, array $lineas, string $totalComprobante, ?User $usuario = null): Collection
    {
        if (! Etapa3A::migrada()) {
            throw ValidationException::withMessages(['desglose' => 'Esta base todavía no tiene el desglose impositivo.']);
        }
        if ($lineas === []) {
            throw ValidationException::withMessages(['desglose' => 'Indicá al menos una línea de desglose.']);
        }

        return DB::transaction(function () use ($origen, $lineas, $totalComprobante, $usuario) {
            $origen->newQuery()->whereKey($origen->getKey())->lockForUpdate()->firstOrFail();
            if (ComprobanteDesglose::query()->where('origen_type', $origen->getMorphClass())->where('origen_id', $origen->getKey())->exists()) {
                throw ValidationException::withMessages(['desglose' => 'El comprobante ya tiene su desglose; no se modifica.']);
            }

            $partes = [];
            $suma = '0.00';
            foreach ($lineas as $n => $linea) {
                $alicuota = Alicuota::query()->find($linea['alicuota_id']);
                if ($alicuota === null || ! $alicuota->activa) {
                    throw ValidationException::withMessages(["desglose.{$n}.alicuota_id" => 'Elegí una alícuota activa.']);
                }
                $importe = Dinero::normalizar($linea['importe']);
                if (! Dinero::esPositivo($importe)) {
                    throw ValidationException::withMessages(["desglose.{$n}.importe" => 'El importe tiene que ser mayor que cero.']);
                }
                $tasa = Dinero::normalizar($alicuota->getRawOriginal('tasa'));
                $parte = self::partir($importe, $tasa, (bool) $linea['incluido']);
                $suma = Dinero::sumar($suma, $parte['total']);
                $partes[] = $parte + ['alicuota_id' => $alicuota->id, 'tasa' => $tasa];
            }
            if (Dinero::comparar($suma, Dinero::normalizar($totalComprobante)) !== 0) {
                throw ValidationException::withMessages(['desglose' => 'Las líneas suman '.Dinero::formatear($suma).' y el comprobante es de '.Dinero::formatear(Dinero::normalizar($totalComprobante)).'.']);
            }

            return (new Collection($partes))->map(fn (array $p) => ComprobanteDesglose::query()->create($p + [
                'origen_type' => $origen->getMorphClass(), 'origen_id' => $origen->getKey(), 'user_id' => $usuario?->id,
            ]));
        });
    }
}
