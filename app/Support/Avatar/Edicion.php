<?php

namespace App\Support\Avatar;

use App\Models\Asiento;
use App\Models\AvatarIntervencion;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\Dispositivo;
use App\Models\OrdenAutorizacion;
use App\Models\OrdenCotizacion;
use App\Models\OrdenCotizacionDetalle;
use App\Models\OrdenEntrega;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\Reingresos;
use App\Support\Ordenes\RelojOrden;
use App\Support\Ordenes\TallerOrden;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\TiposEquipo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Edición de órdenes y ventas en MODO AVATAR. Los campos salen de las columnas de la base: una
 * columna nueva queda editable sola. Lo que mueve dinero, stock o estados no se edita acá: pasa
 * por sus servicios (Importes, FlujoOrden, TallerOrden).
 */
final class Edicion
{
    /** Columnas de la orden o la venta que no se editan como un dato suelto. */
    private const BLOQUEADAS = ['id', 'numero', 'numero_anterior', 'estado', 'created_at', 'updated_at', 'avatar_eliminada_at', 'avatar_eliminada_por',
        'posicion', 'equipo_verificado_huella', 'equipo_verificado_modo', 'equipo_verificado_at', 'equipo_verificado_por', 'solicitud_catalogo',
        'subtotal', 'descuento', 'total', 'anulada_at', 'anulada_por', 'danos'];

    /** Referencias a otras tablas que se pueden cambiar (las demás no se ofrecen). */
    private const REFERENCIAS = ['cliente_id' => 'cliente', 'dispositivo_id' => 'dispositivo', 'recibido_por' => 'usuario', 'tecnico_id' => 'usuario',
        'responsable_id' => 'usuario', 'reparacion_tecnico_id' => 'usuario', 'user_id' => 'usuario', 'entregado_por' => 'usuario'];

    /** Fechas guardadas en UTC (las demás están en la hora del negocio). */
    private const UTC = ['toma_at', 'reparacion_inicio', 'reparacion_fin', 'entrega.fecha'];

    /** Partes editables de la orden o la venta: solo los campos indicados. */
    private const HIJAS = [
        'orden' => [
            'diagnostico' => ['Diagnóstico', ['diagnostico', 'falla_encontrada', 'causa_probable', 'mediciones', 'procedimiento', 'repuestos_necesarios', 'observaciones']],
            'cotizacion' => ['Presupuesto', ['fecha', 'vencimiento', 'observaciones']],
            'cotizacion_detalle' => ['Línea del presupuesto', ['descripcion']],
            'autorizacion' => ['Respuesta del cliente', ['fecha', 'medio', 'observaciones']],
            'repuesto' => ['Repuesto', ['descripcion']],
            'accesorio' => ['Accesorio', ['nombre', 'cantidad', 'observacion']],
            'entrega' => ['Entrega', ['fecha', 'retirado_por', 'retirado_documento', 'estado_final', 'trabajos_realizados', 'garantia_dias', 'garantia_alcance', 'observaciones', 'conformidad']],
        ],
        'venta' => [
            'venta_detalle' => ['Línea de la venta', ['descripcion']],
        ],
    ];

