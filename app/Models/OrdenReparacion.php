<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use App\Support\Catalogo\IdentidadEquipo;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Orden de reparación (etapa 12).
 *
 * Pertenece a un cliente y, si el modelo está en el catálogo, a un dispositivo. Los datos
 * de la unidad recibida (IMEI, serie, color…) son de la orden. El estado solo cambia con
 * App\Support\Ordenes\FlujoOrden (transiciones válidas + historial).
 *
 * @property int $id
 * @property string $numero
 * @property int $cliente_id
 * @property int|null $dispositivo_id
 * @property string $estado
 * @property array $cliente_snapshot
 * @property array $equipo_snapshot
 */
class OrdenReparacion extends Model
{
    protected $table = 'ordenes_reparacion';

    public const ESTADOS = [
        // Etapa 15: los dos primeros estados del ciclo los maneja el sistema y se muestran
        // como «Pendiente» (recién recibida) y «Cotizado» (con cotización enviada al cliente).
        'recibido' => 'Pendiente',
        'pendiente_diagnostico' => 'Pendiente de diagnóstico',
        'en_diagnostico' => 'En diagnóstico',
        'esperando_aprobacion' => 'Cotizado',
        'esperando_repuesto' => 'Esperando repuesto',
        'pendiente_reparacion' => 'Pendiente de reparación',
        'en_reparacion' => 'En reparación',
        'en_control_calidad' => 'En control de calidad',
        'listo_para_retirar' => 'Listo para retirar',
        'entregado' => 'Entregado',
        'sin_reparacion' => 'Sin reparación',
        'cancelado' => 'Cancelado',
        // Equipo antiguo que queda registrado aunque no se repare: fuera del trabajo pendiente, sin perder nada.
        'abandonada' => 'Orden abandonada',
    ];

    /**
     * Transiciones válidas. "entregado" no está: solo se llega registrando la entrega
     * (desde listo para retirar, sin reparación o cancelado). De «Orden abandonada» se sale
     * recuperándola (FlujoOrden::transiciones agrega el estado que tenía antes).
     */
    public const TRANSICIONES = [
        'recibido' => ['pendiente_diagnostico', 'en_diagnostico', 'cancelado', 'abandonada'],
        'pendiente_diagnostico' => ['en_diagnostico', 'cancelado', 'abandonada'],
        'en_diagnostico' => ['esperando_aprobacion', 'esperando_repuesto', 'pendiente_reparacion', 'en_reparacion', 'sin_reparacion', 'cancelado', 'abandonada'],
        'esperando_aprobacion' => ['esperando_repuesto', 'pendiente_reparacion', 'en_reparacion', 'sin_reparacion', 'cancelado', 'abandonada'],
        'esperando_repuesto' => ['pendiente_reparacion', 'en_reparacion', 'esperando_aprobacion', 'sin_reparacion', 'cancelado', 'abandonada'],
        'pendiente_reparacion' => ['en_reparacion', 'esperando_repuesto', 'cancelado', 'abandonada'],
        'en_reparacion' => ['listo_para_retirar', 'en_control_calidad', 'esperando_aprobacion', 'esperando_repuesto', 'sin_reparacion', 'cancelado', 'abandonada'],
        'en_control_calidad' => ['listo_para_retirar', 'en_reparacion', 'abandonada'],
        'listo_para_retirar' => ['en_reparacion', 'abandonada'],
        'sin_reparacion' => ['abandonada'],
        'cancelado' => [],
        'entregado' => [],
        'abandonada' => ['recibido'],
    ];

    /**
     * Grupos del panel (etapa 13): cuatro indicadores en lugar de uno por estado. Los
     * estados siguen existiendo; "En diagnóstico" cuenta como pendiente (todavía no
     * tiene presupuesto) y "Pendiente de reparación" y "En control de calidad", como
     * en reparación.
     */
    public const GRUPOS = [
        'pendientes' => ['texto' => 'Pendientes', 'estados' => ['recibido', 'pendiente_diagnostico', 'en_diagnostico']],
        'en_espera' => ['texto' => 'En espera', 'estados' => ['esperando_aprobacion', 'esperando_repuesto']],
        'en_reparacion' => ['texto' => 'En reparación', 'estados' => ['pendiente_reparacion', 'en_reparacion', 'en_control_calidad']],
        'listos' => ['texto' => 'Listos para retirar', 'estados' => ['listo_para_retirar']],
    ];

