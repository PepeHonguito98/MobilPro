<?php

namespace App\Models;

use App\Support\Simulacion\Personal\CatalogoPersonal;
use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/**
 * Empleado virtual del simulador (etapa R3). Siempre en la base de demostración.
 *
 * No es un usuario: no inicia sesión, no tiene rol ni permisos del sistema. Opera dentro
 * de la simulación con la identidad de un actor de la demo de su mismo rol (actor_id), y
 * sus capacidades son las de la simulación (CatalogoPersonal::CAPACIDADES), no permisos.
 */
class SimulacionEmpleado extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_empleados';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'sueldo' => 'decimal:2', 'bono_presentismo' => 'decimal:2', 'capacidades' => 'array', 'especialidades' => 'array', 'habilidades' => 'array', 'horario' => 'array', 'objetivos' => 'array',
            'comisiones' => 'array', 'experiencia_meses' => 'integer', 'autonomia' => 'integer', 'productividad' => 'integer',
            'dificultad_maxima' => 'integer', 'max_ordenes' => 'integer', 'asistencia_pct' => 'integer', 'puntualidad_pct' => 'integer',
            'permite_extra' => 'boolean', 'max_extra_min' => 'integer', 'actor_id' => 'integer',
        ];
    }

    public function nombreCompleto(): string
    {
        return trim($this->nombre.' '.$this->apellido);
    }

    /** Nombre para los eventos: «Lucía Romero (Técnico)». */
    public function etiqueta(): string
    {
        return $this->nombreCompleto().' ('.(CatalogoPersonal::ROLES[$this->rol]['texto'] ?? $this->rol).')';
    }

    public function puede(string $capacidad): bool
    {
        return in_array($capacidad, $this->capacidades ?? [], true);
    }

    /** Nivel 1–5 de una habilidad (3 si no se configuró). */
    public function habilidad(string $clave): int
    {
        return max(1, min(5, (int) (($this->habilidades ?? [])[$clave] ?? 3)));
    }

    /** Horario del día de la semana ISO (1 = lunes): ['entrada' => 'HH:MM', 'salida' => 'HH:MM'] o null si no trabaja. */
    public function horarioDia(int $diaIso): ?array
    {
        $d = ($this->horario['dias'] ?? [])[(string) $diaIso] ?? ($this->horario['dias'] ?? [])[$diaIso] ?? null;

        return is_array($d) && ! empty($d['entrada']) && ! empty($d['salida']) ? $d : null;
    }

    /** @return array{inicio: ?string, minutos: int, pago: bool} */
    public function descanso(): array
    {
        $d = $this->horario['descanso'] ?? [];

        return ['inicio' => $d['inicio'] ?? null, 'minutos' => (int) ($d['minutos'] ?? 0), 'pago' => (bool) ($d['pago'] ?? false)];
    }

    /** Especialista en ese tipo de trabajo (sin especialidades = generalista). */
    public function esEspecialista(?string $plantilla): bool
    {
        return $plantilla !== null && in_array(CatalogoPersonal::especialidadDe($plantilla), $this->especialidades ?? [], true);
    }

    /** ¿Puede hacer ese tipo de trabajo? Un generalista hace todos; un especialista, solo los suyos. */
    public function aceptaTrabajo(?string $plantilla): bool
    {
        return ($this->especialidades ?? []) === [] || $this->esEspecialista($plantilla);
    }
}