    private const ETIQUETAS = ['cliente_id' => 'Cliente', 'dispositivo_id' => 'Modelo del catálogo', 'imei1' => 'IMEI 1', 'imei2' => 'IMEI 2', 'serie' => 'Número de serie',
        'user_id' => 'Vendedor', 'falla_declarada' => 'Falla declarada', 'falla_desde' => 'Desde cuándo falla', 'como_se_dano' => 'Cómo se dañó',
        'danos_observaciones' => 'Observaciones de los daños', 'autorizacion_previa_importe' => 'Autorización previa: importe',
        'autorizacion_previa_detalle' => 'Autorización previa: detalle', 'tecnico_id' => 'Técnico', 'responsable_id' => 'Responsable',
        'reparacion_tecnico_id' => 'Técnico que reparó', 'codigo_tecnico' => 'Código técnico', 'porta_sim' => 'Porta SIM', 'categoria_cliente' => 'Tipo de cliente',
        'toma_at' => 'Primera toma', 'variante' => 'Variante (4G/5G)', 'equipo_no_catalogado' => 'Equipo fuera del catálogo', 'reparacion_fin' => 'Fin de la reparación',
        'reparacion_inicio' => 'Inicio de la reparación', 'reparacion_minutos' => 'Minutos de reparación', 'reparacion_trabajo' => 'Trabajo realizado',
        'estado_encendido' => '¿Enciende?', 'desbloqueo' => 'Forma de desbloqueo', 'medio_comunicacion' => 'Medio de comunicación', 'cliente_snapshot.nombre' => 'Nombre del cliente en esta orden',
        'cliente_snapshot.identificacion' => 'Identificación del cliente en esta orden', 'equipo_snapshot.marca' => 'Marca impresa', 'equipo_snapshot.modelo' => 'Modelo impreso',
        'equipo_snapshot.variante' => 'Variante impresa', 'equipo_snapshot.codigo' => 'Código impreso', 'equipo_snapshot.no_catalogado' => 'Equipo impreso (fuera del catálogo)',
        'fecha_ingreso' => 'Fecha de ingreso', 'fecha_estimada' => 'Entrega estimada', 'fecha_pactada' => 'Fecha pactada', 'recibido_por' => 'Recibió', 'entregado_por' => 'Entregó',
        'precio_modalidad' => 'Precio informado: modalidad', 'precio_desde' => 'Precio informado: desde (o fijo)', 'precio_hasta' => 'Precio informado: hasta', 'garantia_dias' => 'Garantía (días)',
        'identificacion_adicional' => 'Identificación adicional', 'antecedentes' => 'Antecedentes', 'chip_memoria' => 'Chip y memoria'];

    // ------------------------------------------------------------------ lectura

    /**
     * Todo lo editable de la orden o la venta.
     *
     * @return list<array{entidad: string, id: int, titulo: string, campos: list<array<string, mixed>>}>
     */
    public static function campos(OrdenReparacion|Venta $base): array
    {
        $modulo = ModoAvatar::modulo($base);
        $grupos = [['entidad' => $modulo, 'id' => $base->id, 'titulo' => $modulo === 'orden' ? 'Datos de la orden' : 'Datos de la venta', 'campos' => self::paraPantalla($base, $modulo)]];
        foreach (self::HIJAS[$modulo] as $entidad => [$titulo]) {
            foreach (self::hijas($base, $entidad)->get() as $n => $fila) {
                $grupos[] = ['entidad' => $entidad, 'id' => $fila->getKey(), 'titulo' => $titulo.($n > 0 ? ' '.($n + 1) : ''), 'campos' => self::paraPantalla($fila, $entidad)];
            }
        }

        return $grupos;
    }

    /** @return list<array<string, mixed>> */
    private static function paraPantalla(Model $fila, string $entidad): array
    {
        return array_values(array_map(function (array $spec) use ($fila) {
            $valor = self::leer($fila, $spec);

            return ['campo' => $spec['campo'], 'etiqueta' => $spec['etiqueta'], 'tipo' => $spec['tipo'], 'obligatorio' => ! $spec['nulo'], 'valor' => $valor,
                'texto' => self::texto($spec, $valor), 'opciones' => $spec['opciones'] ?? null];
        }, self::especificaciones($fila, $entidad)));
    }