    /** Estados que requieren una cotización aprobada o una autorización previa. */
    public const REQUIEREN_AUTORIZACION = ['esperando_repuesto', 'pendiente_reparacion', 'en_reparacion'];

    /** Estados desde los que se puede entregar el equipo. */
    public const ENTREGABLES = ['listo_para_retirar', 'sin_reparacion', 'cancelado'];

    public const TIPOS_DISPOSITIVO = ['celular' => 'Celular', 'tablet' => 'Tablet', 'reloj' => 'Reloj inteligente', 'otro' => 'Otro'];

    public const ENCENDIDO = ['enciende' => 'Enciende', 'no_enciende' => 'No enciende', 'intermitente' => 'Enciende con intermitencias', 'no_probado' => 'No probado'];

    /** «¿Enciende?» al recibir (etapa 15): Sí / No / No sé. «No sé» es el «no probado» de siempre. */
    /** Al recibir solo se responde Sí o No (las órdenes anteriores con «No probado» se siguen mostrando con ENCENDIDO). */
    public const ENCENDIDO_RECEPCION = ['enciende' => 'Sí', 'no_enciende' => 'No'];

    /** Elementos recibidos con el equipo (etapa 15), cada uno por separado. */
    public const ELEMENTOS = ['porta_sim' => 'Porta SIM', 'chip_memoria' => 'Chip y memoria', 'funda' => 'Funda'];

    /** Precio estimado (etapa 15): no es un pago ni una cotización. */
    public const PRECIO_MODALIDADES = ['fijo' => 'Precio fijo', 'rango' => 'Precio aproximado', 'maximo' => 'Precio máximo'];

    /** P01: elección «A cotizar» en la recepción; la orden se guarda sin precio (precio_modalidad null). */
    public const PRECIO_A_COTIZAR = 'cotizar';

    /** P01: equipo recibido sin el modelo exacto (lo confirma el técnico); no pide alta en el catálogo. */
    public const MODELO_A_CONFIRMAR = 'Modelo a confirmar';

    public const SOLICITUD_A_CONFIRMAR = 'a_confirmar';

    /**
     * Acceso al equipo (etapa 13). PIN, patrón y contraseña se guardan aparte y
     * cifrados (OrdenCredencial), con consentimiento, y se borran al cerrar la orden.
     */
    public const METODOS_ACCESO = [
        'sin_bloqueo' => 'Sin bloqueo',
        'pin' => 'PIN',
        'patron' => 'Patrón',
        'contrasena' => 'Contraseña',
        'no_informado' => 'No proporcionado',
    ];

    /** Todos los valores posibles (incluye los de la etapa 12, que ya no se ofrecen). */
    public const DESBLOQUEO = self::METODOS_ACCESO + [
        'cliente_presente' => 'El cliente desbloquea en persona cuando haga falta',
        'sin_pruebas' => 'Autoriza reparar sin pruebas con el equipo desbloqueado',
    ];

    public const MEDIOS_COMUNICACION = ['whatsapp' => 'WhatsApp', 'telefono' => 'Llamada', 'email' => 'Correo', 'presencial' => 'En persona'];

    public const RESULTADOS_CHECKLIST = ['funciona' => 'Funciona', 'falla' => 'Presenta falla', 'no_probado' => 'No probado', 'no_aplica' => 'No aplica'];

    /** Prioridad de trabajo (etapa 17B), de mayor a menor urgencia. */
    public const PRIORIDADES = ['urgente' => 'Urgente', 'alta' => 'Alta', 'normal' => 'Normal', 'baja' => 'Baja'];

    protected $guarded = ['id', 'numero', 'estado'];

    protected static function booted(): void
    {
        // MODO AVATAR: lo que está en la papelera no se ve ni se opera.
        static::addGlobalScope(Papelera::ALCANCE, Papelera::alcance());
    }

