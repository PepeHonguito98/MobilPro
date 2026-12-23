<?php

namespace App\Ai\Tools\Clini;

use App\Models\OrdenReparacion;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Busca órdenes de reparación. Sin «Tiene datos de clientes» no manda el nombre del cliente (va a servicios gratis que
 * entrenan con lo recibido). Los importes, solo a quien los ve. Patrón, PIN y contraseña nunca.
 */
class BuscarOrdenes extends Herramienta
{
    private const MAXIMO = 40;

    protected function capacidad(): string
    {
        return 'ordenes.ver';
    }

    public function description(): Stringable|string
    {
        return 'Busca órdenes de reparación por número, equipo o cliente, y filtra por estado, atrasadas o fecha de ingreso. '
            .'Devuelve número, estado, equipo, falla, técnico, fechas y, si la persona puede verlo, el precio. '
            .'También cuenta cuántas hay en cada estado (con "contar": true).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'buscar' => $schema->string()->description('Número de orden, modelo de equipo o cliente. Vacío = todas.'),
            'estado' => $schema->string()->enum(['', ...array_keys(OrdenReparacion::ESTADOS)])->description('Estado exacto. Vacío = todos.'),
            'atrasadas' => $schema->boolean()->description('Solo las que pasaron su fecha estimada y no están listas.'),
            'desde' => $schema->string()->description('Ingresadas desde esta fecha, AAAA-MM-DD.'),
            'hasta' => $schema->string()->description('Ingresadas hasta esta fecha, AAAA-MM-DD.'),
            'contar' => $schema->boolean()->description('Devolver solo la cantidad por estado, sin el detalle.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $estado = array_key_exists((string) ($datos['estado'] ?? ''), OrdenReparacion::ESTADOS) ? $datos['estado'] : null;
        $desde = self::fecha($datos['desde'] ?? null);
        $hasta = self::fecha($datos['hasta'] ?? null);
        $consulta = OrdenReparacion::query()
            // Sin datos de clientes no se busca por cliente: solo por número y equipo.
            ->where(fn ($q) => $this->privado ? $q->buscar((string) ($datos['buscar'] ?? ''))
                : $q->buscar((string) ($datos['buscar'] ?? ''), 'orden')->orWhere(fn ($q) => $q->buscar((string) ($datos['buscar'] ?? ''), 'equipo')))
            ->when($estado, fn ($q) => $q->where('estado', $estado))
            ->when($datos['atrasadas'] ?? false, fn ($q) => $q->atrasadas())
            ->when($desde, fn ($q) => $q->where('fecha_ingreso', '>=', $desde.' 00:00:00'))
            ->when($hasta, fn ($q) => $q->where('fecha_ingreso', '<=', $hasta.' 23:59:59'));

        if ($datos['contar'] ?? false) {
            $cuenta = (clone $consulta)->toBase()->selectRaw('estado, COUNT(*) AS n')->groupBy('estado')->pluck('n', 'estado');
            if ($cuenta->isEmpty()) {
                return 'No hay órdenes con esos filtros.';
            }

            return "Órdenes por estado:\n".$cuenta->map(fn ($n, $e) => '- '.(OrdenReparacion::ESTADOS[$e] ?? $e).": {$n}")->implode("\n")
                ."\nTotal: ".$cuenta->sum();
        }

        $total = (clone $consulta)->count();
        if ($total === 0) {
            return 'No hay órdenes con esos filtros.';
        }
        $importes = DatosEconomicos::verImportes($this->usuario);
        $fecha = fn ($f) => $f?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y');
        $renglones = $consulta->with(['dispositivo.marca', 'tecnico:id,name', ...($this->privado ? ['cliente:id,nombre,apellido'] : [])])
            ->orderByDesc('fecha_ingreso')->orderByDesc('id')->limit(self::MAXIMO)->get()
            ->map(fn (OrdenReparacion $o) => "- {$o->numero} · ".(OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado).' · '.$o->nombreEquipoActual()
                .' · falla: '.str($o->falla_declarada)->squish()->limit(80)
                .' · ingresó '.$fecha($o->fecha_ingreso)
                .($o->fecha_estimada ? ' · estimada '.$o->fecha_estimada->format('d/m/Y') : '')
                .($o->tecnico ? " · técnico {$o->tecnico->name}" : '')
                .($this->privado && $o->cliente ? ' · cliente '.trim($o->cliente->nombre.' '.$o->cliente->apellido) : '')
                .($importes && $o->precio_desde !== null ? ' · precio $'.number_format((float) $o->precio_desde, 0, ',', '.') : ''))
            ->implode("\n");
        $mas = $total > self::MAXIMO ? "\n(Hay {$total}; se muestran las ".self::MAXIMO.' más recientes.)' : '';
        $sinCliente = $this->privado ? '' : "\n(Sin nombres de clientes: esta conversación no está marcada «Tiene datos de clientes».)";

        return "Órdenes ({$total}):\n{$renglones}{$mas}{$sinCliente}";
    }
}
