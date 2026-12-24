<?php

namespace App\Ai\Tools\Clini;

use App\Models\Cliente;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Stringable;

/**
 * Cuenta corriente de clientes (`cuentas.ver`): el saldo y los últimos movimientos de uno, o quiénes deben o tienen
 * plata a favor. Lleva nombres de clientes: solo en conversaciones con «Tiene datos de clientes».
 */
class CuentaCorrienteCliente extends Herramienta
{
    private const MOVIMIENTOS = 20;

    private const LISTA = 40;

    protected function capacidad(): string
    {
        return 'cuentas.ver';
    }

    protected function datosPersonales(): bool
    {
        return true;
    }

    public function description(): Stringable|string
    {
        return 'Cuenta corriente de clientes. Con «cliente» (id de buscar_clientes): saldo (deuda o a favor) y los últimos movimientos '
            .'con el saldo después de cada uno. Con «listar» = deudores o a_favor: los clientes que deben o que tienen plata a favor, '
            .'de mayor a menor.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cliente' => $schema->integer()->description('Id del cliente.'),
            'listar' => $schema->string()->enum(['', 'deudores', 'a_favor']),
            'desde' => $schema->string()->description('Movimientos desde esta fecha, AAAA-MM-DD (solo con cliente).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        if (is_numeric($datos['cliente'] ?? null)) {
            return $this->cliente((int) $datos['cliente'], self::fecha($datos['desde'] ?? null));
        }
        $listar = (string) ($datos['listar'] ?? '');
        if (! in_array($listar, ['deudores', 'a_favor'], true)) {
            return 'Decime el id del cliente, o «listar» = deudores o a_favor.';
        }
        $saldos = DB::table('cliente_movimientos')->selectRaw('cliente_id, SUM(importe * signo) AS saldo')->groupBy('cliente_id')
            ->havingRaw($listar === 'deudores' ? 'SUM(importe * signo) < 0' : 'SUM(importe * signo) > 0')
            ->orderByRaw($listar === 'deudores' ? 'SUM(importe * signo) ASC' : 'SUM(importe * signo) DESC')->limit(self::LISTA)->get();
        if ($saldos->isEmpty()) {
            return $listar === 'deudores' ? 'Ningún cliente tiene deuda.' : 'Ningún cliente tiene plata a favor.';
        }
        $clientes = Cliente::query()->whereIn('id', $saldos->pluck('cliente_id'))->get(['id', 'nombre', 'apellido', 'categoria'])->keyBy('id');
        $total = $saldos->reduce(fn (string $t, $s) => Dinero::sumar($t, Dinero::normalizar($s->saldo)), '0.00');

        return ($listar === 'deudores' ? 'Clientes con deuda' : 'Clientes con plata a favor')." ({$saldos->count()}, total "
            .Dinero::formatear(ltrim($total, '-')).'):'."\n".$saldos->map(function ($s) use ($clientes) {
                $c = $clientes[$s->cliente_id] ?? null;

                return "- id {$s->cliente_id}: ".($c ? trim("{$c->nombre} {$c->apellido}").' · '.(Cliente::CATEGORIAS[$c->categoria] ?? $c->categoria) : 'cliente')
                    .' · '.Dinero::formatear(ltrim(Dinero::normalizar($s->saldo), '-'));
            })->implode("\n");
    }

    private function cliente(int $id, ?string $desde): string
    {
        $c = Cliente::query()->find($id);
        if ($c === null) {
            return 'No hay un cliente con ese id: buscalo con buscar_clientes.';
        }
        $r = CuentaCorriente::resumenDe($c);
        $estado = CuentaCorriente::ESTADOS[$r['estado']] ?? $r['estado'];
        $lineas = ["Cliente id {$c->id}: ".trim("{$c->nombre} {$c->apellido}")." · {$estado}"
            .($r['estado'] === 'deuda' ? ' de '.Dinero::formatear($r['deuda']) : ($r['estado'] === 'a_favor' ? ' de '.Dinero::formatear($r['a_favor']) : ''))
            ." · {$r['movimientos']} movimientos"];
        $movimientos = CuentaCorriente::historial($c, array_filter(['desde' => $desde]), self::MOVIMIENTOS);
        if ($movimientos->total() > 0) {
            $lineas[] = 'Últimos movimientos (del más nuevo al más viejo; el saldo negativo es deuda):';
            foreach ($movimientos->items() as $m) {
                $lineas[] = "- {$m['fecha']} · {$m['tipo_texto']} · ".($m['signo'] < 0 ? '−' : '+').Dinero::formatear($m['importe'])
                    ." · {$m['concepto']} · saldo ".Dinero::formatear($m['saldo_resultante']).($m['usuario'] ? " · {$m['usuario']}" : '')
                    .($m['revertido_por'] ? ' · revertido' : '');
            }
        }

        return implode("\n", $lineas)."\nFicha: ".route('panel.clientes.show', $c->id);
    }
}