    protected function casts(): array
    {
        return [
            'fecha_ingreso' => 'datetime',
            'fecha_estimada' => 'datetime',
            'fecha_pactada' => 'datetime',
            // Correcciones funcionales.
            'toma_at' => 'datetime',
            'equipo_verificado_at' => 'datetime',
            'acepta_riesgo_apagado' => 'boolean',
            'cliente_informado_at' => 'datetime',
            'posicion' => 'integer',
            'reparacion_inicio' => 'datetime',
            'reparacion_fin' => 'datetime',
            'reparacion_minutos' => 'integer',
            'danos' => 'array',
            'cliente_snapshot' => 'array',
            'equipo_snapshot' => 'array',
            'autorizacion_previa_importe' => 'decimal:2',
            'porta_sim' => 'boolean',
            'chip_memoria' => 'boolean',
            'funda' => 'boolean',
            'precio_desde' => 'decimal:2',
            'precio_hasta' => 'decimal:2',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    public function recibidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recibido_por');
    }

    public function tecnico(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tecnico_id');
    }

    /** Etapa 17A: historial de asignación de técnicos. */
    public function asignaciones(): HasMany
    {
        return $this->hasMany(OrdenAsignacion::class, 'orden_id');
    }

    /** Etapa 18: quién responde ante el cliente por el pacto. */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function solicitudes(): HasMany
    {
        return $this->hasMany(OrdenSolicitud::class, 'orden_id')->orderByDesc('id');
    }

    public function pactoHistorial(): HasMany
    {
        return $this->hasMany(OrdenPactoHistorial::class, 'orden_id')->orderByDesc('id');
    }

    /** P01 v3: ¿se entregó sin reparar? El estado anterior a «Entregado» fue «Sin reparación» o «Cancelado». */
    public function entregadaSinReparacion(): bool
    {
        if ($this->estado !== 'entregado') {
            return false;
        }
        $paso = $this->relationLoaded('historial')
            ? $this->historial->where('estado_nuevo', 'entregado')->sortByDesc('id')->first()
            : $this->historial()->reorder()->where('estado_nuevo', 'entregado')->orderByDesc('id')->first(['id', 'estado_anterior']);

        return in_array($paso?->estado_anterior, ['sin_reparacion', 'cancelado'], true);
    }

    public function historial(): HasMany
    {
        return $this->hasMany(OrdenEstadoHistorial::class, 'orden_id')->orderBy('id');
    }

    public function checklist(): HasMany
    {
        return $this->hasMany(OrdenChecklist::class, 'orden_id');
    }

    public function accesorios(): HasMany
    {
        return $this->hasMany(OrdenAccesorio::class, 'orden_id')->orderBy('id');
    }

    public function diagnosticos(): HasMany
    {
        return $this->hasMany(OrdenDiagnostico::class, 'orden_id')->orderByDesc('id');
    }

    public function cotizaciones(): HasMany
    {
        return $this->hasMany(OrdenCotizacion::class, 'orden_id')->orderByDesc('version');
    }

    public function repuestos(): HasMany
    {
        return $this->hasMany(OrdenRepuesto::class, 'orden_id')->orderBy('id');
    }

    public function pruebas(): HasMany
    {
        return $this->hasMany(OrdenPrueba::class, 'orden_id')->orderBy('id');
    }

    public function adjuntos(): HasMany
    {
        return $this->hasMany(OrdenAdjunto::class, 'orden_id')->orderBy('id');
    }

    public function tiposTrabajo(): BelongsToMany
    {
        return $this->belongsToMany(TipoTrabajo::class, 'orden_tipo_trabajo', 'orden_id', 'tipo_trabajo_id')->withPivot('detalle')->orderBy('orden');
    }

    public function credencial(): HasOne
    {
        return $this->hasOne(OrdenCredencial::class, 'orden_id');
    }

    public function entrega(): HasOne
    {
        return $this->hasOne(OrdenEntrega::class, 'orden_id');
    }

    /** Pausa sin cerrar (Support\Ordenes\Pausas), si la hay. */
    public function pausaAbierta(): HasOne
    {
        return $this->hasOne(OrdenPausa::class, 'orden_id')->whereNull('fin');
    }

    public function informadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cliente_informado_por');
    }

    /** Tramos del reloj automático (Support\Ordenes\RelojOrden), en orden. */
    public function tramosReloj(): HasMany
    {
        return $this->hasMany(OrdenTiempo::class, 'orden_id')->where('origen', 'automatico')->orderBy('inicio');
    }