    /**
     * Campos editables de una fila, deducidos de su tabla.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function especificaciones(Model $fila, string $entidad): array
    {
        $base = isset(ModoAvatar::MODULOS[$entidad]);
        $solo = $base ? null : (self::HIJAS['orden'][$entidad][1] ?? self::HIJAS['venta'][$entidad][1]);
        $casts = $fila->getCasts();
        $res = [];
        foreach (self::columnas($fila->getConnection()->getName(), $fila->getTable()) as $col) {
            $campo = $col['name'];
            if ($solo !== null ? ! in_array($campo, $solo, true) : in_array($campo, self::BLOQUEADAS, true)) {
                continue;
            }
            if (($casts[$campo] ?? null) === 'array') {
                foreach (array_filter((array) $fila->{$campo}, fn ($v, $k) => is_string($k) && ! is_array($v), ARRAY_FILTER_USE_BOTH) as $clave => $_) {
                    $res["{$campo}.{$clave}"] = ['campo' => "{$campo}.{$clave}", 'etiqueta' => self::etiqueta("{$campo}.{$clave}"), 'tipo' => 'texto', 'nulo' => true, 'max' => 150];
                }

                continue;
            }
            $referencia = self::REFERENCIAS[$campo] ?? null;
            if ($solo === null && $referencia === null && (str_ends_with($campo, '_id') || str_ends_with($campo, '_por'))) {
                continue;
            }
            $spec = ['campo' => $campo, 'etiqueta' => self::etiqueta($campo), 'tipo' => $referencia ?? self::tipo($col['type']), 'nulo' => (bool) $col['nullable'], 'max' => null,
                'utc' => in_array($campo, self::UTC, true) || in_array("{$entidad}.{$campo}", self::UTC, true)];
            if (preg_match('/char.*\((\d+)\)/', $col['type'], $m)) {
                $spec['max'] = (int) $m[1];
            } elseif (preg_match('/^numeric\((\d+),(\d+)\)/', $col['type'], $m)) {
                $spec['max'] = (int) $m[1] - (int) $m[2]; // dígitos enteros
            } elseif ($col['type'] === 'smallint') {
                $spec['max'] = 32767;
            }
            if ($spec['tipo'] === 'usuario') {
                $spec['opciones'] = self::usuarios();
            } elseif ($base && ($opciones = self::opciones($campo)) !== null) {
                $spec['tipo'] = 'opcion';
                $spec['opciones'] = $opciones;
            }
            $res[$campo] = $spec;
        }

        return $res;
    }

    private static function tipo(string $columna): string
    {
        return match (true) {
            str_contains($columna, 'bool'), $columna === 'tinyint(1)' => 'booleano',
            str_contains($columna, 'numeric'), str_contains($columna, 'decimal') => 'importe',
            str_contains($columna, 'int') => 'numero',
            str_contains($columna, 'timestamp'), str_contains($columna, 'datetime') => 'fecha',
            $columna === 'date' => 'dia',
            $columna === 'text' => 'largo',
            default => 'texto',
        };
    }

    /** @return array<string, string>|null */
    private static function opciones(string $campo): ?array
    {
        return match ($campo) {
            'prioridad' => OrdenReparacion::PRIORIDADES,
            'medio_comunicacion' => OrdenReparacion::MEDIOS_COMUNICACION,
            'estado_encendido' => OrdenReparacion::ENCENDIDO,
            'desbloqueo' => OrdenReparacion::DESBLOQUEO,
            'precio_modalidad' => OrdenReparacion::PRECIO_MODALIDADES,
            'categoria_cliente' => array_combine(array_keys(Cliente::CATEGORIAS), array_map(fn ($k) => ucfirst($k), array_keys(Cliente::CATEGORIAS))),
            'tipo_dispositivo' => ($c = TiposEquipo::claves()) ? array_combine($c, array_map(ucfirst(...), $c)) : null,
            default => null,
        };
    }

    /** @return array<int, string> */
    private static function usuarios(): array
    {
        return once(fn () => User::query()->orderBy('name')->pluck('name', 'id')->all());
    }

    /** @return list<array<string, mixed>> */
    private static function columnas(string $conexion, string $tabla): array
    {
        return once(fn () => DB::connection($conexion)->getSchemaBuilder()->getColumns($tabla));
    }

    private static function etiqueta(string $campo): string
    {
        return self::ETIQUETAS[$campo] ?? ucfirst(str_replace(['_', '.'], ' ', $campo));
    }

    public static function etiquetaDe(string $entidad, ?string $campo): ?string
    {
        $titulo = self::HIJAS['orden'][$entidad][0] ?? self::HIJAS['venta'][$entidad][0] ?? null;

        return $campo === null ? null : ($titulo ? "{$titulo}: " : '').self::etiqueta($campo);
    }

    private static function hijas(OrdenReparacion|Venta $base, string $entidad)
    {
        return match ($entidad) {
            'diagnostico' => $base->diagnosticos(),
            'cotizacion' => $base->cotizaciones(),
            'cotizacion_detalle' => $base->hasManyThrough(OrdenCotizacionDetalle::class, OrdenCotizacion::class, 'orden_id', 'cotizacion_id'),
            'autorizacion' => OrdenAutorizacion::query()->whereIn('cotizacion_id', $base->cotizaciones()->pluck('id')),
            'repuesto' => $base->repuestos(),
            'accesorio' => $base->accesorios(),
            'entrega' => $base->entrega(),
            'venta_detalle' => $base->detalles(),
            default => throw ValidationException::withMessages(['cambios' => 'Ese dato no se puede modificar.']),
        };
    }

