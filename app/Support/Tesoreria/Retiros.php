<?php

namespace App\Support\Tesoreria;

use App\Models\GastoCategoria;
use App\Models\RetiroCaja;
use App\Models\RetiroRendicion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\EtapaBCaja;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Retiros de efectivo del personal (caja, etapa B). Vendedor, socio o Programador retira dinero de la caja con
 * importe, motivo, responsable (quien retira), fecha y hora; el comprobante es opcional. Sale de la caja contra
 * «Fondos a rendir» (ContabilizadorCaja). Un socio lo rinde después: lo devuelto vuelve a la caja y lo gastado se
 * imputa a una categoría de gasto (asiento contra «Fondos a rendir», sin otra salida de caja). Nada se borra: un
 * retiro sin rendir se anula con la reversión de su salida.
 */
final class Retiros
{
    /** @param  array{importe: string, motivo: string, fecha?: ?string}  $d */
    public static function registrar(array $d, ?UploadedFile $comprobante, User $u): RetiroCaja
    {
        self::exigirMigrada();
        $importe = Dinero::desdeEntrada($d['importe'] ?? null) ?? '0';
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
        }
        $motivo = trim((string) ($d['motivo'] ?? ''));
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::withMessages(['motivo' => 'Escribí el motivo del retiro.']);
        }
        $fecha = CuentaCorriente::fecha($d['fecha'] ?? null);
        if ($fecha->gt(now(CuentaCorriente::ZONA)->addMinute())) {
            throw ValidationException::withMessages(['fecha' => 'La fecha no puede ser futura.']);
        }
        $ruta = $comprobante ? Tesoreria::guardarComprobante($comprobante, 'retiros') : null;

        try {
            return DB::transaction(function () use ($importe, $motivo, $fecha, $ruta, $u) {
                $r = RetiroCaja::create(['user_id' => $u->id, 'fecha' => $fecha, 'importe' => $importe, 'motivo' => $motivo, 'comprobante' => $ruta]);
                $caja = Caja::registrar(['tipo' => 'retiro_personal', 'importe' => $importe, 'medio' => Jornadas::EFECTIVO, 'referencia' => $r,
                    'concepto' => Str::limit("Retiro de {$u->name}: {$motivo}", 197), 'fecha' => $fecha->format('Y-m-d H:i:s')], $u);
                $r->forceFill(['caja_movimiento_id' => $caja->id])->save();

                return $r;
            });
        } catch (\Throwable $e) {
            if ($ruta) {
                Storage::disk('local')->delete($ruta);
            }
            throw $e;
        }
    }

    /** Anula un retiro sin rendir: su salida de caja se revierte. */
    public static function anular(RetiroCaja $retiro, string $motivo, User $u): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá por qué se anula.']);
        }
        DB::transaction(function () use ($retiro, $motivo, $u) {
            $r = RetiroCaja::query()->lockForUpdate()->findOrFail($retiro->id);
            if ($r->estado() !== 'pendiente') {
                throw ValidationException::withMessages(['motivo' => $r->estado() === 'anulado' ? 'El retiro ya estaba anulado.' : 'El retiro ya se rindió: no se anula.']);
            }
            if ($r->movimiento) {
                Caja::revertir($r->movimiento, "Anulación del retiro: {$motivo}", $u, $r);
            }
            $r->forceFill(['anulado_at' => now(), 'anulado_por' => $u->id, 'anulacion_motivo' => Str::limit($motivo, 250, '')])->save();
        });
    }

    /**
     * Rinde un retiro completo: devolución a la caja y/o gasto por categoría. La suma tiene que ser el importe retirado.
     *
     * @param  list<array{tipo: string, importe: string, categoria_id?: int|string|null}>  $lineas
     */
    public static function rendir(RetiroCaja $retiro, array $lineas, User $u): void
    {
        $plan = [];
        $total = '0.00';
        foreach (array_values($lineas) as $i => $l) {
            $tipo = $l['tipo'] ?? '';
            if (! isset(RetiroRendicion::TIPOS[$tipo])) {
                throw ValidationException::withMessages(["lineas.{$i}.tipo" => 'Elegí si es devolución o gasto.']);
            }
            $importe = Dinero::desdeEntrada($l['importe'] ?? null);
            if ($importe === null || ! Dinero::esPositivo($importe)) {
                throw ValidationException::withMessages(["lineas.{$i}.importe" => 'Cada línea necesita un importe mayor que cero.']);
            }
            $categoria = null;
            if ($tipo === 'gasto') {
                $categoria = GastoCategoria::query()->where('activo', true)->find((int) ($l['categoria_id'] ?? 0))
                    ?? throw ValidationException::withMessages(["lineas.{$i}.categoria_id" => 'Elegí una categoría de gasto activa.']);
            }
            $plan[] = [$tipo, $importe, $categoria];
            $total = Dinero::sumar($total, $importe);
        }
        if ($plan === []) {
            throw ValidationException::withMessages(['lineas' => 'Indicá cómo se rinde el retiro.']);
        }

        DB::transaction(function () use ($retiro, $plan, $total, $u) {
            $r = RetiroCaja::query()->lockForUpdate()->findOrFail($retiro->id);
            if ($r->estado() !== 'pendiente') {
                throw ValidationException::withMessages(['lineas' => $r->estado() === 'anulado' ? 'El retiro está anulado.' : 'El retiro ya se rindió.']);
            }
            $retirado = Dinero::normalizar($r->getRawOriginal('importe'));
            if (Dinero::comparar($total, $retirado) !== 0) {
                throw ValidationException::withMessages(['lineas' => 'La rendición suma '.Dinero::formatear($total).' y el retiro fue de '.Dinero::formatear($retirado).': tienen que coincidir.']);
            }
            $nombre = $r->responsable?->name ?? 'personal';
            foreach ($plan as [$tipo, $importe, $categoria]) {
                $caja = $tipo === 'devolucion'
                    ? Caja::registrar(['tipo' => 'rendicion_fondos', 'importe' => $importe, 'medio' => Jornadas::EFECTIVO, 'referencia' => $r,
                        'concepto' => Str::limit("Devolución del retiro #{$r->id} ({$nombre})", 197)], $u)
                    : null;
                RetiroRendicion::create(['retiro_id' => $r->id, 'tipo' => $tipo, 'importe' => $importe, 'categoria_id' => $categoria?->id,
                    'caja_movimiento_id' => $caja?->id, 'user_id' => $u->id, 'created_at' => now()]);
            }
            $r->forceFill(['rendido_at' => now(), 'rendido_por' => $u->id])->save();
        });
    }

    private static function exigirMigrada(): void
    {
        if (! EtapaBCaja::migrada()) {
            throw ValidationException::withMessages(['importe' => 'Esta base todavía no tiene los retiros de caja: falta aplicar la migración.']);
        }
    }
}
