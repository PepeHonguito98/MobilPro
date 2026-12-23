<?php

namespace App\Support\Clini;

use App\Ai\Tools\Clini\ProponerOrdenNueva;
use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Models\CliniConversacion;
use App\Models\CliniPropuesta;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Compras\PedidosImportador;
use App\Support\Inventario\Stock;
use App\Support\Inventario\UnirArticulos;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\RegistroOrden;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Propuestas de Clini (decisión del propietario: Clini propone y una persona confirma). La herramienta solo guarda lo
 * que quiere hacer; al confirmar se vuelve a controlar el permiso de quien confirma y se aplica con los servicios de
 * siempre (Stock::mover, UnirArticulos, el modelo de clientes), en transacción y con bloqueo. Si algo cambió desde que
 * se propuso (el stock, por ejemplo), no se aplica: queda «No se pudo aplicar» con el motivo.
 */
final class Propuestas
{
    /** Capacidad que hace falta para confirmar cada tipo. */
    public const CAPACIDADES = [
        'ajuste_stock' => 'inventario.editar',
        'unir_articulos' => 'inventario.editar',
        'corregir_clientes' => 'clientes.editar',
        'orden_nueva' => 'ordenes.crear',
        'estado_orden' => 'ordenes.trabajar',
        'pedido_importador' => 'compras.registrar',
    ];

    /** @var list<int> propuestas creadas en el intento actual del chat (si el servicio falla, se descartan) */
    private static array $delIntento = [];

    /** @param  array<string, mixed>  $datos */
    public static function crear(CliniConversacion $c, User $u, string $tipo, array $datos, string $resumen): CliniPropuesta
    {
        $p = CliniPropuesta::create(['conversacion_id' => $c->id, 'user_id' => $u->id, 'tipo' => $tipo, 'datos' => $datos, 'resumen' => $resumen]);
        self::$delIntento[] = $p->id;

        return $p;
    }

    /** Empieza un intento con un servicio de IA. */
    public static function empezarIntento(): void
    {
        self::$delIntento = [];
    }

    /** El servicio falló a mitad de camino: lo que propuso no se muestra (el siguiente servicio vuelve a proponerlo). */
    public static function anularIntento(): void
    {
        if (self::$delIntento !== []) {
            CliniPropuesta::query()->whereIn('id', self::$delIntento)->where('estado', 'pendiente')->delete();
        }
        self::$delIntento = [];
    }

    /** El servicio respondió: las propuestas del intento quedan colgadas de su mensaje. */
    public static function cerrarIntento(int $mensajeId): void
    {
        if (self::$delIntento !== []) {
            CliniPropuesta::query()->whereIn('id', self::$delIntento)->update(['mensaje_id' => $mensajeId]);
        }
        self::$delIntento = [];
    }

    public static function confirmar(CliniPropuesta $propuesta, User $u): CliniPropuesta
    {
        $capacidad = self::CAPACIDADES[$propuesta->tipo] ?? null;
        if ($propuesta->user_id !== $u->id || $capacidad === null || ! $u->can($capacidad)) {
            throw ValidationException::withMessages(['propuesta' => 'No podés confirmar esta propuesta.']);
        }
        try {
            return DB::transaction(function () use ($propuesta, $u) {
                $p = CliniPropuesta::query()->lockForUpdate()->findOrFail($propuesta->id);
                if ($p->estado !== 'pendiente') {
                    throw ValidationException::withMessages(['propuesta' => 'Esta propuesta ya se resolvió.']);
                }
                $resultado = match ($p->tipo) {
                    'ajuste_stock' => self::ajustarStock($p->datos, $u),
                    'unir_articulos' => self::unirArticulos($p->datos, $u),
                    'corregir_clientes' => self::corregirClientes($p->datos),
                    'orden_nueva' => self::crearOrden($p->datos, $u),
                    'estado_orden' => self::cambiarEstado($p->datos, $u),
                    'pedido_importador' => 'pedido a importador n.º '.($pedido = PedidosImportador::crear($p->datos, $u))->id.' cargado: '.route('panel.compras.importadores.show', $pedido->id),
                };
                $p->update(['estado' => 'confirmada', 'resultado' => $resultado, 'resuelta_at' => now()]);
                RegistroActividad::registrar('clini', 'propuesta_confirmada', 'info', "Clini, a pedido de {$u->name}: {$resultado}",
                    ['usuario' => $u, 'sujeto' => $p, 'descripcion' => $p->resumen]);

                return $p;
            });
        } catch (ValidationException $e) {
            $motivo = implode(' ', $e->validator->errors()->all());
            if (CliniPropuesta::query()->whereKey($propuesta->id)->where('estado', 'pendiente')->update(['estado' => 'fallida', 'resultado' => $motivo, 'resuelta_at' => now()]) === 0) {
                throw $e;
            }

            return $propuesta->fresh();
        }
    }

    public static function descartar(CliniPropuesta $propuesta, User $u): CliniPropuesta
    {
        if ($propuesta->user_id !== $u->id) {
            throw ValidationException::withMessages(['propuesta' => 'No podés descartar esta propuesta.']);
        }
        CliniPropuesta::query()->whereKey($propuesta->id)->where('estado', 'pendiente')->update(['estado' => 'descartada', 'resuelta_at' => now()]);

        return $propuesta->fresh();
    }

