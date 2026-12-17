<?php

namespace App\Support\Ordenes;

use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Models\Dispositivo;
use App\Models\OrdenReparacion;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Support\Actividad\EventosNegocio;
use App\Support\Catalogo\IdentidadEquipo;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Notificaciones\Notificaciones;
use App\Support\Numerador;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alta de una orden de reparación: número correlativo, recepción, checklist, daños y
 * accesorios, en una sola transacción. Guarda además una fotografía (snapshot) del
 * cliente y del equipo tal como eran al recibirlo, para los comprobantes históricos.
 */
final class RegistroOrden
{
    /** Campos de la orden que vienen del formulario (validados por OrdenRequest). */
    public const CAMPOS = [
        'cliente_id', 'dispositivo_id', 'equipo_no_catalogado', 'tipo_dispositivo', 'color', 'imei1', 'imei2', 'serie',
        'identificacion_adicional', 'estado_encendido', 'observaciones_identificacion', 'desbloqueo', 'fecha_ingreso',
        'falla_declarada', 'falla_desde', 'antecedentes', 'estado_general', 'observaciones_recepcion', 'fecha_estimada',
        'medio_comunicacion', 'danos', 'danos_observaciones', 'checklist_observaciones', 'autorizacion_previa_importe',
        'autorizacion_previa_detalle', 'tecnico_id',
        // Etapa 15
        'codigo_tecnico', 'porta_sim', 'chip_memoria', 'funda', 'precio_modalidad', 'precio_desde', 'precio_hasta',
        // Correcciones funcionales
        'como_se_dano',
        // Mejoras de órdenes
        'acepta_riesgo_apagado',
    ];

    public const SIN_CATEGORIA = 'El cliente no tiene tipo (minorista o mayorista): definilo en su ficha. El número de la orden depende de eso.';

    public static function categoriaDistinta(string $ficha): string
    {
        return 'Este cliente es '.mb_strtolower(Cliente::CATEGORIAS[$ficha] ?? $ficha).' según su ficha. La clasificación no se cambia desde la orden: si corresponde, editá la ficha del cliente.';
    }

