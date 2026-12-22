<?php

namespace App\Support\Ordenes;

use App\Models\ArticuloInventario;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Avatar\Importes;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\StockProveedores;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Costos;
use App\Support\Inventario\GarantiasProveedor;
use App\Support\Inventario\Stock;
use App\Support\Proveedores\CostosProveedor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Trabajo del taller sobre una orden: diagnóstico, reparación, repuestos (con stock),
 * control de calidad, fotos, pagos y entrega.
 */
final class TallerOrden
{
    /** Estados en los que se pueden registrar repuestos usados. */
    public const ESTADOS_REPUESTOS = ['recibido', 'pendiente_diagnostico', 'en_diagnostico', 'esperando_aprobacion', 'esperando_repuesto', 'pendiente_reparacion', 'en_reparacion', 'en_control_calidad'];

    public const SIN_REPUESTOS = 'Solo se cargan repuestos en una orden abierta (sin terminar, cancelar ni abandonar).';

    /** Nueva versión del diagnóstico. La falla declarada por el cliente no se toca. */
    public static function diagnosticar(OrdenReparacion $orden, array $datos, User $usuario): void
    {
        self::abierta($orden, 'diagnostico');
        // Etapa 17A: si se indica otro autor, tiene que ser un técnico activo.
        $autor = isset($datos['tecnico_id']) ? Tecnicos::exigirTecnico((int) $datos['tecnico_id']) : $usuario;
        $orden->diagnosticos()->create($datos + ['tecnico_id' => $autor->id]);
        // La orden sin técnico queda asignada a quien diagnostica solo si es técnico.
        Tecnicos::asignarSiCorresponde($orden, $autor);
    }

    public static function guardarReparacion(OrdenReparacion $orden, array $datos): void
    {
        self::abierta($orden, 'reparacion_trabajo');
        $orden->update($datos);
    }

    /** Estados de un repuesto de la orden. Solo «usado» cuenta en el costo de la orden. */
    public const ESTADOS_REPUESTO = ['prueba' => 'En prueba', 'usado' => 'Registrado', 'devuelto' => 'Devuelto', 'baja' => 'Dado de baja'];

    /**
     * Repuesto usado. Del inventario: se descuenta el stock en este momento (una sola vez,
     * con su movimiento asociado a este repuesto). Libre: solo queda registrado, con su costo si se indicó.
     *
     * Con "prueba": repuesto pedido para pruebas. Sale del stock igual, pero no cuenta en el costo de la orden hasta
     * confirmarlo (confirmarRepuesto); si no funciona se devuelve al stock o se da de baja.
     *
     * @param  array{articulo_inventario_id?: ?int, descripcion?: ?string, cantidad: int, proveedor_id?: ?int, prueba?: bool, costo?: ?string}  $datos
     */
    public static function usarRepuesto(OrdenReparacion $orden, array $datos, User $usuario): OrdenRepuesto
    {
        if (! in_array($orden->estado, self::ESTADOS_REPUESTOS, true)) {
            throw ValidationException::withMessages(['articulo_inventario_id' => self::SIN_REPUESTOS]);
        }

        return DB::transaction(function () use ($orden, $datos, $usuario) {
            $articulo = isset($datos['articulo_inventario_id']) ? ArticuloInventario::findOrFail($datos['articulo_inventario_id']) : null;
            // Stock por proveedor: si el artículo tiene el proveedor elegido, el repuesto sale de su stock con su precio
            // y su costo. Sin elegir (o con uno que el artículo no tiene), como siempre: el orden de descuento.
            $vinculo = $articulo !== null && ! empty($datos['proveedor_id']) && StockProveedores::migrada()
                ? DB::table('articulo_proveedor')->where('articulo_inventario_id', $articulo->id)->where('proveedor_id', (int) $datos['proveedor_id'])->first(['proveedor_id', 'precio_venta'])
                : null;
            $costoProveedor = $vinculo !== null ? (CostosProveedor::porProveedor([$articulo->id])[$articulo->id][(int) $vinculo->proveedor_id]['pesos'] ?? null) : null;
            $repuesto = $orden->repuestos()->create([
                'articulo_inventario_id' => $articulo?->id,
                'descripcion' => $articulo ? Stock::nombre($articulo) : $datos['descripcion'],
                'cantidad' => $datos['cantidad'],
                'precio_unitario' => $vinculo?->precio_venta ?? $articulo?->getRawOriginal('precio_venta'),
                // Etapa 19C: costo de ese momento (null si no tiene costo registrado). Libre: el costo indicado.
                // Compra con un retiro de caja: el costo real de esa compra (costo_compra; no viene de formularios).
                'costo_unitario' => $articulo ? ($datos['costo_compra'] ?? $costoProveedor ?? Costos::actual('articulo', $articulo->id)) : ($datos['costo'] ?? null),
                'estado' => ! empty($datos['prueba']) ? 'prueba' : 'usado',
                'user_id' => $usuario->id,
                ...self::conProveedor($datos['proveedor_id'] ?? null),
            ]);
            if ($articulo) {
                Stock::mover($articulo, -$datos['cantidad'], 'uso_reparacion', $repuesto, $usuario,
                    "Orden {$orden->numero}".($repuesto->estado === 'prueba' ? ' (prueba)' : ''), 'articulo_inventario_id',
                    $vinculo !== null ? (int) $vinculo->proveedor_id : Stock::AUTOMATICO);
            }

            return $repuesto;
        });
    }