    /** Cargos y pagos de esta orden en la cuenta corriente del cliente. */
    public function movimientos(): MorphMany
    {
        return $this->morphMany(ClienteMovimiento::class, 'origen')->orderBy('fecha')->orderBy('id');
    }

    /** Nombre del equipo: modelo del catálogo o el texto del no catalogado. */
    public function nombreEquipo(): string
    {
        $s = $this->equipo_snapshot ?? [];

        $nombre = Dispositivo::nombreVisible($s['marca'] ?? '', $s['modelo'] ?? ''); // sin repetir la marca
        // Variante de conectividad (etapa 15), si no está ya en el nombre comercial.
        if ($nombre !== '' && ! empty($s['variante']) && ! preg_match('/\b'.preg_quote($s['variante'], '/').'\b/i', $nombre)) {
            $nombre .= ' '.$s['variante'];
        }

        return $nombre ?: ($this->equipo_no_catalogado ?? 'Equipo sin identificar');
    }

    /**
     * P01c: nombre del equipo con el modelo vinculado hoy (si lo hay) y si no la foto del ingreso.
     * Única composición «marca + modelo» para tableros y listados: antes se armaba a mano en
     * cada lugar y salía «TCL TCL 40 SE» (el catálogo guarda el modelo con la marca).
     */
    public function nombreEquipoActual(): string
    {
        $d = $this->dispositivo;
        if (! $d) {
            return $this->nombreEquipo();
        }

        return Dispositivo::nombreVisible($d->marca?->nombre, IdentidadEquipo::etiqueta($d->modelo, $this->variante));
    }

    /** P01d: el trabajo escrito al elegir «Otro» («Cambio de FPC»), o null. */
    public function trabajoDetallado(): ?string
    {
        $tipos = $this->relationLoaded('tiposTrabajo') ? $this->tiposTrabajo : $this->tiposTrabajo()->get();
        $otro = $tipos->first(fn (TipoTrabajo $t) => TipoTrabajo::esOtro($t->nombre) && trim((string) $t->pivot->detalle) !== '');

        return $otro ? trim((string) $otro->pivot->detalle) : null;
    }

    /** «$ 15.000», «Entre $ 10.000 y $ 15.000», «Hasta $ 20.000» o null (etapa 15). */
    public function textoPrecio(): ?string
    {
        $importe = fn (string $campo) => Dinero::formatear(Dinero::normalizar((string) $this->getRawOriginal($campo)));

        return match ($this->precio_modalidad) {
            'fijo' => $this->precio_desde !== null ? $importe('precio_desde') : null,
            'rango' => $this->precio_desde !== null && $this->precio_hasta !== null ? 'Entre '.$importe('precio_desde').' y '.$importe('precio_hasta') : null,
            'maximo' => $this->precio_hasta !== null ? 'Hasta '.$importe('precio_hasta') : null,
            default => null,
        };
    }

    /** Elementos recibidos: [{clave, texto, recibido (true/false/null)}] (null = orden anterior a la etapa 15). */
    public function elementosRecibidos(): array
    {
        return collect(self::ELEMENTOS)->map(fn ($texto, $clave) => ['clave' => $clave, 'texto' => $texto, 'recibido' => $this->{$clave}])->values()->all();
    }

    /** Fecha estimada para mostrar: «05/12/2026 18:00», o solo el día si no tiene hora (órdenes anteriores). */
    public function textoFechaEstimada(): ?string
    {
        if ($this->fecha_estimada === null) {
            return null;
        }

        return $this->fecha_estimada->format('H:i') === '00:00' ? $this->fecha_estimada->format('d/m/Y') : $this->fecha_estimada->format('d/m/Y H:i');
    }

    /** Días en el taller según la fecha de ingreso (hora local): 0 = hoy. */
    public function diasEnTaller(): int
    {
        $ingreso = Carbon::createFromFormat('Y-m-d', $this->fecha_ingreso->format('Y-m-d'), CuentaCorriente::ZONA)->startOfDay();

        return max(0, (int) round($ingreso->diffInDays(now(CuentaCorriente::ZONA)->startOfDay())));
    }

