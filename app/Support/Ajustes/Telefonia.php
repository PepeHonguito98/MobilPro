<?php

namespace App\Support\Ajustes;

use App\Models\Ajuste;
use App\Models\User;
use Illuminate\Validation\Rule;

/**
 * Reglas de numeración telefónica (correcciones funcionales), editables en Ajustes.
 *
 * Valores iniciales para Argentina: código de país 54, prefijo nacional 0 (troncal), móviles
 * con 9 después del código de país en formato internacional y 15 en el formato local
 * antiguo, número nacional de 10 dígitos (código de área + abonado). Ej.: 2616350112 →
 * +5492616350112. Viven en la base real (como todos los ajustes).
 */
final class Telefonia
{
    public const CLAVE = 'telefonos';

    public const PAISES = ['AR' => 'Argentina', 'OTRO' => 'Otro país'];

    public const DEFECTO = [
        'pais' => 'AR',
        'codigo_pais' => '54',
        'prefijo_nacional' => '0',
        'prefijo_movil_internacional' => '9',
        'prefijo_movil_local' => '15',
        'digitos_nacionales' => 10,
        // Un teléfono sin 15 ni 9 se toma como fijo (no se le agrega el 9 de celular). Los
        // contactos de WhatsApp siempre son celulares.
        'asumir_movil' => false,
        'whatsapp_url' => 'https://wa.me/',
    ];

    /** @return array{pais: string, codigo_pais: string, prefijo_nacional: string, prefijo_movil_internacional: string, prefijo_movil_local: string, digitos_nacionales: int, asumir_movil: bool, whatsapp_url: string} */
    public static function leer(): array
    {
        static $cache = null;
        if (app()->runningUnitTests()) {
            $cache = null; // cada prueba con su propia configuración
        }

        return $cache ??= self::completar((array) Ajuste::leer(self::CLAVE, []));
    }

    public static function completar(array $v): array
    {
        $c = array_merge(self::DEFECTO, array_intersect_key($v, self::DEFECTO));
        $c['digitos_nacionales'] = (int) $c['digitos_nacionales'];
        $c['asumir_movil'] = (bool) $c['asumir_movil'];
        foreach (['codigo_pais', 'prefijo_nacional', 'prefijo_movil_internacional', 'prefijo_movil_local'] as $k) {
            $c[$k] = preg_replace('/\D/', '', (string) $c[$k]);
        }

        return $c;
    }

    public static function reglas(): array
    {
        return [
            'pais' => ['required', Rule::in(array_keys(self::PAISES))],
            'codigo_pais' => ['required', 'regex:/^\d{1,3}$/'],
            'prefijo_nacional' => ['nullable', 'regex:/^\d{0,2}$/'],
            'prefijo_movil_internacional' => ['nullable', 'regex:/^\d{0,2}$/'],
            'prefijo_movil_local' => ['nullable', 'regex:/^\d{0,2}$/'],
            'digitos_nacionales' => ['required', 'integer', 'min:6', 'max:13'],
            'asumir_movil' => ['boolean'],
            'whatsapp_url' => ['required', 'url:https', 'max:60'],
        ];
    }

    public static function guardar(array $datos, User $usuario): void
    {
        Ajuste::guardar(self::CLAVE, self::completar($datos), $usuario);
    }
}
