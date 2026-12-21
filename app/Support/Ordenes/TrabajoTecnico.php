<?php

namespace App\Support\Ordenes;

use App\Models\ArticuloInventario;
use App\Models\OrdenChecklistTecnico;
use App\Models\OrdenMensajeCliente;
use App\Models\OrdenNota;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Esquema\P01;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\P01v3;
use App\Support\Inventario\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * P01 — Trabajo diario del técnico sobre una orden, en pocos pasos y siempre por el flujo real
 * (FlujoOrden valida cada transición, la autorización del cliente y deja el historial):
 *
 * - «ORDEN LISTA» (P01c): repuestos, trabajo realizado y resultado en un formulario. «OK» la
 *   pasa DIRECTO a «Listo para retirar»; el control de calidad es opcional y nunca bloquea.
 *   «Entregado» sigue exigiendo registrar la entrega: terminar nunca entrega el equipo.
 *   «No reparada» la pasa a «Sin reparación» con el motivo.
 * - Diagnóstico y precio (P01c): un texto y un importe; el presupuesto sale de ahí.
 * - «REPARACIÓN APROBADA» (P01c): registra la aceptación del cliente (Cotizaciones::decidir).
 * - Falta repuesto: pasa a «Esperando repuesto» (solo con la reparación autorizada), con el
 *   material y una nota; el técnico responsable se conserva. Retomar vuelve a «En reparación».
 * - Checklist opcional: comprobaciones que se agregan y se marcan; nunca bloquean el cierre.
 */
final class TrabajoTecnico
{
    public const RESULTADOS = ['ok' => 'OK', 'no_reparada' => 'No reparada'];

    /** Prefijos del historial: permiten contar reparaciones cerradas por técnico (estadísticas). */
    public const PREFIJO_OK = 'Reparación finalizada (OK)';

    public const PREFIJO_NO_REPARADA = 'No reparada';

    public const PREFIJO_FALTA = 'Falta repuesto';

    /** P01 v3: motivo del cambio cuando el trabajo realizado difiere de lo informado al cliente. */
    public const MOTIVO_MODIFICADO = 'Modificado respecto de lo informado al cliente';

    /** Estados desde los que «ORDEN LISTA» con OK termina la orden (P01c: también desde control de calidad). */
    public const ESTADOS_CIERRE_OK = ['en_diagnostico', 'esperando_aprobacion', 'esperando_repuesto', 'pendiente_reparacion', 'en_reparacion', 'en_control_calidad'];

