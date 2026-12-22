<?php

namespace App\Support\Notificaciones;

use App\Models\Ajuste;
use App\Models\Notificacion;
use App\Support\Permisos\Permisos;

/**
 * Tipos de notificación y qué roles reciben cada uno (Administración → Usuarios → Configuración
 * de roles). Son los cambios de estado de una orden que el sistema ya registra y la respuesta del
 * cliente al presupuesto; cada aviso se guarda contra un cambio de estado (notificaciones.historial_id).
 *
 * Lo elegido se guarda en Ajuste «notificaciones_roles» (base real, sin migración). Lo que no está
 * guardado usa el valor inicial: activas «orden lista para retirar» y las respuestas al
 * presupuesto (DE_FABRICA). Solo cuenta para los avisos nuevos: no cambia ni borra los ya generados.
 *
 * El programador recibe siempre todos los avisos activos: no es una opción.
 *
 * @phpstan-type Config array{activa: bool, roles: list<string>, sonido: bool}
 */
final class TiposNotificacion
{
    public const AJUSTE = 'notificaciones_roles';

    public const PROGRAMADOR = 'admin_programador';

    public const ORDEN_NUEVA = 'orden_nueva';

    public const REINGRESO = 'orden_reingreso';

    public const PRESUPUESTO_APROBADO = 'presupuesto_aprobado';

    public const PRESUPUESTO_RECHAZADO = 'presupuesto_rechazado';

    /** Alguien tomó la lista de compras: se avisa a todos quién salió a comprar (migración 2027_01_13). */
    public const COMPRA_TOMADA = 'orden_compra_tomada';

    /** K1: entró lo que un cliente esperaba: hay que avisarle (migración 2027_01_14). */
    public const INGRESO_ESPERADO = 'ingreso_esperado';

    /** Respuestas del cliente: cada una tiene su propio sonido. */
    public const RESPUESTAS = [self::PRESUPUESTO_APROBADO, self::PRESUPUESTO_RECHAZADO];

    /** Activas mientras no se configure otra cosa. */
    private const DE_FABRICA = [Notificacion::ORDEN_LISTA, ...self::RESPUESTAS, self::COMPRA_TOMADA, self::INGRESO_ESPERADO];

    /** tipo => [nombre, cuándo se genera, texto que sigue al número de orden] */
    public const TIPOS = [
        self::ORDEN_NUEVA => ['Nueva orden recibida', 'Al registrar el ingreso de un equipo.', 'recibida'],
        'orden_diagnostico' => ['Orden en diagnóstico', 'Cuando un técnico empieza a revisar el equipo.', 'en diagnóstico'],
        'orden_aprobacion' => ['Cotización pendiente de aprobación', 'Cuando la orden queda esperando la respuesta del cliente.', 'espera la aprobación del cliente'],
        self::PRESUPUESTO_APROBADO => ['Presupuesto aprobado', 'Cuando se registra que el cliente aceptó el presupuesto. Tiene su propio sonido.', 'presupuesto aprobado'],
        self::PRESUPUESTO_RECHAZADO => ['Presupuesto rechazado', 'Cuando se registra que el cliente no aceptó el presupuesto. Tiene su propio sonido.', 'presupuesto rechazado'],
        'orden_reparacion' => ['Reparación comenzada', 'Cuando la orden pasa a «En reparación».', 'en reparación'],
        'orden_repuesto' => ['Orden esperando repuesto', 'Cuando la reparación se detiene por falta de un repuesto.', 'espera un repuesto'],
        'orden_control' => ['Control de calidad pendiente', 'Cuando termina la reparación y falta controlarla.', 'espera el control de calidad'],
        Notificacion::ORDEN_LISTA => ['Lista para retirar', 'Cuando el equipo queda listo para que el cliente lo retire.', 'lista para retirar'],
        'orden_entregada' => ['Equipo entregado', 'Al entregar el equipo al cliente.', 'entregada'],
        'orden_sin_reparacion' => ['Orden cerrada sin reparación', 'Cuando la orden se cierra sin reparar el equipo.', 'cerrada sin reparación'],
        'orden_cancelada' => ['Orden cancelada', 'Al cancelar una orden.', 'cancelada'],
        self::REINGRESO => ['Reingreso por garantía', 'Cuando un equipo ya entregado vuelve por garantía.', 'reingresó por garantía'],
        self::COMPRA_TOMADA => ['Orden de compra tomada', 'Cuando alguien toma la lista de compras y sale a comprar.', 'la tomó'],
        self::INGRESO_ESPERADO => ['Entró lo que un cliente esperaba', 'Cuando entra mercadería o un equipo que un cliente pidió que le avisen.', 'espera un aviso'],
    ];

    /** estado al que pasa la orden => tipo */
    private const POR_ESTADO = [
        'en_diagnostico' => 'orden_diagnostico',
        'esperando_aprobacion' => 'orden_aprobacion',
        'en_reparacion' => 'orden_reparacion',
        'esperando_repuesto' => 'orden_repuesto',
        'en_control_calidad' => 'orden_control',
        'listo_para_retirar' => Notificacion::ORDEN_LISTA,
        'entregado' => 'orden_entregada',
        'sin_reparacion' => 'orden_sin_reparacion',
        'cancelado' => 'orden_cancelada',
    ];

    /** Estados de espera: al salir de ellos, sus avisos sin leer ya no sirven. */
    private const DE_ESPERA = ['esperando_aprobacion', 'esperando_repuesto', 'en_control_calidad', 'listo_para_retirar'];

    public static function deEstado(?string $estado): ?string
    {
        return self::POR_ESTADO[$estado] ?? null;
    }

    public static function queCaduca(?string $estado): ?string
    {
        return in_array($estado, self::DE_ESPERA, true) ? self::POR_ESTADO[$estado] : null;
    }

    /** @return list<string> roles que se pueden elegir (el programador va siempre) */
    public static function rolesElegibles(): array
    {
        return array_values(array_diff(array_keys(Permisos::ROLES), [self::PROGRAMADOR]));
    }

    /** @return array<string, Config> */
    public static function configuracion(): array
    {
        $guardado = Ajuste::leer(self::AJUSTE, []);
        $config = [];
        foreach (array_keys(self::TIPOS) as $tipo) {
            $g = is_array($guardado[$tipo] ?? null) ? $guardado[$tipo] : [];
            $config[$tipo] = [
                'activa' => (bool) ($g['activa'] ?? in_array($tipo, self::DE_FABRICA, true)),
                'roles' => array_values(array_intersect(self::rolesElegibles(), is_array($g['roles'] ?? null) ? $g['roles'] : self::rolesElegibles())),
                'sonido' => (bool) ($g['sonido'] ?? true),
            ];
        }

        return $config;
    }

    /** @return list<string> */
    public static function conSonido(): array
    {
        return array_keys(array_filter(self::configuracion(), fn (array $c) => $c['activa'] && $c['sonido']));
    }
}
