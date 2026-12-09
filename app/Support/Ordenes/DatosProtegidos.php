<?php

namespace App\Support\Ordenes;

use App\Models\Auditoria;
use App\Models\Dispositivo;
use App\Models\OrdenCambio;
use App\Models\OrdenCampoAutoria;
use App\Models\OrdenEquipoCambio;
use App\Models\OrdenReparacion;
use App\Models\OrdenSolicitud;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Permisos\Jerarquia;
use App\Support\Permisos\Permisos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Etapa 22: datos de la orden protegidos por jerarquía o por aprobación.
 *
 * Clasificación (CLASES):
 * - libre: observaciones internas (notas), adjuntos, pruebas. Cualquiera autorizado agrega.
 * - historial: estado, técnico, prioridad, fecha estimada y tipos de trabajo. Cambio directo
 *   para quien tiene la capacidad de esa acción, siempre con historial.
 * - jerarquia: modelo, identificación, color y versión. Si quien fijó el valor actual tiene
 *   un nivel MAYOR, el cambio no se aplica: se genera una solicitud. Entre iguales, directo.
 * - aprobacion: precio acordado, falla declarada, condiciones de recepción y responsable.
 *   Directo solo para quien resuelve solicitudes («solicitudes.resolver») con nivel igual o
 *   mayor que el autor del valor actual; el resto pide aprobación.
 *
 * La protección mira QUIÉN fijó el valor y con qué nivel (orden_campo_autoria), no el rol
 * actual. Sin autoría registrada (órdenes anteriores): la última corrección del equipo o,
 * si no hay, quien recibió la orden (con su nivel de hoy).
 *
 * Todo cambio aplicado deja una fila en orden_cambios (en una base sin la etapa 22, en la
 * auditoría de la base real; nunca en la demo, para no mezclar datos de simulación).
 */
final class DatosProtegidos
{
    /** campo => [etiqueta, clase] */
    public const CAMPOS = [
        'dispositivo_id' => ['Marca y modelo', 'jerarquia'],
        'equipo_no_catalogado' => ['Equipo (no catalogado)', 'jerarquia'],
        'variante' => ['Versión', 'jerarquia'],
        'codigo_tecnico' => ['Código técnico', 'jerarquia'],
        'imei1' => ['IMEI 1', 'jerarquia'],
        'imei2' => ['IMEI 2', 'jerarquia'],
        'serie' => ['Número de serie', 'jerarquia'],
        'identificacion_adicional' => ['Identificación adicional', 'jerarquia'],
        'color' => ['Color', 'jerarquia'],
        'precio' => ['Precio acordado', 'aprobacion'],
        'falla_declarada' => ['Falla declarada', 'aprobacion'],
        'estado_general' => ['Estado general al recibir', 'aprobacion'],
        'observaciones_recepcion' => ['Observaciones de recepción', 'aprobacion'],
        'estado_encendido' => ['¿Encendía al recibirlo?', 'aprobacion'],
        'responsable_id' => ['Responsable', 'aprobacion'],
    ];

    public const CLASES = [
        'libre' => 'Libre',
        'historial' => 'Con historial',
        'jerarquia' => 'Protegido por jerarquía',
        'aprobacion' => 'Requiere aprobación',
    ];

    /** Datos con historial (documentados para la ficha). */
    public const HISTORIAL = ['estado' => 'Estado', 'tecnico_id' => 'Técnico', 'prioridad' => 'Prioridad', 'fecha_estimada' => 'Entrega estimada',
        'tipos_trabajo' => 'Tipos de trabajo'];

    /** Otros campos con historial en orden_cambios (sin protección). */
    public const OTROS = ['tipos_trabajo' => 'Tipos de trabajo', 'fallas' => 'Fallas', 'solicitud' => 'Solicitud', 'nota' => 'Nota',
        // P01 v3: trabajo realizado distinto de lo informado al cliente.
        'reparacion_trabajo' => 'Trabajo realizado'];

    public static function etiqueta(string $campo): string
    {
        return self::CAMPOS[$campo][0] ?? self::OTROS[$campo] ?? self::HISTORIAL[$campo] ?? $campo;
    }

