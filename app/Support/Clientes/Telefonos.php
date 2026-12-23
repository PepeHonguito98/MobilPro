<?php

namespace App\Support\Clientes;

use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Support\Ajustes\Telefonia;
use Illuminate\Support\Collection;

/**
 * Normalización de teléfonos (correcciones funcionales).
 *
 * El número cargado se conserva tal cual (cliente_contactos.valor); acá se calcula el
 * formato internacional (+5492616350112) según las reglas de Ajustes → Teléfonos:
 * 1. Se quitan espacios, guiones, puntos y paréntesis.
 * 2. Si ya trae código internacional (+ o 00, o empieza con el código del país y tiene el
 *    largo de un número internacional), no se le vuelve a agregar.
 * 3. Se quita el prefijo nacional (0) y el 15 local de los móviles («261 15 635-0112»).
 * 4. El número nacional tiene que tener la cantidad de dígitos configurada; si no, queda
 *    «incompleto» o «inválido» y no se genera enlace de WhatsApp.
 * 5. Con «asumir móvil», el formato internacional lleva el 9 de los móviles argentinos.
 * Números de otros países (+ con otro código) se aceptan si tienen de 8 a 15 dígitos.
 */
final class Telefonos
{
    public const ESTADOS = ['valido' => 'Válido', 'incompleto' => 'Incompleto', 'invalido' => 'No válido', 'manual' => 'Corregido a mano'];

    /**
     * $movil: true = es un celular (contactos de WhatsApp); null = se deduce (un 9 o un 15
     * escritos lo indican; si no, decide el ajuste «asumir celular»).
     *
     * @return array{original: string, normalizado: ?string, estado: string, mensaje: ?string}
     */
    public static function normalizar(?string $valor, ?array $reglas = null, ?bool $movil = null): array
    {
        $r = $reglas ? Telefonia::completar($reglas) : Telefonia::leer();
        $original = trim((string) $valor);
        $res = fn (?string $n, string $estado, ?string $mensaje = null) => ['original' => $original, 'normalizado' => $n, 'estado' => $estado, 'mensaje' => $mensaje];

        if ($original === '' || preg_match('/[^\d\s+().\-\/]/', $original) || substr_count($original, '+') > 1 || (str_contains($original, '+') && ! str_starts_with($original, '+'))) {
            return $res(null, 'invalido', 'El número solo puede tener dígitos, espacios, guiones, paréntesis y un + al principio.');
        }
        $digitos = preg_replace('/\D/', '', $original);
        $internacional = str_starts_with($original, '+') || str_starts_with($digitos, '00');
        if (str_starts_with($digitos, '00')) {
            $digitos = substr($digitos, 2);
        }
        $cc = $r['codigo_pais'];
        $largoNacional = $r['digitos_nacionales'];
        $movilInt = $r['prefijo_movil_internacional'];

        // Sin «+» pero con el código del país y el largo de un número internacional (5492616350112).
        if (! $internacional && $cc !== '' && str_starts_with($digitos, $cc)) {
            $resto = substr($digitos, strlen($cc));
            if (strlen($resto) === $largoNacional || ($movilInt !== '' && strlen($resto) === $largoNacional + strlen($movilInt) && str_starts_with($resto, $movilInt))) {
                $internacional = true;
            }
        }

        if ($internacional) {
            if ($cc === '' || ! str_starts_with($digitos, $cc)) {
                // Otro país: se acepta tal cual si el largo es razonable.
                return strlen($digitos) >= 8 && strlen($digitos) <= 15 && $digitos[0] !== '0'
                    ? $res('+'.$digitos, 'valido', 'Número de otro país: se usa tal como se cargó.')
                    : $res(null, 'invalido', 'El número internacional tiene que tener entre 8 y 15 dígitos.');
            }
            $nacional = substr($digitos, strlen($cc));
            if ($movilInt !== '' && str_starts_with($nacional, $movilInt) && strlen($nacional) === $largoNacional + strlen($movilInt)) {
                $nacional = substr($nacional, strlen($movilInt));
                $movil ??= true; // el 9 escrito indica celular
            }
        } else {
            $nacional = $digitos;
            if ($r['prefijo_nacional'] !== '' && str_starts_with($nacional, $r['prefijo_nacional'])) {
                $nacional = substr($nacional, strlen($r['prefijo_nacional']));
            }
        }
        $sinQuince = self::sinQuinceLocal($nacional, $r);
        if ($sinQuince !== $nacional) {
            $movil ??= true; // el 15 escrito indica celular
        }
        $nacional = $sinQuince;

        if (strlen($nacional) < $largoNacional) {
            return $res(null, 'incompleto', strlen($nacional) <= 8
                ? 'Falta el código de área (ej.: 261 635-0112).'
                : 'Faltan dígitos: el número completo tiene '.$largoNacional.' dígitos con el código de área.');
        }
        if (strlen($nacional) > $largoNacional) {
            return $res(null, 'invalido', 'El número tiene dígitos de más: revisalo.');
        }
        if ($nacional[0] === '0') {
            return $res(null, 'invalido', 'El código de área no puede empezar con 0 después de quitar el prefijo.');
        }

        return $res('+'.$cc.(($movil ?? $r['asumir_movil']) ? $movilInt : '').$nacional, 'valido');
    }

