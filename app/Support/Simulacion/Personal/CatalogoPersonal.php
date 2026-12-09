<?php

namespace App\Support\Simulacion\Personal;

use App\Support\Demo\GeneradorDemo;

/**
 * Catálogos del personal virtual (etapas R3–R5). Las capacidades son de la SIMULACIÓN:
 * no son permisos del sistema y no cambian roles ni permisos reales.
 */
final class CatalogoPersonal
{
    /** Rol del empleado virtual: texto, capacidades que admite y las que trae por defecto. */
    public const ROLES = [
        'tecnico' => ['texto' => 'Técnico', 'admite' => ['diagnostico', 'cotizacion', 'reparacion', 'control_calidad', 'recepcion', 'entrega', 'venta', 'atencion'],
            // S7: en MobilPro el rol Técnico no prepara cotizaciones (cotizaciones.crear): por defecto las hace recepción o venta.
            'defecto' => ['diagnostico', 'reparacion', 'control_calidad']],
        'vendedor' => ['texto' => 'Vendedor', 'admite' => ['venta', 'recepcion', 'entrega', 'atencion', 'cotizacion'], 'defecto' => ['venta', 'entrega', 'cotizacion']],
        'recepcion' => ['texto' => 'Recepción', 'admite' => ['recepcion', 'entrega', 'atencion', 'venta', 'cotizacion'], 'defecto' => ['recepcion', 'entrega', 'atencion', 'cotizacion']],
        'administrador' => ['texto' => 'Administración', 'admite' => ['mercaderia', 'ajuste_stock', 'supervision', 'atencion', 'recepcion', 'entrega', 'venta', 'cotizacion'],
            'defecto' => ['mercaderia', 'ajuste_stock', 'supervision']],
    ];

    public const CAPACIDADES = [
        'recepcion' => 'Recibir equipos y crear órdenes',
        'venta' => 'Vender en el mostrador',
        'entrega' => 'Entregar equipos y cobrar',
        'atencion' => 'Atender al cliente: respuestas a cotizaciones y reclamos',
        'diagnostico' => 'Tomar órdenes y diagnosticar',
        'cotizacion' => 'Cotizar reparaciones',
        'reparacion' => 'Reparar equipos',
        'control_calidad' => 'Hacer el control de calidad',
        'mercaderia' => 'Reponer mercadería',
        'ajuste_stock' => 'Contar y ajustar el stock',
        'supervision' => 'Ayudar a quien necesita intervención',
    ];

    /** Habilidades 1–5: cuál pesa en cada tipo de tarea. */
    public const HABILIDADES = [
        'tecnica' => 'Resolución técnica',
        'atencion' => 'Atención al cliente',
        'ventas' => 'Ventas',
        'administracion' => 'Tareas administrativas',
        'calidad' => 'Control de calidad',
    ];

    /** Especialidades técnicas: qué tipos de trabajo (plantillas del taller) abarca cada una. */
    public const ESPECIALIDADES = [
        'pantallas' => ['texto' => 'Pantallas y módulos', 'trabajos' => ['Cambio de módulo / pantalla']],
        'energia' => ['texto' => 'Baterías y carga', 'trabajos' => ['Cambio de batería', 'Reparación de pin de carga']],
        'componentes' => ['texto' => 'Cámaras, audio y botones', 'trabajos' => ['Reparación de cámaras', 'Reparación de audio', 'Reparación de botones']],
        'placa' => ['texto' => 'Placa, señal y humedad', 'trabajos' => ['Problema de señal o conectividad', 'Daño por humedad']],
        'software' => ['texto' => 'Software y mantenimiento', 'trabajos' => ['Problema de software', 'Mantenimiento']],
    ];

    /** Dificultad 1–5 de cada tipo de trabajo. */
    public const DIFICULTAD = [
        'Cambio de módulo / pantalla' => 2, 'Cambio de batería' => 1, 'Reparación de pin de carga' => 3, 'Reparación de cámaras' => 2,
        'Reparación de audio' => 2, 'Reparación de botones' => 3, 'Problema de señal o conectividad' => 3, 'Daño por humedad' => 5,
        'Problema de software' => 2, 'Mantenimiento' => 1,
    ];

