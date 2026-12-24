<?php

namespace App\Support\Clientes;

use App\Models\ArticuloInventario;
use App\Models\AvisoIngreso;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Ajustes\Negocio;
use App\Support\Esquema\AvisosIngreso as Esquema;
use App\Support\Inventario\NombreArticulo;
use App\Support\Inventario\Stock;
use App\Support\Notificaciones\Notificaciones;
use Illuminate\Validation\ValidationException;

/**
 * K1: «Avisarle cuando haya nuevo ingreso». Se anota desde la ficha del cliente o desde el Inicio: cualquier ingreso
 * (general), un artículo del inventario o un modelo de equipo.
 *
 * - Cuenta como ingreso la mercadería que entra por una compra, un artículo nuevo cargado con stock y un equipo que se
 *   carga o vuelve a tener stock en Equipos en venta (decisión del propietario, 21/12/2026). Las correcciones de stock
 *   de un artículo no cuentan.
 * - Al entrar, el aviso pasa a «llegó» (con lo que entró) y se avisa en la campana. El local le escribe al cliente (el
 *   sistema no manda WhatsApp solo) y lo marca «avisado»: ahí se cierra.
 */
final class AvisosIngreso
{
    /**
     * @param  array{tipo: string, articulo_inventario_id?: ?int, dispositivo_id?: ?int, nota?: ?string}  $datos
     */
    public static function anotar(Cliente $cliente, array $datos, User $usuario): AvisoIngreso
    {
        Esquema::exigir();
        $tipo = $datos['tipo'];
        if ($tipo === 'articulo' && empty($datos['articulo_inventario_id'])) {
            throw ValidationException::withMessages(['articulo_inventario_id' => 'Elegí el artículo que espera.']);
        }
        if ($tipo === 'equipo' && empty($datos['dispositivo_id'])) {
            throw ValidationException::withMessages(['dispositivo_id' => 'Elegí el modelo de equipo que espera.']);
        }
        $nota = trim((string) ($datos['nota'] ?? ''));

        $aviso = AvisoIngreso::create([
            'cliente_id' => $cliente->id,
            'tipo' => $tipo,
            'articulo_inventario_id' => $tipo === 'articulo' ? (int) $datos['articulo_inventario_id'] : null,
            'dispositivo_id' => $tipo === 'equipo' ? (int) $datos['dispositivo_id'] : null,
            'nota' => $nota !== '' ? mb_substr($nota, 0, 300) : null,
            'estado' => 'esperando',
            'user_id' => $usuario->id,
        ]);
        RegistroActividad::registrar('clientes', 'aviso_ingreso', 'info',
            "Aviso de nuevo ingreso para {$cliente->nombreCompleto()}: ".self::queEspera($aviso), ['usuario' => $usuario]);

        return $aviso;
    }

    /** Ya se le avisó al cliente: el aviso se cierra. */
    public static function marcarAvisado(AvisoIngreso $aviso, User $usuario): void
    {
        if (! in_array($aviso->estado, ['esperando', 'llego'], true)) {
            throw ValidationException::withMessages(['aviso' => 'Ese aviso ya está cerrado.']);
        }
        $aviso->update(['estado' => 'avisado', 'avisado_at' => now(), 'avisado_por' => $usuario->id]);
        RegistroActividad::registrar('clientes', 'aviso_ingreso_avisado', 'info',
            "Avisado {$aviso->cliente?->nombreCompleto()}: ".($aviso->llego_detalle ?? self::queEspera($aviso)), ['usuario' => $usuario]);
    }

    /** Ya no lo espera (o se anotó por error). */
    public static function cancelar(AvisoIngreso $aviso, User $usuario): void
    {
        if (! in_array($aviso->estado, ['esperando', 'llego'], true)) {
            throw ValidationException::withMessages(['aviso' => 'Ese aviso ya está cerrado.']);
        }
        $aviso->update(['estado' => 'cancelado']);
        RegistroActividad::registrar('clientes', 'aviso_ingreso_cancelado', 'info',
            "Aviso de ingreso cancelado: {$aviso->cliente?->nombreCompleto()} · ".self::queEspera($aviso), ['usuario' => $usuario]);
    }

