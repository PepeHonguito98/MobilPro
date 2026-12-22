<?php

namespace App\Support\Ordenes;

use App\Models\ClienteMovimiento;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Validation\ValidationException;

/**
 * Entrega de una orden cancelada o sin reparación (decisión del propietario, diciembre de 2026). Se pregunta cada vez:
 *
 * - Si tenía un precio aprobado: cuánto se cobra (de $0 a ese precio, por ejemplo la revisión). Lo que no se cobra se
 *   revierte en la cuenta corriente (el cargo original queda intacto, con su reversión), y se carga el importe elegido.
 *   Así el importe final de la entrega, el saldo y el asiento del servicio salen por lo que realmente se cobra.
 * - Si queda plata a favor (la seña o lo pagado de más): se deja en la billetera del cliente o se le devuelve en el
 *   momento, por el medio y la cuenta elegidos.
 *
 * Se llama dentro de la transacción de la entrega, con la orden bloqueada. No aplica a un reingreso por garantía ni a
 * una orden que ya tiene su entrega (MODO AVATAR).
 */
final class CierreSinReparacion
{
    public const ESTADOS = ['sin_reparacion', 'cancelado'];

    public const BILLETERA = 'billetera';

    public const DEVOLVER = 'devolver';

    public const DESTINOS = [self::BILLETERA => 'Dejarla en su billetera', self::DEVOLVER => 'Devolverla ahora'];

    public static function corresponde(OrdenReparacion $orden): bool
    {
        return in_array($orden->estado, self::ESTADOS, true) && Reingresos::abierto($orden) === null && ! $orden->entrega()->exists();
    }

    /** ¿Puede decidir cuánto se cobra? Lo mismo que corregir el precio al entregar. */
    public static function puedeDecidirCargo(User $usuario): bool
    {
        return $usuario->can('ordenes.cobrar') && $usuario->can('cotizaciones.aprobar');
    }

    /**
     * Deja cargado solo lo que se cobra. $cobrar null = no se indicó (con precio aprobado es obligatorio).
     *
     * @throws ValidationException
     */
    public static function aplicarCargo(OrdenReparacion $orden, ?string $cobrar, User $usuario): void
    {
        $cargado = CuentaCorriente::totalesDeOrigen($orden)['cargado'];
        if (! Dinero::esPositivo($cargado)) {
            return;
        }
        $precio = Dinero::formatear($cargado);
        if (! self::puedeDecidirCargo($usuario)) {
            // Sin permiso para ver importes, el mensaje no dice el precio.
            $de = DatosEconomicos::verImportes($usuario) ? " de {$precio}" : '';
            throw ValidationException::withMessages(['cobrar_cierre' => "La orden tiene un precio aprobado{$de}: la entrega la registra quien puede cobrar y aprobar presupuestos, que decide cuánto se cobra."]);
        }
        if ($cobrar === null) {
            throw ValidationException::withMessages(['cobrar_cierre' => 'Indicá cuánto se cobra por esta orden (0 si no se cobra nada).']);
        }
        if (Dinero::comparar($cobrar, '0') < 0 || Dinero::comparar($cobrar, $cargado) > 0) {
            throw ValidationException::withMessages(['cobrar_cierre' => "Lo que se cobra va de $ 0 a {$precio} (el precio aprobado)."]);
        }
        if (Dinero::comparar($cobrar, $cargado) === 0) {
            return; // Se cobra todo: el cargo queda como está.
        }

        $situacion = $orden->estado === 'cancelado' ? 'cancelada' : 'sin reparación';
        $motivo = "Orden {$orden->numero} {$situacion}: al entregar se cobra ".Dinero::formatear($cobrar)." de {$precio}.";
        $cargos = ClienteMovimiento::query()->where('origen_type', $orden->getMorphClass())->where('origen_id', $orden->id)
            ->where(fn ($q) => $q->where('tipo', 'cargo')->orWhere(fn ($a) => $a->where('tipo', 'ajuste')->where('signo', '<', 0)))
            ->whereDoesntHave('reversion')->orderBy('id')->get();
        foreach ($cargos as $cargo) {
            // En la cuenta donde está: el cliente de la orden pudo cambiar (MODO AVATAR).
            CuentaCorriente::revertir($cargo->cliente, $cargo, $motivo, $usuario);
        }
        if (Dinero::esPositivo($cobrar)) {
            CuentaCorriente::registrar($orden->cliente, [
                'tipo' => 'cargo', 'importe' => $cobrar,
                'concepto' => "Orden {$orden->numero} {$situacion}", 'observaciones' => $motivo,
            ], $usuario, $orden);
        }
        RegistroActividad::registrar('ordenes', 'cargo_cierre', 'comercial', "Cargo ajustado al entregar {$orden->numero}",
            ['descripcion' => $motivo, 'sujeto' => $orden, 'usuario' => $usuario]);
    }

    /**
     * Qué se hace con lo que queda a favor en la orden: billetera o devolución en el momento.
     *
     * @throws ValidationException
     */
    public static function destinoFavor(OrdenReparacion $orden, ?string $destino, ?string $medio, ?int $cuentaId, User $usuario): void
    {
        $aFavor = CuentaCorriente::totalesDeOrigen($orden)['a_favor'];
        if (! Dinero::esPositivo($aFavor)) {
            return;
        }
        if (! array_key_exists((string) $destino, self::DESTINOS)) {
            $cuanto = DatosEconomicos::verImportes($usuario) ? Dinero::formatear($aFavor) : 'plata';
            throw ValidationException::withMessages(['favor' => "Quedan {$cuanto} a favor del cliente: elegí si quedan en su billetera o se le devuelven ahora."]);
        }
        if ($destino === self::BILLETERA) {
            return; // La orden queda cerrada: lo pagado de más ya cuenta en su billetera (Billetera::de).
        }
        if (! $usuario->can('ordenes.devolver_dinero')) {
            throw ValidationException::withMessages(['favor' => 'No tenés permiso para devolver dinero: dejalo en la billetera del cliente.']);
        }
        if ($medio === null || $medio === '') {
            throw ValidationException::withMessages(['favor_medio' => 'Elegí por qué medio se devuelve el dinero.']);
        }
        $situacion = $orden->estado === 'cancelado' ? 'cancelada' : 'sin reparación';
        TallerOrden::devolverDinero($orden, $aFavor, "Devolución al entregar la orden {$situacion}", $usuario, $medio, $cuentaId);
    }
}