    /**
     * P01 v3: repuesto que no está en el inventario (comprado afuera, del cliente…). Queda en la orden
     * con su costo, SIN tocar el stock ni registrar movimiento. Su costo cuenta en el margen de la
     * orden (Costos::margenOrden) pero no en el costo de mercaderías (Contabilidad: no salió del inventario).
     */
    public static function usarRepuestoExterno(OrdenReparacion $orden, string $descripcion, int $cantidad, string $costo, User $usuario, ?int $proveedorId = null, bool $prueba = false): OrdenRepuesto
    {
        if (! in_array($orden->estado, self::ESTADOS_REPUESTOS, true)) {
            throw ValidationException::withMessages(['externos' => self::SIN_REPUESTOS]);
        }

        return $orden->repuestos()->create([
            'articulo_inventario_id' => null,
            'descripcion' => mb_substr(trim($descripcion), 0, 150),
            'cantidad' => max(1, $cantidad),
            'precio_unitario' => null,
            'costo_unitario' => $costo,
            'estado' => $prueba ? 'prueba' : 'usado',
            'user_id' => $usuario->id,
            ...self::conProveedor($proveedorId),
        ]);
    }

    /**
     * Complemento P01: proveedor del repuesto, opcional (no saberlo nunca impide registrar el repuesto).
     * Solo en bases con la migración; uno que no existe se rechaza con un mensaje claro.
     *
     * @return array{proveedor_id?: ?int}
     */
    private static function conProveedor(mixed $proveedorId): array
    {
        if (! P01Complemento::migrada()) {
            return [];
        }
        $id = $proveedorId === null || $proveedorId === '' ? null : (int) $proveedorId;
        if ($id !== null && ! Proveedor::query()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['proveedor_id' => 'El proveedor elegido ya no existe: elegí otro o dejalo vacío.']);
        }