    /** Fila a modificar, controlando que sea de esta orden o venta. */
    private static function fila(OrdenReparacion|Venta $base, string $entidad, int $id): Model
    {
        if ($entidad === ModoAvatar::modulo($base)) {
            return $base;
        }
        if (! isset(self::HIJAS[ModoAvatar::modulo($base)][$entidad])) {
            throw ValidationException::withMessages(['cambios' => 'Ese dato no se puede modificar.']);
        }

        return self::hijas($base, $entidad)->get()->firstWhere('id', $id)
            ?? throw ValidationException::withMessages(['cambios' => 'El dato que querés modificar ya no existe.']);
    }

    /** Valor actual, en el formato que usa la pantalla. */
    private static function leer(Model $fila, array $spec): mixed
    {
        if (str_contains($spec['campo'], '.')) {
            return data_get($fila, $spec['campo']);
        }
        $crudo = $fila->getRawOriginal($spec['campo']) ?? $fila->getAttributes()[$spec['campo']] ?? null;
        if ($crudo === null) {
            return null;
        }

        return match ($spec['tipo']) {
            'booleano' => (bool) $crudo,
            'importe' => Dinero::normalizar($crudo),
            'numero', 'cliente', 'dispositivo', 'usuario' => (int) $crudo,
            'fecha' => ($spec['utc'] ? Carbon::parse($crudo, 'UTC')->setTimezone(CuentaCorriente::ZONA) : Carbon::parse($crudo))->format('Y-m-d\TH:i'),
            'dia' => substr((string) $crudo, 0, 10),
            default => (string) $crudo,
        };
    }

    /** Cómo se lee el valor en el historial y en la pantalla. */
    private static function texto(array $spec, mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return match ($spec['tipo']) {
            'booleano' => $valor ? 'Sí' : 'No',
            'importe' => Dinero::formatear((string) $valor),
            'fecha' => Carbon::parse($valor)->format('d/m/Y H:i'),
            'dia' => Carbon::parse($valor)->format('d/m/Y'),
            'cliente' => Cliente::withTrashed()->find($valor)?->nombreCompleto() ?? "#{$valor}",
            'dispositivo' => ($d = Dispositivo::with('marca')->find($valor)) ? Dispositivo::nombreVisible($d->marca->nombre, $d->modelo) : "#{$valor}",
            'usuario', 'opcion' => (string) ($spec['opciones'][$valor] ?? $valor),
            default => (string) $valor,
        };
    }

    // ------------------------------------------------------------------ escritura

    /**
     * Guarda los cambios y deja una intervención por campo.
     *
     * @param  list<array{entidad: string, id: int, campo: string, valor: mixed, previo?: mixed, foto?: ?array}>  $cambios
     */
    public static function aplicar(OrdenReparacion|Venta $base, array $cambios, Intervencion $i): int
    {
        return DB::transaction(function () use ($base, $cambios, $i) {
            $base = ModoAvatar::bloquear($base);
            $hechos = 0;
            foreach ($cambios as $c) {
                $fila = self::fila($base, $c['entidad'], (int) $c['id']);
                $spec = self::especificaciones($fila, $c['entidad'])[$c['campo']]
                    ?? throw ValidationException::withMessages(['cambios' => 'El campo «'.self::etiqueta($c['campo']).'» no se puede modificar.']);
                $clave = "{$c['entidad']}.{$c['id']}.".str_replace('.', '-', $c['campo']);
                $antes = self::leer($fila, $spec);
                if (array_key_exists('previo', $c) && (string) $c['previo'] !== (string) $antes) {
                    throw ValidationException::withMessages([$clave => 'Este dato cambió mientras editabas: ahora es «'.(self::texto($spec, $antes) ?? 'vacío').'». Recargá la pantalla.']);
                }
                $valor = self::interpretar($spec, $c['valor'], $clave);
                if ($valor === $antes || ($valor === null && $antes === '') || ($valor === '' && $antes === null)) {
                    continue;
                }
                $anterior = ['valor' => $antes, 'texto' => self::texto($spec, $antes)];
                $nuevo = ['valor' => $valor, 'texto' => self::texto($spec, $valor)];
                if ($base instanceof OrdenReparacion && $fila === $base && in_array($c['campo'], ['cliente_id', 'dispositivo_id'], true)) {
                    $copia = $c['campo'] === 'cliente_id' ? 'cliente_snapshot' : 'equipo_snapshot';
                    $anterior['foto'] = $base->{$copia};
                    $base->{$copia} = $c['foto'] ?? ($c['campo'] === 'cliente_id' ? RegistroOrden::fotoCliente(Cliente::findOrFail($valor)) : self::fotoEquipo($base, $valor));
                    $nuevo['foto'] = $base->{$copia};
                }
                self::escribir($fila, $spec, $valor);
                $fila->save();
                ModoAvatar::registrar($base, 'editar', $c['campo'], $anterior, $nuevo, $i, $fila, $c['entidad']);
                self::consecuencias($base, $fila, $c['campo'], $antes, $valor, $i);
                $hechos++;
            }
            if ($hechos === 0) {
                throw ValidationException::withMessages(['cambios' => 'No hay cambios para guardar.']);
            }

            return $hechos;
        });
    }

