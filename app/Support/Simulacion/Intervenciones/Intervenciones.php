<?php

namespace App\Support\Simulacion\Intervenciones;

use App\Models\ArticuloInventario;
use App\Models\OrdenReparacion;
use App\Models\SimulacionClienteEspera;
use App\Models\SimulacionClienteVirtual;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionEscenario;
use App\Models\SimulacionIntervencion;
use App\Models\SimulacionJornada;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionProgramado;
use App\Models\SimulacionPuntoControl;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Models\Venta;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Inventario\Stock;
use App\Support\Simulacion\Clientes\CatalogoClientes;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Clientes\DecisionesCliente;
use App\Support\Simulacion\Escenarios\CatalogoEscenarios;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Motor\BloqueoEscriturasReales;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Personal\CatalogoPersonal;
use App\Support\Simulacion\Personal\Empleados;
use App\Support\Simulacion\Personal\Nomina;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use App\Support\Ventas\Devoluciones;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Intervención manual durante una corrida (etapa R8), sin detener el motor.
 *
 * Una intervención se ejecuta ya (en la hora virtual actual) o se programa para una hora
 * virtual futura, y puede repetirse (cada N minutos virtuales, N veces). El motor las
 * procesa en cada paso y en el avance manual del reloj (procesarHasta), en orden y una
 * sola vez cada una (fila bloqueada y estado comprobado, como los vencimientos). Las
 * programadas se pueden cancelar antes de ejecutarse.
 *
 * Cada una guarda quién la hizo, el motivo, los parámetros, la hora virtual, el resultado
 * y el efecto (antes / después), y deja un evento en la corrida. Es historia: no la borran
 * los puntos de control ni el reinicio de la demo. Al recuperar un punto, las que estaban
 * pendientes en ese instante se vuelven a programar en la corrida que continúa.
 *
 * Todo actúa sobre la base demo, con la guardia de aislamiento y el bloqueo de escrituras
 * reales. No se envían mensajes ni notificaciones.
 */
final class Intervenciones
{
    public const TIPOS = [
        'cliente_agregar' => ['texto' => 'Agregar un cliente', 'grupo' => 'Clientes'],
        'cliente_retirar' => ['texto' => 'Retirar un cliente', 'grupo' => 'Clientes'],
        'cliente_presupuesto' => ['texto' => 'Cambiar el presupuesto de un cliente', 'grupo' => 'Clientes'],
        'cliente_paciencia' => ['texto' => 'Cambiar la paciencia de un cliente', 'grupo' => 'Clientes'],
        'cliente_preferencia' => ['texto' => 'Modificar la preferencia de un cliente', 'grupo' => 'Clientes'],
        'demanda_extra' => ['texto' => 'Crear una demanda extraordinaria', 'grupo' => 'Clientes'],
        'queja' => ['texto' => 'Simular una queja', 'grupo' => 'Reclamos'],
        'reclamo' => ['texto' => 'Crear un reclamo (o pedido de garantía)', 'grupo' => 'Reclamos'],
        'falla_operativa' => ['texto' => 'Provocar una falla operativa', 'grupo' => 'Operación'],
        'empleado_ausente' => ['texto' => 'Simular la ausencia de un empleado', 'grupo' => 'Operación'],
        'empleado_reincorporar' => ['texto' => 'Reincorporar a un empleado', 'grupo' => 'Operación'],
        'repuestos' => ['texto' => 'Cambiar la disponibilidad de repuestos', 'grupo' => 'Operación'],
        'demora_proveedor' => ['texto' => 'Inyectar una demora de proveedor', 'grupo' => 'Operación'],
        'resolver_emergencia' => ['texto' => 'Resolver una emergencia', 'grupo' => 'Operación'],
        'prioridad' => ['texto' => 'Cambiar una prioridad de atención', 'grupo' => 'Operación'],
        'condicion_economica' => ['texto' => 'Modificar una condición económica', 'grupo' => 'Economía'],
        'promocion' => ['texto' => 'Aplicar una promoción', 'grupo' => 'Economía'],
        // Fase 1 (S5): operan con los mismos servicios que las pantallas de Inventario y Ventas.
        'precios' => ['texto' => 'Modificar precios de venta', 'grupo' => 'Economía'],
        'stock' => ['texto' => 'Cambiar el stock de un artículo', 'grupo' => 'Operación'],
        'devolucion' => ['texto' => 'Registrar una devolución de venta', 'grupo' => 'Clientes'],
    ];

    public const FALLAS = ['caida_sistema', 'falla_internet', 'ausencia_empleados', 'sobrecarga_taller', 'demoras_reparacion', 'falta_repuestos', 'problemas_caja',
        'aumento_reclamos', 'abastecimiento', 'retraso_proveedores'];

    public const ECONOMICAS = ['inflacion', 'variacion_costos', 'precios_proveedores', 'poder_adquisitivo', 'tipo_cambio', 'reduccion_margenes', 'aumento_gastos', 'liquidez'];

    public const ESTADOS = ['programada' => 'Programada', 'ejecutada' => 'Ejecutada', 'cancelada' => 'Cancelada', 'fallida' => 'Fallida'];

    private static ?bool $migrado = null;

    public static function migrado(): bool
    {
        return self::$migrado ??= Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_intervenciones');
    }

    public static function olvidar(): void
    {
        self::$migrado = null;
    }