    /** ¿El número normalizado es de un celular del país configurado (+54 9…) o de otro país? */
    public static function esMovil(?string $normalizado): bool
    {
        if ($normalizado === null) {
            return false;
        }
        $r = Telefonia::leer();
        if ($r['codigo_pais'] === '' || ! str_starts_with($normalizado, '+'.$r['codigo_pais'])) {
            return true; // otro país: no se puede distinguir, se permite
        }

        return $r['prefijo_movil_internacional'] !== '' && str_starts_with($normalizado, '+'.$r['codigo_pais'].$r['prefijo_movil_internacional']);
    }

    /**
     * Número de un cliente para wa.me (solo dígitos con código de país): su WhatsApp o, si no tiene, un teléfono celular;
     * nunca un fijo. Null si no hay uno válido (V2 y K1).
     */
    public static function whatsappDeCliente(?Cliente $cliente): ?string
    {
        return self::whatsappDeContactos($cliente?->contactos ?? collect());
    }

    /**
     * Lo mismo para cualquier lista de contactos (clientes o proveedores, que usan el mismo modelo): primero el WhatsApp,
     * si no un celular; el principal antes que los demás.
     *
     * @param  Collection<int, ClienteContacto>  $contactos
     */
    public static function whatsappDeContactos(Collection $contactos): ?string
    {
        $contactos = $contactos->sortByDesc('principal');
        $c = $contactos->first(fn (ClienteContacto $c) => $c->tipo === 'whatsapp') ?? $contactos->first(fn (ClienteContacto $c) => $c->tipo === 'telefono');
        $n = $c?->numeroNormalizado();

        return $n !== null && ($c->tipo === 'whatsapp' || self::esMovil($n)) ? substr($n, 1) : null;
    }

    /** Enlace de WhatsApp para un número normalizado (+5492616350112 → https://wa.me/5492616350112). */
    public static function whatsapp(?string $normalizado): ?string
    {
        if ($normalizado === null || ! preg_match('/^\+\d{8,15}$/', $normalizado)) {
            return null;
        }

        return rtrim(Telefonia::leer()['whatsapp_url'], '/').'/'.substr($normalizado, 1);
    }

    /** Valida una corrección manual: formato internacional completo (+ y de 8 a 15 dígitos). */
    public static function manualValido(?string $valor): ?string
    {
        $v = preg_replace('/[\s().\-]/', '', trim((string) $valor));

        return preg_match('/^\+[1-9]\d{7,14}$/', $v) ? $v : null;
    }

    /**
     * Quita el 15 local de un móvil («261 15 6350112»): solo si el número tiene justo dos
     * dígitos de más y el 15 aparece después de un código de área de 2 a 4 dígitos.
     */
    private static function sinQuinceLocal(string $nacional, array $r): string
    {
        $quince = $r['prefijo_movil_local'];
        if ($quince === '' || strlen($nacional) !== $r['digitos_nacionales'] + strlen($quince)) {
            return $nacional;
        }
        foreach ([2, 3, 4] as $area) {
            if (substr($nacional, $area, strlen($quince)) === $quince) {
                return substr($nacional, 0, $area).substr($nacional, $area + strlen($quince));
            }
        }

        return $nacional;
    }
}