    private static function interpretar(array $spec, mixed $valor, string $clave): mixed
    {
        $error = fn (string $m) => throw ValidationException::withMessages([$clave => "{$spec['etiqueta']}: {$m}"]);
        if ($spec['tipo'] === 'booleano') {
            return $valor === null || $valor === '' ? ($spec['nulo'] ? null : $error('elegí sí o no.')) : filter_var($valor, FILTER_VALIDATE_BOOLEAN);
        }
        if (is_array($valor)) {
            $error('valor no válido.');
        }
        $texto = trim((string) $valor);
        if ($texto === '') {
            return match (true) {
                $spec['nulo'] => null,
                $spec['tipo'] === 'largo' => '', // textos que la base guarda vacíos
                default => $error('no puede quedar vacío.'),
            };
        }

        switch ($spec['tipo']) {
            case 'importe':
                $importe = Dinero::desdeEntrada($texto) ?? $error('escribí un importe válido.');

                return strlen(explode('.', ltrim($importe, '0'))[0]) <= ($spec['max'] ?? 12) ? $importe : $error('el importe es demasiado grande.');
            case 'numero':
                return preg_match('/^\d{1,9}$/', $texto) && (int) $texto <= ($spec['max'] ?? PHP_INT_MAX) ? (int) $texto : $error('escribí un número válido.');
            case 'fecha':
            case 'dia':
                try {
                    $formato = $spec['tipo'] === 'dia' ? 'Y-m-d' : 'Y-m-d\TH:i';
                    $f = Carbon::createFromFormat($formato, $spec['tipo'] === 'dia' ? $texto : substr($texto, 0, 16));
                } catch (Throwable) {
                    $f = null;
                }

                return $f && $f->year >= 2000 && $f->year <= 2100 ? $f->format($formato) : $error('escribí una fecha válida.');
            case 'cliente':
                return Cliente::query()->whereKey((int) $texto)->exists() ? (int) $texto : $error('elegí un cliente activo.');
            case 'dispositivo':
                return Dispositivo::query()->whereKey((int) $texto)->exists() ? (int) $texto : $error('elegí un modelo del catálogo.');
            case 'usuario':
                return isset($spec['opciones'][(int) $texto]) ? (int) $texto : $error('elegí un usuario.');
            case 'opcion':
                return isset($spec['opciones'][$texto]) ? $texto : $error('elegí una opción de la lista.');
            default:
                $max = $spec['max'] ?? 5000;

                return mb_strlen($texto) <= $max ? $texto : $error("admite hasta {$max} caracteres.");
        }
    }

    private static function escribir(Model $fila, array $spec, mixed $valor): void
    {
        [$campo, $clave] = array_pad(explode('.', $spec['campo'], 2), 2, null);
        if ($clave !== null) {
            $fila->{$campo} = array_merge((array) $fila->{$campo}, [$clave => $valor]);

            return;
        }
        if ($spec['tipo'] === 'fecha' && $valor !== null) {
            $fecha = $spec['utc'] ? Carbon::parse($valor, CuentaCorriente::ZONA)->utc() : Carbon::parse($valor);
            $valor = $fecha->format('Y-m-d H:i:s');
        }
        $fila->forceFill([$campo => $valor]);
    }

