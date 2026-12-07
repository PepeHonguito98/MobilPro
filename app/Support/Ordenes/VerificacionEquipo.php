<?php

namespace App\Support\Ordenes;

use App\Models\Dispositivo;
use App\Models\OrdenEquipoCambio;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Catalogo\IdentidadEquipo;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\Correcciones;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Confirmación técnica de los datos del equipo (correcciones funcionales).
 *
 * Marca, modelo, versión (4G/5G) e identificadores los carga quien recibe el equipo; el
 * técnico los confirma o los corrige. Estados:
 * - Pendiente de verificar: nunca se verificó, o algún dato cambió después de verificarlo
 *   (se guarda una huella de los datos verificados: si no coincide, hay que volver a verificar).
 * - Verificado: el técnico confirmó los datos tal como estaban.
 * - Modificado y verificado: el técnico completó o corrigió datos (queda cada valor anterior
 *   y nuevo, con usuario y fecha).
 */
final class VerificacionEquipo
{
    /** Datos que se verifican: campo => etiqueta. */
    public const CAMPOS = [
        'dispositivo_id' => 'Marca y modelo',
        'equipo_no_catalogado' => 'Equipo (no catalogado)',
        'variante' => 'Versión',
        'codigo_tecnico' => 'Código técnico',
        'imei1' => 'IMEI 1',
        'imei2' => 'IMEI 2',
        'serie' => 'Número de serie',
        'identificacion_adicional' => 'Identificación adicional',
    ];

    public const ESTADOS = ['pendiente' => 'Pendiente de verificar', 'verificado' => 'Verificado', 'modificado' => 'Modificado y verificado'];

    public static function huella(OrdenReparacion $orden): string
    {
        $datos = [];
        foreach (array_keys(self::CAMPOS) as $c) {
            $v = $orden->getAttribute($c);
            $datos[$c] = $v === null || $v === '' ? null : (string) $v;
        }

        return hash('sha256', json_encode($datos));
    }

    public static function estado(OrdenReparacion $orden): string
    {
        if (! Correcciones::migrada() || $orden->equipo_verificado_at === null) {
            return 'pendiente';
        }
        if (! hash_equals((string) $orden->equipo_verificado_huella, self::huella($orden))) {
            return 'pendiente'; // cambió algo después de verificar
        }

        return $orden->equipo_verificado_modo === 'modificado' ? 'modificado' : 'verificado';
    }

    public static function verificado(OrdenReparacion $orden): bool
    {
        return self::estado($orden) !== 'pendiente';
    }

    /** El técnico confirma los datos tal como están. */
    public static function confirmar(OrdenReparacion $orden, User $usuario): void
    {
        Correcciones::exigir();
        DB::transaction(function () use ($orden, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            self::exigirAbierta($orden);
            if ($orden->dispositivo_id === null && trim((string) $orden->equipo_no_catalogado) === '') {
                throw ValidationException::withMessages(['equipo' => 'Falta la marca y el modelo: completalos antes de confirmar.']);
            }
            $lote = (string) Str::uuid();
            OrdenEquipoCambio::create(['orden_id' => $orden->id, 'accion' => 'confirmar', 'campo' => null, 'anterior' => null, 'nuevo' => null,
                'user_id' => $usuario->id, 'lote' => $lote, 'created_at' => now()]);
            $orden->forceFill(['equipo_verificado_por' => $usuario->id, 'equipo_verificado_at' => now(), 'equipo_verificado_modo' => 'verificado',
                'equipo_verificado_huella' => self::huella($orden)])->save();
            RegistroActividad::registrar('ordenes', 'equipo_verificado', 'info', "{$usuario->name} verificó los datos del equipo de {$orden->numero}",
                ['sujeto' => $orden, 'usuario' => $usuario]);
        });
    }