    public static function clase(string $campo): string
    {
        return self::CAMPOS[$campo][1] ?? (isset(self::HISTORIAL[$campo]) ? 'historial' : 'libre');
    }

    // ---------------------------------------------------------------------------------
    // Autoría

    /** @return array{user_id: ?int, nombre: ?string, nivel: int, origen: string} */
    public static function autor(OrdenReparacion $orden, string $campo): array
    {
        if (Etapa22::migrada()) {
            $a = OrdenCampoAutoria::query()->with('usuario:id,name')->where('orden_id', $orden->id)->where('campo', $campo)->first();
            if ($a !== null) {
                return ['user_id' => $a->user_id, 'nombre' => $a->usuario?->name, 'nivel' => (int) $a->nivel, 'origen' => 'registrado'];
            }
        }
        if (Correcciones::migrada() && isset(VerificacionEquipo::CAMPOS[$campo])) {
            $c = OrdenEquipoCambio::query()->where('orden_id', $orden->id)->where('campo', $campo)->where('accion', 'modificar')->orderByDesc('id')->first();
            if ($c !== null) {
                $u = User::query()->find($c->user_id);

                return ['user_id' => $c->user_id, 'nombre' => $u?->name, 'nivel' => Jerarquia::nivel($u), 'origen' => 'correccion'];
            }
        }
        $u = User::query()->find($orden->recibido_por);

        return ['user_id' => $orden->recibido_por, 'nombre' => $u?->name, 'nivel' => Jerarquia::nivel($u), 'origen' => 'recepcion'];
    }

    public static function registrarAutoria(OrdenReparacion $orden, string $campo, User $usuario): void
    {
        if (! Etapa22::migrada() || ! isset(self::CAMPOS[$campo])) {
            return;
        }
        OrdenCampoAutoria::query()->updateOrCreate(['orden_id' => $orden->id, 'campo' => $campo],
            ['user_id' => $usuario->id, 'nivel' => Jerarquia::nivel($usuario), 'updated_at' => now()]);
    }

    /** Al crear la orden: quien la recibe fija cada dato protegido que tenga valor. */
    public static function inicializar(OrdenReparacion $orden, User $usuario): void
    {
        if (! Etapa22::migrada()) {
            return;
        }
        foreach (array_keys(self::CAMPOS) as $campo) {
            if (self::valorTexto($orden, $campo) !== null) {
                self::registrarAutoria($orden, $campo, $usuario);
            }
        }
    }

    // ---------------------------------------------------------------------------------
    // Decisión

    /** 'directo' o 'solicitud' para que $usuario cambie $campo en esta orden. */
    public static function decidir(OrdenReparacion $orden, string $campo, User $usuario): string
    {
        $clase = self::clase($campo);
        if (! in_array($clase, ['jerarquia', 'aprobacion'], true) || ! Etapa22::migrada()) {
            return 'directo';
        }
        // Completar un dato vacío no pisa a nadie: nadie lo fijó todavía.
        if (self::valorTexto($orden, $campo) === null) {
            return 'directo';
        }
        $autor = self::autor($orden, $campo);
        $mio = Jerarquia::nivel($usuario);
        if ($autor['user_id'] === $usuario->id && $clase === 'jerarquia') {
            return 'directo';
        }

        return match ($clase) {
            'jerarquia' => $autor['nivel'] > $mio ? 'solicitud' : 'directo',
            default => $usuario->can('solicitudes.resolver') && $mio >= $autor['nivel'] ? 'directo' : 'solicitud',
        };
    }

    // ---------------------------------------------------------------------------------
    // Cambio (aplicar o pedir)