    /** Lo que arrastra el cambio: saldo del cliente y responsable técnico. */
    private static function consecuencias(OrdenReparacion|Venta $base, Model $fila, string $campo, mixed $antes, mixed $valor, Intervencion $i): void
    {
        if ($campo === 'fecha' && ($fila instanceof Venta || $fila instanceof OrdenEntrega)) {
            [$clave, $importe] = $fila instanceof Venta ? ["venta:{$fila->id}", $fila->getRawOriginal('total')] : ["entrega:{$fila->id}", $fila->getRawOriginal('importe_final')];
            if (Contabilidad::periodoCerrado(substr((string) $valor, 0, 7)) && Dinero::esPositivo(Dinero::normalizar($importe)) && Asiento::query()->where('origen_clave', $clave)->doesntExist()) {
                throw ValidationException::withMessages(['cambios' => 'Esa fecha es de un período contable cerrado y el importe todavía no se asentó. Guardá primero los otros cambios y probá de nuevo.']);
            }
        }
        if ($fila !== $base) {
            return;
        }
        if ($campo === 'cliente_id') {
            $base->unsetRelation('cliente');
            $saldos = Importes::saldosAjenos($base, $base->cliente_id);
            if ($valor === null && ClienteMovimiento::query()->where('origen_type', $base->getMorphClass())->where('origen_id', $base->id)->exists()) {
                throw ValidationException::withMessages(['saldo' => 'La venta tiene movimientos en la cuenta corriente: elegí otro cliente, no la dejes sin cliente.']);
            }
            if ($saldos !== [] && ! $i->confirmaSaldo) {
                $detalle = collect($saldos)->map(fn ($s) => Dinero::formatear(Dinero::comparar($s['saldo'], '0') < 0 ? Dinero::negar($s['saldo']) : $s['saldo'])
                    .(Dinero::comparar($s['saldo'], '0') < 0 ? ' de deuda' : ' a favor'))->implode(' y ');
                throw ValidationException::withMessages(['saldo' => "Esta operación dejó {$detalle} en la cuenta del cliente anterior. Si confirmás, ese saldo pasa a la cuenta del cliente nuevo."]);
            }
            Importes::trasladarSaldo($base, $i->usuario);
        }
        if ($campo === 'tecnico_id' && $base instanceof OrdenReparacion) {
            Tecnicos::historial($base, $valor === null ? 'quitar' : 'asignar', $valor, $antes, $i->usuario, "MODO AVATAR: {$i->motivo}");
            RelojOrden::alReasignar($base, in_array($base->estado, Tecnicos::ESTADOS_TOMABLES, true) ? $valor : null);
        }
    }

    /** @return array<string, mixed> */
    private static function fotoEquipo(OrdenReparacion $orden, ?int $dispositivoId): array
    {
        $d = $dispositivoId ? Dispositivo::with(['marca', 'codigos'])->findOrFail($dispositivoId) : null;

        return $d
            ? ['marca' => $d->marca->nombre, 'modelo' => $d->modelo, 'variante' => $orden->variante, 'codigo' => $orden->codigo_tecnico,
                'codigos' => $d->codigos->pluck('codigo')->take(6)->values()->all()]
            : ['marca' => null, 'modelo' => null, 'no_catalogado' => $orden->equipo_no_catalogado];
    }

    // ------------------------------------------------------------------ estados

    /** Pasa la orden a cualquier estado, también desde «Entregado». La entrega ya registrada se conserva. */
    public static function estado(OrdenReparacion $orden, string $nuevo, Intervencion $i, ?string $retiradoPor = null): void
    {
        DB::transaction(function () use ($orden, $nuevo, $i, $retiradoPor) {
            $orden = ModoAvatar::bloquear($orden);
            $anterior = $orden->estado;
            $nota = "MODO AVATAR: {$i->motivo}";
            if ($nuevo === $anterior || ! isset(OrdenReparacion::ESTADOS[$nuevo])) {
                throw ValidationException::withMessages(['estado' => 'Elegí un estado distinto del actual.']);
            }
            $sinReingreso = Reingresos::abierto($orden) === null;
            $pasaPorLista = $nuevo === 'listo_para_retirar' || ($nuevo === 'entregado' && ! in_array($anterior, OrdenReparacion::ENTREGABLES, true) && ! ($sinReingreso && $orden->entrega()->exists()));
            if ($pasaPorLista && ! $i->confirmaCargo && ($cargo = FlujoOrden::cargoPorAceptar($orden)) !== null) {
                throw ValidationException::withMessages(['cargo' => 'La orden tiene un precio fijo de '.Dinero::formatear($cargo).' que todavía no se cargó: al seguir, se carga en la cuenta corriente del cliente.']);
            }
            if ($nuevo !== 'entregado') {
                FlujoOrden::cambiar($orden, $nuevo, $nota, $i->usuario, excepcion: true, avatar: true);
            } elseif ($sinReingreso && $orden->entrega()->exists()) {
                // Ya se había entregado: vuelve a su estado sin repetir la entrega.
                FlujoOrden::marcarEntregada($orden, $i->usuario, $nota);
                Importes::reconocerEntrega($orden, $i->usuario);
            } else {
                $entregada = $orden->entrega()->exists();
                if (! $entregada && blank($retiradoPor)) {
                    throw ValidationException::withMessages(['retirado_por' => 'Indicá quién retiró el equipo.']);
                }
                if (! in_array($anterior, OrdenReparacion::ENTREGABLES, true)) {
                    FlujoOrden::cambiar($orden, 'listo_para_retirar', $nota, $i->usuario, excepcion: true, avatar: true);
                }
                TallerOrden::entregar($orden->fresh(), ['retirado_por' => $retiradoPor ?: $orden->entrega()->value('retirado_por')], $i->usuario);
            }
            $texto = fn ($e) => ['valor' => $e, 'texto' => OrdenReparacion::ESTADOS[$e] ?? $e];
            ModoAvatar::registrar($orden, 'estado', 'estado', $texto($anterior), $texto($nuevo), $i);
        });
    }