    /** @param  array{articulo_id: int, stock_anterior: int, stock_nuevo: int, motivo: string}  $d */
    private static function ajustarStock(array $d, User $u): string
    {
        $a = ArticuloInventario::query()->lockForUpdate()->find($d['articulo_id'])
            ?? throw ValidationException::withMessages(['propuesta' => 'El artículo ya no existe.']);
        if ((int) $a->stock !== (int) $d['stock_anterior']) {
            throw ValidationException::withMessages(['propuesta' => "El stock cambió desde que Clini lo propuso (era {$d['stock_anterior']}, ahora {$a->stock}). Pedile que lo vuelva a revisar."]);
        }
        $diferencia = (int) $d['stock_nuevo'] - (int) $a->stock;
        Stock::mover($a, $diferencia, 'ajuste_manual', null, $u, mb_substr('Clini: '.$d['motivo'], 0, 250));

        return "stock del artículo {$a->id} de {$d['stock_anterior']} a {$d['stock_nuevo']}";
    }

    /** @param  array{queda_id: int, copia_id: int, precio: ?string}  $d */
    private static function unirArticulos(array $d, User $u): string
    {
        $queda = ArticuloInventario::query()->find($d['queda_id']);
        $copia = ArticuloInventario::query()->find($d['copia_id']);
        if ($queda === null || $copia === null) {
            throw ValidationException::withMessages(['propuesta' => 'Alguno de los dos artículos ya no existe.']);
        }
        UnirArticulos::unir($queda, $copia, $d['precio'], $u);

        return "artículo {$copia->id} unido al {$queda->id}";
    }

    /** @param  array{cambios: list<array{cliente_id: int, nombre?: string, apellido?: string, contactos?: list<array{id: int, valor: string}>}>}  $d */
    private static function corregirClientes(array $d): string
    {
        $n = 0;
        foreach ($d['cambios'] as $cambio) {
            $c = Cliente::query()->lockForUpdate()->find($cambio['cliente_id']);
            if ($c === null) {
                continue;
            }
            $c->fill(array_filter(['nombre' => $cambio['nombre'] ?? null, 'apellido' => $cambio['apellido'] ?? null], fn ($v) => $v !== null && trim($v) !== ''));
            $c->save();
            foreach ($cambio['contactos'] ?? [] as $t) {
                $contacto = ClienteContacto::query()->where('cliente_id', $c->id)->find($t['id']);
                if ($contacto === null) {
                    continue;
                }
                if (($error = ClienteContacto::errorDeValor($contacto->tipo, $t['valor'])) !== null) {
                    throw ValidationException::withMessages(['propuesta' => "Cliente {$c->id}: {$error}"]);
                }
                $contacto->update(['valor' => trim($t['valor'])]);
            }
            $n++;
        }

        return "datos de {$n} ".($n === 1 ? 'cliente corregidos' : 'clientes corregidos');
    }

    /** @param  array<string, mixed>  $d  campos de ProponerOrdenNueva::CAMPOS */
    private static function crearOrden(array $d, User $u): string
    {
        // Se vuelve a validar con el formulario de recepción, con la fecha y hora de ahora.
        $orden = RegistroOrden::crear(ProponerOrdenNueva::validar(array_intersect_key($d, array_flip(ProponerOrdenNueva::CAMPOS)), $u), $u);

        return "orden {$orden->numero} creada: ".route('panel.ordenes.show', $orden->id);
    }

    /** @param  array{orden_id: int, estado_anterior: string, estado: string, observacion: ?string}  $d */
    private static function cambiarEstado(array $d, User $u): string
    {
        $o = OrdenReparacion::query()->lockForUpdate()->find($d['orden_id']) ?? throw ValidationException::withMessages(['propuesta' => 'La orden ya no existe.']);
        if ($o->estado !== $d['estado_anterior']) {
            throw ValidationException::withMessages(['propuesta' => "La orden {$o->numero} cambió de estado desde que Clini lo propuso (ahora está «"
                .(OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado).'»).']);
        }
        $posible = collect(FlujoOrden::disponibles($o, $u))->firstWhere('estado', $d['estado']);
        if ($posible === null || $posible['bloqueo'] !== null) {
            throw ValidationException::withMessages(['propuesta' => $posible['bloqueo'] ?? 'Ese cambio de estado ya no está permitido.']);
        }
        FlujoOrden::cambiar($o, $d['estado'], $d['observacion'], $u);

        return "orden {$o->numero} pasada a «".OrdenReparacion::ESTADOS[$d['estado']].'»';
    }

    /** Para el chat. @return array<string, mixed> */
    public static function paraMostrar(CliniPropuesta $p): array
    {
        return ['id' => $p->id, 'tipo' => $p->tipo, 'resumen' => $p->resumen, 'estado' => $p->estado,
            'estado_texto' => CliniPropuesta::ESTADOS[$p->estado] ?? $p->estado, 'resultado' => $p->resultado];
    }
}