    /** Reglas de los parámetros de cada tipo. */
    public static function reglasParametros(string $tipo): array
    {
        $cliente = ['cliente_id' => ['required', 'integer']];
        $duracion = ['duracion_min' => ['nullable', 'integer', 'min:1', 'max:43200']];
        $nivel = ['intensidad' => ['required', 'integer', 'min:1', 'max:5']];

        return match ($tipo) {
            'cliente_agregar' => ['perfil_id' => ['nullable', 'integer'], 'motivo' => ['required', Rule::in(['compra', 'reparacion'])], 'nombre' => ['nullable', 'string', 'max:60'],
                'apellido' => ['nullable', 'string', 'max:60'], 'presupuesto' => ['nullable', 'numeric', 'min:1000', 'max:5000000']],
            'cliente_retirar' => $cliente,
            'cliente_presupuesto' => $cliente + ['presupuesto' => ['required', 'numeric', 'min:1000', 'max:5000000']],
            'cliente_paciencia' => $cliente + ['paciencia_min' => ['required', 'integer', 'min:3', 'max:240']],
            'cliente_preferencia' => $cliente + ['interes' => ['nullable', Rule::in(array_keys(CatalogoClientes::INTERESES))],
                'medio' => ['nullable', Rule::in(array_keys(CatalogoClientes::MEDIOS))], 'producto' => ['nullable', Rule::in(array_keys(CatalogoClientes::PRODUCTOS))]],
            'demanda_extra' => ['clientes' => ['required', 'integer', 'min:1', 'max:50'], 'motivo' => ['required', Rule::in(['compra', 'reparacion', 'mixto'])],
                'minutos' => ['required', 'integer', 'min:0', 'max:480']],
            'queja' => $cliente + ['motivo' => ['required', 'string', 'max:200']],
            'reclamo' => $cliente + ['motivo' => ['required', 'string', 'max:200'], 'orden_id' => ['nullable', 'integer'], 'garantia' => ['nullable', 'boolean']],
            'falla_operativa' => ['condicion' => ['required', Rule::in(self::FALLAS)], 'duracion_min' => ['required', 'integer', 'min:1', 'max:43200']] + $nivel,
            'empleado_ausente', 'empleado_reincorporar' => ['empleado_id' => ['required', 'integer']],
            'repuestos' => ['accion' => ['required', Rule::in(['agotar', 'reponer'])], 'articulo_id' => ['nullable', 'integer'], 'cantidad' => ['nullable', 'integer', 'min:1', 'max:100']] + $duracion,
            'demora_proveedor' => ['dias' => ['required', 'integer', 'min:1', 'max:30']] + $duracion,
            'resolver_emergencia' => [],
            'prioridad' => ['tarea' => ['required', Rule::in(array_keys(CatalogoPersonal::TAREAS))], 'puntos' => ['required', 'integer', 'min:-50', 'max:50']],
            'condicion_economica' => ['condicion' => ['required', Rule::in(self::ECONOMICAS)]] + $nivel + $duracion,
            'promocion' => ['descuento_pct' => ['required', 'integer', 'min:1', 'max:40'], 'duracion_min' => ['required', 'integer', 'min:1', 'max:43200']],
            'precios' => ['alcance' => ['required', Rule::in(['articulo', 'todos'])], 'articulo_id' => ['nullable', 'required_if:alcance,articulo', 'integer'],
                'porcentaje' => ['required', 'numeric', 'min:-50', 'max:300', 'not_in:0']],
            'stock' => ['articulo_id' => ['required', 'integer'], 'cantidad' => ['required', 'integer', 'min:-500', 'max:500', 'not_in:0'], 'motivo' => ['nullable', 'string', 'max:200']],
            'devolucion' => ['venta_id' => ['nullable', 'integer'], 'motivo' => ['required', 'string', 'min:3', 'max:200'], 'destino' => ['nullable', Rule::in(['stock', 'revision'])]],
            default => [],
        };
    }

    // ---------------------------------------------------------------- Registrar, cancelar

    /**
     * Registra una intervención: la ejecuta ya o la deja programada.
     *
     * @return array{intervencion: SimulacionIntervencion, mensaje: string}
     */
    public static function registrar(array $datos, ?User $usuario = null): array
    {
        ControlMotor::exigirPermiso($usuario);
        $base = Validator::make($datos, [
            'tipo' => ['required', Rule::in(array_keys(self::TIPOS))],
            'parametros' => ['nullable', 'array'],
            'motivo' => ['nullable', 'string', 'max:255'],
            'cuando' => ['required', Rule::in(['ahora', 'programar'])],
            'ejecutar_en' => ['nullable', 'required_if:cuando,programar', 'date_format:Y-m-d\TH:i'],
            'repeticion' => ['nullable', 'array'],
            'repeticion.cada_min' => ['nullable', 'required_with:repeticion.veces', 'integer', 'min:1', 'max:43200'],
            'repeticion.veces' => ['nullable', 'required_with:repeticion.cada_min', 'integer', 'min:2', 'max:100'],
        ], [], ['ejecutar_en' => 'hora programada', 'repeticion.cada_min' => 'intervalo', 'repeticion.veces' => 'repeticiones'])->validate();
        $params = Validator::make($datos['parametros'] ?? [], self::reglasParametros($base['tipo']))->validate();
        $corrida = SimulacionCorrida::activa();
        if ($corrida === null || $corrida->cerrada()) {
            throw ValidationException::withMessages(['corrida' => 'Para intervenir tiene que haber una corrida activa.']);
        }
        $ahora = Escenarios::ahora();
        self::verificarReferencias($base['tipo'], $params);
        $cuando = $base['cuando'] === 'programar'
            ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $base['ejecutar_en'], Escenarios::zona())->second(0)->utc()
            : $ahora;
        if ($base['cuando'] === 'programar' && $cuando <= $ahora) {
            throw ValidationException::withMessages(['ejecutar_en' => 'Esa hora ya pasó en el reloj virtual ('.Escenarios::texto($ahora).'). Elegí una posterior o ejecutala ahora.']);
        }
        $repeticion = ! empty($base['repeticion']['cada_min']) ? ['cada_min' => (int) $base['repeticion']['cada_min'], 'veces' => (int) $base['repeticion']['veces']] : null;
        GuardiaAislamiento::verificar();
        $i = DB::connection(ModoDemo::CONEXION)->transaction(function () use ($base, $params, $corrida, $cuando, $repeticion, $usuario) {
            $i = SimulacionIntervencion::query()->create([
                'corrida_id' => $corrida->id, 'tipo' => $base['tipo'], 'parametros' => $params, 'motivo' => $base['motivo'] ?? null, 'estado' => 'programada',
                'ejecutar_en' => $cuando, 'repeticion' => $repeticion, 'numero' => 1, 'usuario_id' => $usuario?->id, 'usuario_nombre' => $usuario?->name ?? 'Sistema',
            ]);
            if ($base['cuando'] === 'programar') {
                (new RegistroEventos(null, null, $corrida->id))->registrar($i->usuario_nombre, 'usuario', 'intervencion', 'Programó: '.self::TIPOS[$i->tipo]['texto'],
                    'Para el '.Escenarios::texto($cuando).($repeticion ? " · se repite cada {$repeticion['cada_min']} min, {$repeticion['veces']} veces" : ''), null,
                    self::describir($i), null, 'intervencion', null, $i->motivo, 'intervencion.programada');
            }

            return $i;
        });
        if ($base['cuando'] === 'ahora') {
            self::procesar($i->id);
            $i->refresh();

            return ['intervencion' => $i, 'mensaje' => ($i->estado === 'ejecutada' ? 'Intervención aplicada: ' : 'La intervención no se pudo aplicar: ').$i->resultado];
        }