    // ------------------------------------------------------------------ deshacer

    /** ¿Se puede deshacer? y, si el dato cambió después, qué tiene ahora. */
    public static function situacion(AvatarIntervencion $x, OrdenReparacion|Venta $base): array
    {
        if (! in_array($x->operacion, ['editar', 'estado', 'importe'], true) || $base->avatar_eliminada_at !== null) {
            return ['recuperable' => false, 'cambio' => false];
        }
        if ($x->operacion === 'estado') {
            return ['recuperable' => true, 'cambio' => $base->estado !== $x->nuevo['valor']];
        }
        if ($x->operacion === 'importe') {
            $doc = self::documento($x, $base);

            $foto = $doc ? Importes::foto($doc) : null;
            // Si el presupuesto se volvió a armar, sus líneas ya no son las mismas.
            if ($foto === null || array_keys($foto['lineas']) != array_keys($x->anterior['lineas'])) {
                return ['recuperable' => false, 'cambio' => false];
            }

            return ['recuperable' => true, 'cambio' => $foto != $x->nuevo];
        }
        try {
            $fila = self::fila($base, $x->entidad, $x->registro_id);
        } catch (ValidationException) {
            return ['recuperable' => false, 'cambio' => false];
        }
        $spec = self::especificaciones($fila, $x->entidad)[$x->campo] ?? null;

        return ['recuperable' => $spec !== null, 'cambio' => $spec !== null && self::leer($fila, $spec) != $x->nuevo['valor']];
    }

    public static function deshacer(AvatarIntervencion $x, Intervencion $i, bool $forzar): void
    {
        DB::transaction(function () use ($x, $i, $forzar) {
            $base = ModoAvatar::bloquear(ModoAvatar::base($x->modulo, $x->modulo_id));
            $s = $base->numero === $x->referencia ? self::situacion($x, $base) : ['recuperable' => false];
            if (! $s['recuperable']) {
                throw ValidationException::withMessages(['intervencion' => 'Esta intervención no se puede deshacer.']);
            }
            if ($s['cambio'] && ! $forzar) {
                throw ValidationException::withMessages(['forzar' => 'Ese dato volvió a cambiar después de esta intervención: si seguís, se pierde el valor actual.']);
            }
            match ($x->operacion) {
                'estado' => self::estado($base, $x->anterior['valor'], $i),
                'importe' => Importes::cambiar($base, self::documento($x, $base), $x->anterior['lineas'], $x->anterior['descuento'], $i, $x->anterior['autorizado'] ?? null),
                default => self::aplicar($base, [['entidad' => $x->entidad, 'id' => $x->registro_id, 'campo' => $x->campo,
                    'valor' => $x->anterior['valor'], 'foto' => $x->anterior['foto'] ?? null]], $i),
            };
        });
    }

    private static function documento(AvatarIntervencion $x, OrdenReparacion|Venta $base): OrdenCotizacion|Venta|null
    {
        return $base instanceof Venta ? $base : $base->cotizaciones()->whereKey($x->registro_id)->first();
    }
}
