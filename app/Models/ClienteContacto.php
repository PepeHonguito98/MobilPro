<?php

namespace App\Models;

use App\Support\Clientes\Telefonos;
use App\Support\Esquema\Correcciones;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Medio de contacto de un cliente (teléfono, WhatsApp, correo, redes…).
 *
 * El valor se guarda tal como se cargó: las acciones (llamar, abrir WhatsApp…) se
 * calculan al mostrarlo y nunca reescriben el número. Como máximo un contacto
 * principal por cliente (índice único parcial; ver ClienteContactos).
 *
 * @property int $id
 * @property int $cliente_id
 * @property string $tipo
 * @property string $valor
 * @property string|null $etiqueta
 * @property bool $principal
 * @property string|null $observaciones
 * @property string|null $valor_normalizado formato internacional (+5492616350112), sin tocar valor
 * @property string|null $normalizacion valido | incompleto | invalido | manual
 */
class ClienteContacto extends Model
{
    protected $table = 'cliente_contactos';

    public const TIPOS = [
        'telefono' => 'Teléfono',
        'whatsapp' => 'WhatsApp',
        'email' => 'Correo electrónico',
        'instagram' => 'Instagram',
        'facebook' => 'Facebook',
        'red_social' => 'Otra red social',
        'otro' => 'Otro',
    ];

    protected $fillable = ['tipo', 'valor', 'etiqueta', 'principal', 'observaciones'];

    protected function casts(): array
    {
        return ['principal' => 'boolean'];
    }

    /** Corrección manual del número internacional (casos especiales); no se guarda en una columna propia. */
    public ?string $numeroManual = null;

    protected static function booted(): void
    {
        // El número normalizado se recalcula cada vez que cambia el valor (o se corrige a mano).
        static::saving(function (ClienteContacto $c) {
            if (! in_array($c->tipo, ['telefono', 'whatsapp'], true)) {
                if (Correcciones::migrada($c->getConnectionName())) {
                    $c->valor_normalizado = null;
                    $c->normalizacion = null;
                }

                return;
            }
            if (! Correcciones::migrada($c->getConnectionName())) {
                return;
            }
            if ($c->numeroManual !== null && ($manual = Telefonos::manualValido($c->numeroManual)) !== null) {
                $c->valor_normalizado = $manual;
                $c->normalizacion = 'manual';
            } elseif ($c->isDirty(['valor', 'tipo']) || $c->normalizacion === null) {
                $n = Telefonos::normalizar($c->valor, null, $c->tipo === 'whatsapp' ? true : null);
                $c->valor_normalizado = $n['normalizado'];
                $c->normalizacion = $n['estado'];
            }
        });
    }

    /**
     * Normalización vigente: la guardada o, para contactos anteriores a la corrección, la
     * calculada al vuelo (sin escribir nada).
     *
     * @return array{normalizado: ?string, estado: ?string, mensaje: ?string}
     */
    public function normalizacion(): array
    {
        if (! in_array($this->tipo, ['telefono', 'whatsapp'], true)) {
            return ['normalizado' => null, 'estado' => null, 'mensaje' => null];
        }
        if (($this->attributes['normalizacion'] ?? null) === 'manual' || (($this->attributes['normalizacion'] ?? null) === 'valido' && ($this->attributes['valor_normalizado'] ?? null))) {
            return ['normalizado' => $this->attributes['valor_normalizado'], 'estado' => $this->attributes['normalizacion'], 'mensaje' => null];
        }
        $n = Telefonos::normalizar($this->valor, null, $this->tipo === 'whatsapp' ? true : null);

        return ['normalizado' => $n['normalizado'], 'estado' => $n['estado'], 'mensaje' => $n['mensaje']];
    }

