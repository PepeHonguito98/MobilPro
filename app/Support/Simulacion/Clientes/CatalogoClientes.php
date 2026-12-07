<?php

namespace App\Support\Simulacion\Clientes;

/**
 * Catálogo de los clientes virtuales (etapa R6): rasgos, perfiles iniciales y tipos de
 * hechos del historial. Los perfiles son configurables desde el Centro de simulación.
 */
final class CatalogoClientes
{
    /** Rasgos de un cliente: texto, mínimo y máximo permitidos. */
    public const RASGOS = [
        'presupuesto' => ['texto' => 'Presupuesto disponible ($)', 'min' => 1000, 'max' => 5000000],
        'exigencia' => ['texto' => 'Nivel de exigencia (1–5)', 'min' => 1, 'max' => 5],
        'paciencia_min' => ['texto' => 'Paciencia: minutos que tolera esperar', 'min' => 3, 'max' => 240],
        'sensibilidad_precio' => ['texto' => 'Sensibilidad al precio (1–5)', 'min' => 1, 'max' => 5],
        'sensibilidad_espera' => ['texto' => 'Sensibilidad a la espera (1–5)', 'min' => 1, 'max' => 5],
        'urgencia' => ['texto' => 'Urgencia (1–5)', 'min' => 1, 'max' => 5],
        'frecuencia_dias' => ['texto' => 'Frecuencia de compra: cada cuántos días vuelve', 'min' => 1, 'max' => 365],
        'fidelidad' => ['texto' => 'Fidelidad inicial (0–100)', 'min' => 0, 'max' => 100],
        'prob_regreso' => ['texto' => 'Probabilidad de regresar (%)', 'min' => 0, 'max' => 100],
        'prob_abandono' => ['texto' => 'Probabilidad de abandonar una operación (%)', 'min' => 0, 'max' => 100],
        'edad' => ['texto' => 'Edad', 'min' => 16, 'max' => 90],
    ];

    public const INTERESES = ['compra' => 'Comprar (accesorios, repuestos, equipos)', 'reparacion' => 'Reparar su equipo', 'ambos' => 'Las dos cosas'];

    public const MEDIOS = ['efectivo' => 'Efectivo', 'transferencia' => 'Transferencia', 'tarjeta' => 'Tarjeta', 'cualquiera' => 'Cualquiera'];

    public const PRODUCTOS = ['cualquiera' => 'Cualquier producto', 'accesorios' => 'Accesorios y repuestos', 'equipos' => 'Equipos'];

    public const ESTADOS = ['activo' => 'Activo', 'en_local' => 'En el local', 'perdido' => 'Dejó de venir', 'retirado' => 'Retirado (intervención)'];

    /** Perfiles con los que arranca la configuración (editables). */
    public const PERFILES_INICIALES = [
        'precio' => ['nombre' => 'Busca precio', 'descripcion' => 'Compara y rechaza lo caro; presupuesto medio.', 'peso' => 30, 'rasgos' => [
            'presupuesto' => [15000, 60000], 'exigencia' => [2, 3], 'paciencia_min' => [20, 40], 'sensibilidad_precio' => [4, 5], 'sensibilidad_espera' => [2, 3],
            'urgencia' => [1, 3], 'frecuencia_dias' => [30, 90], 'fidelidad' => [25, 45], 'prob_regreso' => [30, 50], 'prob_abandono' => [10, 25], 'edad' => [18, 70],
            'interes' => 'ambos', 'medio' => 'efectivo', 'producto' => 'accesorios']],
        'urgente' => ['nombre' => 'Apurado', 'descripcion' => 'Paga más si se resuelve rápido; poca paciencia.', 'peso' => 20, 'rasgos' => [
            'presupuesto' => [60000, 200000], 'exigencia' => [3, 4], 'paciencia_min' => [8, 20], 'sensibilidad_precio' => [1, 2], 'sensibilidad_espera' => [4, 5],
            'urgencia' => [4, 5], 'frecuencia_dias' => [45, 120], 'fidelidad' => [30, 50], 'prob_regreso' => [35, 55], 'prob_abandono' => [15, 30], 'edad' => [22, 60],
            'interes' => 'reparacion', 'medio' => 'tarjeta', 'producto' => 'cualquiera']],
        'fiel' => ['nombre' => 'Cliente de la casa', 'descripcion' => 'Vuelve seguido y tolera más; alta fidelidad.', 'peso' => 20, 'rasgos' => [
            'presupuesto' => [40000, 150000], 'exigencia' => [2, 3], 'paciencia_min' => [30, 60], 'sensibilidad_precio' => [2, 3], 'sensibilidad_espera' => [1, 3],
            'urgencia' => [2, 3], 'frecuencia_dias' => [15, 45], 'fidelidad' => [70, 90], 'prob_regreso' => [70, 90], 'prob_abandono' => [3, 10], 'edad' => [25, 80],
            'interes' => 'ambos', 'medio' => 'cualquiera', 'producto' => 'cualquiera']],
        'exigente' => ['nombre' => 'Exigente', 'descripcion' => 'Buen presupuesto, poca tolerancia a errores y demoras.', 'peso' => 15, 'rasgos' => [
            'presupuesto' => [80000, 250000], 'exigencia' => [5, 5], 'paciencia_min' => [15, 30], 'sensibilidad_precio' => [2, 3], 'sensibilidad_espera' => [3, 5],
            'urgencia' => [3, 4], 'frecuencia_dias' => [30, 90], 'fidelidad' => [35, 55], 'prob_regreso' => [40, 60], 'prob_abandono' => [10, 20], 'edad' => [25, 65],
            'interes' => 'ambos', 'medio' => 'transferencia', 'producto' => 'equipos']],
        'ajustado' => ['nombre' => 'Presupuesto ajustado', 'descripcion' => 'Presupuesto bajo: acepta la opción más económica.', 'peso' => 15, 'rasgos' => [
            'presupuesto' => [8000, 30000], 'exigencia' => [1, 3], 'paciencia_min' => [30, 60], 'sensibilidad_precio' => [4, 5], 'sensibilidad_espera' => [1, 2],
            'urgencia' => [1, 2], 'frecuencia_dias' => [60, 150], 'fidelidad' => [30, 50], 'prob_regreso' => [30, 50], 'prob_abandono' => [10, 20], 'edad' => [16, 75],
            'interes' => 'reparacion', 'medio' => 'efectivo', 'producto' => 'accesorios']],
    ];

