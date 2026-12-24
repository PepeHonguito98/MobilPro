<?php

namespace App\Ai\Tools\Clini;

use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\JornadaCaja;
use App\Models\MedioPago;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Jornadas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Dinero (`finanzas.ver`): el saldo de cada cuenta (efectivo, bancos, billeteras, divisas) y el estado de la caja de hoy,
 * o los gastos de un período por categoría, como en Cuentas y Gastos.
 */
class ConsultarDinero extends Herramienta
{
    private const GASTOS = 30;

    protected function capacidad(): string
    {
        return 'finanzas.ver';
    }

    public function description(): Stringable|string
    {
        return 'Consulta el dinero del local. ver = cuentas (por defecto): saldo de cada cuenta (con su id, medio y moneda) y el estado de '
            .'la caja de hoy. ver = gastos: los gastos de un período (sin fechas, este mes), el total por categoría, los últimos gastos '
            .'y las categorías con su id (las que pide proponer_gasto).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ver' => $schema->string()->enum(['cuentas', 'gastos']),
            'desde' => $schema->string()->description('Fecha inicial de los gastos, AAAA-MM-DD.'),
            'hasta' => $schema->string()->description('Fecha final de los gastos, AAAA-MM-DD.'),
            'categoria' => $schema->string()->description('Solo los gastos de esta categoría (parte del nombre).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        return ($datos['ver'] ?? 'cuentas') === 'gastos' ? $this->gastos($datos) : $this->cuentas();
    }

    private function cuentas(): string
    {
        $cuentas = Cuentas::listar(true);
        $lineas = [];
        $jornada = Jornadas::vigente();
        $lineas[] = 'Caja de hoy: '.($jornada === null ? 'sin abrir' : (JornadaCaja::ESTADOS[$jornada->estado] ?? $jornada->estado));
        if ($cuentas === []) {
            return $lineas[0]."\nEsta base todavía no tiene cuentas financieras.";
        }
        $lineas[] = 'Cuentas (saldo en su moneda):';
        $pesos = '0.00';
        foreach ($cuentas as $c) {
            $lineas[] = "- id {$c['id']}: {$c['nombre']} · {$c['medio_texto']} · {$c['moneda']} · saldo "
                .($c['moneda'] === 'ARS' ? Dinero::formatear($c['saldo']) : Dinero::normalizar($c['saldo'])." {$c['moneda']}")
                .($c['sistema'] ? ' (del sistema)' : '');
            if ($c['moneda'] === 'ARS') {
                $pesos = Dinero::sumar($pesos, $c['saldo']);
            }
        }
        $lineas[] = 'Total en pesos: '.Dinero::formatear($pesos);

        return implode("\n", $lineas);
    }

    /** @param  array<string, mixed>  $datos */
    private function gastos(array $datos): string
    {
        $hoy = now(CuentaCorriente::ZONA);
        $desde = self::fecha($datos['desde'] ?? null) ?? $hoy->copy()->startOfMonth()->format('Y-m-d');
        $hasta = self::fecha($datos['hasta'] ?? null) ?? $hoy->format('Y-m-d');
        $buscar = mb_strtolower(trim((string) ($datos['categoria'] ?? '')));
        $categorias = GastoCategoria::query()->orderBy('orden')->orderBy('nombre')->get(['id', 'nombre', 'activo']);
        $elegidas = $buscar === '' ? null : $categorias->filter(fn ($c) => str_contains(mb_strtolower($c->nombre), $buscar))->pluck('id');
        if ($elegidas !== null && $elegidas->isEmpty()) {
            return "No hay una categoría «{$buscar}». Categorías: ".$categorias->pluck('nombre')->implode(', ').'.';
        }
        // La fecha del gasto se guarda en la hora del local.
        $q = Gasto::query()->with(['categoria:id,nombre', 'proveedor:id,nombre', 'usuario:id,name'])->whereNull('anulado_at')
            ->whereBetween('fecha', [$desde.' 00:00:00', $hasta.' 23:59:59'])->when($elegidas, fn ($q) => $q->whereIn('categoria_id', $elegidas));
        $porCategoria = (clone $q)->selectRaw('categoria_id, SUM(importe) AS total, COUNT(*) AS cantidad')->groupBy('categoria_id')->get()->keyBy('categoria_id');
        $total = $porCategoria->reduce(fn (string $t, $f) => Dinero::sumar($t, Dinero::normalizar((string) $f->total)), '0.00');

        $lineas = ["Gastos del {$desde} al {$hasta} (sin anulados): total ".Dinero::formatear($total)];
        foreach ($porCategoria->sortByDesc(fn ($f) => (float) $f->total) as $id => $f) {
            $lineas[] = '- '.($categorias->firstWhere('id', $id)?->nombre ?? 'Sin categoría').": {$f->cantidad} gastos, ".Dinero::formatear(Dinero::normalizar((string) $f->total));
        }
        $ultimos = $q->orderByDesc('fecha')->orderByDesc('id')->limit(self::GASTOS)->get();
        if ($ultimos->isNotEmpty()) {
            $lineas[] = 'Últimos gastos:';
            foreach ($ultimos as $g) {
                $lineas[] = '- '.$g->fecha->format('d/m H:i').' · '.($g->categoria?->nombre ?? '—').": {$g->descripcion} · "
                    .Dinero::formatear(Dinero::normalizar((string) $g->getRawOriginal('importe'))).' · '.MedioPago::nombre($g->medio)
                    .($g->proveedor ? " · {$g->proveedor->nombre}" : '').($g->usuario ? " · {$g->usuario->name}" : '');
            }
        }
        $lineas[] = 'Categorías: '.$categorias->where('activo', true)->map(fn ($c) => "id {$c->id} {$c->nombre}")->implode(', ');

        return implode("\n", $lineas);
    }
}