    /**
     * Tipos de tarea: texto, capacidad necesaria, habilidad que pesa, minutos base (sin
     * ajustes), prioridad base (más alto = antes) y si atiende a un cliente presente.
     */
    public const TAREAS = [
        'supervision' => ['texto' => 'Intervención', 'capacidad' => 'supervision', 'habilidad' => 'administracion', 'minutos' => 15, 'prioridad' => 95],
        'venta' => ['texto' => 'Venta', 'capacidad' => 'venta', 'habilidad' => 'ventas', 'minutos' => 12, 'prioridad' => 90],
        'recepcion' => ['texto' => 'Recepción', 'capacidad' => 'recepcion', 'habilidad' => 'atencion', 'minutos' => 15, 'prioridad' => 85],
        'entrega' => ['texto' => 'Entrega', 'capacidad' => 'entrega', 'habilidad' => 'atencion', 'minutos' => 10, 'prioridad' => 80],
        'reclamo' => ['texto' => 'Atención de un reclamo', 'capacidad' => 'atencion', 'habilidad' => 'atencion', 'minutos' => 15, 'prioridad' => 75],
        'aprobacion' => ['texto' => 'Respuesta a cotización', 'capacidad' => 'atencion', 'habilidad' => 'atencion', 'minutos' => 6, 'prioridad' => 70],
        'control_calidad' => ['texto' => 'Control de calidad', 'capacidad' => 'control_calidad', 'habilidad' => 'calidad', 'minutos' => 15, 'prioridad' => 60],
        'cotizacion' => ['texto' => 'Cotización', 'capacidad' => 'cotizacion', 'habilidad' => 'tecnica', 'minutos' => 10, 'prioridad' => 55],
        'reparacion' => ['texto' => 'Reparación', 'capacidad' => 'reparacion', 'habilidad' => 'tecnica', 'minutos' => 20, 'prioridad' => 50],
        'diagnostico' => ['texto' => 'Diagnóstico', 'capacidad' => 'diagnostico', 'habilidad' => 'tecnica', 'minutos' => 15, 'prioridad' => 45],
        'mercaderia' => ['texto' => 'Reposición de mercadería', 'capacidad' => 'mercaderia', 'habilidad' => 'administracion', 'minutos' => 20, 'prioridad' => 30],
        'ajuste' => ['texto' => 'Conteo de stock', 'capacidad' => 'ajuste_stock', 'habilidad' => 'administracion', 'minutos' => 30, 'prioridad' => 10],
    ];

    public const MODALIDADES = [
        'mensual' => 'Sueldo mensual',
        'jornal' => 'Por jornada',
        'por_hora' => 'Por hora',
    ];

    public const ESTADOS = [
        'activo' => 'Activo',
        'licencia' => 'De licencia (paga)',
        'vacaciones' => 'De vacaciones (pagas)',
        'suspendido' => 'Suspendido (sin goce)',
        'inactivo' => 'Desactivado',
    ];

    /** Objetivos del período (mes virtual) que dan una bonificación al cumplirse. */
    public const OBJETIVOS = [
        'reparaciones' => ['texto' => 'Reparaciones terminadas', 'tarea' => 'reparacion'],
        'diagnosticos' => ['texto' => 'Diagnósticos', 'tarea' => 'diagnostico'],
        'controles' => ['texto' => 'Controles de calidad', 'tarea' => 'control_calidad'],
        'recepciones' => ['texto' => 'Equipos recibidos', 'tarea' => 'recepcion'],
        'entregas' => ['texto' => 'Equipos entregados', 'tarea' => 'entrega'],
        'ventas_cantidad' => ['texto' => 'Ventas concretadas', 'tarea' => 'venta'],
        'ventas_importe' => ['texto' => 'Importe vendido ($)', 'tarea' => 'venta'],
    ];

