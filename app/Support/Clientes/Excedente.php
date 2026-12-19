<?php

namespace App\Support\Clientes;

use App\Models\Cliente;
use App\Models\MedioPago;
use App\Models\User;
use App\Support\Finanzas\Caja;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Pago mayor que lo que se debe (venta o pago de una orden): el usuario elige qué hacer con
 * la diferencia. Nunca se decide solo.
 *
 * - «vuelto»: se devuelve en efectivo en el momento. Entra a la caja solo lo que queda
 *   (lo recibido menos el vuelto) y la nota «recibido … · vuelto …» queda en el pago.
 * - «menos_billetera»: con parte del pago hecha con la billetera del cliente, se usa menos billetera (el cliente
 *   conserva ese dinero a favor). No pasa por la caja: esa plata nunca salió de la billetera.
 * - «a_cuenta»: queda como dinero a favor del cliente. Se registra aparte del pago, como
 *   «Dinero a favor» en su cuenta corriente (origen = la operación) y como cobro en cuenta
 *   corriente en la caja, con su medio. Desde ahí se ve en el saldo, en el historial y se usa
 *   en otra venta con el medio «Saldo a favor».
 *
 * repartir() solo calcula (sin escribir); acreditar() registra, dentro de la transacción de la
 * operación: si algo falla no queda nada, y el excedente se registra una sola vez.
 */
final class Excedente
{
    public const VUELTO = 'vuelto';

    public const A_CUENTA = 'a_cuenta';

    public const MENOS_BILLETERA = 'menos_billetera';

    /** Medio de la billetera del cliente (RegistroVentas::MEDIO_SALDO). */
    public const MEDIO_BILLETERA = 'saldo';

    /** Solo en la entrega de una orden (PagosOrden): la orden pasa a valer lo que se cobró. No es un destino del dinero. */
    public const CORREGIR_PRECIO = 'corregir_precio';

    public const DESTINOS = [self::VUELTO => 'Vuelto en efectivo', self::A_CUENTA => 'A cuenta del cliente', self::MENOS_BILLETERA => 'Usar menos de la billetera'];

    /**
     * La cuenta financiera elegida en cada línea (si la hay) acompaña a su importe, también en lo que queda a cuenta.
     *
     * @param  list<array{medio: string, importe: string, cuenta_financiera_id?: ?int}>  $pagos
     * @return array{pagos: list<array{medio: string, importe: string, cuenta_financiera_id: ?int, nota?: string}>, excedente: string, vuelto: string, a_cuenta: list<array{medio: string, importe: string, cuenta_financiera_id: ?int}>}
     *
     * @throws ValidationException
     */
    public static function repartir(array $pagos, string $debe, ?string $destino, bool $conCliente, string $campo = 'pagos'): array
    {
        $pagos = array_values(array_map(fn ($p) => ['medio' => (string) $p['medio'], 'importe' => Dinero::normalizar($p['importe']),
            'cuenta_financiera_id' => isset($p['cuenta_financiera_id']) ? (int) $p['cuenta_financiera_id'] : null, 'llegada' => $p['llegada'] ?? null], $pagos));
        $suma = array_reduce($pagos, fn ($s, $p) => Dinero::sumar($s, $p['importe']), '0.00');
        $debe = Dinero::comparar($debe, '0') > 0 ? Dinero::normalizar($debe) : '0.00';
        $excedente = Dinero::comparar($suma, $debe) > 0 ? Dinero::restar($suma, $debe) : '0.00';
        $sin = ['pagos' => $pagos, 'excedente' => $excedente, 'vuelto' => '0.00', 'a_cuenta' => []];
        if (! Dinero::esPositivo($excedente)) {
            return $sin;
        }

        $texto = Dinero::formatear($excedente);
        if (! isset(self::DESTINOS[$destino ?? ''])) {
            throw ValidationException::withMessages([$campo => "El pago supera lo que se debe en {$texto}: elegí si se entrega como vuelto o queda a cuenta del cliente."]);
        }

        if ($destino === self::MENOS_BILLETERA) {
            $billetera = array_reduce(array_filter($pagos, fn ($p) => $p['medio'] === self::MEDIO_BILLETERA), fn ($s, $p) => Dinero::sumar($s, $p['importe']), '0.00');
            if (Dinero::comparar($billetera, $excedente) < 0) {
                throw ValidationException::withMessages([$campo => "Sobran {$texto}: lo pagado con la billetera (".Dinero::formatear($billetera).') no alcanza para usar esa diferencia menos. Elegí el vuelto.']);
            }
            // Se descuenta de las líneas de billetera, empezando por la última.
            $resto = $excedente;
            for ($i = count($pagos) - 1; $i >= 0 && Dinero::esPositivo($resto); $i--) {
                if ($pagos[$i]['medio'] !== self::MEDIO_BILLETERA) {
                    continue;
                }
                $sale = Dinero::minimo($pagos[$i]['importe'], $resto);
                $pagos[$i]['importe'] = Dinero::restar($pagos[$i]['importe'], $sale);
                $resto = Dinero::restar($resto, $sale);
            }

            return ['pagos' => self::sinCeros($pagos), 'excedente' => $excedente, 'vuelto' => '0.00', 'a_cuenta' => []];
        }

        if ($destino === self::VUELTO) {
            $efectivo = array_reduce(array_filter($pagos, fn ($p) => $p['medio'] === 'efectivo'), fn ($s, $p) => Dinero::sumar($s, $p['importe']), '0.00');
            if (Dinero::comparar($efectivo, $excedente) < 0) {
                throw ValidationException::withMessages([$campo => "El vuelto ({$texto}) se entrega en efectivo y supera lo recibido en efectivo (".Dinero::formatear($efectivo).').']);
            }
            // El vuelto sale del efectivo recibido, empezando por la última línea en efectivo.
            $resto = $excedente;
            for ($i = count($pagos) - 1; $i >= 0 && Dinero::esPositivo($resto); $i--) {
                if ($pagos[$i]['medio'] !== 'efectivo') {
                    continue;
                }
                $recibido = $pagos[$i]['importe'];
                $sale = Dinero::minimo($recibido, $resto);
                $pagos[$i]['importe'] = Dinero::restar($recibido, $sale);
                $pagos[$i]['nota'] = 'Recibido '.Dinero::formatear($recibido).' en efectivo · vuelto '.Dinero::formatear($sale);
                $resto = Dinero::restar($resto, $sale);
            }

            return ['pagos' => self::sinCeros($pagos), 'excedente' => $excedente, 'vuelto' => $excedente, 'a_cuenta' => []];
        }

        if (! $conCliente) {
            throw ValidationException::withMessages([$campo => 'Para dejar dinero a cuenta, la operación necesita un cliente. Elegí el cliente o entregá el vuelto.']);
        }
        // A cuenta: la diferencia se separa de las últimas líneas (con su medio) y se registra aparte.
        $partes = [];
        $resto = $excedente;
        for ($i = count($pagos) - 1; $i >= 0 && Dinero::esPositivo($resto); $i--) {
            $sale = Dinero::minimo($pagos[$i]['importe'], $resto);
            $pagos[$i]['importe'] = Dinero::restar($pagos[$i]['importe'], $sale);
            array_unshift($partes, ['medio' => $pagos[$i]['medio'], 'importe' => $sale, 'cuenta_financiera_id' => $pagos[$i]['cuenta_financiera_id'], 'llegada' => $pagos[$i]['llegada']]);
            $resto = Dinero::restar($resto, $sale);
        }

        return ['pagos' => self::sinCeros($pagos), 'excedente' => $excedente, 'vuelto' => '0.00', 'a_cuenta' => $partes];
    }