    /**
     * P01c — «ORDEN LISTA»: un solo formulario para terminar la orden.
     *
     * - Repuestos usados del inventario (con cantidades): se descuentan del stock con su
     *   movimiento, ligados a la orden. Se puede terminar sin repuestos.
     * - «Trabajo realizado» (un solo campo).
     * - Resultado: OK → «Listo para retirar» DIRECTO. No reparado → «Sin reparación» con motivo.
     * - Control de calidad opcional: si viene, se registra (queda en el historial), pero nunca
     *   bloquea ni demora la entrega.
     *
     * Todo en una transacción con la orden bloqueada: si algo falla no se descuenta nada, y un
     * segundo envío encuentra la orden ya lista (no hay doble descuento). Antes de tocar nada se
     * juntan TODOS los faltantes (Requisitos) para mostrarlos juntos con su solución.
     *
     * @param  list<array{articulo_inventario_id: int, cantidad: int}>  $repuestos
     * @param  array<string, array{resultado?: string, observacion?: ?string}>|null  $control
     * @param  list<array{descripcion: string, costo: string|int|float, cantidad?: ?int}>  $externos  P01 v3: repuestos fuera del inventario
     *                                                                                                (sin stock ni movimiento; el costo queda en la orden)
     * @param  ?int  $mensajeId  P01 v3: mensaje con el que se informó el trabajo al cliente (de esta orden)
     */
    public static function cerrar(OrdenReparacion $orden, string $resultado, string $trabajo, ?string $observacion, User $usuario,
        array $repuestos = [], ?array $control = null, ?string $controlObservaciones = null, bool $confirmarEquipo = true,
        array $externos = [], ?int $mensajeId = null, bool $conControl = false, bool $reparacionMia = false): string
    {
        $trabajo = trim($trabajo);
        $observacion = $observacion !== null && trim($observacion) !== '' ? trim($observacion) : null;
        if (! array_key_exists($resultado, self::RESULTADOS)) {
            throw ValidationException::withMessages(['resultado' => 'Elegí el resultado: OK o No reparado.']);
        }

        $externos = self::externosValidos($externos);

        return DB::transaction(function () use ($orden, $resultado, $trabajo, $observacion, $usuario, $repuestos, $control, $controlObservaciones, $confirmarEquipo, $externos, $mensajeId, $conControl, $reparacionMia) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            // Con control: otra persona cierra como lista la orden que tomó un técnico; firma el control de calidad y la
            // reparación queda del técnico (o de quien cierra, si puede quedársela y lo pide).
            $reparo = $conControl ? self::exigirCierreConControl($orden, $resultado, $control, $reparacionMia, $usuario) : $usuario;
            if (! $conControl) {
                self::exigirResponsable($orden, $usuario);
            }
            if ($orden->estado === 'listo_para_retirar' || $orden->estado === 'sin_reparacion') {
                // Segundo envío del mismo formulario (doble toque, reintento): ya está terminada.
                throw ValidationException::withMessages(['orden' => "La orden {$orden->numero} ya está terminada («".OrdenReparacion::ESTADOS[$orden->estado].'»).']);
            }

            $req = Requisitos::para('terminar la orden');
            // No reparado: el motivo va en la observación (o, como antes, en el texto del trabajo).
            // P01d: es opcional; el historial guarda igual usuario, fecha y resultado.
            $motivo = $observacion ?? $trabajo;
            if ($resultado === 'no_reparada') {
                if (! in_array('sin_reparacion', OrdenReparacion::TRANSICIONES[$orden->estado] ?? [], true)) {
                    $req->falta('En el estado «'.OrdenReparacion::ESTADOS[$orden->estado].'» la orden no se puede cerrar como no reparada.');
                }
            } else {
                if (mb_strlen($trabajo) < 3) {
                    $req->falta('Escribí el trabajo realizado.', 'orden-lista-trabajo');
                }
                if (! in_array($orden->estado, self::ESTADOS_CIERRE_OK, true)) {
                    $req->falta('En el estado «'.OrdenReparacion::ESTADOS[$orden->estado].'» la orden no se puede terminar como reparada.');
                }
                if (! FlujoOrden::tieneAutorizacion($orden)) {
                    $req->falta('Falta la aprobación del cliente (REPARACIÓN APROBADA).', 'autorizacion', 'Ir a la aprobación');
                } elseif ($orden->cotizaciones()->whereIn('estado', ['enviada', 'pendiente'])->exists()) {
                    $req->falta('Hay un presupuesto pendiente de aprobación: registrá la respuesta del cliente.', 'autorizacion', 'Ir a la aprobación');
                }
                if (Correcciones::migrada() && ! VerificacionEquipo::verificado($orden)) {
                    if (self::modeloAConfirmar($orden)) {
                        $req->falta('Falta elegir el modelo del equipo («Modelo a confirmar»).', 'equipo', 'Elegir el modelo');
                    } elseif (! $confirmarEquipo) {
                        $req->falta('Confirmá los datos del equipo (marca y modelo).', 'orden-lista-equipo');
                    }
                }
            }
            // El chequeo de stock es solo del inventario: los externos no descuentan nada.
            $articulos = self::articulosConStock($repuestos, $req);
            $mensaje = self::mensajeInformado($orden, $mensajeId);
            $req->exigir();

            if (! $conControl) {
                Tecnicos::asignarSiCorresponde($orden, $usuario, 'Al terminar la orden');
            }

            if ($resultado === 'no_reparada') {
                self::usarRepuestos($orden, $articulos, $usuario, $externos);
                self::guardarReparacion($orden, $trabajo !== '' ? $trabajo : ($motivo !== '' ? $motivo : self::PREFIJO_NO_REPARADA), $trabajo !== '' ? $observacion : null, $usuario,
                    $trabajo !== '' ? $mensaje : null);
                FlujoOrden::cambiar($orden, 'sin_reparacion', self::PREFIJO_NO_REPARADA.($motivo !== '' ? ': '.$motivo : '')
                    .($trabajo !== '' && $observacion !== null ? "\nTrabajo realizado: ".$trabajo : ''), $usuario);

                return "Orden {$orden->numero}: no reparada. Queda lista para devolver al cliente.";
            }

            if (Correcciones::migrada() && ! VerificacionEquipo::verificado($orden)) {
                VerificacionEquipo::confirmar($orden, $usuario); // quien la termina tiene el equipo en la mano
                $orden->refresh();
            }
            if (! in_array($orden->estado, ['en_reparacion', 'en_control_calidad'], true)) {
                // Pasa por «En reparación» (FlujoOrden vuelve a exigir la aprobación del cliente).
                FlujoOrden::cambiar($orden, 'en_reparacion', 'Al terminar la orden', $usuario);
                $orden->refresh();
            }
            self::usarRepuestos($orden, $articulos, $usuario, $externos);
            self::guardarReparacion($orden, $trabajo, $observacion, $usuario, $mensaje, $reparo);
            $controlTexto = '';
            if ($control !== null && $control !== [] && Correcciones::migrada()) {
                // Opcional: queda registrado (con su resultado) y no frena la orden.
                $c = ControlCalidad::registrar($orden, $control, $controlObservaciones, $usuario);
                $orden->refresh();
                $controlTexto = $c->resultado === 'aprobado' ? ' Control de calidad aprobado.' : ' Control de calidad registrado con observaciones.';
            }
            $firma = $conControl ? "\nLista con el control de calidad de {$usuario->name}; reparación de {$reparo->name}." : '';
            FlujoOrden::cambiar($orden, 'listo_para_retirar', self::PREFIJO_OK.': '.$trabajo.($observacion ? "\n".$observacion : '').$firma, $usuario);

            return "Orden {$orden->numero} lista para retirar.{$controlTexto}".($conControl ? " La reparación queda de {$reparo->name}." : '');
        });
    }

    /**
     * Deja asignados a la orden los repuestos elegidos, sin terminarla: salen del stock ahora. En prueba no cuentan en el
     * costo hasta confirmarlos (TallerOrden::confirmarRepuesto). Todos o ninguno.
     *
     * @param  list<array{articulo_inventario_id: int, cantidad: int, proveedor_id?: ?int}>  $repuestos
     * @param  list<array{descripcion: string, costo: string|int|float, cantidad?: ?int, proveedor_id?: ?int}>  $externos
     */
    public static function guardarRepuestos(OrdenReparacion $orden, array $repuestos, array $externos, bool $prueba, User $usuario): string
    {
        $externos = self::externosValidos($externos);
        if ($repuestos === [] && $externos === []) {
            throw ValidationException::withMessages(['repuestos' => 'Elegí al menos un repuesto.']);
        }

        return DB::transaction(function () use ($orden, $repuestos, $externos, $prueba, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            self::exigirResponsable($orden, $usuario);
            if (! in_array($orden->estado, TallerOrden::ESTADOS_REPUESTOS, true)) {
                throw ValidationException::withMessages(['orden' => TallerOrden::SIN_REPUESTOS]);
            }
            $req = Requisitos::para('guardar los repuestos');
            $articulos = self::articulosConStock($repuestos, $req);
            $req->exigir();
            self::usarRepuestos($orden, $articulos, $usuario, $externos, $prueba);

            $uno = count($articulos) + count($externos) === 1;

            return $prueba
                ? ($uno ? 'Repuesto guardado' : 'Repuestos guardados').' como prueba. Si funciona, confirmalo en «Repuestos utilizados».'
                : ($uno ? 'Repuesto guardado' : 'Repuestos guardados').' en la orden.';
        });
    }

    /**
     * P01c — Diagnóstico y precio en un solo paso. El texto es a la vez el diagnóstico y la
     * descripción del presupuesto (no se escribe dos veces): se guarda como versión nueva del
     * diagnóstico solo si cambió. Con precio se crea o actualiza UNA cotización de una línea
     * (la misma de siempre: historial, autorización y cargo en cuenta no cambian) y, si ya se
     * puede, queda «pendiente de aprobación». Sin precio, la orden sigue «a cotizar».
     */
    public static function diagnosticoYPrecio(OrdenReparacion $orden, string $texto, ?string $precio, bool $confirmarEquipo, User $usuario): string
    {
        $texto = trim($texto);
        $req = Requisitos::para('guardar el diagnóstico');
        $trabaja = $usuario->can('ordenes.trabajar');
        $cotiza = $usuario->can('cotizaciones.crear') && $usuario->can('ordenes.importes');
        if ($precio !== null && ! $cotiza) {
            throw ValidationException::withMessages(['precio' => 'No tenés permiso para cargar precios.']);
        }
        $ultimo = $orden->diagnosticos()->latest('id')->value('diagnostico');
        $cambiaTexto = $texto !== '' && $texto !== trim((string) $ultimo);
        if ($cambiaTexto && ! $trabaja) {
            throw ValidationException::withMessages(['diagnostico' => 'No tenés permiso para cargar el diagnóstico.']);
        }
        if ($texto === '' || mb_strlen($texto) < 3) {
            $req->falta('Escribí el diagnóstico o el trabajo a realizar.', 'diagnostico-precio');
        }
        if ($precio !== null && ! Dinero::esPositivo($precio)) {
            $req->falta('El precio tiene que ser mayor que cero.', 'diagnostico-precio');
        }
        $req->exigir();

        return DB::transaction(function () use ($orden, $texto, $precio, $confirmarEquipo, $usuario, $cambiaTexto, $trabaja) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if ($cambiaTexto) {
                TallerOrden::diagnosticar($orden, ['diagnostico' => $texto], $usuario);
            }
            if ($confirmarEquipo && $trabaja && Correcciones::migrada() && ! VerificacionEquipo::verificado($orden) && ! self::modeloAConfirmar($orden)) {
                VerificacionEquipo::confirmar($orden, $usuario);
            }
            $orden->refresh();
            if ($precio === null) {
                return $cambiaTexto ? 'Diagnóstico guardado. Falta el precio para pedir la aprobación.' : 'Sin cambios.';
            }

            $abierta = $orden->cotizaciones()->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->latest('id')->first();
            $lineas = [['tipo' => 'servicio', 'descripcion' => self::descripcionPresupuesto($texto), 'cantidad' => '1.00', 'precio_unitario' => $precio]];
            $datos = ['lineas' => $lineas, 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
                'observaciones' => mb_strlen($texto) > 200 ? Str::limit($texto, 2000, '') : null];
            if ($abierta !== null && $abierta->estado !== 'borrador') {
                $mismo = Dinero::comparar(Dinero::normalizar((string) $abierta->getRawOriginal('total')), $precio) === 0;
                if (! $mismo) {
                    throw Requisitos::para('cambiar el precio')
                        ->falta('El presupuesto ya está esperando la respuesta del cliente: registrá su respuesta antes de cambiar el precio.', 'autorizacion', 'Ir a la aprobación')
                        ->error();
                }

                return 'Diagnóstico guardado. El presupuesto sigue pendiente de aprobación.';
            }
            if ($abierta === null && ($aprobada = $orden->cotizaciones()->where('estado', 'aprobada')->latest('id')->first()) !== null) {
                if (Dinero::comparar(Dinero::normalizar((string) $aprobada->getRawOriginal('total')), $precio) === 0) {
                    return 'Diagnóstico guardado. El cliente ya aceptó ese precio.';
                }
                // Precio distinto de uno ya aceptado: versión nueva del presupuesto (la aprobada se conserva).
                $datos['reemplaza_id'] = $aprobada->id;
            }
            $cot = Cotizaciones::guardarBorrador($orden, $abierta, $datos, $usuario);
            if (Finalizacion::pendientesCotizar($orden, $cot) === []) {
                Cotizaciones::marcar($cot, 'pendiente', $usuario);

                return 'Diagnóstico y precio guardados: presupuesto pendiente de aprobación.';
            }

            return 'Diagnóstico y precio guardados.';
        });
    }

    /**
     * P01c — «REPARACIÓN APROBADA»: el cliente acepta el precio. Es el mismo registro de
     * autorización de siempre (Cotizaciones::decidir: usuario, fecha, medio, importe y cargo en
     * la cuenta corriente). Con un precio fijo de la recepción y sin presupuesto, se arma el
     * presupuesto con ese precio y se aprueba (no se pide otro). Sin precio, lleva al precio.
     */
    public static function aprobar(OrdenReparacion $orden, string $medio, User $usuario): string
    {
        return DB::transaction(function () use ($orden, $medio, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if (in_array($orden->estado, ['entregado', 'cancelado', 'listo_para_retirar', 'sin_reparacion'], true)) {
                throw ValidationException::withMessages(['orden' => 'La orden ya está terminada.']);
            }
            if ($orden->estado === 'abandonada') {
                throw ValidationException::withMessages(['orden' => 'La orden está abandonada: hay que recuperarla antes de aprobarla.']);
            }
            $abierta = $orden->cotizaciones()->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->latest('id')->first();
            if ($abierta === null && $orden->cotizaciones()->where('estado', 'aprobada')->exists()) {
                return 'El cliente ya había aceptado el presupuesto.';
            }
            $req = Requisitos::para('aprobar la reparación');
            $fijo = $orden->precio_modalidad === 'fijo' && $orden->getRawOriginal('precio_desde') !== null
                ? Dinero::normalizar((string) $orden->getRawOriginal('precio_desde')) : null;
            if ($abierta === null && $fijo === null) {
                $req->falta('Falta el precio de la reparación.', 'diagnostico-precio', 'Cargar el precio');
            }
            if ($abierta !== null && ! Dinero::esPositivo(Dinero::normalizar((string) $abierta->getRawOriginal('total')))) {
                $req->falta('El presupuesto no tiene importe.', 'diagnostico-precio', 'Cargar el precio');
            }
            $req->exigir();

            if ($abierta === null) {
                $texto = $orden->diagnosticos()->latest('id')->value('diagnostico') ?: ($orden->trabajoDetallado() ?: ($orden->falla_declarada ?: 'Reparación'));
                $abierta = Cotizaciones::guardarBorrador($orden, null, [
                    'lineas' => [['tipo' => 'servicio', 'descripcion' => self::descripcionPresupuesto((string) $texto), 'cantidad' => '1.00', 'precio_unitario' => $fijo]],
                    'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
                    'observaciones' => 'Precio fijo informado al recibir la orden.',
                ], $usuario);
            }
            Cotizaciones::decidir($abierta, [
                'decision' => 'aprobada', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => $medio,
            ], $usuario);
            // Aprobada: la orden pasa a reparación (si alguien la tiene) o queda pendiente de reparar.
            $orden->refresh();
            if (in_array($orden->estado, ['en_diagnostico', 'esperando_aprobacion'], true)) {
                try {
                    DB::transaction(fn () => FlujoOrden::cambiar($orden, $orden->tecnico_id ? 'en_reparacion' : 'pendiente_reparacion', 'Cliente aceptó el presupuesto', $usuario));
                } catch (ValidationException) {
                    // Algún requisito de la transición no se cumple: queda en su estado (aprobada igual).
                }
            }

            return 'Cliente aceptó el presupuesto: reparación aprobada.';
        });
    }

    /** Descripción de una línea de presupuesto (la base admite 200 caracteres, en una línea). */
    public static function descripcionPresupuesto(string $texto): string
    {
        return Str::limit(trim(preg_replace('/\s+/u', ' ', $texto)), 200, '');
    }

    private static function modeloAConfirmar(OrdenReparacion $orden): bool
    {
        return $orden->dispositivo_id === null && $orden->equipo_no_catalogado === OrdenReparacion::MODELO_A_CONFIRMAR;
    }

    /**
     * Revisa los repuestos pedidos antes de tocar nada: que existan y que alcance el stock.
     * Los que no alcanzan se agregan a los requisitos con el acceso al inventario.
     *
     * @param  list<array{articulo_inventario_id: int, cantidad: int}>  $repuestos
     * @return list<array{0: ArticuloInventario, 1: int}>
     */
    private static function articulosConStock(array $repuestos, Requisitos $req): array
    {
        $pedidos = [];
        $proveedores = [];
        foreach ($repuestos as $r) {
            $id = (int) ($r['articulo_inventario_id'] ?? 0);
            $pedidos[$id] = ($pedidos[$id] ?? 0) + max(1, (int) ($r['cantidad'] ?? 1));
            // Complemento P01: proveedor opcional (el primero indicado para ese artículo).
            $proveedores[$id] ??= ! empty($r['proveedor_id']) ? (int) $r['proveedor_id'] : null;
        }
        $salida = [];
        foreach ($pedidos as $id => $cantidad) {
            $articulo = ArticuloInventario::query()->find($id);
            if ($articulo === null) {
                $req->falta('Uno de los repuestos ya no existe en el inventario: quitalo de la lista.', 'orden-lista-repuestos');

                continue;
            }
            $stock = $articulo->stock;
            if ($stock === null || (int) $stock < $cantidad) {
                $req->faltaEn('Stock insuficiente de «'.Stock::nombre($articulo).'»: hay '.((int) $stock).' y se necesitan '.$cantidad.'.',
                    route('panel.inventario.edit', $articulo->id), 'Ver en el inventario');

                continue;
            }
            $salida[] = [$articulo, $cantidad, $proveedores[$id] ?? null];
        }

        return $salida;
    }

    /**
     * @param  list<array{0: ArticuloInventario, 1: int, 2: ?int}>  $articulos
     * @param  list<array{descripcion: string, costo: string, cantidad: int, proveedor_id: ?int}>  $externos
     */
    private static function usarRepuestos(OrdenReparacion $orden, array $articulos, User $usuario, array $externos = [], bool $prueba = false): void
    {
        foreach ($articulos as [$articulo, $cantidad, $proveedorId]) {
            TallerOrden::usarRepuesto($orden, ['articulo_inventario_id' => $articulo->id, 'cantidad' => $cantidad, 'proveedor_id' => $proveedorId, 'prueba' => $prueba], $usuario);
        }
        foreach ($externos as $e) {
            TallerOrden::usarRepuestoExterno($orden, $e['descripcion'], $e['cantidad'], $e['costo'], $usuario, $e['proveedor_id'], $prueba);
        }
    }

    /**
     * P01 v3: repuestos que no están en el inventario, limpios (descripción, costo «0.00» y cantidad ≥ 1).
     *
     * @return list<array{descripcion: string, costo: string, cantidad: int}>
     */
    private static function externosValidos(array $externos): array
    {
        $salida = [];
        foreach ($externos as $e) {
            $descripcion = trim((string) ($e['descripcion'] ?? ''));
            $costo = Dinero::desdeEntrada($e['costo'] ?? '');
            if ($descripcion === '' || $costo === null) {
                throw ValidationException::withMessages(['externos' => 'Revisá los repuestos fuera del inventario: cada uno necesita nombre y costo.']);
            }
            $salida[] = ['descripcion' => mb_substr($descripcion, 0, 150), 'costo' => $costo, 'cantidad' => max(1, (int) ($e['cantidad'] ?? 1)),
                'proveedor_id' => ! empty($e['proveedor_id']) ? (int) $e['proveedor_id'] : null];
        }

        return $salida;
    }

    /** P01 v3: el mensaje indicado tiene que ser de esta orden (preferentemente uno enviado). */
    private static function mensajeInformado(OrdenReparacion $orden, ?int $mensajeId): ?OrdenMensajeCliente
    {
        if ($mensajeId === null || ! P01v3::migrada()) {
            return null;
        }
        $m = OrdenMensajeCliente::query()->where('orden_id', $orden->id)->find($mensajeId);
        if ($m === null) {
            throw ValidationException::withMessages(['mensaje_cliente_id' => 'El mensaje al cliente indicado no es de esta orden.']);
        }

        return $m;
    }

    /** Falta un repuesto: espera con el material identificado, sin perder el responsable. */
    public static function faltaRepuesto(OrdenReparacion $orden, string $material, ?string $nota, User $usuario): string
    {
        $material = trim($material);
        $nota = $nota !== null && trim($nota) !== '' ? trim($nota) : null;
        if (mb_strlen($material) < 2) {
            throw ValidationException::withMessages(['material' => 'Indicá qué repuesto o material falta.']);
        }

        return DB::transaction(function () use ($orden, $material, $nota, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            self::exigirResponsable($orden, $usuario);
            Tecnicos::asignarSiCorresponde($orden, $usuario, 'Al registrar que falta un repuesto');
            $texto = self::PREFIJO_FALTA.': '.$material.($nota ? " — {$nota}" : '');
            if ($orden->estado !== 'esperando_repuesto') {
                // Solo con la reparación autorizada (FlujoOrden: cotización aprobada o autorización previa).
                FlujoOrden::cambiar($orden, 'esperando_repuesto', $texto, $usuario);
            }
            self::nota($orden, $usuario, $texto);

            return "Orden {$orden->numero} en espera de repuesto ({$material}). Sigue a cargo de ".($orden->fresh()->tecnico?->name ?? 'su responsable').'.';
        });
    }

    /** Consiguió el material: la reparación sigue (mismo responsable). */
    public static function retomar(OrdenReparacion $orden, ?string $nota, User $usuario): string
    {
        return DB::transaction(function () use ($orden, $nota, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            self::exigirResponsable($orden, $usuario);
            if ($orden->estado !== 'esperando_repuesto') {
                throw ValidationException::withMessages(['orden' => 'La orden no está esperando un repuesto.']);
            }
            Tecnicos::asignarSiCorresponde($orden, $usuario, 'Al retomar la reparación');
            $texto = 'Retoma la reparación'.($nota !== null && trim($nota) !== '' ? ': '.trim($nota) : ' (consiguió el material)');
            FlujoOrden::cambiar($orden, 'en_reparacion', $texto, $usuario);
            self::nota($orden, $usuario, $texto);

            return "Orden {$orden->numero} de nuevo en reparación.";
        });
    }

    /** Material que falta según la última espera de repuesto registrada (o null). */
    public static function materialFaltante(OrdenReparacion $orden): ?string
    {
        if ($orden->estado !== 'esperando_repuesto') {
            return null;
        }
        $obs = $orden->historial()->where('estado_nuevo', 'esperando_repuesto')->latest('id')->value('observacion');

        return is_string($obs) && str_starts_with($obs, self::PREFIJO_FALTA.': ') ? mb_substr($obs, mb_strlen(self::PREFIJO_FALTA) + 2) : null;
    }

    // ------------------------------------------------------------------ Checklist opcional

    public static function agregarComprobacion(OrdenReparacion $orden, string $texto, User $usuario): OrdenChecklistTecnico
    {
        P01::exigir();
        $texto = trim($texto);
        if (mb_strlen($texto) < 2 || mb_strlen($texto) > 160) {
            throw ValidationException::withMessages(['texto' => 'Escribí la comprobación (entre 2 y 160 caracteres).']);
        }
        if (in_array($orden->estado, ['entregado', 'cancelado'], true)) {
            throw ValidationException::withMessages(['texto' => 'La orden está cerrada.']);
        }
        if (OrdenChecklistTecnico::query()->where('orden_id', $orden->id)->count() >= 40) {
            throw ValidationException::withMessages(['texto' => 'El checklist ya tiene 40 comprobaciones.']);
        }

        return OrdenChecklistTecnico::create(['orden_id' => $orden->id, 'texto' => $texto, 'hecho' => false, 'user_id' => $usuario->id]);
    }

    public static function marcarComprobacion(OrdenChecklistTecnico $item, bool $hecho, User $usuario): void
    {
        P01::exigir();
        $item->forceFill($hecho ? ['hecho' => true, 'hecho_por' => $usuario->id, 'hecho_at' => now()] : ['hecho' => false, 'hecho_por' => $usuario->id, 'hecho_at' => now()])->save();
    }

    /** @return list<array<string, mixed>> */
    public static function checklist(OrdenReparacion $orden): array
    {
        if (! P01::migrada()) {
            return [];
        }

        return OrdenChecklistTecnico::query()->with(['usuario:id,name', 'marcadoPor:id,name'])->where('orden_id', $orden->id)->orderBy('id')->get()
            ->map(fn (OrdenChecklistTecnico $c) => [
                'id' => $c->id, 'texto' => $c->texto, 'hecho' => $c->hecho, 'agregado_por' => $c->usuario?->name,
                'agregado_el' => $c->created_at?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                'marcado_por' => $c->marcadoPor?->name,
                'marcado_el' => $c->hecho_at?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
            ])->values()->all();
    }

    // ------------------------------------------------------------------ Para la ficha

    /** Qué acciones del técnico se ofrecen ahora en la ficha. @return array<string, mixed> */
    public static function paraMostrar(OrdenReparacion $orden, User $usuario): array
    {
        $estado = $orden->estado;
        $abierta = ! in_array($estado, Tecnicos::ESTADOS_FINALES, true) && $estado !== 'en_control_calidad';
        $autorizada = FlujoOrden::tieneAutorizacion($orden);

        return [
            'puede_cerrar_ok' => $abierta && in_array($estado, self::ESTADOS_CIERRE_OK, true) && $autorizada,
            'puede_cerrar_no' => in_array('sin_reparacion', OrdenReparacion::TRANSICIONES[$estado] ?? [], true),
            'puede_falta_repuesto' => $autorizada && in_array('esperando_repuesto', OrdenReparacion::TRANSICIONES[$estado] ?? [], true),
            'puede_retomar' => $estado === 'esperando_repuesto',
            // Cerrar con control de calidad la orden que tomó otro técnico (la reparación queda de ese técnico).
            'cierre_con_control' => $abierta && in_array($estado, self::ESTADOS_CIERRE_OK, true) && $autorizada
                && $orden->tecnico_id !== null && $orden->tecnico_id !== $usuario->id && $usuario->can('ordenes.control_calidad') ? [
                    'tecnico' => User::query()->whereKey($orden->tecnico_id)->value('name'),
                    'puede_quedarsela' => $usuario->can('ordenes.reparacion_propia'),
                ] : null,
            'autorizada' => $autorizada,
            'material_faltante' => self::materialFaltante($orden),
            'cierre' => $orden->reparacion_fin ? [
                'fecha' => $orden->reparacion_fin->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                'tecnico' => $orden->reparacion_tecnico_id ? User::query()->whereKey($orden->reparacion_tecnico_id)->value('name') : null,
                'trabajo' => $orden->reparacion_trabajo,
            ] : null,
            'checklist_disponible' => P01::migrada(),
            'checklist' => self::checklist($orden),
            'notas_disponibles' => Etapa22::migrada(),
            // Complemento P01: ¿se puede indicar el proveedor de cada repuesto?
            'proveedor_repuesto' => P01Complemento::migrada(),
            'responsable_otro' => $orden->tecnico_id !== null && $orden->tecnico_id !== $usuario->id && ! $usuario->can('ordenes.supervisar'),
        ];
    }

    // ------------------------------------------------------------------ Internos

    /** La orden de otro técnico la trabaja él (o quien supervisa); no se le saca sin reasignarla. */
    private static function exigirResponsable(OrdenReparacion $orden, User $usuario): void
    {
        if ($orden->tecnico_id !== null && $orden->tecnico_id !== $usuario->id && ! $usuario->can('ordenes.supervisar')) {
            throw ValidationException::withMessages(['orden' => 'La orden está a cargo de '.(User::query()->whereKey($orden->tecnico_id)->value('name') ?? 'otro técnico')
                .'. Pedí que te la reasignen para trabajarla.']);
        }
    }

    /**
     * Cierre con control: la orden la tomó otro técnico, el resultado es OK y quien cierra firma el control de calidad (al
     * menos un ítem respondido). Devuelve quién queda como autor de la reparación: el técnico de la orden o, si lo pide y
     * tiene «ordenes.reparacion_propia», quien cierra.
     *
     * @param  array<mixed>|null  $control
     */
    private static function exigirCierreConControl(OrdenReparacion $orden, string $resultado, ?array $control, bool $reparacionMia, User $usuario): User
    {
        if ($resultado !== 'ok') {
            throw ValidationException::withMessages(['resultado' => 'Con el control de calidad solo se cierra como ORDEN LISTA (OK).']);
        }
        if ($orden->tecnico_id === null || $orden->tecnico_id === $usuario->id) {
            throw ValidationException::withMessages(['orden' => 'Esta orden no la tomó otro técnico: cerrala desde ORDEN LISTA como siempre.']);
        }
        if (! Correcciones::migrada() || $control === null || $control === []) {
            throw ValidationException::withMessages(['control' => 'Para cerrar la orden de otro técnico, completá el control de calidad: es tu firma.']);
        }
        if ($reparacionMia) {
            if (! $usuario->can('ordenes.reparacion_propia')) {
                throw ValidationException::withMessages(['reparacion_mia' => 'No podés quedarte con la reparación: queda del técnico que tomó la orden.']);
            }

            return $usuario;
        }

        return User::query()->findOrFail($orden->tecnico_id);
    }

    private static function guardarReparacion(OrdenReparacion $orden, string $trabajo, ?string $observacion, User $usuario, ?OrdenMensajeCliente $mensaje = null, ?User $reparo = null): void
    {
        $orden->forceFill([
            'reparacion_trabajo' => $trabajo,
            'reparacion_observaciones' => $observacion,
            'reparacion_inicio' => $orden->reparacion_inicio ?? $orden->toma_at ?? now(),
            'reparacion_fin' => now(),
            'reparacion_tecnico_id' => ($reparo ?? $usuario)->id,
        ] + (P01v3::migrada() ? ['reparacion_mensaje_id' => $mensaje?->id] : []))->save();
        // P01 v3: si el trabajo realizado no es lo que se informó al cliente, queda registrado (el mensaje no se toca).
        $informado = $mensaje !== null ? trim((string) ($mensaje->contenido['trabajo'] ?? '')) : null;
        if ($informado !== null && $informado !== trim($trabajo)) {
            DatosProtegidos::registrarCambio($orden, 'reparacion_trabajo', $informado, trim($trabajo), $usuario, self::MOTIVO_MODIFICADO);
        }
    }

    /** ¿El trabajo realizado cambió respecto del mensaje con el que se informó al cliente? */
    public static function modificadoRespectoMensaje(OrdenReparacion $orden): bool
    {
        if (! P01v3::migrada() || $orden->reparacion_mensaje_id === null) {
            return false;
        }
        $m = OrdenMensajeCliente::query()->find($orden->reparacion_mensaje_id);

        return $m !== null && trim((string) ($m->contenido['trabajo'] ?? '')) !== trim((string) $orden->reparacion_trabajo);
    }

    private static function nota(OrdenReparacion $orden, User $usuario, string $texto): void
    {
        if (Etapa22::migrada()) {
            OrdenNota::create(['orden_id' => $orden->id, 'user_id' => $usuario->id, 'texto' => mb_substr($texto, 0, 2000), 'created_at' => now()]);
        }
    }
}