    /**
     * Cambia un dato protegido: lo aplica si corresponde o genera una solicitud.
     *
     * @return array{resultado: string, solicitud: ?OrdenSolicitud} resultado: aplicado | solicitud | sin_cambios
     */
    public static function cambiar(OrdenReparacion $orden, string $campo, mixed $valor, User $usuario, ?string $motivo): array
    {
        if (! isset(self::CAMPOS[$campo])) {
            throw ValidationException::withMessages(['campo' => 'Ese dato no se puede cambiar desde acá.']);
        }
        self::exigirPermisoCampo($campo, $usuario);

        return DB::transaction(function () use ($orden, $campo, $valor, $usuario, $motivo) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            self::exigirAbierta($orden);
            $nuevo = self::normalizar($orden, $campo, $valor);
            if (self::comparable($orden, $campo) === self::comparableDe($campo, $nuevo)) {
                return ['resultado' => 'sin_cambios', 'solicitud' => null];
            }
            if ($campo === 'responsable_id' && $nuevo !== null) {
                Jerarquia::exigirAsignable($usuario, User::query()->findOrFail($nuevo), 'valor');
            }
            if (self::decidir($orden, $campo, $usuario) === 'solicitud') {
                return ['resultado' => 'solicitud', 'solicitud' => self::solicitar($orden, $campo, $nuevo, $usuario, $motivo)];
            }
            self::aplicar($orden, $campo, $nuevo, $usuario, $motivo);

            return ['resultado' => 'aplicado', 'solicitud' => null];
        });
    }

    /** Aplica el valor (ya normalizado) con historial y nueva autoría. */
    public static function aplicar(OrdenReparacion $orden, string $campo, mixed $nuevo, User $autor, ?string $motivo, ?OrdenSolicitud $solicitud = null, ?string $lote = null): void
    {
        $anterior = self::valorTexto($orden, $campo);
        if ($campo === 'precio') {
            $orden->forceFill(['precio_modalidad' => $nuevo['modalidad'] ?? null, 'precio_desde' => $nuevo['desde'] ?? null, 'precio_hasta' => $nuevo['hasta'] ?? null]);
        } else {
            $orden->forceFill([$campo => $nuevo]);
            if ($campo === 'dispositivo_id' && $orden->solicitud_catalogo) {
                $orden->solicitud_catalogo = 'resuelta';
            }
        }
        $orden->save();
        self::registrarCambio($orden, $campo, $anterior, self::valorTexto($orden, $campo), $autor, $motivo, $solicitud, $lote);
        self::registrarAutoria($orden, $campo, $autor);
    }

    /**
     * Historial de un cambio. Con la etapa 22: orden_cambios. Sin ella, en la base real, la
     * auditoría general (en la demo sin migrar no se escribe en la real).
     */
    public static function registrarCambio(OrdenReparacion $orden, string $campo, ?string $anterior, ?string $nuevo, User $usuario, ?string $motivo = null,
        ?OrdenSolicitud $solicitud = null, ?string $lote = null): void
    {
        if ($anterior === $nuevo) {
            return;
        }
        if (Etapa22::migrada()) {
            OrdenCambio::create([
                'orden_id' => $orden->id, 'campo' => $campo, 'anterior' => $anterior, 'nuevo' => $nuevo, 'user_id' => $usuario->id,
                'nivel' => Jerarquia::nivel($usuario), 'solicitud_id' => $solicitud?->id, 'motivo' => $motivo !== null && trim($motivo) !== '' ? trim($motivo) : null,
                'lote' => $lote, 'created_at' => now(),
            ]);

            return;
        }
        if (! ModoDemo::activo()) {
            Auditoria::registrar('orden.cambio', $orden, [$campo => $anterior], [$campo => $nuevo], $motivo, $usuario);
        }
    }

    // ---------------------------------------------------------------------------------
    // Solicitudes

    public static function solicitar(OrdenReparacion $orden, string $campo, mixed $nuevo, User $usuario, ?string $motivo): OrdenSolicitud
    {
        Etapa22::exigir();
        // P01d: el motivo es opcional (la columna no admite nulos: se guarda vacío).
        $motivo = trim((string) $motivo);
        if (OrdenSolicitud::query()->where('orden_id', $orden->id)->where('user_id', $usuario->id)->where('ambito', 'dato')->where('campo', $campo)
            ->whereIn('estado', ['pendiente', 'aclaracion'])->exists()) {
            throw ValidationException::withMessages(['campo' => 'Ya pediste un cambio de «'.self::etiqueta($campo).'» en esta orden y sigue sin resolver.']);
        }
        $autor = self::autor($orden, $campo);
        $propuesto = self::textoDe($campo, $nuevo);
        $s = OrdenSolicitud::create([
            'orden_id' => $orden->id, 'user_id' => $usuario->id, 'tipo' => 'dato', 'valor' => Str::limit((string) $propuesto, 37, '…'),
            'motivo' => $motivo, 'ambito' => 'dato', 'campo' => $campo, 'valor_anterior' => self::valorTexto($orden, $campo),
            'valor_propuesto' => json_encode(['valor' => $nuevo, 'texto' => $propuesto], JSON_UNESCAPED_UNICODE),
            'autor_original_id' => $autor['user_id'], 'autor_original_nivel' => $autor['nivel'], 'solicitante_nivel' => Jerarquia::nivel($usuario),
        ]);
        self::registrarCambio($orden, 'solicitud', null, 'Pidió cambiar «'.self::etiqueta($campo).'» a: '.($propuesto ?? 'vacío'), $usuario, $motivo, $s);
        RegistroActividad::registrar('ordenes', 'solicitud_cambio', 'atencion', "{$usuario->name} pide cambiar ".mb_strtolower(self::etiqueta($campo))." en {$orden->numero}", [
            'descripcion' => ($propuesto ?? 'vacío').($motivo !== '' ? ' · '.$motivo : ''), 'sujeto' => $orden, 'usuario' => $usuario,
        ]);

        return $s;
    }

    /** ¿Puede $usuario resolver esta solicitud de dato? */
    public static function puedeResolver(OrdenSolicitud $s, User $usuario): bool
    {
        return $usuario->can('solicitudes.resolver') && $s->user_id !== $usuario->id
            && Jerarquia::nivel($usuario) >= (int) ($s->autor_original_nivel ?? 0)
            && ($s->campo !== 'precio' || $usuario->can('ordenes.importes'));
    }

    /** decision: aprobar | rechazar | aclaracion. */
    public static function resolver(OrdenSolicitud $solicitud, string $decision, ?string $respuesta, User $usuario): void
    {
        DB::transaction(function () use ($solicitud, $decision, $respuesta, $usuario) {
            $s = OrdenSolicitud::query()->lockForUpdate()->findOrFail($solicitud->id);
            if (! self::puedeResolver($s, $usuario)) {
                throw ValidationException::withMessages(['decision' => $s->user_id === $usuario->id
                    ? 'No podés resolver tu propia solicitud.' : 'Esta solicitud la resuelve alguien con nivel igual o mayor al de quien fijó el dato.']);
            }
            if ($s->estado !== 'pendiente') {
                throw ValidationException::withMessages(['decision' => $s->estado === 'aclaracion'
                    ? 'La solicitud espera la aclaración de quien la pidió.' : 'La solicitud ya fue resuelta.']);
            }
            $respuesta = trim((string) $respuesta);
            // P01d: rechazar no exige motivo; pedir una aclaración sí necesita la pregunta.
            if ($decision === 'aclaracion' && mb_strlen($respuesta) < 5) {
                throw ValidationException::withMessages(['respuesta' => 'Escribí qué necesitás que te aclaren.']);
            }
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($s->orden_id);
            if ($decision === 'aprobar') {
                self::exigirAbierta($orden);
                if (self::valorTexto($orden, (string) $s->campo) !== $s->valor_anterior) {
                    throw ValidationException::withMessages(['decision' => 'El dato cambió desde que se pidió la solicitud: rechazala o pedí una aclaración.']);
                }
                $nuevo = json_decode((string) $s->valor_propuesto, true)['valor'] ?? null;
                if ($s->campo === 'responsable_id' && $nuevo !== null) {
                    Jerarquia::exigirAsignable($usuario, User::query()->findOrFail($nuevo), 'decision');
                }
                // Quien aprueba respalda el valor: queda como autor, con su nivel.
                self::aplicar($orden, (string) $s->campo, $nuevo, $usuario, $respuesta !== '' ? $respuesta : 'Solicitud aprobada', $s);
            }
            $estado = ['aprobar' => 'aprobada', 'rechazar' => 'rechazada', 'aclaracion' => 'aclaracion'][$decision];
            $s->forceFill(['estado' => $estado, 'respuesta' => $respuesta !== '' ? $respuesta : null]
                + ($decision === 'aclaracion' ? [] : ['resuelto_por' => $usuario->id, 'resuelto_at' => now()]))->save();
            self::registrarCambio($orden, 'solicitud', null, OrdenSolicitud::ESTADOS[$estado].' · '.self::etiqueta((string) $s->campo), $usuario,
                $respuesta !== '' ? $respuesta : null, $s);
            RegistroActividad::registrar('ordenes', 'solicitud_resuelta', $decision === 'rechazar' ? 'atencion' : 'info', match ($decision) {
                'aprobar' => 'Aprobado el cambio de '.mb_strtolower(self::etiqueta((string) $s->campo))." en {$orden->numero}",
                'rechazar' => 'Rechazado el cambio de '.mb_strtolower(self::etiqueta((string) $s->campo))." en {$orden->numero}",
                default => "{$usuario->name} pide una aclaración en {$orden->numero}",
            }, ['descripcion' => $respuesta !== '' ? $respuesta : null, 'sujeto' => $orden, 'usuario' => $usuario]);
        });
    }

    public static function aclarar(OrdenSolicitud $solicitud, string $texto, User $usuario): void
    {
        DB::transaction(function () use ($solicitud, $texto, $usuario) {
            $s = OrdenSolicitud::query()->lockForUpdate()->findOrFail($solicitud->id);
            if ($s->user_id !== $usuario->id) {
                throw ValidationException::withMessages(['aclaracion' => 'Solo quien pidió el cambio contesta la aclaración.']);
            }
            if ($s->estado !== 'aclaracion') {
                throw ValidationException::withMessages(['aclaracion' => 'Esta solicitud no espera una aclaración.']);
            }
            if (mb_strlen(trim($texto)) < 3) {
                throw ValidationException::withMessages(['aclaracion' => 'Escribí la aclaración.']);
            }
            $s->forceFill(['estado' => 'pendiente', 'aclaracion_respuesta' => trim($texto)])->save();
            self::registrarCambio($s->orden, 'solicitud', null, 'Aclaró su solicitud de «'.self::etiqueta((string) $s->campo).'»', $usuario, trim($texto), $s);
            RegistroActividad::registrar('ordenes', 'solicitud_cambio', 'atencion', "{$usuario->name} aclaró su solicitud en {$s->orden->numero}", [
                'descripcion' => trim($texto), 'sujeto' => $s->orden, 'usuario' => $usuario,
            ]);
        });
    }

    /** Texto del valor propuesto de una solicitud de dato. */
    public static function propuestoTexto(OrdenSolicitud $s): ?string
    {
        return json_decode((string) $s->valor_propuesto, true)['texto'] ?? $s->valor;
    }

    // ---------------------------------------------------------------------------------
    // Ficha

    /**
     * Datos protegidos con su valor, autor, clase y si el usuario los cambia directo o pide.
     *
     * @return list<array<string, mixed>>
     */
    public static function paraMostrar(OrdenReparacion $orden, User $usuario): array
    {
        if (! Etapa22::migrada()) {
            return [];
        }
        $autorias = OrdenCampoAutoria::query()->with('usuario:id,name')->where('orden_id', $orden->id)->get()->keyBy('campo');
        $res = [];
        foreach (self::CAMPOS as $campo => [$etiqueta, $clase]) {
            if ($campo === 'precio' && ! $usuario->can('ordenes.importes')) {
                continue;
            }
            $a = $autorias->get($campo);
            $autor = $a ? ['nombre' => $a->usuario?->name, 'nivel' => (int) $a->nivel, 'origen' => 'registrado'] : self::autor($orden, $campo);
            $res[] = [
                'campo' => $campo, 'etiqueta' => $etiqueta, 'clase' => $clase, 'clase_texto' => self::CLASES[$clase],
                'valor' => self::valorTexto($orden, $campo), 'editable' => self::valorEditable($orden, $campo),
                'autor' => $autor['nombre'], 'autor_nivel' => $autor['nivel'], 'autor_origen' => $autor['origen'],
                'modo' => self::puedeIntentar($campo, $usuario) ? self::decidir($orden, $campo, $usuario) : null,
            ];
        }

        return $res;
    }

    public static function puedeIntentar(string $campo, User $usuario): bool
    {
        if ($campo === 'precio' && ! $usuario->can('ordenes.importes')) {
            return false;
        }
        if ($campo === 'responsable_id') {
            return $usuario->can('ordenes.pactar') || $usuario->can('ordenes.solicitar_cambio') || $usuario->can('ordenes.editar');
        }

        return $usuario->can('ordenes.editar') || $usuario->can('ordenes.trabajar');
    }

    // ---------------------------------------------------------------------------------
    // Valores

    public static function valorTexto(OrdenReparacion $orden, string $campo): ?string
    {
        if ($campo === 'precio') {
            return $orden->precio_modalidad ? $orden->textoPrecio() : null;
        }

        return self::textoDe($campo, $campo === 'precio' ? null : $orden->getAttribute($campo));
    }

    public static function textoDe(string $campo, mixed $v): ?string
    {
        if ($v === null || $v === '' || $v === []) {
            return null;
        }

        return match ($campo) {
            'dispositivo_id' => ($d = Dispositivo::query()->with('marca:id,nombre')->find((int) $v)) ? $d->nombreCompleto() : "Modelo #{$v}",
            'responsable_id' => User::query()->whereKey($v)->value('name') ?? "Usuario #{$v}",
            'estado_encendido' => OrdenReparacion::ENCENDIDO[$v] ?? (string) $v,
            'precio' => self::textoPrecio(is_array($v) ? $v : []),
            default => mb_substr((string) $v, 0, 5000),
        };
    }

    /** @param array{modalidad?: ?string, desde?: ?string, hasta?: ?string} $p */
    private static function textoPrecio(array $p): ?string
    {
        $m = $p['modalidad'] ?? null;
        if ($m === null) {
            return null;
        }
        $f = fn ($x) => $x === null ? '' : Dinero::formatear((string) $x);

        return match ($m) {
            'fijo' => $f($p['desde']),
            'rango' => 'Entre '.$f($p['desde']).' y '.$f($p['hasta']),
            'maximo' => 'Menos de '.$f($p['hasta']),
            default => null,
        };
    }

    /** Valor actual en el formato del formulario. */
    private static function valorEditable(OrdenReparacion $orden, string $campo): mixed
    {
        if ($campo === 'precio') {
            return ['modalidad' => $orden->precio_modalidad, 'desde' => $orden->getRawOriginal('precio_desde'), 'hasta' => $orden->getRawOriginal('precio_hasta')];
        }
        $v = $orden->getAttribute($campo);

        return $v === null ? null : (string) $v;
    }

    private static function comparable(OrdenReparacion $orden, string $campo): string
    {
        if ($campo === 'precio') {
            return self::comparableDe('precio', ['modalidad' => $orden->precio_modalidad,
                'desde' => $orden->getRawOriginal('precio_desde'), 'hasta' => $orden->getRawOriginal('precio_hasta')]);
        }

        return self::comparableDe($campo, $orden->getAttribute($campo));
    }

    private static function comparableDe(string $campo, mixed $v): string
    {
        if ($campo === 'precio') {
            $v = is_array($v) ? $v : [];
            $n = fn ($x) => $x === null || $x === '' ? '' : Dinero::normalizar((string) $x);

            return ($v['modalidad'] ?? '').'|'.$n($v['desde'] ?? null).'|'.$n($v['hasta'] ?? null);
        }

        return $v === null ? '' : (string) $v;
    }

    /** @throws ValidationException */
    private static function normalizar(OrdenReparacion $orden, string $campo, mixed $valor): mixed
    {
        $texto = is_string($valor) ? (trim($valor) === '' ? null : trim($valor)) : $valor;
        $error = fn (string $m) => throw ValidationException::withMessages(['valor' => $m]);

        return match ($campo) {
            'dispositivo_id' => $texto === null ? $error('Elegí un modelo del catálogo.')
                : (Dispositivo::query()->whereKey((int) $texto)->exists() ? (int) $texto : $error('Elegí un modelo del catálogo.')),
            'imei1', 'imei2' => $texto === null ? null
                : (preg_match('/^\d{14,16}$/', $limpio = preg_replace('/[\s\-]/', '', (string) $texto)) ? $limpio : $error('El IMEI tiene que tener de 14 a 16 dígitos.')),
            'variante' => $texto === null || in_array($texto, ['4G', '5G'], true) ? $texto : $error('La versión es 4G o 5G.'),
            'estado_encendido' => isset(OrdenReparacion::ENCENDIDO[(string) $texto]) ? $texto : $error('Elegí una opción.'),
            'falla_declarada' => mb_strlen((string) $texto) >= 3 && mb_strlen((string) $texto) <= 5000 ? $texto : $error('Escribí la falla (de 3 a 5000 caracteres).'),
            'responsable_id' => $texto === null ? null
                : (User::query()->whereKey((int) $texto)->where('activo', true)->exists() ? (int) $texto : $error('Elegí un usuario activo.')),
            'precio' => self::normalizarPrecio(is_array($valor) ? $valor : []),
            'equipo_no_catalogado', 'serie', 'color', 'codigo_tecnico', 'identificacion_adicional' => $texto !== null && mb_strlen((string) $texto) > 150
                ? $error('Es demasiado largo.') : $texto,
            default => $texto !== null && mb_strlen((string) $texto) > 2000 ? $error('Es demasiado largo (hasta 2000 caracteres).') : $texto,
        };
    }

    /** @return array{modalidad: ?string, desde: ?string, hasta: ?string} */
    private static function normalizarPrecio(array $v): array
    {
        $m = $v['modalidad'] ?? null;
        $m = $m === '' ? null : $m;
        if ($m !== null && ! isset(OrdenReparacion::PRECIO_MODALIDADES[$m])) {
            throw ValidationException::withMessages(['valor' => 'Elegí cómo se informa el precio.']);
        }
        $imp = function ($x) {
            if ($x === null || $x === '') {
                return null;
            }
            $n = Dinero::desdeEntrada((string) $x);
            if ($n === null || ! Dinero::esPositivo($n)) {
                throw ValidationException::withMessages(['valor' => 'Los importes tienen que ser mayores que cero.']);
            }

            return $n;
        };
        $desde = in_array($m, ['fijo', 'rango'], true) ? $imp($v['desde'] ?? null) : null;
        $hasta = in_array($m, ['rango', 'maximo'], true) ? $imp($v['hasta'] ?? null) : null;
        if (in_array($m, ['fijo', 'rango'], true) && $desde === null) {
            throw ValidationException::withMessages(['valor' => 'Indicá el importe.']);
        }
        if (in_array($m, ['rango', 'maximo'], true) && $hasta === null) {
            throw ValidationException::withMessages(['valor' => 'Indicá el importe máximo.']);
        }
        if ($m === 'rango' && Dinero::comparar($desde, $hasta) >= 0) {
            throw ValidationException::withMessages(['valor' => 'En un precio aproximado, «desde» tiene que ser menor que «hasta».']);
        }

        return ['modalidad' => $m, 'desde' => $desde, 'hasta' => $hasta];
    }

    /** @throws ValidationException */
    private static function exigirPermisoCampo(string $campo, User $usuario): void
    {
        if (! self::puedeIntentar($campo, $usuario)) {
            throw ValidationException::withMessages(['campo' => 'No tenés permiso para cambiar «'.self::etiqueta($campo).'».']);
        }
    }

    private static function exigirAbierta(OrdenReparacion $orden): void
    {
        if (in_array($orden->estado, ['entregado', 'cancelado'], true)) {
            throw ValidationException::withMessages(['valor' => 'La orden está cerrada: sus datos ya no se modifican.']);
        }
    }

    /** Nivel del rol actual, para mostrar (sin ajustes individuales). */
    public static function nivelTexto(int $nivel): string
    {
        $rol = array_search($nivel, Jerarquia::NIVELES, true);

        return $rol !== false ? (Permisos::ROLES[$rol][0] ?? 'Nivel').' · '.$nivel : "Nivel {$nivel}";
    }
}