    /**
     * El técnico completa o corrige datos: cada cambio queda con el valor anterior y el nuevo,
     * y la orden queda «Modificado y verificado».
     *
     * Etapa 22: un dato que fijó alguien de mayor nivel no se pisa: se genera una solicitud de
     * aprobación (con el motivo) y el resto de los cambios se aplica.
     *
     * @param  array<string, mixed>  $cambios
     * @return int solicitudes generadas
     */
    public static function modificar(OrdenReparacion $orden, array $cambios, User $usuario, ?string $motivo = null): int
    {
        Correcciones::exigir();

        return DB::transaction(function () use ($orden, $cambios, $usuario, $motivo) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            self::exigirAbierta($orden);
            $nuevos = self::normalizar($orden, $cambios);
            $lote = (string) Str::uuid();
            $hubo = false;
            $solicitudes = 0;
            $aplicados = [];
            foreach ($nuevos as $campo => $valor) {
                $anterior = $orden->getAttribute($campo);
                if ((string) ($anterior ?? '') === (string) ($valor ?? '')) {
                    continue;
                }
                if (DatosProtegidos::decidir($orden, $campo, $usuario) === 'solicitud') {
                    DatosProtegidos::solicitar($orden, $campo, $valor, $usuario, $motivo);
                    $solicitudes++;

                    continue;
                }
                $hubo = true;
                $aplicados[] = $campo;
                OrdenEquipoCambio::create(['orden_id' => $orden->id, 'accion' => 'modificar', 'campo' => $campo,
                    'anterior' => self::texto($campo, $anterior), 'nuevo' => self::texto($campo, $valor), 'user_id' => $usuario->id, 'lote' => $lote, 'created_at' => now()]);
                $orden->setAttribute($campo, $valor);
            }
            if (! $hubo && $solicitudes > 0) {
                return $solicitudes; // nada se aplicó: todo quedó pendiente de aprobación
            }
            if (! $hubo) {
                throw ValidationException::withMessages(['equipo' => 'No cambiaste ningún dato. Si están bien, usá «Confirmar datos».']);
            }
            if ($orden->dispositivo_id === null && trim((string) $orden->equipo_no_catalogado) === '') {
                throw ValidationException::withMessages(['equipo' => 'Falta la marca y el modelo.']);
            }
            $orden->forceFill(['equipo_verificado_por' => $usuario->id, 'equipo_verificado_at' => now(), 'equipo_verificado_modo' => 'modificado'])->save();
            $orden->forceFill(['equipo_verificado_huella' => self::huella($orden)])->save();
            foreach ($aplicados as $campo) {
                DatosProtegidos::registrarAutoria($orden, $campo, $usuario);
            }
            RegistroActividad::registrar('ordenes', 'equipo_verificado', 'info', "{$usuario->name} corrigió y verificó los datos del equipo de {$orden->numero}",
                ['sujeto' => $orden, 'usuario' => $usuario]);

            return $solicitudes;
        });
    }

    /**
     * @return array{estado: string, estado_texto: string, por: ?string, fecha: ?string, cambios: list<array<string, mixed>>, revalidar: bool, datos: array<string, ?string>}
     */
    public static function paraMostrar(OrdenReparacion $orden): array
    {
        $estado = self::estado($orden);
        $migrada = Correcciones::migrada();
        $cambios = ! $migrada ? collect() : OrdenEquipoCambio::query()->with('usuario:id,name')->where('orden_id', $orden->id)->orderByDesc('id')->limit(40)->get();

        return [
            'disponible' => $migrada,
            'estado' => $estado,
            'estado_texto' => self::ESTADOS[$estado],
            'por' => $estado !== 'pendiente' ? User::query()->whereKey($orden->equipo_verificado_por)->value('name') : null,
            'fecha' => $estado !== 'pendiente' ? $orden->equipo_verificado_at?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i') : null,
            // Se había verificado, pero algún dato cambió después.
            'revalidar' => $migrada && $orden->equipo_verificado_at !== null && $estado === 'pendiente',
            'datos' => collect(self::CAMPOS)->mapWithKeys(fn ($t, $c) => [$c => self::texto($c, $orden->getAttribute($c))])->all(),
            'valores' => [
                'dispositivo_id' => $orden->dispositivo_id, 'equipo_no_catalogado' => $orden->equipo_no_catalogado, 'variante' => $orden->variante,
                'codigo_tecnico' => $orden->codigo_tecnico, 'imei1' => $orden->imei1, 'imei2' => $orden->imei2, 'serie' => $orden->serie,
                'identificacion_adicional' => $orden->identificacion_adicional,
            ],
            'cambios' => $cambios->map(fn (OrdenEquipoCambio $c) => [
                'accion' => $c->accion === 'confirmar' ? 'Confirmó los datos' : 'Modificó',
                'campo' => $c->campo ? (self::CAMPOS[$c->campo] ?? $c->campo) : null,
                'anterior' => $c->anterior, 'nuevo' => $c->nuevo, 'usuario' => $c->usuario?->name,
                'fecha' => $c->created_at?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
            ])->values()->all(),
        ];
    }

    private static function exigirAbierta(OrdenReparacion $orden): void
    {
        if (in_array($orden->estado, ['entregado', 'cancelado'], true)) {
            throw ValidationException::withMessages(['equipo' => 'La orden está cerrada: los datos del equipo ya no se modifican.']);
        }
    }

    /** @return array<string, mixed> */
    private static function normalizar(OrdenReparacion $orden, array $cambios): array
    {
        $texto = fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
        $res = [];
        foreach (array_keys(self::CAMPOS) as $c) {
            if (array_key_exists($c, $cambios)) {
                $res[$c] = $texto($cambios[$c]);
            }
        }
        foreach (['imei1', 'imei2'] as $c) {
            if (isset($res[$c])) {
                $res[$c] = preg_replace('/[\s\-]/', '', (string) $res[$c]);
                if (! preg_match('/^\d{14,16}$/', $res[$c])) {
                    throw ValidationException::withMessages([$c => 'El IMEI tiene que tener de 14 a 16 dígitos.']);
                }
            }
        }
        if (array_key_exists('variante', $res) && $res['variante'] !== null && ! in_array($res['variante'], ['4G', '5G'], true)) {
            throw ValidationException::withMessages(['variante' => 'La versión es 4G o 5G.']);
        }
        if (array_key_exists('dispositivo_id', $res) && $res['dispositivo_id'] !== null) {
            $d = Dispositivo::query()->with('codigos:id,dispositivo_id,codigo')->find((int) $res['dispositivo_id']);
            if ($d === null) {
                throw ValidationException::withMessages(['dispositivo_id' => 'Elegí un modelo del catálogo.']);
            }
            $res['dispositivo_id'] = $d->id;
            // Versión con respaldo del catálogo si el modelo la define; si no, la que confirma el técnico.
            $res['variante'] = IdentidadEquipo::variante($d) ?? ($res['variante'] ?? null);
            $codigo = $res['codigo_tecnico'] ?? ($d->id === $orden->dispositivo_id ? $orden->codigo_tecnico : null);
            if ($codigo !== null && ! $d->codigos->contains(fn ($c) => strcasecmp($c->codigo, $codigo) === 0)) {
                throw ValidationException::withMessages(['codigo_tecnico' => 'Ese código técnico no corresponde al modelo elegido.']);
            }
            $res['codigo_tecnico'] = $codigo;
        }
        foreach (['equipo_no_catalogado' => 150, 'serie' => 60, 'identificacion_adicional' => 100, 'codigo_tecnico' => 50] as $c => $max) {
            if (isset($res[$c]) && mb_strlen((string) $res[$c]) > $max) {
                throw ValidationException::withMessages([$c => "Hasta {$max} caracteres."]);
            }
        }

        return $res;
    }

    private static function texto(string $campo, mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if ($campo === 'dispositivo_id') {
            $d = Dispositivo::query()->with('marca:id,nombre')->find((int) $valor);

            return $d ? $d->nombreCompleto() : '#'.$valor;
        }

        return (string) $valor;
    }
}