    public const HECHOS = [
        'visita' => 'Llegó al local', 'regreso' => 'Volvió al local', 'abandono' => 'Se fue sin ser atendido', 'compra' => 'Compró', 'sin_compra' => 'Consultó y no compró',
        'reparacion' => 'Dejó un equipo para reparar', 'sin_reparacion' => 'No dejó el equipo', 'cotizacion_aceptada' => 'Aceptó la cotización',
        'cotizacion_rechazada' => 'Rechazó la cotización', 'alternativa' => 'Recibió una alternativa más económica', 'pago' => 'Pagó', 'pago_pendiente' => 'Dejó saldo pendiente',
        'retiro' => 'Retiró su equipo', 'reclamo' => 'Reclamó', 'queja' => 'Se quejó', 'garantia' => 'Pidió la garantía', 'reclamo_resuelto' => 'Su reclamo se resolvió',
        'reclamo_rechazado' => 'Su reclamo no prosperó', 'perdido' => 'Dejó de venir al negocio', 'cambio' => 'Cambio manual (intervención)',
    ];

    /** Validación de los rangos de un perfil. */
    public static function reglasPerfil(): array
    {
        $r = [
            'nombre' => ['required', 'string', 'max:60'], 'descripcion' => ['nullable', 'string', 'max:255'], 'peso' => ['required', 'integer', 'min:0', 'max:100'],
            'activo' => ['required', 'boolean'], 'rasgos' => ['required', 'array'],
            'rasgos.interes' => ['required', 'in:'.implode(',', array_keys(self::INTERESES))],
            'rasgos.medio' => ['required', 'in:'.implode(',', array_keys(self::MEDIOS))],
            'rasgos.producto' => ['required', 'in:'.implode(',', array_keys(self::PRODUCTOS))],
        ];
        foreach (self::RASGOS as $k => $d) {
            $r["rasgos.{$k}"] = ['required', 'array', 'size:2'];
            $r["rasgos.{$k}.*"] = ['required', 'numeric', 'min:'.$d['min'], 'max:'.$d['max']];
        }

        return $r;
    }

    public static function paraFormulario(): array
    {
        $lista = fn (array $a) => collect($a)->map(fn ($t, $k) => ['valor' => $k, 'texto' => $t])->values()->all();

        return [
            'rasgos' => collect(self::RASGOS)->map(fn ($d, $k) => ['clave' => $k] + $d)->values()->all(),
            'intereses' => $lista(self::INTERESES), 'medios' => $lista(self::MEDIOS), 'productos' => $lista(self::PRODUCTOS),
            'estados' => $lista(self::ESTADOS), 'hechos' => $lista(self::HECHOS),
        ];
    }
}
