<?php

namespace App\Ai\Tools\Clini;

use App\Support\Clientes\CuentaCorriente;
use App\Support\Estadisticas\EstadisticasPersonas;
use App\Support\Estadisticas\Periodo;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Stringable;

/**
 * Desempeño individual o del equipo (lo mismo que Análisis → Estadísticas del equipo): reparadas por tipo de trabajo
 * (cuántos ISP, FRP, módulos…), cotizadas, entregas, horas, ventas y acciones, contra el período anterior. Los importes,
 * solo si la persona que pregunta tiene «analisis.ver».
 */
class ConsultarDesempeno extends Herramienta
{
    protected function capacidad(): string
    {
        return 'clini.usar';
    }

    public function description(): Stringable|string
    {
        return 'Consulta el desempeño de los empleados en un período: reparadas (y cuántas de cada tipo de trabajo, como ISP, FRP o '
            .'cambio de módulo), no reparadas, cotizadas, tomadas, entregadas, horas trabajadas, ventas, órdenes recibidas, presupuestos '
            .'aceptados, devoluciones y acciones registradas, comparado con el período anterior de igual duración. Sirve para «¿cuántos '
            .'ISP hizo Juan este mes?», «¿quién reparó más esta semana?» o «comparame a los técnicos». Sin fechas, el mes en curso.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'desde' => $schema->string()->description('Fecha inicial, AAAA-MM-DD. Vacío: el primero del mes.'),
            'hasta' => $schema->string()->description('Fecha final, AAAA-MM-DD. Vacío: hoy.'),
            'persona' => $schema->string()->description('Parte del nombre de un empleado para ver solo a esa persona, con detalle. Vacío: todo el equipo.'),
            'tipo_trabajo' => $schema->string()->description('Parte del nombre de un tipo de trabajo (ej. ISP) para ver cuántos hizo cada uno.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $hoy = Carbon::now(CuentaCorriente::ZONA)->startOfDay();
        $desde = Periodo::fecha(self::fecha($datos['desde'] ?? null)) ?? $hoy->copy()->startOfMonth();
        $hasta = Periodo::fecha(self::fecha($datos['hasta'] ?? null)) ?? $hoy;
        if ($desde->gt($hasta)) {
            [$desde, $hasta] = [$hasta, $desde];
        }
        if ($desde->diffInDays($hasta) > Periodo::MAX_DIAS) {
            $desde = $hasta->copy()->subDays(Periodo::MAX_DIAS);
        }
        $importes = $this->usuario->can('analisis.ver');
        $equipo = EstadisticasPersonas::equipo($desde, $hasta, 'dia', $this->usuario, $importes);
        $personas = collect($equipo['personas']);

        $nombre = mb_strtolower(trim((string) ($datos['persona'] ?? '')));
        if ($nombre !== '') {
            $personas = $personas->filter(fn ($p) => str_contains(mb_strtolower($p['nombre']), $nombre))->values();
            if ($personas->isEmpty()) {
                return "No hay ningún empleado que se llame «{$datos['persona']}».";
            }
        }
        $tipo = mb_strtolower(trim((string) ($datos['tipo_trabajo'] ?? '')));
        $periodo = "Del {$desde->format('d/m/Y')} al {$hasta->format('d/m/Y')}";
        $lineas = [$periodo.($importes ? '' : ' (sin importes: la persona que pregunta no los ve)').'. Entre paréntesis, el período anterior.'];

        if ($tipo !== '') {
            $lineas[] = "Reparadas del tipo «{$datos['tipo_trabajo']}», por persona:";
            foreach ($personas as $p) {
                $n = collect($p['por_tipo'])->filter(fn ($v, $t) => str_contains(mb_strtolower($t), $tipo))->sum();
                $lineas[] = "- {$p['nombre']}: {$n}";
            }
            $lineas[] = 'Solo cuentan las órdenes cerradas como reparadas que tienen ese tipo de trabajo marcado.';
        }

        foreach ($personas as $p) {
            $partes = [];
            foreach (EstadisticasPersonas::INDICADORES as $k => [$etiqueta, , $esImporte]) {
                if (! array_key_exists($k, $p) || ((float) $p[$k] === 0.0 && (float) ($p['anterior'][$k] ?? 0) === 0.0)) {
                    continue;
                }
                $valor = fn ($v) => $k === 'segundos' ? round(((int) $v) / 3600, 1).' h' : ($esImporte ? '$'.number_format((float) $v, 0, ',', '.') : (string) $v);
                $partes[] = "{$etiqueta}: {$valor($p[$k])} ({$valor($p['anterior'][$k] ?? 0)})";
            }
            $linea = "- {$p['nombre']}".($p['rol'] ? " ({$p['rol']})" : '').': '.($partes === [] ? 'sin actividad registrada' : implode('; ', $partes));
            if ($p['por_tipo'] !== [] && ($nombre !== '' || $tipo === '')) {
                $linea .= '. Reparadas por tipo: '.collect($p['por_tipo'])->map(fn ($n, $t) => "{$t} {$n}")->implode(', ');
            }
            if ($nombre !== '' && $p['por_modulo'] !== []) {
                $linea .= '. Acciones por sección: '.collect($p['por_modulo'])->map(fn ($n, $m) => ($equipo['modulos'][$m] ?? $m)." {$n}")->implode(', ');
            }
            $lineas[] = $linea;
        }

        return implode("\n", $lineas)."\nEl detalle con gráficos está en Análisis → Estadísticas del equipo: ".route('panel.estadisticas.equipo', [
            'desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d')]);
    }
}