    public static function crear(array $datos, User $usuario): OrdenReparacion
    {
        return DB::transaction(function () use ($datos, $usuario) {
            // Etapa 15: con la reserva de la vista previa, el número es el que se mostró; si
            // esa reserva ya se usó (doble clic, reintento), se devuelve la misma orden.
            $cliente = Cliente::query()->with('contactos', 'datosFiscales')->findOrFail($datos['cliente_id']);
            // Correcciones funcionales (reemplaza la regla de la etapa 16B): la categoría es la
            // de la ficha del cliente y se aplica sola. Define la serie (OR-F / OR-M) y queda
            // guardada en la orden como dato histórico: cambiar la ficha después no altera las
            // órdenes anteriores. Si llega otra categoría, se rechaza.
            $categoria = $cliente->categoria ?: 'minorista';
            if (! Numerador::categoriaValida($categoria)) {
                throw ValidationException::withMessages(['categoria_cliente' => self::SIN_CATEGORIA]);
            }
            if (($datos['categoria_cliente'] ?? null) !== null && $datos['categoria_cliente'] !== $categoria) {
                throw ValidationException::withMessages(['categoria_cliente' => self::categoriaDistinta($categoria)]);
            }
            $serie = Numerador::serieDeOrden($categoria);

            $reserva = null;
            if (! empty($datos['reserva_token'])) {
                $tomada = ReservaNumero::tomar($datos['reserva_token'], $usuario, $serie);
                if ($tomada['existente'] !== null) {
                    return $tomada['existente'];
                }
                $reserva = $tomada['reserva'];
            }

            $dispositivo = isset($datos['dispositivo_id']) ? Dispositivo::with('marca', 'codigos')->findOrFail($datos['dispositivo_id']) : null;
            // Variante de conectividad: la del catálogo (nunca la que mande el navegador).
            $variante = $dispositivo ? IdentidadEquipo::variante($dispositivo) : null;

            // Columnas de migraciones que esta base puede no tener todavía.
            $campos = array_diff(self::CAMPOS, Correcciones::migrada() ? [] : ['como_se_dano'], MejorasOrdenes::migrada() ? [] : ['acepta_riesgo_apagado']);
            $orden = new OrdenReparacion(collect($datos)->only($campos)->all());
            // P01: «A cotizar» = sin precio informado (la modalidad queda vacía, como antes de cargarlo).
            if ($orden->precio_modalidad === OrdenReparacion::PRECIO_A_COTIZAR) {
                $orden->forceFill(['precio_modalidad' => null, 'precio_desde' => null, 'precio_hasta' => null]);
            }
            // La falla escrita es opcional si se indicó cómo se dañó: se guarda vacía (la columna no admite nulos)
            // y no se copia la causa en la falla.
            $orden->falla_declarada ??= '';
            $orden->forceFill([
                'numero' => $reserva?->numero ?? Numerador::siguiente($serie),
                'categoria_cliente' => $categoria,
                'variante' => $variante,
                'estado' => 'recibido',
                'recibido_por' => $usuario->id,
                // P01: «Modelo a confirmar» no es un pedido de alta en el catálogo: lo confirma el técnico.
                'solicitud_catalogo' => $dispositivo === null ? (! empty($datos['modelo_a_confirmar']) ? OrdenReparacion::SOLICITUD_A_CONFIRMAR : 'pendiente') : null,
                'cliente_snapshot' => self::fotoCliente($cliente),
                'equipo_snapshot' => $dispositivo
                    ? ['marca' => $dispositivo->marca->nombre, 'modelo' => $dispositivo->modelo, 'variante' => $variante,
                        'codigo' => $datos['codigo_tecnico'] ?? null, 'codigos' => $dispositivo->codigos->pluck('codigo')->take(6)->values()->all()]
                    : ['marca' => null, 'modelo' => null, 'no_catalogado' => $datos['equipo_no_catalogado'] ?? null],
            ])->save();

            // Checklist: todos los elementos configurados; lo que no se informó queda "no probado".
            $informados = collect($datos['checklist'] ?? [])->keyBy('item');
            foreach (array_keys(config('taller.checklist')) as $item) {
                $orden->checklist()->create([
                    'item' => $item,
                    'resultado' => $informados[$item]['resultado'] ?? 'no_probado',
                    'observacion' => $informados[$item]['observacion'] ?? null,
                ]);
            }
            foreach ($datos['accesorios'] ?? [] as $a) {
                $orden->accesorios()->create(['nombre' => $a['nombre'], 'cantidad' => $a['cantidad'] ?? 1, 'observacion' => $a['observacion'] ?? null]);
            }
            $ingreso = $orden->historial()->create(['estado_anterior' => null, 'estado_nuevo' => 'recibido', 'user_id' => $usuario->id, 'observacion' => 'Ingreso del equipo']);

            // Tipos de trabajo (etapa 13): solo los activos de la lista.
            // Etapa 15: con su aclaración (ej.: backup → solo fotos).
            if (! empty($datos['tipos_trabajo'])) {
                $detalles = $datos['tipos_detalle'] ?? [];
                $orden->tiposTrabajo()->sync(TipoTrabajo::query()->where('activo', true)->whereIn('id', $datos['tipos_trabajo'])->pluck('id')
                    ->mapWithKeys(fn ($id) => [$id => ['detalle' => $detalles[$id] ?? $detalles[(string) $id] ?? null]])->all());
            }
            // Credencial de desbloqueo: cifrada y con consentimiento (CredencialesEquipo).
            if (in_array($orden->desbloqueo, CredencialesEquipo::METODOS_CON_DATO, true)) {
                CredencialesEquipo::registrar($orden, $orden->desbloqueo, (string) ($datos['credencial_valor'] ?? ''),
                    (bool) ($datos['credencial_consentimiento'] ?? false), $usuario, $datos['_ip'] ?? null);
            }
            // Etapa 22: quien recibe fija los datos protegidos; fallas del catálogo elegidas (el texto del cliente se conserva).
            DatosProtegidos::inicializar($orden, $usuario);
            TiposEquipo::guardarFallas($orden, $datos['fallas'] ?? [], $usuario, false);
            EventosNegocio::ordenCreada($orden, $usuario);
            Notificaciones::alRecibir($orden, $ingreso, $usuario);
            if ($orden->tecnico_id) {
                Tecnicos::historial($orden, 'asignar', $orden->tecnico_id, null, $usuario, 'Al recibir la orden');
            }
            // Seña o pago inicial: pago real por el camino de siempre (saldo, medio, cuenta corriente,
            // caja). Si supera el saldo de referencia, se rechaza todo (la orden tampoco se crea).
            // Un reenvío con la misma reserva ya devolvió la orden existente arriba: no se duplica.
            $inicial = $datos['pago_inicial_importe'] ?? null;
            if ($inicial !== null && Dinero::esPositivo((string) $inicial)) {
                try {
                    PagosOrden::registrar($orden, 'sena', [['medio' => $datos['pago_inicial_medio'] ?? null, 'importe' => (string) $inicial]], $usuario,
                        ! empty($datos['reserva_token']) ? 'recepcion:'.$datos['reserva_token'] : null, 'Seña al recibir el equipo');
                } catch (ValidationException $e) {
                    $campo = array_key_exists('medio', $e->errors()) ? 'pago_inicial_medio' : 'pago_inicial_importe';
                    throw ValidationException::withMessages([$campo => collect($e->errors())->flatten()->first()]);
                }
            }
            if ($reserva !== null) {
                ReservaNumero::marcarUsada($reserva, $orden);
            }

            return $orden;
        });
    }

    /** Datos del cliente al momento de la recepción (para el comprobante). */
    public static function fotoCliente(Cliente $cliente): array
    {
        $f = $cliente->datosFiscales;

        return [
            'nombre' => $cliente->nombreCompleto(),
            'contactos' => $cliente->contactos->map(fn (ClienteContacto $c) => [
                'tipo' => ClienteContacto::TIPOS[$c->tipo] ?? $c->tipo,
                'valor' => $c->valor,
                'principal' => $c->principal,
            ])->values()->all(),
            'identificacion' => $f && $f->numero_identificacion ? trim(($f->tipo_identificacion ?? '').' '.$f->numero_identificacion) : null,
        ];
    }
}