    /** Número internacional válido para WhatsApp y llamadas (+549…), o null. */
    public function numeroNormalizado(): ?string
    {
        return $this->normalizacion()['normalizado'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /**
     * Error de validación del valor según el tipo, o null si es válido.
     * Teléfono y WhatsApp: solo números, espacios, +, guiones, puntos y paréntesis (6 a 15 dígitos).
     */
    public static function errorDeValor(?string $tipo, ?string $valor, ?string $manual = null): ?string
    {
        $valor = trim((string) $valor);
        if ($valor === '') {
            return 'Escribí el dato de contacto.';
        }
        // Números: con dígitos de más o caracteres raros se rechazan; un WhatsApp tiene que
        // quedar con un número completo (o corregido a mano) para poder abrir la conversación.
        if (in_array($tipo, ['telefono', 'whatsapp'], true) && preg_match('/^\+?[\d\s().\-]+$/', $valor) && ($manual === null || trim($manual) === '')) {
            $n = Telefonos::normalizar($valor);
            if ($n['estado'] === 'invalido' || ($tipo === 'whatsapp' && $n['estado'] !== 'valido')) {
                return $n['mensaje'] ?? 'El número no es válido.';
            }
        }

        return match ($tipo) {
            'telefono', 'whatsapp' => preg_match('/^\+?[\d\s().\-]+$/', $valor) && self::cantidadDigitos($valor) >= 6 && self::cantidadDigitos($valor) <= 15
                ? null : 'El número solo puede tener dígitos, espacios, +, guiones o paréntesis (de 6 a 15 dígitos).',
            'email' => filter_var($valor, FILTER_VALIDATE_EMAIL) ? null : 'El correo electrónico no es válido.',
            default => null,
        };
    }

    /**
     * Acciones directas posibles para este contacto: [['tipo', 'texto', 'url'], …].
     * Solo se ofrecen cuando hay datos suficientes; si no, el contacto se muestra sin acción.
     */
    public function acciones(): array
    {
        $valor = trim($this->valor);
        $acciones = [];

        if (in_array($this->tipo, ['telefono', 'whatsapp'], true)) {
            // WhatsApp solo con un número válido normalizado: el enlace abre la conversación directa.
            $normalizado = $this->numeroNormalizado();
            if ($this->tipo === 'whatsapp' && ($wa = Telefonos::whatsapp($normalizado)) !== null) {
                $acciones[] = ['tipo' => 'whatsapp', 'texto' => 'Abrir WhatsApp', 'url' => $wa];
            }
            if ($normalizado !== null) {
                $acciones[] = ['tipo' => 'llamar', 'texto' => 'Llamar', 'url' => 'tel:'.$normalizado];
            } else {
                $digitos = preg_replace('/\D/', '', $valor);
                if (strlen($digitos) >= 6 && strlen($digitos) <= 15) {
                    $acciones[] = ['tipo' => 'llamar', 'texto' => 'Llamar', 'url' => 'tel:'.(str_starts_with($valor, '+') ? '+' : '').$digitos];
                }
            }
        } elseif ($this->tipo === 'email' && filter_var($valor, FILTER_VALIDATE_EMAIL)) {
            $acciones[] = ['tipo' => 'email', 'texto' => 'Enviar correo', 'url' => 'mailto:'.$valor];
        } elseif (($url = $this->enlace($valor)) !== null) {
            $acciones[] = ['tipo' => 'enlace', 'texto' => 'Abrir', 'url' => $url];
        }

        return $acciones;
    }

    /** Aviso cuando el número no se pudo normalizar (incompleto o no válido): sin enlace de WhatsApp. */
    public function aviso(): ?string
    {
        if (! in_array($this->tipo, ['telefono', 'whatsapp'], true)) {
            return null;
        }
        $n = $this->normalizacion();
        if ($n['normalizado'] !== null) {
            return null;
        }
        $motivo = $n['mensaje'] ?? 'El número no es válido.';

        return $this->tipo === 'whatsapp'
            ? $motivo.' Hasta corregirlo no se puede abrir WhatsApp.'
            : $motivo;
    }

    /**
     * Número en formato internacional para wa.me (solo dígitos, con código de país), o null.
     * Solo si el número YA trae el código de país (+54… o 0054…): no se inventan prefijos.
     * Para contactos guardados usar numeroNormalizado(), que aplica las reglas de Ajustes.
     */
    public static function numeroInternacional(string $valor): ?string
    {
        $valor = trim($valor);
        if (! preg_match('/^(\+|00)/', $valor)) {
            return null;
        }
        $digitos = preg_replace('/\D/', '', $valor);
        if (str_starts_with($valor, '00')) {
            $digitos = substr($digitos, 2);
        }

        return strlen($digitos) >= 8 && strlen($digitos) <= 15 && $digitos[0] !== '0' ? $digitos : null;
    }

    /** Enlace de redes u otros: la URL guardada (http/https) o, en Instagram, el usuario (@usuario). */
    private function enlace(string $valor): ?string
    {
        if (preg_match('#^https?://#i', $valor) && filter_var($valor, FILTER_VALIDATE_URL)) {
            return $valor;
        }
        if (preg_match('/^www\.[^\s]+\.[^\s]+$/i', $valor) && filter_var('https://'.$valor, FILTER_VALIDATE_URL)) {
            return 'https://'.$valor;
        }
        if ($this->tipo === 'instagram' && preg_match('/^@?([A-Za-z0-9._]{1,30})$/', $valor, $m)) {
            return "https://www.instagram.com/{$m[1]}/";
        }

        return null;
    }

    private static function cantidadDigitos(string $valor): int
    {
        return strlen(preg_replace('/\D/', '', $valor));
    }
}