        return ['intervencion' => $i, 'mensaje' => self::TIPOS[$i->tipo]['texto'].': programada para el '.Escenarios::texto($cuando).'.'];
    }

    public static function cancelar(SimulacionIntervencion $i, ?User $usuario = null, ?string $motivo = null): string
    {
        ControlMotor::exigirPermiso($usuario);
        GuardiaAislamiento::verificar();

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($i, $usuario, $motivo) {
            $i = SimulacionIntervencion::query()->lockForUpdate()->findOrFail($i->id);
            if ($i->estado !== 'programada') {
                throw ValidationException::withMessages(['intervencion' => 'Solo se cancela una intervención programada (esta está '.mb_strtolower(self::ESTADOS[$i->estado] ?? $i->estado).').']);
            }
            $i->fill(['estado' => 'cancelada', 'cancelada_at' => SimulacionReloj::actual()->instante ?? RelojNegocio::real(),
                'resultado' => mb_substr('Cancelada por '.($usuario?->name ?? 'el sistema').($motivo ? ': '.$motivo : ''), 0, 500)])->save();
            (new RegistroEventos(null, null, $i->corrida_id))->registrar($usuario?->name ?? 'Sistema', 'usuario', 'intervencion', 'Canceló: '.self::TIPOS[$i->tipo]['texto'],
                'Estaba programada para el '.Escenarios::texto($i->ejecutar_en), null, self::describir($i), null, 'intervencion', null, $motivo, 'intervencion.cancelada');

            return self::TIPOS[$i->tipo]['texto'].': cancelada.';
        });
    }

    private static function verificarReferencias(string $tipo, array $p): void
    {
        if (isset($p['cliente_id']) && ! SimulacionClienteVirtual::query()->whereKey($p['cliente_id'])->exists()) {
            throw ValidationException::withMessages(['parametros.cliente_id' => 'Ese cliente virtual no existe.']);
        }
        if (isset($p['empleado_id']) && ! SimulacionEmpleado::query()->whereKey($p['empleado_id'])->exists()) {
            throw ValidationException::withMessages(['parametros.empleado_id' => 'Ese empleado virtual no existe.']);
        }
        if (! empty($p['articulo_id']) && ! ArticuloInventario::query()->whereKey($p['articulo_id'])->exists()) {
            throw ValidationException::withMessages(['parametros.articulo_id' => 'Ese artículo no existe en la demo.']);
        }
        if (! empty($p['venta_id']) && ! Venta::query()->whereKey($p['venta_id'])->exists()) {
            throw ValidationException::withMessages(['parametros.venta_id' => 'Esa venta no existe en la demo.']);
        }
        if (! empty($p['orden_id']) && ! OrdenReparacion::query()->whereKey($p['orden_id'])->exists()) {
            throw ValidationException::withMessages(['parametros.orden_id' => 'Esa orden no existe en la demo.']);
        }
        if ($tipo === 'reclamo' && ! empty($p['garantia']) && empty($p['orden_id'])) {
            throw ValidationException::withMessages(['parametros.orden_id' => 'Para pedir la garantía indicá la orden.']);
        }
    }

    // ---------------------------------------------------------------- Procesar con el reloj virtual

    /** Ejecuta, en orden, las intervenciones de la corrida que vencen hasta $hasta. */
    public static function procesarHasta(CarbonInterface $hasta, int $limite = 50): int
    {
        if (! self::migrado()) {
            return 0;
        }
        $corridaId = SimulacionReloj::actual()->corrida_id;
        $tope = CarbonImmutable::instance($hasta)->utc()->format('Y-m-d H:i:s.v');
        $n = 0;
        $vistas = [];
        while ($n < $limite) {
            $id = SimulacionIntervencion::query()->where('corrida_id', $corridaId)->where('estado', 'programada')->where('ejecutar_en', '<=', $tope)
                ->whereNotIn('id', $vistas)->orderBy('ejecutar_en')->orderBy('id')->value('id');
            if ($id === null) {
                break;
            }
            $vistas[] = $id;
            if (self::procesar((int) $id)) {
                $n++;
            }
        }

        return $n;
    }

    /** Ejecuta una intervención (idempotente). true si la ejecutó esta llamada. */
    public static function procesar(int $id): bool
    {
        GuardiaAislamiento::verificar();

        return BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($id) {
            $i = SimulacionIntervencion::query()->lockForUpdate()->find($id);
            if ($i === null || $i->estado !== 'programada') {
                return false; // ya la procesó otro (motor, avance manual o el panel)
            }
            $t = CarbonImmutable::instance($i->ejecutar_en)->utc();
            try {
                $r = DB::connection(ModoDemo::CONEXION)->transaction(fn () => RegistroActividad::comoSimulacion(fn () => RelojNegocio::congelar($t, fn () => self::aplicar($i, $t))));
                $i->fill(['estado' => 'ejecutada', 'ejecutada_en' => $t, 'resultado' => mb_substr($r['resultado'], 0, 500), 'efecto' => $r['efecto'] ?? null])->save();
            } catch (ValidationException $e) {
                $i->fill(['estado' => 'fallida', 'ejecutada_en' => $t, 'resultado' => mb_substr(collect($e->errors())->flatten()->first() ?? 'No se pudo aplicar.', 0, 500)])->save();
            } catch (Throwable $e) {
                report($e);
                $i->fill(['estado' => 'fallida', 'ejecutada_en' => $t, 'resultado' => mb_substr('Error: '.$e->getMessage(), 0, 500)])->save();
            }
            (new RegistroEventos(null, null, $i->corrida_id))->registrar($i->usuario_nombre ?? 'Sistema', 'usuario', 'intervencion',
                ($i->estado === 'ejecutada' ? 'Intervino: ' : 'Intervención fallida: ').self::TIPOS[$i->tipo]['texto'].($i->numero > 1 ? " (repetición {$i->numero})" : ''),
                self::describir($i), null, $i->resultado, null, $i->estado === 'ejecutada' ? 'intervencion' : 'error', $i->estado === 'fallida' ? $i->resultado : null, $i->motivo,
                'intervencion.'.$i->tipo, $t);
            self::repetir($i, $t);

            return true;
        }));
    }

    /** Programa la siguiente repetición de la serie (una sola vez: clave única). */
    private static function repetir(SimulacionIntervencion $i, CarbonImmutable $t): void
    {
        $rep = $i->repeticion;
        if (empty($rep['cada_min']) || $i->numero >= (int) ($rep['veces'] ?? 1)) {
            return;
        }
        $origen = $i->origen_id ?? $i->id;
        SimulacionIntervencion::query()->insertOrIgnore([
            'corrida_id' => $i->corrida_id, 'tipo' => $i->tipo, 'parametros' => json_encode($i->parametros, JSON_UNESCAPED_UNICODE), 'motivo' => $i->motivo, 'estado' => 'programada',
            'ejecutar_en' => $t->addMinutes((int) $rep['cada_min'])->format('Y-m-d H:i:s.v'), 'repeticion' => json_encode($rep), 'numero' => $i->numero + 1, 'origen_id' => $origen,
            'usuario_id' => $i->usuario_id, 'usuario_nombre' => $i->usuario_nombre, 'clave' => "serie:{$origen}:".($i->numero + 1),
            'created_at' => RelojNegocio::realTexto(), 'updated_at' => RelojNegocio::realTexto(),
        ]);
    }

    // ---------------------------------------------------------------- Efectos

    /** @return array{resultado: string, efecto?: array} */
    private static function aplicar(SimulacionIntervencion $i, CarbonImmutable $t): array
    {
        $p = $i->parametros ?? [];
        $corrida = SimulacionCorrida::query()->find($i->corrida_id);
        $cliente = fn () => SimulacionClienteVirtual::query()->find($p['cliente_id'] ?? 0) ?? throw ValidationException::withMessages(['cliente' => 'El cliente virtual ya no existe.']);
        $empleado = fn () => SimulacionEmpleado::query()->find($p['empleado_id'] ?? 0) ?? throw ValidationException::withMessages(['empleado' => 'El empleado virtual ya no existe.']);
        $temporal = function (string $condicion, int $intensidad, ?int $minutos, ?float $valor = null) use ($i, $t) {
            $c = array_filter(['tipo' => $condicion, 'intensidad' => $intensidad, 'valor' => $valor], fn ($x) => $x !== null);
            $e = Escenarios::temporal('Intervención: '.CatalogoEscenarios::CONDICIONES[$condicion]['texto'].' ('.$intensidad.'/5'.($minutos ? ", {$minutos} min" : '').')', [$c], $minutos, $i->id);

            return ['resultado' => CatalogoEscenarios::CONDICIONES[$condicion]['texto'].' en vigor'.($minutos ? ' hasta el '.Escenarios::texto($e->fin) : ' hasta que se resuelva'),
                'efecto' => ['escenario_id' => $e->id, 'condicion' => $condicion, 'intensidad' => $intensidad, 'hasta' => $e->fin?->toIso8601String(),
                    'factores' => CatalogoEscenarios::resumen(Escenarios::factores($t))]];
        };

        switch ($i->tipo) {
            case 'cliente_agregar':
                $perfiles = collect(ClientesVirtuales::perfiles())->filter(fn ($x) => $x->activo);
                $azar = ClientesVirtuales::azar($corrida, "intervencion|{$i->id}", $t);
                $perfil = ! empty($p['perfil_id']) ? $perfiles->firstWhere('id', (int) $p['perfil_id']) : null;
                $perfil ??= $perfiles->firstWhere('id', (int) $azar->ponderado($perfiles->mapWithKeys(fn ($x) => [$x->id => max(1, $x->peso)])->all()));
                if ($perfil === null) {
                    throw ValidationException::withMessages(['perfil' => 'No hay perfiles de clientes activos.']);
                }
                $c = ClientesVirtuales::generar($perfil, $azar, $corrida?->id);
                $c->fill(array_filter(['nombre' => $p['nombre'] ?? null, 'apellido' => $p['apellido'] ?? null,
                    'presupuesto' => isset($p['presupuesto']) ? number_format((float) $p['presupuesto'], 2, '.', '') : null]) + ['origen' => 'manual'])->save();
                $llegada = self::abiertoDesde($corrida, $t);
                ClientesVirtuales::encolar($c, $p['motivo'] === 'compra' ? 'venta' : 'recepcion', $llegada, $corrida);

                return ['resultado' => "Llegó {$c->nombreCompleto()} ({$c->codigo}, perfil «{$perfil->nombre}») a ".($p['motivo'] === 'compra' ? 'comprar' : 'reparar')
                    .($llegada > $t ? ' en la próxima apertura ('.Escenarios::texto($llegada).')' : ''), 'efecto' => ['cliente' => $c->codigo, 'cliente_id' => $c->id]];

            case 'cliente_retirar':
                $c = $cliente();
                $antes = $c->estado;
                $n = SimulacionClienteEspera::query()->where('cliente_virtual_id', $c->id)->where('estado', 'esperando')
                    ->update(['estado' => 'abandono', 'atendido' => $t->format('Y-m-d H:i:s.v')]);
                $c->fill(['estado' => 'retirado', 'proxima_visita' => null])->save();
                ClientesVirtuales::historial($c, 'cambio', 'Retirado de la simulación por intervención', $t, 0, $corrida?->id);

                return ['resultado' => "{$c->nombreCompleto()} ya no participa de la simulación".($n ? ' (se fue del local)' : ''), 'efecto' => ['antes' => $antes, 'despues' => 'retirado']];

            case 'cliente_presupuesto':
                $c = $cliente();
                $antes = (string) $c->presupuesto;
                $c->fill(['presupuesto' => number_format((float) $p['presupuesto'], 2, '.', '')])->save();
                ClientesVirtuales::historial($c, 'cambio', 'Presupuesto: $ '.number_format((float) $antes, 0, ',', '.').' → $ '.number_format((float) $c->presupuesto, 0, ',', '.'), $t, 0, $corrida?->id);

                return ['resultado' => "Presupuesto de {$c->nombreCompleto()}: $ ".number_format((float) $c->presupuesto, 0, ',', '.'), 'efecto' => ['antes' => $antes, 'despues' => (string) $c->presupuesto]];

            case 'cliente_paciencia':
                $c = $cliente();
                $antes = $c->paciencia_min;
                $c->fill(['paciencia_min' => (int) $p['paciencia_min']])->save();
                SimulacionClienteEspera::query()->where('cliente_virtual_id', $c->id)->where('estado', 'esperando')->update(['paciencia_min' => DecisionesCliente::paciencia($c)]);
                ClientesVirtuales::historial($c, 'cambio', "Paciencia: {$antes} → {$c->paciencia_min} min", $t, 0, $corrida?->id);

                return ['resultado' => "Paciencia de {$c->nombreCompleto()}: {$c->paciencia_min} min", 'efecto' => ['antes' => $antes, 'despues' => $c->paciencia_min]];

            case 'cliente_preferencia':
                $c = $cliente();
                $antes = $c->preferencias ?? [];
                $c->fill(['preferencias' => array_merge($antes, array_filter(['interes' => $p['interes'] ?? null, 'medio' => $p['medio'] ?? null, 'producto' => $p['producto'] ?? null]))])->save();
                ClientesVirtuales::historial($c, 'cambio', 'Preferencias modificadas', $t, 0, $corrida?->id, null, null, ['antes' => $antes, 'despues' => $c->preferencias]);

                return ['resultado' => "Preferencias de {$c->nombreCompleto()} actualizadas", 'efecto' => ['antes' => $antes, 'despues' => $c->preferencias]];

            case 'demanda_extra':
                $perfiles = collect(ClientesVirtuales::perfiles())->filter(fn ($x) => $x->activo && $x->peso > 0)->values();
                if ($perfiles->isEmpty()) {
                    throw ValidationException::withMessages(['perfil' => 'No hay perfiles de clientes activos.']);
                }
                $inicio = self::abiertoDesde($corrida, $t);
                $n = (int) $p['clientes'];
                $codigos = [];
                $f = Escenarios::factores($inicio);
                for ($k = 0; $k < $n; $k++) {
                    $a = ClientesVirtuales::azar($corrida, "demanda|{$i->id}|{$k}", $t);
                    $c = ClientesVirtuales::generar($perfiles->firstWhere('id', (int) $a->ponderado($perfiles->mapWithKeys(fn ($x) => [$x->id => $x->peso])->all())), $a, $corrida?->id);
                    $motivo = $p['motivo'] === 'mixto' ? DecisionesCliente::motivo($c, $f, $a) : ($p['motivo'] === 'compra' ? 'venta' : 'recepcion');
                    ClientesVirtuales::encolar($c, $motivo, $inicio->addSeconds((int) round($k * ((int) $p['minutos'] * 60) / max(1, $n))), $corrida);
                    $codigos[] = $c->codigo;
                }

                return ['resultado' => "Demanda extraordinaria: {$n} clientes en ".($p['minutos'] ?: 'el acto').($p['minutos'] ? ' min' : ''), 'efecto' => ['clientes' => $codigos]];

            case 'queja':
            case 'reclamo':
                $c = $cliente();
                $tipo = $i->tipo === 'queja' ? 'queja' : (! empty($p['garantia']) ? 'garantia' : 'reclamo');
                $r = ClientesVirtuales::abrirReclamo($c, $tipo, $p['motivo'], self::abiertoDesde($corrida, $t), $corrida, $p['orden_id'] ?? null, null, $i->id);

                return ['resultado' => ucfirst($tipo)." de {$c->nombreCompleto()}: espera ser atendido", 'efecto' => ['reclamo_id' => $r->id, 'satisfaccion' => $c->fresh()->satisfaccion]];

            case 'falla_operativa':
                return $temporal($p['condicion'], (int) $p['intensidad'], (int) $p['duracion_min']);

            case 'condicion_economica':
                return $temporal($p['condicion'], (int) $p['intensidad'], isset($p['duracion_min']) ? (int) $p['duracion_min'] : null);

            case 'promocion':
                return $temporal('promociones', max(1, min(5, (int) ceil($p['descuento_pct'] / 8))), (int) $p['duracion_min'], (float) $p['descuento_pct']);

            case 'empleado_ausente':
                return self::ausente($empleado(), $t);

            case 'empleado_reincorporar':
                return self::reincorporar($empleado(), $t);

            case 'repuestos':
                return self::repuestos($p, $t, $temporal);

            case 'demora_proveedor':
                $pendientes = SimulacionProgramado::query()->where('tipo', 'proveedor_entrega')->where('estado', 'pendiente')->where('corrida_id', $i->corrida_id)->get();
                foreach ($pendientes as $pr) {
                    $pr->fill(['fecha' => CarbonImmutable::instance($pr->fecha)->addDays((int) $p['dias'])])->save();
                }
                $r = ['resultado' => count($pendientes).' pedido(s) pendiente(s) demorados '.$p['dias'].' días', 'efecto' => ['pedidos' => $pendientes->pluck('id')->all(), 'dias' => (int) $p['dias']]];
                if (! empty($p['duracion_min'])) {
                    $x = $temporal('retraso_proveedores', min(5, (int) $p['dias']), (int) $p['duracion_min']);
                    $r['resultado'] .= '; '.$x['resultado'];
                    $r['efecto'] += $x['efecto'];
                }

                return $r;

            case 'resolver_emergencia':
                $terminados = [];
                foreach (Escenarios::vigentes($t, $i->corrida_id) as $e) {
                    if (collect($e->condiciones)->pluck('tipo')->intersect(CatalogoEscenarios::EMERGENCIAS)->isNotEmpty()) {
                        Escenarios::terminar($e);
                        $terminados[] = $e->nombre;
                    }
                }
                $ayudas = 0;
                foreach (SimulacionEmpleadoTarea::query()->where('estado', 'intervencion')->get() as $tarea) {
                    $restante = (int) ($tarea->datos['restante'] ?? $tarea->minutos_estimados);
                    $tarea->fill(['estado' => 'en_curso', 'fin_previsto' => $t->addMinutes($restante), 'intervencion_resuelta' => $t,
                        'datos' => array_merge($tarea->datos ?? [], ['resuelta_por_usuario' => true])])->save();
                    $ayudas++;
                }
                if ($terminados === [] && $ayudas === 0) {
                    throw ValidationException::withMessages(['emergencia' => 'No había ninguna emergencia en curso (caída del sistema, falla de Internet, problemas de caja o empleados esperando ayuda).']);
                }

                return ['resultado' => trim(($terminados ? 'Terminó: '.implode(', ', $terminados).'. ' : '').($ayudas ? "Se destrabaron {$ayudas} tarea(s) que esperaban ayuda." : '')),
                    'efecto' => ['escenarios' => $terminados, 'tareas' => $ayudas]];

            case 'precios':
                return self::precios($p);

            case 'stock':
                $a = ArticuloInventario::query()->find($p['articulo_id']) ?? throw ValidationException::withMessages(['articulo' => 'El artículo ya no existe.']);
                $antes = (int) $a->stock;
                if ($antes + (int) $p['cantidad'] < 0) {
                    throw ValidationException::withMessages(['cantidad' => Stock::nombre($a)." tiene {$antes} u.: no se pueden quitar ".abs((int) $p['cantidad']).'.']);
                }
                // Mismo movimiento que un ajuste de Inventario: queda en el historial de stock con su motivo.
                Stock::mover($a, (int) $p['cantidad'], 'ajuste_manual', null, EconomiaSimulada::administracion(),
                    'Intervención de la simulación: '.($p['motivo'] ?? ((int) $p['cantidad'] > 0 ? 'ingreso de stock' : 'baja de stock')));

                return ['resultado' => Stock::nombre($a).": stock {$antes} → ".(int) $a->fresh()->stock, 'efecto' => ['articulo_id' => $a->id, 'antes' => $antes, 'despues' => (int) $a->fresh()->stock]];

            case 'devolucion':
                return self::devolucion($p, $i);

            case 'prioridad':
                $pp = SimulacionPersonal::paraActualizar();
                $cfg = $pp->config ?? [];
                $antes = (int) ($cfg['prioridades'][$p['tarea']] ?? 0);
                $prioridades = $cfg['prioridades'] ?? [];
                if ((int) $p['puntos'] === 0) {
                    unset($prioridades[$p['tarea']]);
                } else {
                    $prioridades[$p['tarea']] = (int) $p['puntos'];
                }
                $pp->config = array_merge($cfg, ['prioridades' => $prioridades]);
                $pp->save();

                return ['resultado' => 'Prioridad de «'.CatalogoPersonal::TAREAS[$p['tarea']]['texto'].'»: '.($p['puntos'] > 0 ? '+' : '').$p['puntos'].' puntos',
                    'efecto' => ['antes' => $antes, 'despues' => (int) $p['puntos']]];
        }

        throw ValidationException::withMessages(['tipo' => 'Tipo de intervención desconocido.']);
    }

    /** Ausencia: si todavía no entró, falta; si está trabajando, se retira ahora (sin goce del resto). Sigue ausente hasta reincorporarlo. */
    private static function ausente(SimulacionEmpleado $e, CarbonImmutable $t): array
    {
        $pp = SimulacionPersonal::paraActualizar();
        $cfg = $pp->config ?? [];
        if (isset($cfg['ausentes'][(string) $e->id])) {
            throw ValidationException::withMessages(['empleado' => "{$e->nombreCompleto()} ya figura ausente."]);
        }
        $extra = Empleados::liberarTarea($e, 'Se ausentó (intervención)');
        $j = SimulacionJornada::query()->where('empleado_id', $e->id)->where('estado', 'abierta')->where('corrida_id', SimulacionReloj::actual()->corrida_id)
            ->where('salida_prevista', '>', $t->format('Y-m-d H:i:s.v'))->orderByDesc('fecha')->first();
        $registro = ['desde' => $t->toIso8601String(), 'jornada' => $j?->id, 'salida' => null];
        $detalle = 'Sin jornada en curso: falta desde su próxima jornada.';
        if ($j !== null) {
            if ($j->entrada === null || CarbonImmutable::instance($j->entrada) >= $t) {
                $j->fill(['asistencia' => 'ausente', 'entrada' => null, 'minutos_tarde' => 0])->save();
                $detalle = 'Falta hoy (se aplica la regla de ausencias).';
            } else {
                // Se retira ahora: se paga lo trabajado. Se guarda su salida para poder reincorporarlo hoy.
                $registro['salida'] = CarbonImmutable::instance($j->salida_prevista)->utc()->toIso8601String();
                $trabajado = Nomina::minutosNetos($e, CarbonImmutable::instance($j->entrada_prevista)->setTimezone(Nomina::zona()), $t->setTimezone(Nomina::zona()));
                $j->fill(['salida_prevista' => $t, 'minutos_programados' => max(0, min((int) $j->minutos_programados, $trabajado))])->save();
                $detalle = 'Se retiró a las '.$t->setTimezone(Nomina::zona())->format('H:i').': se paga lo trabajado.';
            }
        }
        $pp->config = array_merge($cfg, ['ausentes' => ($cfg['ausentes'] ?? []) + [(string) $e->id => $registro]]);
        $pp->save();
        RegistroEventos::sistema("{$e->etiqueta()} se ausentó", $detalle.$extra, 'personal', 'personal.ausencia', $t);

        return ['resultado' => "{$e->nombreCompleto()} ausente. {$detalle}{$extra}", 'efecto' => ['empleado_id' => $e->id, 'jornada' => $j?->id]];
    }

    private static function reincorporar(SimulacionEmpleado $e, CarbonImmutable $t): array
    {
        $pp = SimulacionPersonal::paraActualizar();
        $cfg = $pp->config ?? [];
        if (! isset($cfg['ausentes'][(string) $e->id])) {
            throw ValidationException::withMessages(['empleado' => "{$e->nombreCompleto()} no estaba ausente."]);
        }
        $ausentes = $cfg['ausentes'];
        $registro = is_array($ausentes[(string) $e->id]) ? $ausentes[(string) $e->id] : [];
        unset($ausentes[(string) $e->id]);
        $pp->config = array_merge($cfg, ['ausentes' => $ausentes]);
        $pp->save();
        $zona = Nomina::zona();
        $corridaId = SimulacionReloj::actual()->corrida_id;
        $detalle = 'Vuelve en su próxima jornada.';
        $salida = ! empty($registro['salida']) ? CarbonImmutable::parse($registro['salida'])->utc() : null;
        $retirado = ! empty($registro['jornada']) && $salida !== null && $salida > $t
            ? SimulacionJornada::query()->where('id', $registro['jornada'])->where('estado', 'abierta')->first() : null;
        $j = $retirado ?? SimulacionJornada::query()->where('empleado_id', $e->id)->where('estado', 'abierta')->where('asistencia', 'ausente')
            ->where('corrida_id', $corridaId)->where('salida_prevista', '>', $t->format('Y-m-d H:i:s.v'))->orderByDesc('fecha')->first();
        if ($retirado !== null) {
            // Se había retirado hoy: vuelve hasta su salida original; se paga desde su regreso.
            $retirado->fill(['salida_prevista' => $salida, 'minutos_programados' => (int) $retirado->minutos_programados
                + Nomina::minutosNetos($e, $t->setTimezone($zona), $salida->setTimezone($zona))])->save();
            $detalle = 'Vuelve a trabajar ahora, hasta las '.$salida->setTimezone($zona)->format('H:i').'.';
        } elseif ($j !== null) {
            $minutos = Nomina::minutosNetos($e, $t->setTimezone($zona), CarbonImmutable::instance($j->salida_prevista)->setTimezone($zona));
            $j->fill(['asistencia' => 'presente', 'entrada' => $t, 'entrada_prevista' => $t, 'minutos_programados' => $minutos])->save();
            $detalle = 'Vuelve a trabajar ahora (se paga desde su regreso).';
        }
        RegistroEventos::sistema("{$e->etiqueta()} se reincorporó", $detalle, 'personal', 'personal.reincorporacion', $t);

        return ['resultado' => "{$e->nombreCompleto()} reincorporado. {$detalle}", 'efecto' => ['empleado_id' => $e->id, 'jornada' => $j?->id]];
    }

    private static function repuestos(array $p, CarbonImmutable $t, callable $temporal): array
    {
        if (! empty($p['articulo_id'])) {
            $a = ArticuloInventario::query()->findOrFail($p['articulo_id']);
            $actor = User::query()->find(1_000_001) ?? throw ValidationException::withMessages(['actor' => 'Falta el actor de Administración de la demo.']);
            $antes = (int) $a->stock;
            if ($p['accion'] === 'agotar') {
                if ($antes <= 0) {
                    throw ValidationException::withMessages(['articulo' => Stock::nombre($a).' ya no tiene stock.']);
                }
                Stock::mover($a, -$antes, 'ajuste_manual', null, $actor, 'Intervención de la simulación: sin disponibilidad');
            } else {
                Stock::mover($a, (int) ($p['cantidad'] ?? 5), 'ajuste_manual', null, $actor, 'Intervención de la simulación: disponibilidad repuesta');
            }

            return ['resultado' => Stock::nombre($a).": stock de demostración {$antes} → ".(int) $a->fresh()->stock, 'efecto' => ['articulo_id' => $a->id, 'antes' => $antes, 'despues' => (int) $a->fresh()->stock]];
        }
        if ($p['accion'] === 'agotar') {
            return $temporal('falta_repuestos', 5, isset($p['duracion_min']) ? (int) $p['duracion_min'] : 480);
        }
        $terminados = [];
        foreach (Escenarios::vigentes($t) as $e) {
            if ($e->origen === 'intervencion' && collect($e->condiciones)->pluck('tipo')->contains('falta_repuestos')) {
                Escenarios::terminar($e);
                $terminados[] = $e->nombre;
            }
        }

        return ['resultado' => $terminados ? 'Vuelven a conseguirse los módulos ('.count($terminados).' falta(s) terminada(s))' : 'No había faltas de repuestos provocadas por intervención',
            'efecto' => ['escenarios' => $terminados]];
    }

    /** S5: cambia el precio de venta como la pantalla de Inventario (actualiza el artículo); uno o todos los activos. */
    private static function precios(array $p): array
    {
        $articulos = $p['alcance'] === 'articulo'
            ? ArticuloInventario::query()->whereKey($p['articulo_id'])->get()
            : ArticuloInventario::query()->where('activo', true)->where('precio_venta', '>', 0)->orderBy('id')->limit(2000)->get();
        if ($articulos->isEmpty()) {
            throw ValidationException::withMessages(['articulo' => 'No hay artículos para cambiarles el precio.']);
        }
        $factor = 1 + (float) $p['porcentaje'] / 100;
        $cambios = [];
        foreach ($articulos as $a) {
            $antes = Dinero::normalizar((string) $a->getRawOriginal('precio_venta'));
            $nuevo = Dinero::normalizar(number_format(max(1, round((float) $antes * $factor)), 2, '.', ''));
            $a->update(['precio_venta' => $nuevo]);
            $cambios[] = ['articulo_id' => $a->id, 'antes' => $antes, 'despues' => $nuevo];
        }
        $signo = $p['porcentaje'] > 0 ? '+' : '';

        return ['resultado' => count($cambios).' artículo(s): precio de venta '.$signo.$p['porcentaje'].' %'
            .(count($cambios) === 1 ? ' ($ '.number_format((float) $cambios[0]['antes'], 0, ',', '.').' → $ '.number_format((float) $cambios[0]['despues'], 0, ',', '.').')' : ''),
            'efecto' => ['porcentaje' => (float) $p['porcentaje'], 'articulos' => count($cambios), 'muestra' => array_slice($cambios, 0, 20)]];
    }

    /**
     * S5: devolución de una venta con el flujo real (Devoluciones::registrar: stock, saldo o
     * reintegro por caja y, al sincronizar, sus asientos). Sin venta indicada se toma la última
     * con productos para devolver. El token evita registrarla dos veces.
     */
    private static function devolucion(array $p, SimulacionIntervencion $i): array
    {
        $venta = ! empty($p['venta_id']) ? Venta::query()->find($p['venta_id'])
            : Venta::query()->where('estado', '!=', 'anulada')->whereHas('detalles', fn ($q) => $q->whereColumn('cantidad_devuelta', '<', 'cantidad'))->orderByDesc('id')->first();
        if ($venta === null) {
            throw ValidationException::withMessages(['venta' => 'No hay ventas con productos para devolver.']);
        }
        $detalle = $venta->detalles()->whereColumn('cantidad_devuelta', '<', 'cantidad')->orderBy('id')->first()
            ?? throw ValidationException::withMessages(['venta' => "La venta {$venta->numero} ya no tiene productos para devolver."]);
        // Se reintegra por el medio con que se cobró (los medios internos, como saldo o cambio, van en efectivo).
        $medio = DB::table('venta_pagos')->where('venta_id', $venta->id)->orderBy('id')->value('medio');
        $medio = in_array($medio, ['efectivo', 'transferencia', 'tarjeta'], true) ? $medio : 'efectivo';
        $d = Devoluciones::registrar($venta, [
            'token' => 'sim-intervencion-'.$i->id, 'motivo' => 'Simulación: '.$p['motivo'], 'modalidad' => $venta->cliente_id ? 'saldo' : 'reintegro', 'medio' => $medio,
            'items' => [['detalle_id' => $detalle->id, 'cantidad' => 1, 'destino' => $p['destino'] ?? 'stock']],
        ], EconomiaSimulada::administracion());

        return ['resultado' => "Devolución de 1 u. de «{$detalle->descripcion}» de la venta {$venta->numero}: $ ".number_format((float) $d->getRawOriginal('importe'), 0, ',', '.')
            .($venta->cliente_id ? ' (saldo a favor del cliente)' : ' (reintegro por caja)'), 'efecto' => ['venta_id' => $venta->id, 'devolucion_id' => $d->id, 'importe' => (string) $d->getRawOriginal('importe')]];
    }

    /** Si el local está cerrado, los clientes llegan en la próxima apertura. */
    private static function abiertoDesde(?SimulacionCorrida $corrida, CarbonImmutable $t): CarbonImmutable
    {
        $cal = RelojVirtual::calendario($corrida);
        if (($corrida?->fuera_de_horario) || $cal->abierto($t)) {
            return $t;
        }

        return ($cal->proximaApertura($t) ?? $t)->addMinutes(5)->utc();
    }

    // ---------------------------------------------------------------- Corridas y puntos de control

    /** Pendientes de la corrida (se guardan en el punto de control). */
    public static function paraPunto(int $corridaId): array
    {
        if (! self::migrado()) {
            return [];
        }

        return SimulacionIntervencion::query()->where('corrida_id', $corridaId)->where('estado', 'programada')->orderBy('ejecutar_en')->orderBy('id')->get()
            ->map(fn (SimulacionIntervencion $i) => ['id' => $i->id, 'tipo' => $i->tipo, 'parametros' => $i->parametros, 'motivo' => $i->motivo,
                'ejecutar_en' => CarbonImmutable::instance($i->ejecutar_en)->utc()->toIso8601String(), 'repeticion' => $i->repeticion, 'numero' => $i->numero,
                'origen_id' => $i->origen_id ?? $i->id, 'usuario_id' => $i->usuario_id, 'usuario_nombre' => $i->usuario_nombre])->all();
    }

    /** Al terminar una corrida, sus programadas quedan canceladas (no se ejecutan en otra). */
    public static function alCerrarCorrida(SimulacionCorrida $c, string $motivo = 'La corrida terminó antes de ejecutarla'): void
    {
        if (! self::migrado()) {
            return;
        }
        SimulacionIntervencion::query()->where('corrida_id', $c->id)->where('estado', 'programada')
            ->update(['estado' => 'cancelada', 'resultado' => $motivo, 'updated_at' => RelojNegocio::realTexto()]);
    }

    /**
     * Al recuperar un punto: las intervenciones pendientes en ese instante vuelven a
     * programarse en la corrida que continúa, y los escenarios temporales vigentes en ese
     * instante se copian para ella. El historial de la corrida original no se toca.
     */
    public static function alRecuperar(SimulacionPuntoControl $p, SimulacionCorrida $nueva, SimulacionCorrida $origen): int
    {
        if (! self::migrado()) {
            return 0;
        }
        self::alCerrarCorrida($origen, "La corrida continuó en {$nueva->codigo} desde un punto de control");
        $n = 0;
        foreach ($p->pendientes ?? [] as $x) {
            $n += SimulacionIntervencion::query()->insertOrIgnore([
                'corrida_id' => $nueva->id, 'tipo' => $x['tipo'], 'parametros' => json_encode($x['parametros'] ?? [], JSON_UNESCAPED_UNICODE), 'motivo' => $x['motivo'] ?? null,
                'estado' => 'programada', 'ejecutar_en' => CarbonImmutable::parse($x['ejecutar_en'])->utc()->format('Y-m-d H:i:s.v'),
                'repeticion' => isset($x['repeticion']) ? json_encode($x['repeticion']) : null, 'numero' => (int) ($x['numero'] ?? 1), 'origen_id' => $x['origen_id'] ?? $x['id'],
                'usuario_id' => $x['usuario_id'] ?? null, 'usuario_nombre' => $x['usuario_nombre'] ?? null, 'clave' => "punto:{$p->id}:{$nueva->id}:{$x['id']}",
                'created_at' => RelojNegocio::realTexto(), 'updated_at' => RelojNegocio::realTexto(),
            ]);
        }
        $instante = CarbonImmutable::instance($p->instante_virtual)->utc();
        foreach (SimulacionEscenario::query()->where('corrida_id', $origen->id)->where('activo', true)->get() as $e) {
            $vigente = ($e->inicio === null || CarbonImmutable::instance($e->inicio) <= $instante) && ($e->fin === null || CarbonImmutable::instance($e->fin) > $instante);
            $yaCopiado = SimulacionEscenario::query()->where('corrida_id', $nueva->id)->where('intervencion_id', $e->intervencion_id)->where('nombre', $e->nombre)->exists();
            if ($vigente && ! $yaCopiado) {
                $copia = $e->replicate(['created_at', 'updated_at']);
                $copia->fill(['corrida_id' => $nueva->id, 'anunciado_fin' => null])->save();
            }
        }
        Escenarios::olvidar();

        return $n;
    }

    // ---------------------------------------------------------------- Para el panel

    public static function describir(SimulacionIntervencion $i): string
    {
        $p = $i->parametros ?? [];
        $partes = [];
        if (isset($p['cliente_id'])) {
            $c = SimulacionClienteVirtual::query()->find($p['cliente_id']);
            $partes[] = $c ? $c->nombreCompleto().' ('.$c->codigo.')' : 'cliente #'.$p['cliente_id'];
        }
        if (isset($p['empleado_id'])) {
            $partes[] = SimulacionEmpleado::query()->find($p['empleado_id'])?->nombreCompleto() ?? 'empleado #'.$p['empleado_id'];
        }
        if (isset($p['condicion'])) {
            $partes[] = (CatalogoEscenarios::CONDICIONES[$p['condicion']]['texto'] ?? $p['condicion']).(isset($p['intensidad']) ? " {$p['intensidad']}/5" : '');
        }
        foreach (['presupuesto' => '$ %s', 'paciencia_min' => '%s min', 'clientes' => '%s clientes', 'dias' => '%s días', 'descuento_pct' => '%s %%', 'duracion_min' => 'por %s min',
            'puntos' => '%s puntos', 'motivo' => '%s', 'tarea' => '%s', 'accion' => '%s', 'articulo_id' => 'artículo #%s', 'venta_id' => 'venta #%s',
            'porcentaje' => 'precio %s %%', 'cantidad' => '%s u.'] as $k => $fmt) {
            if (isset($p[$k]) && $p[$k] !== '') {
                $partes[] = sprintf($fmt, is_numeric($p[$k]) && $k === 'presupuesto' ? number_format((float) $p[$k], 0, ',', '.') : $p[$k]);
            }
        }

        return mb_substr(implode(' · ', $partes) ?: self::TIPOS[$i->tipo]['texto'], 0, 155);
    }

    public static function paraMostrar(SimulacionIntervencion $i): array
    {
        $zona = Escenarios::zona();

        return [
            'id' => $i->id, 'tipo' => $i->tipo, 'texto' => self::TIPOS[$i->tipo]['texto'] ?? $i->tipo, 'parametros' => $i->parametros, 'descripcion' => self::describir($i),
            'motivo' => $i->motivo, 'estado' => $i->estado, 'estado_texto' => self::ESTADOS[$i->estado] ?? $i->estado, 'usuario' => $i->usuario_nombre,
            'ejecutar_en' => $i->ejecutar_en?->setTimezone($zona)->format('d/m/Y H:i'), 'ejecutada_en' => $i->ejecutada_en?->setTimezone($zona)->format('d/m/Y H:i'),
            'repeticion' => $i->repeticion, 'numero' => $i->numero, 'resultado' => $i->resultado, 'efecto' => $i->efecto, 'corrida_id' => $i->corrida_id,
        ];
    }

    public static function paraFormulario(): array
    {
        return [
            'tipos' => collect(self::TIPOS)->map(fn ($t, $k) => ['valor' => $k, 'texto' => $t['texto'], 'grupo' => $t['grupo']])->values()->all(),
            'fallas' => collect(self::FALLAS)->map(fn ($k) => ['valor' => $k, 'texto' => CatalogoEscenarios::CONDICIONES[$k]['texto']])->all(),
            'economicas' => collect(self::ECONOMICAS)->map(fn ($k) => ['valor' => $k, 'texto' => CatalogoEscenarios::CONDICIONES[$k]['texto']])->all(),
            'tareas' => collect(CatalogoPersonal::TAREAS)->map(fn ($t, $k) => ['valor' => $k, 'texto' => $t['texto']])->values()->all(),
        ];
    }
}
