<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/**
 * Cliente virtual del simulador (etapa R6). Siempre en la base de demostración.
 *
 * Identidad ficticia y rasgos que guían sus decisiones (presupuesto, exigencia, paciencia,
 * sensibilidad al precio y a la espera, urgencia, preferencias), más su estado (satisfacción,
 * fidelidad, contadores y próxima visita). Para operar en el negocio simulado lo representa
 * un cliente de la demo (cliente_id), que se crea la primera vez que hace falta.
 */
class SimulacionClienteVirtual extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_clientes_virtuales';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'presupuesto' => 'decimal:2', 'gasto_total' => 'decimal:2', 'preferencias' => 'array', 'ultima_visita' => 'datetime', 'proxima_visita' => 'datetime',
            'edad' => 'integer', 'perfil_id' => 'integer', 'corrida_id' => 'integer', 'cliente_id' => 'integer', 'exigencia' => 'integer', 'paciencia_min' => 'integer',
            'sensibilidad_precio' => 'integer', 'sensibilidad_espera' => 'integer', 'urgencia' => 'integer', 'frecuencia_dias' => 'integer', 'fidelidad' => 'integer',
            'prob_regreso' => 'integer', 'prob_abandono' => 'integer', 'satisfaccion' => 'integer', 'visitas' => 'integer', 'compras' => 'integer',
            'reparaciones' => 'integer', 'cotizaciones_aceptadas' => 'integer', 'cotizaciones_rechazadas' => 'integer', 'reclamos' => 'integer',
            'garantias' => 'integer', 'abandonos' => 'integer', 'regresos' => 'integer',
        ];
    }

    public function nombreCompleto(): string
    {
        return trim($this->nombre.' '.$this->apellido);
    }

    /** Preferencia (interés: compra | reparacion | ambos; medio de pago; producto). */
    public function preferencia(string $clave, mixed $defecto = null): mixed
    {
        return ($this->preferencias ?? [])[$clave] ?? $defecto;
    }
}
