<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Esquema\Correcciones;

/**
 * Pasos de taller que hacen los flujos automáticos (simulador, carga y semilla de la demo)
 * con las mismas reglas que una persona (correcciones funcionales): el técnico verifica
 * los datos del equipo antes de cotizar o terminar, y el control de calidad se registra
 * como checklist. Con una base sin actualizar se usa la regla anterior (pruebas sueltas).
 */
final class FlujoAutomatico
{
    public const COMO_SE_DANO = ['Caída', 'Golpe', 'Contacto con líquido', 'Desgaste por uso', 'Dejó de funcionar solo', 'No sabe'];

    /** El técnico confirma los datos del equipo (si todavía no están verificados). */
    public static function verificarEquipo(OrdenReparacion $orden, User $tecnico): void
    {
        if (Correcciones::migrada() && ! VerificacionEquipo::verificado($orden->fresh())) {
            VerificacionEquipo::confirmar($orden, $tecnico);
        }
    }

    /** Control de calidad aprobado: todos los ítems verificados (o, sin la base actualizada, dos pruebas OK). */
    public static function controlAprobado(OrdenReparacion $orden, User $usuario): void
    {
        if (! Correcciones::migrada()) {
            TallerOrden::registrarPruebas($orden->fresh(), [['prueba' => 'Enciende y carga', 'resultado' => 'ok'], ['prueba' => 'Funciona lo reparado', 'resultado' => 'ok']], $usuario);

            return;
        }
        self::verificarEquipo($orden, $usuario);
        $items = collect(ControlCalidad::items())->map(fn () => ['resultado' => 'verificado'])->all();
        ControlCalidad::registrar($orden->fresh(), $items, null, $usuario);
    }
}
