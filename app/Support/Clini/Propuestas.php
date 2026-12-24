<?php

namespace App\Support\Clini;

use App\Ai\Tools\Clini\ProponerCotizacion;
use App\Ai\Tools\Clini\ProponerGasto;
use App\Ai\Tools\Clini\ProponerOrdenNueva;
use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Models\CliniConversacion;
use App\Models\CliniPropuesta;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Compras\OrdenesCompra;
use App\Support\Compras\PedidosImportador;
use App\Support\Finanzas\Tesoreria;
use App\Support\Inventario\Stock;
use App\Support\Inventario\UnirArticulos;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\PreciosReparacion;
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
        'cotizacion' => 'cotizaciones.crear',
        // La capacidad depende de la entidad (CamposEditables::capacidad); se controla también cada campo al aplicar.
        'editar_campos' => 'clini.usar',
        'precios_reparacion' => 'inventario.valores',
        'lista_compras' => 'compras.registrar',
        'gasto' => 'finanzas.registrar',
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
        $capacidad = $propuesta->tipo === 'editar_campos'
            ? CamposEditables::capacidad((string) ($propuesta->datos['entidad'] ?? ''))
            : (self::CAPACIDADES[$propuesta->tipo] ?? null);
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
                    'cotizacion' => self::cotizar($p->datos, $u),
                    'editar_campos' => self::editarCampos($p->datos, $u),
                    'precios_reparacion' => self::preciosReparacion($p->datos, $u),
                    'lista_compras' => self::listaCompras($p->datos, $u),
                    'gasto' => self::gasto($p->datos, $u),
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

    /** @param  array{entidad: string, id: int, cambios: list<array{campo: string, anterior: ?string, nuevo: ?string}>, motivo: ?string}  $d */
    private static function editarCampos(array $d, User $u): string
    {
        $entidad = (string) $d['entidad'];
        $m = CamposEditables::buscar($entidad, (string) $d['id']) ?? throw ValidationException::withMessages(['propuesta' => 'El registro ya no existe.']);
        $m = $m->newQuery()->lockForUpdate()->findOrFail($m->getKey());
        $aplicar = [];
        foreach ($d['cambios'] as $c) {
            if (! CamposEditables::puede($u, $entidad, $c['campo'])) {
                throw ValidationException::withMessages(['propuesta' => "No podés cambiar el campo «{$c['campo']}»."]);
            }
            $ahora = CamposEditables::actual($entidad, $m, $c['campo']);
            if ($ahora !== $c['anterior']) {
                throw ValidationException::withMessages(['propuesta' => 'El registro cambió desde que Clini lo propuso ('.$c['campo'].' ahora es '
                    .CamposEditables::mostrar($entidad, $c['campo'], $ahora).'). Pedile que lo vuelva a revisar.']);
            }
            $aplicar[$c['campo']] = CamposEditables::normalizar($entidad, $m, $c['campo'], $c['nuevo']);
        }
        CamposEditables::aplicar($entidad, $m, $aplicar, $u, $d['motivo'] ?? null);

        return CamposEditables::ENTIDADES[$entidad]['texto'].' «'.CamposEditables::nombre($entidad, $m->fresh() ?? $m).'» actualizado: '.implode(', ', array_keys($aplicar));
    }

    /**
     * Cada renglón se aplica con PreciosReparacion::guardar; si alguno cambió desde la propuesta, no se aplica ninguno.
     *
     * @param  array{cambios: list<array{tipo_trabajo_id: int, dispositivo_id: ?int, categoria: string, concepto: string, anterior: ?string, nuevo: ?string}>, motivo: ?string}  $d
     */
    private static function preciosReparacion(array $d, User $u): string
    {
        foreach ($d['cambios'] as $c) {
            $ahora = PreciosReparacion::actual((int) $c['tipo_trabajo_id'], $c['dispositivo_id'], $c['categoria'], $c['concepto']);
            if ($ahora !== $c['anterior']) {
                throw ValidationException::withMessages(['propuesta' => 'La lista de precios cambió desde que Clini lo propuso. Pedile que la vuelva a revisar.']);
            }
        }
        foreach ($d['cambios'] as $c) {
            PreciosReparacion::guardar((int) $c['tipo_trabajo_id'], $c['dispositivo_id'], $c['categoria'], $c['nuevo'], $u, $c['concepto']);
        }
        $n = count($d['cambios']);

        return $n.($n === 1 ? ' precio de la lista de reparaciones actualizado' : ' precios de la lista de reparaciones actualizados').': '.route('panel.precios_reparacion.index');
    }

    /**
     * Cada renglón entra con OrdenesCompra::agregar, que vuelve a validar el artículo, el proveedor local y la orden.
     *
     * @param  array{renglones: list<array{articulo_inventario_id: ?int, descripcion: ?string, cantidad: int, proveedor_id: ?int, nota: ?string, orden: ?string}>}  $d
     */
    private static function listaCompras(array $d, User $u): string
    {
        foreach ($d['renglones'] as $r) {
            if (filled($r['orden'] ?? null) && ! $u->can('ordenes.ver')) {
                throw ValidationException::withMessages(['propuesta' => 'No podés ver órdenes: no se anota un renglón para una orden.']);
            }
            OrdenesCompra::agregar($r, $u);
        }
        $n = count($d['renglones']);

        return $n.($n === 1 ? ' renglón anotado' : ' renglones anotados').' en la lista de compras: '.route('panel.compras.create');
    }

    /**
     * Se vuelve a validar la categoría, la cuenta y el proveedor, y se registra como desde Gastos (fecha: ahora).
     *
     * @param  array<string, mixed>  $d  datos de ProponerGasto::validar
     */
    private static function gasto(array $d, User $u): string
    {
        $g = Tesoreria::gasto(ProponerGasto::validar(['categoria' => (string) $d['categoria_id'], 'descripcion' => $d['descripcion'], 'importe' => $d['importe'],
            'cuenta' => (string) $d['cuenta_financiera_id'], 'proveedor' => $d['proveedor_id'] === null ? '' : (string) $d['proveedor_id'], 'comprobante' => $d['comprobante_numero'] ?? '']), null, $u);

        return "gasto n.º {$g->id} registrado por ".Dinero::formatear(Dinero::normalizar((string) $g->getRawOriginal('importe'))).': '.route('panel.finanzas.gastos');
    }

    /** @param  array<string, mixed>  $d  orden_id y los datos de ProponerCotizacion::validar */
    private static function cotizar(array $d, User $u): string
    {
        $o = OrdenReparacion::query()->find($d['orden_id']) ?? throw ValidationException::withMessages(['propuesta' => 'La orden ya no existe.']);
        $c = Cotizaciones::guardarBorrador($o, null, ProponerCotizacion::validar($d), $u);

        return "cotización v{$c->version} de la orden {$o->numero} guardada en borrador (total $".Dinero::normalizar((string) $c->getRawOriginal('total')).'): '.route('panel.ordenes.show', $o->id);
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