        return ['proveedor_id' => $id];
    }

    /** Repuesto en prueba que funcionó: pasa a registrado y desde ahora cuenta en el costo de la orden. */
    public static function confirmarRepuesto(OrdenRepuesto $repuesto, User $usuario): void
    {
        DB::transaction(function () use ($repuesto, $usuario) {
            $repuesto = self::bloquear($repuesto, ['prueba'], 'repuesto', 'Solo se confirma un repuesto que está en prueba.');
            $repuesto->update(['estado' => 'usado']);
            RegistroActividad::registrar('ordenes', 'repuesto_confirmado', 'info',
                "Orden {$repuesto->orden->numero}: el repuesto en prueba «{$repuesto->descripcion}» funcionó y quedó registrado", ['usuario' => $usuario, 'sujeto' => $repuesto->orden]);
        });
    }

    /**
     * Repuesto que falló o quedó dañado: se da de baja. No vuelve al stock (ya salió) y no cuenta en el costo de la
     * orden: es una pérdida del taller. Motivo obligatorio; queda quién y cuándo.
     */
    public static function bajaRepuesto(OrdenRepuesto $repuesto, string $motivo, User $usuario, bool $alProveedor = false): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá por qué se da de baja (mínimo 5 caracteres).']);
        }
        DB::transaction(function () use ($repuesto, $motivo, $usuario, $alProveedor) {
            $repuesto = self::bloquear($repuesto, ['prueba', 'usado'], 'motivo', 'Este repuesto ya fue devuelto o dado de baja.');
            $repuesto->update(['estado' => 'baja', 'devuelto_por' => $usuario->id, 'devuelto_at' => now(), 'motivo_devolucion' => $motivo]);
            if ($alProveedor) {
                // D2: el repuesto fallado queda apartado para devolverlo al proveedor por garantía (se ve en Faltantes).
                GarantiasProveedor::desdeOrden($repuesto, $motivo, $usuario);
            }
            RegistroActividad::registrar('ordenes', 'repuesto_baja', 'advertencia',
                "Orden {$repuesto->orden->numero}: repuesto «{$repuesto->descripcion}» dado de baja: {$motivo}", ['usuario' => $usuario, 'sujeto' => $repuesto->orden]);
        });
    }

    /**
     * Repuesto bloqueado y en uno de los estados indicados, con la orden sin entregar.
     *
     * @param  list<string>  $estados
     */
    private static function bloquear(OrdenRepuesto $repuesto, array $estados, string $campo, string $mensaje): OrdenRepuesto
    {
        $repuesto = OrdenRepuesto::query()->with('orden')->lockForUpdate()->findOrFail($repuesto->id);
        if (! in_array($repuesto->estado, $estados, true)) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
        if ($repuesto->orden->estado === 'entregado') {
            throw ValidationException::withMessages([$campo => 'La orden ya se entregó: sus repuestos no cambian.']);
        }

        return $repuesto;
    }

    /** Repuesto no utilizado (o en prueba) que vuelve: se reintegra el stock con un movimiento inverso (una sola vez). */
    public static function devolverRepuesto(OrdenRepuesto $repuesto, ?string $motivo, User $usuario): void
    {
        // P01d: motivo opcional (queda quién y cuándo en el repuesto).
        $motivo = trim((string) $motivo) !== '' ? trim((string) $motivo) : null;
        DB::transaction(function () use ($repuesto, $motivo, $usuario) {
            $repuesto = self::bloquear($repuesto, ['usado', 'prueba'], 'motivo', 'Este repuesto ya fue devuelto o dado de baja.');
            $repuesto->update(['estado' => 'devuelto', 'devuelto_por' => $usuario->id, 'devuelto_at' => now(), 'motivo_devolucion' => $motivo]);
            if ($repuesto->articulo_inventario_id) {
                $articulo = ArticuloInventario::findOrFail($repuesto->articulo_inventario_id);
                Stock::mover($articulo, $repuesto->cantidad, 'devolucion_reparacion', $repuesto, $usuario,
                    "Orden {$repuesto->orden->numero}".($motivo !== null ? ": {$motivo}" : ''), 'motivo', deshace: Stock::originales($articulo, $repuesto, ['uso_reparacion']));
            }
        });
    }

    /** Pruebas del control de calidad (solo con la orden en control de calidad). */
    public static function registrarPruebas(OrdenReparacion $orden, array $pruebas, User $usuario): void
    {
        if ($orden->estado !== 'en_control_calidad') {
            throw ValidationException::withMessages(['pruebas' => 'Pasá la orden a «En control de calidad» para registrar pruebas.']);
        }
        $ahora = now();
        $ronda = $orden->historial()->where('estado_nuevo', 'en_control_calidad')->max('id');
        foreach ($pruebas as $p) {
            $orden->pruebas()->create($p + ['user_id' => $usuario->id, 'fecha' => $ahora, 'historial_id' => $ronda]);
        }
    }

    /** Fotos en el disco privado: solo se ven a través de la aplicación con sesión iniciada. */
    public static function adjuntar(OrdenReparacion $orden, array $archivos, string $etapa, User $usuario): void
    {
        foreach ($archivos as $archivo) {
            /** @var UploadedFile $archivo */
            // Las fotos de la demo van aparte: el mismo id es otra orden en cada base.
            $ruta = $archivo->store((ModoDemo::activo() ? 'demo/' : '')."ordenes/{$orden->id}", 'local');
            $orden->adjuntos()->create([
                'ruta' => $ruta,
                'nombre_original' => mb_substr($archivo->getClientOriginalName(), 0, 255),
                'mime' => $archivo->getMimeType() ?? 'application/octet-stream',
                'tamano' => $archivo->getSize(),
                'etapa' => $etapa,
                'user_id' => $usuario->id,
            ]);
        }
    }

    /**
     * Pago o seña del cliente por esta orden. Correcciones funcionales: pasa por PagosOrden
     * (saldo, recargo del medio, libro de pagos); se conserva la firma de siempre.
     */
    public static function registrarPago(OrdenReparacion $orden, string $importe, string $medio, User $usuario, ?string $operacion = null): void
    {
        PagosOrden::registrar($orden, null, [['medio' => $medio, 'importe' => $importe]], $usuario);
    }

    /**
     * Pago combinado (etapa 17A): varios medios en una sola operación, todo o nada.
     *
     * @param  list<array{medio: string, importe: string}>  $pagos
     */
    public static function registrarPagos(OrdenReparacion $orden, array $pagos, User $usuario, ?string $tipo = null, ?string $token = null, ?string $observaciones = null, ?string $excedente = null): void
    {
        PagosOrden::registrar($orden, $tipo, $pagos, $usuario, $token, $observaciones, $excedente);
    }

    /**
     * Devolución de dinero pagado por esta orden (no puede superar lo pagado). Sale por el medio y la cuenta elegidos
     * (sin cuenta, la por defecto del medio).
     */
    public static function devolverDinero(OrdenReparacion $orden, string $importe, ?string $motivo, User $usuario, string $medio = 'efectivo', ?int $cuentaId = null): void
    {
        $motivo = trim((string) $motivo) !== '' ? trim((string) $motivo) : null; // P01d: opcional
        // La orden queda bloqueada mientras se controla: dos devoluciones simultáneas no
        // pueden superar juntas lo pagado.
        Caja::exigirMedio($medio);
        DB::transaction(function () use ($orden, $importe, $motivo, $usuario, $medio, $cuentaId) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            $totales = CuentaCorriente::totalesDeOrigen($orden);
            if (Dinero::comparar($importe, $totales['pagado']) > 0) {
                throw ValidationException::withMessages(['importe' => 'No se puede devolver más de lo pagado por esta orden ('.Dinero::formatear($totales['pagado']).').']);
            }
            $movimiento = CuentaCorriente::registrar($orden->cliente, [
                'tipo' => 'devolucion', 'importe' => $importe, 'concepto' => "Devolución {$orden->numero}", 'observaciones' => $motivo,
            ], $usuario, $orden);
            Caja::registrar([
                'tipo' => 'devolucion_orden', 'importe' => $importe, 'medio' => $medio, 'concepto' => "Devolución {$orden->numero}",
                'observaciones' => $motivo, 'origen' => $orden, 'referencia' => $movimiento, 'cliente_movimiento_id' => $movimiento->id,
                'cuenta_financiera_id' => $cuentaId,
            ], $usuario);
        });
    }

    /**
     * Entrega del equipo: (opcionalmente) cobra el pago final, guarda los importes del
     * momento y pasa la orden a «Entregado». Solo desde listo para retirar, sin reparación o cancelado.
     */
    public static function entregar(OrdenReparacion $orden, array $datos, User $usuario): void
    {
        DB::transaction(function () use ($orden, $datos, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if (! in_array($orden->estado, OrdenReparacion::ENTREGABLES, true)) {
                throw ValidationException::withMessages(['retirado_por' => 'Solo se entrega una orden lista para retirar, sin reparación o cancelada.']);
            }
            // O3: con un equipo prestado sin devolver no se entrega (decisión del propietario).
            PrestamosEquipo::exigirDevuelto($orden);
            // Cancelada o sin reparación: primero cuánto se cobra (el cobro de la entrega se hace sobre eso).
            $cierre = CierreSinReparacion::corresponde($orden);
            if ($cierre) {
                CierreSinReparacion::aplicarCargo($orden, $datos['cobrar_cierre'] ?? null, $usuario);
            }
            // Etapa 17A: pagos[] (uno o varios medios); se aceptan los campos de antes.
            $pagos = $datos['pagos'] ?? (! empty($datos['pago_importe']) ? [['importe' => $datos['pago_importe'], 'medio' => $datos['pago_medio'] ?? 'efectivo']] : []);
            if ($pagos !== []) {
                self::registrarPagos($orden, $pagos, $usuario, excedente: $datos['excedente'] ?? null);
            }
            if ($cierre) {
                CierreSinReparacion::destinoFavor($orden, $datos['favor'] ?? null, $datos['favor_medio'] ?? null,
                    isset($datos['favor_cuenta_id']) ? (int) $datos['favor_cuenta_id'] : null, $usuario);
            }
            // Reingreso por garantía: la entrega original se conserva y el cierre queda en el reingreso.
            if (($reingreso = Reingresos::abierto($orden)) !== null) {
                Reingresos::cerrar($reingreso, $orden, $datos, $usuario);
                FlujoOrden::marcarEntregada($orden, $usuario, 'Retiró: '.$datos['retirado_por'].' (cierre del '.mb_strtolower(Reingresos::PREFIJO)." N.º {$reingreso->numero})");

                return;
            }
            // MODO AVATAR: la orden ya se había entregado y se reabrió; la entrega original se conserva.
            if ($orden->entrega()->exists()) {
                FlujoOrden::marcarEntregada($orden, $usuario, 'Retiró: '.$datos['retirado_por'].' (se conserva la entrega original)');
                Importes::reconocerEntrega($orden, $usuario);

                return;
            }
            $orden->entrega()->create(self::datosEntrega($orden, $datos, $usuario) + [
                'fecha' => now(),
                'garantia_dias' => $datos['garantia_dias'] ?? null,
                'garantia_alcance' => $datos['garantia_alcance'] ?? null,
            ]);
            FlujoOrden::marcarEntregada($orden, $usuario, 'Retiró: '.$datos['retirado_por']);
        });
    }

    /**
     * Datos comunes de una entrega y del cierre de un reingreso: quién retira, resultado, trabajos e importes a hoy.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    public static function datosEntrega(OrdenReparacion $orden, array $datos, User $usuario): array
    {
        $totales = CuentaCorriente::totalesDeOrigen($orden);

        return [
            'entregado_por' => $usuario->id,
            'retirado_por' => $datos['retirado_por'],
            'retirado_documento' => $datos['retirado_documento'] ?? null,
            // P01 v2: opcional en la pantalla; la columna exige texto, así que se usa el resultado de la orden.
            'estado_final' => filled($datos['estado_final'] ?? null) ? $datos['estado_final'] : match ($orden->estado) {
                'listo_para_retirar' => 'Reparado.',
                'sin_reparacion' => 'Se devuelve sin reparar.',
                default => 'Orden cancelada: se devuelve el equipo.',
            },
            'trabajos_realizados' => $datos['trabajos_realizados'] ?? $orden->reparacion_trabajo,
            'importe_final' => $totales['cargado'],
            'importe_pagado' => $totales['pagado'],
            'saldo_pendiente' => $totales['pendiente'],
            'observaciones' => $datos['observaciones'] ?? null,
            'conformidad' => (bool) ($datos['conformidad'] ?? false),
        ];
    }

    private static function abierta(OrdenReparacion $orden, string $campo): void
    {
        if ($orden->estado === 'abandonada') {
            throw ValidationException::withMessages([$campo => 'La orden está abandonada: hay que recuperarla antes de trabajarla.']);
        }
        if (in_array($orden->estado, ['entregado', 'cancelado'], true)) {
            throw ValidationException::withMessages([$campo => 'La orden está cerrada.']);
        }
    }
}