    /**
     * Registra el dinero a cuenta: «Dinero a favor» en la cuenta corriente y cobro en la caja,
     * enlazados entre sí y con la operación de origen. Llamar dentro de la transacción de la operación.
     *
     * @param  list<array{medio: string, importe: string, cuenta_financiera_id?: ?int}>  $partes
     */
    public static function acreditar(Cliente $cliente, array $partes, string $operacionTexto, User $usuario, Model $origen, ?string $operacionCaja = null): void
    {
        foreach ($partes as $p) {
            if (! Dinero::esPositivo($p['importe'])) {
                continue;
            }
            Caja::exigirMedio($p['medio']);
            $movimiento = CuentaCorriente::registrar($cliente, [
                'tipo' => 'credito',
                'importe' => $p['importe'],
                'concepto' => "Excedente a cuenta · {$operacionTexto}",
                'observaciones' => 'Medio: '.MedioPago::nombre($p['medio']).'. El cliente pagó de más y eligió dejar la diferencia a su favor.',
            ], $usuario, $origen);
            Caja::registrar([
                'tipo' => 'cobro_cuenta', 'importe' => $p['importe'], 'medio' => $p['medio'],
                'concepto' => "Dinero a cuenta del cliente · {$operacionTexto}",
                'origen' => $origen, 'referencia' => $movimiento, 'cliente_movimiento_id' => $movimiento->id, 'operacion' => $operacionCaja,
                'cuenta_financiera_id' => $p['cuenta_financiera_id'] ?? null, 'llegada' => $p['llegada'] ?? null,
            ], $usuario);
        }
    }

    /** Texto para las observaciones de la operación (vacío si no hubo excedente). */
    public static function nota(array $reparto): ?string
    {
        if (Dinero::esPositivo($reparto['vuelto'])) {
            return 'Vuelto entregado: '.Dinero::formatear($reparto['vuelto']).'.';
        }
        if ($reparto['a_cuenta'] !== []) {
            return 'Quedó a cuenta del cliente: '.Dinero::formatear($reparto['excedente']).'.';
        }

        return null;
    }

    /** @param  list<array{medio: string, importe: string, nota?: string}>  $pagos */
    private static function sinCeros(array $pagos): array
    {
        return array_values(array_filter($pagos, fn ($p) => Dinero::esPositivo($p['importe'])));
    }
}