    public const ASISTENCIAS = [
        'presente' => 'Presente', 'tarde' => 'Llegó tarde', 'ausente' => 'Ausente', 'feriado' => 'Feriado',
        'licencia' => 'Licencia', 'vacaciones' => 'Vacaciones', 'suspendido' => 'Suspendido',
    ];

    /**
     * Reglas generales de la nómina y del comportamiento (editables en el Centro).
     * El recargo de horas extra arranca en 50 % y las cargas sociales en 0 %: se ajustan en
     * la configuración (la simulación no afirma ningún cálculo legal ni fiscal).
     */
    public const CONFIG_INICIAL = [
        'recargo_extra_pct' => 50,
        'regla_ausencia' => 'descontar', // descontar | pagar
        'feriado_pago' => true,
        'tolerancia_tarde_min' => 10,
        'descontar_tarde' => true,
        'cargas_sociales_pct' => 0,
        'max_tardes_presentismo' => 2,
        'tolerancia_espera_min' => 45,
        'max_decisiones_por_paso' => 12,
        'umbral_stock' => 2,
        'dias_conteo' => 7,
        'espera_intervencion_min' => 60,
        // Economía de la simulación (etapa R7): dólar con que se valúa el costo de proveedor (USDT) y
        // costo estimado de un artículo sin costo de proveedor (% del precio de venta). No son los reales.
        'tipo_cambio_base' => 1200,
        'costo_estimado_pct' => 55,
        // Fase 1 (S2/S3): el costo estimado sigue al dólar de la simulación; las compras se pagan a los
        // días indicados; gasto fijo de cada día abierto (alquiler, servicios) registrado en Finanzas.
        'costo_dolarizado' => true,
        'plazo_pago_proveedor_dias' => 7,
        'gasto_fijo_diario' => 0,
    ];

    public static function especialidadDe(?string $plantilla): ?string
    {
        foreach (self::ESPECIALIDADES as $clave => $e) {
            if (in_array($plantilla, $e['trabajos'], true)) {
                return $clave;
            }
        }

        return null;
    }

    public static function dificultad(?string $plantilla): int
    {
        return self::DIFICULTAD[$plantilla] ?? 2;
    }

    /** Horario inicial: lunes a viernes 10:30–19:00 con 30 min de descanso; sábado 10:30–15:00. */
    public static function horarioInicial(): array
    {
        $dias = [];
        foreach (range(1, 5) as $d) {
            $dias[(string) $d] = ['entrada' => '10:30', 'salida' => '19:00'];
        }
        $dias['6'] = ['entrada' => '10:30', 'salida' => '15:00'];
        $dias['7'] = null;

        return ['dias' => $dias, 'descanso' => ['inicio' => '14:00', 'minutos' => 30, 'pago' => false]];
    }

    /** Para el formulario del panel. */
    public static function paraFormulario(): array
    {
        $lista = fn (array $a) => collect($a)->map(fn ($v, $k) => ['valor' => $k, 'texto' => is_array($v) ? $v['texto'] : $v])->values()->all();

        return [
            'roles' => collect(self::ROLES)->map(fn ($r, $k) => ['valor' => $k, 'texto' => $r['texto'], 'admite' => $r['admite'], 'defecto' => $r['defecto']])->values()->all(),
            'capacidades' => $lista(self::CAPACIDADES),
            'habilidades' => $lista(self::HABILIDADES),
            'especialidades' => collect(self::ESPECIALIDADES)->map(fn ($e, $k) => ['valor' => $k, 'texto' => $e['texto'], 'trabajos' => $e['trabajos']])->values()->all(),
            'modalidades' => $lista(self::MODALIDADES),
            'estados' => $lista(self::ESTADOS),
            'objetivos' => $lista(self::OBJETIVOS),
            'horario' => self::horarioInicial(),
            'trabajos' => array_keys(GeneradorDemo::TRABAJOS),
            // S6/S7: roles de MobilPro para el usuario del empleado y qué capacidades del simulador permite cada uno.
            'roles_sistema' => UsuariosVirtuales::paraFormulario(),
        ];
    }
}
