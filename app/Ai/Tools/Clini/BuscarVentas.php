<?php

namespace App\Ai\Tools\Clini;

use App\Models\Venta;
use App\Models\VentaDetalle;
use App\Models\VentaPago;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Numerador;
use App\Support\Ventas\HistorialVentas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Busca ventas de mostrador (por número, fechas, cliente, estado o producto) o muestra el detalle de una: productos,
 * pagos, devoluciones y anulación. Sin el historial completo (`ventas.historial`) solo las de hoy y las pendientes de
 * pago, como en la pantalla. La fecha de la venta se guarda en la hora del local (como la muestra la ficha). El nombre del cliente solo en conversaciones con «Tiene datos de clientes».
 */
class BuscarVentas extends Herramienta
{
    private const MAXIMO = 40;

    protected function capacidad(): string
    {
        return 'ventas.ver';
    }

    public function description(): Stringable|string
    {
        return 'Busca ventas de mostrador: por número (ej. "VT-000123" o "123") devuelve el detalle (productos, pagos, devoluciones, '
            .'anulación); si no, lista las ventas que coinciden con fechas, cliente (id de buscar_clientes), estado o producto. '
            .'Para totales del período, resumen_ventas.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'numero' => $schema->string()->description('Número de la venta: devuelve su detalle.'),
            'desde' => $schema->string()->description('Fecha inicial, AAAA-MM-DD.'),
            'hasta' => $schema->string()->description('Fecha final, AAAA-MM-DD.'),
            'cliente' => $schema->integer()->description('Id del cliente.'),
            'estado' => $schema->string()->enum(['', 'pagada', 'pendiente', 'anulada']),
            'producto' => $schema->string()->description('Parte del nombre de un producto vendido.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $numero = trim((string) ($datos['numero'] ?? ''));

        return $numero !== '' ? $this->detalle($numero) : $this->lista($datos);
    }

    /** @param  array<string, mixed>  $datos */
    private function lista(array $datos): string
    {
        $completo = HistorialVentas::completo($this->usuario);
        $desde = self::fecha($datos['desde'] ?? null);
        $hasta = self::fecha($datos['hasta'] ?? null);
        $producto = trim((string) ($datos['producto'] ?? ''));
        $estado = (string) ($datos['estado'] ?? '');
        $q = Venta::query()->with(['usuario:id,name', 'cliente:id,nombre,apellido'])->withCount('detalles')
            ->when(! $completo, fn ($q) => HistorialVentas::limitar($q))
            ->when($desde, fn ($q) => $q->where('fecha', '>=', $desde.' 00:00:00'))
            ->when($hasta, fn ($q) => $q->where('fecha', '<=', $hasta.' 23:59:59'))
            ->when(is_numeric($datos['cliente'] ?? null), fn ($q) => $q->where('cliente_id', (int) $datos['cliente']))
            ->when(array_key_exists($estado, Venta::ESTADOS), fn ($q) => $q->where('estado', $estado))
            ->when($producto !== '', fn ($q) => $q->whereHas('detalles', fn ($d) => $d->whereRaw(Normalizador::columna('descripcion')." LIKE ? ESCAPE '!'", [Normalizador::contiene($producto)])));
        $total = (clone $q)->count();
        $ventas = $q->orderByDesc('fecha')->orderByDesc('id')->limit(self::MAXIMO)->get();
        $aviso = $completo ? '' : "\n({$this->usuario->name} solo ve las ventas de hoy y las pendientes de pago.)";
        if ($ventas->isEmpty()) {
            return 'No hay ventas con esos datos.'.$aviso;
        }

        return "Ventas ({$ventas->count()}".($total > $ventas->count() ? " de {$total}, las más nuevas" : '')."):\n"
            .$ventas->map(fn (Venta $v) => "- {$v->numero} · ".$v->fecha->format('d/m/Y H:i')
                .' · '.(Venta::ESTADOS[$v->estado] ?? $v->estado).' · total '.Dinero::formatear((string) $v->getRawOriginal('total'))
                ." · {$v->detalles_count} productos · vendió ".($v->usuario?->name ?? '—').' · '.$this->cliente($v))->implode("\n").$aviso;
    }

    private function detalle(string $numero): string
    {
        $digitos = ltrim(preg_replace('/\D/', '', $numero) ?? '', '0');
        $v = $digitos === '' ? null : Venta::query()->with(['usuario:id,name', 'anuladaPor:id,name', 'cliente:id,nombre,apellido', 'detalles', 'pagos.usuario:id,name', 'devoluciones'])
            ->where(fn ($q) => $q->where('numero', Numerador::formato(Numerador::VENTA, (int) $digitos))->orWhere('numero', trim($numero)))->first();
        if ($v === null) {
            return "No encontré la venta «{$numero}».";
        }
        if (! HistorialVentas::puedeVer($v, $this->usuario)) {
            return "{$this->usuario->name} solo puede ver las ventas de hoy y las pendientes de pago: {$v->numero} no está entre esas.";
        }
        $f = fn (string $columna, $m) => Dinero::formatear((string) $m->getRawOriginal($columna));
        $lineas = ["{$v->numero} · ".$v->fecha->format('d/m/Y H:i').' · '.(Venta::ESTADOS[$v->estado] ?? $v->estado)
            .' · vendió '.($v->usuario?->name ?? '—').' · '.$this->cliente($v)];
        $lineas[] = 'Subtotal '.$f('subtotal', $v).(Dinero::comparar((string) $v->getRawOriginal('descuento'), '0') > 0
            ? ' · descuento '.$f('descuento', $v).($v->descuento_motivo ? " ({$v->descuento_motivo})" : '') : '').' · total '.$f('total', $v);
        $lineas[] = 'Productos:';
        foreach ($v->detalles as $d) {
            /** @var VentaDetalle $d */
            $lineas[] = "- {$d->cantidad} × {$d->descripcion}".($d->condicion ? " ({$d->condicion})" : '').' a '.$f('precio_unitario', $d)
                .' = '.$f('subtotal', $d).($d->cantidad_devuelta > 0 ? " · devueltas {$d->cantidad_devuelta}" : '');
        }
        $lineas[] = $v->pagos->isEmpty() ? 'Sin pagos registrados.' : 'Pagos: '.$v->pagos->map(fn (VentaPago $p) => (Venta::MEDIOS_PAGO[$p->medio] ?? $p->medio)
            .' '.$f('importe', $p).' ('.$p->created_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m H:i').', '.($p->usuario?->name ?? '—').')')->implode(' · ');
        if ($v->devoluciones->isNotEmpty()) {
            $lineas[] = "Devoluciones: {$v->devoluciones->count()} (el detalle está en la ficha de la venta).";
        }
        if ($v->estado === 'anulada') {
            $lineas[] = 'Anulada el '.$v->anulada_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i').' por '.($v->anuladaPor?->name ?? '—')
                .($v->anulacion_motivo ? ": {$v->anulacion_motivo}" : '');
        }
        if ($v->observaciones) {
            $lineas[] = 'Observaciones: '.str($v->observaciones)->limit(200);
        }

        return implode("\n", $lineas)."\nFicha: ".route('panel.ventas.show', $v->id);
    }

    /** Sin la marca «Tiene datos de clientes», solo el id del cliente. */
    private function cliente(Venta $v): string
    {
        if ($v->cliente_id === null) {
            return 'sin cliente';
        }

        return $this->privado && $v->cliente ? 'cliente '.trim("{$v->cliente->nombre} {$v->cliente->apellido}")." (id {$v->cliente_id})" : "cliente id {$v->cliente_id}";
    }
}