    /** Orden SQL por prioridad (urgente primero). */
    public static function sqlPrioridad(string $columna = 'prioridad'): string
    {
        return "CASE {$columna} WHEN 'urgente' THEN 0 WHEN 'alta' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END";
    }

    /** Atrasada: sigue en el taller (sin entregar) y pasó la fecha estimada. */
    public function atrasada(): bool
    {
        return $this->fecha_estimada !== null
            && ! in_array($this->estado, ['entregado', 'sin_reparacion', 'cancelado', 'listo_para_retirar', 'abandonada'], true)
            && $this->fecha_estimada->format('Y-m-d') < now(CuentaCorriente::ZONA)->format('Y-m-d');
    }

    public function scopeAtrasadas(Builder $q): Builder
    {
        return $q->whereNotNull('fecha_estimada')
            ->whereNotIn('estado', ['entregado', 'sin_reparacion', 'cancelado', 'listo_para_retirar', 'abandonada'])
            ->where('fecha_estimada', '<', now(CuentaCorriente::ZONA)->format('Y-m-d'));
    }

    /** Dónde buscar: «todo» junta las tres partes. */
    public const CAMPOS_BUSQUEDA = ['todo', 'cliente', 'orden', 'equipo'];

    /**
     * Búsqueda por número (orden), cliente (nombre, teléfono, documento) o equipo (modelo, IMEI, serie).
     * Con $campo «todo» (o uno desconocido) busca en las tres partes.
     */
    public function scopeBuscar(Builder $q, string $texto, string $campo = 'todo'): Builder
    {
        $texto = trim($texto);
        if ($texto === '') {
            return $q;
        }
        $like = Normalizador::contiene($texto);
        $digitos = preg_replace('/\D/', '', $texto);

        $campo = in_array($campo, self::CAMPOS_BUSQUEDA, true) ? $campo : 'todo';
        $en = fn (string $parte) => $campo === 'todo' || $campo === $parte;

        return $q->where(function (Builder $q) use ($texto, $like, $digitos, $en) {
            if ($en('orden')) {
                $q->orWhereRaw(Normalizador::columna('ordenes_reparacion.numero').' LIKE ? ESCAPE \'!\'', [$like])
                    // Etapa 16B: también por el número anterior a la renumeración (OR-2026-000001).
                    ->orWhereRaw(Normalizador::columna('COALESCE(ordenes_reparacion.numero_anterior, \'\')').' LIKE ? ESCAPE \'!\'', [$like]);
                // "123" encuentra OR-F-000123 y OR-M-000123. Etapa 16B: solo si se escribieron
                // números sueltos; con letras ("OR-M-000001") se busca ese número y no el de la otra serie.
                // Buscando solo por orden alcanza con un dígito ("5" → 000005); en «Todo», desde 4 como siempre.
                $minimo = $en('cliente') ? 4 : 1;
                if (strlen($digitos) >= $minimo && ! preg_match('/[a-z]/i', $texto)) {
                    $q->orWhere('ordenes_reparacion.numero', 'like', '%'.str_pad(ltrim($digitos, '0') ?: '0', 6, '0', STR_PAD_LEFT));
                }
            }
            if ($en('cliente')) {
                $q->orWhereHas('cliente', fn ($c) => $c->withTrashed()->buscar($texto));
            }
            if ($en('equipo')) {
                // Modelo: el del catálogo (con marca y códigos) o el que se anotó al recibir.
                $q->orWhereHas('dispositivo', fn ($d) => $d->buscar($texto))
                    ->orWhereRaw(Normalizador::columna($q->getQuery()->getGrammar()->wrap('ordenes_reparacion.equipo_snapshot->modelo'))." LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw(Normalizador::columna('COALESCE(ordenes_reparacion.codigo_tecnico, \'\')').' LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereRaw(Normalizador::columna('COALESCE(ordenes_reparacion.serie, \'\')').' LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereRaw(Normalizador::columna('COALESCE(ordenes_reparacion.equipo_no_catalogado, \'\')').' LIKE ? ESCAPE \'!\'', [$like]);
                if (strlen($digitos) >= 4) {
                    $q->orWhere('ordenes_reparacion.imei1', 'like', "%{$digitos}%")
                        ->orWhere('ordenes_reparacion.imei2', 'like', "%{$digitos}%");
                }
            }
        });
    }
}