    /** Lo llama InventarioMovimiento al crearse (dentro de la transacción del movimiento). */
    public static function alMoverStock(InventarioMovimiento $m): void
    {
        if ($m->cantidad <= 0 || ! Esquema::migrada()) {
            return;
        }
        $item = $m->inventariable;
        $esIngreso = $m->tipo === 'ingreso_mercaderia'
            || ($m->tipo === 'ajuste_manual' && ($item instanceof EquipoVenta || $m->observaciones === 'Carga inicial de stock'));
        if (! $esIngreso || $item === null) {
            return;
        }

        $detalle = self::nombre($item);
        $avisos = AvisoIngreso::query()->whereIn('estado', ['esperando', 'llego'])
            ->where(fn ($q) => $q->where('tipo', 'general')
                ->when($item instanceof ArticuloInventario, fn ($q) => $q->orWhere(fn ($q) => $q->where('tipo', 'articulo')->where('articulo_inventario_id', $item->getKey())))
                ->when($item instanceof EquipoVenta, fn ($q) => $q->orWhere(fn ($q) => $q->where('tipo', 'equipo')->where('dispositivo_id', $item->dispositivo_id))))
            ->lockForUpdate()->get();

        foreach ($avisos as $aviso) {
            if ($aviso->estado === 'llego') {
                // Ya estaba para avisar (general): se suma lo nuevo a la lista, sin otro aviso en la campana.
                if (! str_contains((string) $aviso->llego_detalle, $detalle)) {
                    $aviso->update(['llego_detalle' => mb_substr($aviso->llego_detalle.', '.$detalle, 0, 300)]);
                }

                continue;
            }
            $aviso->update(['estado' => 'llego', 'llego_at' => now(), 'llego_detalle' => mb_substr($detalle, 0, 300)]);
            Notificaciones::alLlegarIngreso($aviso);
        }
    }

    /**
     * Para el Inicio: los que llegaron (falta avisarles), primero los más viejos.
     *
     * @return list<array<string, mixed>>
     */
    public static function paraAvisar(): array
    {
        return AvisoIngreso::query()->with('cliente.contactos')->where('estado', 'llego')->orderBy('llego_at')->limit(30)->get()
            ->map(fn (AvisoIngreso $a) => self::fila($a) + ['mensaje' => self::mensaje($a), 'whatsapp' => Telefonos::whatsappDeCliente($a->cliente)])
            ->values()->all();
    }

    /**
     * Para la ficha del cliente: los abiertos y los últimos cerrados.
     *
     * @return list<array<string, mixed>>
     */
    public static function deCliente(Cliente $cliente): array
    {
        return AvisoIngreso::query()->where('cliente_id', $cliente->id)
            ->orderByRaw("CASE WHEN estado IN ('esperando', 'llego') THEN 0 ELSE 1 END")->orderByDesc('id')->limit(20)->get()
            ->map(fn (AvisoIngreso $a) => self::fila($a) + ['mensaje' => $a->estado === 'llego' ? self::mensaje($a) : null])
            ->values()->all();
    }

    /** Texto para WhatsApp: qué entró y de dónde le escriben. */
    public static function mensaje(AvisoIngreso $a): string
    {
        $nombre = $a->cliente ? explode(' ', trim($a->cliente->nombreCompleto()))[0] : '';
        $negocio = Negocio::nombreComercial();

        return implode("\n", [
            '👋 Hola'.($nombre !== '' ? " {$nombre}" : '').($negocio !== '' ? ", te escribimos de {$negocio}." : '.'),
            '📦 Te avisamos que ya entró lo que esperabas:',
            "✅ {$a->llego_detalle}",
            '',
            '¿Te lo reservamos? 🙌',
        ]);
    }

    /** @return array<string, mixed> */
    private static function fila(AvisoIngreso $a): array
    {
        return [
            'id' => $a->id,
            'cliente' => $a->cliente ? ['id' => $a->cliente->id, 'nombre' => $a->cliente->nombreCompleto()] : null,
            'tipo' => $a->tipo,
            'espera' => self::queEspera($a),
            // Lleva al inventario o a los equipos buscando lo que espera (se muestra con el permiso de cada listado).
            'espera_enlace' => match (true) {
                $a->tipo === 'articulo' && $a->articulo !== null => route('panel.inventario', ['buscar' => $a->articulo->modelo], false),
                $a->tipo === 'equipo' && $a->dispositivo !== null => route('panel.equipos.index', ['buscar' => $a->dispositivo->modelo], false),
                default => null,
            },
            'nota' => $a->nota,
            'estado' => $a->estado,
            'estado_texto' => AvisoIngreso::ESTADOS[$a->estado] ?? $a->estado,
            'llego' => $a->llego_detalle,
            'llego_el' => $a->llego_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
            'anotado_el' => $a->created_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y'),
            'abierto' => in_array($a->estado, ['esperando', 'llego'], true),
        ];
    }

    private static function queEspera(AvisoIngreso $a): string
    {
        return match ($a->tipo) {
            'articulo' => $a->articulo ? self::nombre($a->articulo) : 'Un artículo (ya no está en el inventario)',
            'equipo' => $a->dispositivo ? 'Equipo '.Dispositivo::nombreVisible($a->dispositivo->marca?->nombre, $a->dispositivo->modelo) : 'Un equipo',
            default => 'Cualquier ingreso de mercadería o equipos',
        };
    }

    /** Nombre para el cliente: sin el proveedor que lleva el nombre del artículo. */
    private static function nombre(ArticuloInventario|EquipoVenta $item): string
    {
        return NombreArticulo::sinProveedor(Stock::nombre($item));
    }
}
