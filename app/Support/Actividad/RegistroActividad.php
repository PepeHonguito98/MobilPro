<?php

namespace App\Support\Actividad;

use App\Models\Actividad;
use App\Models\ArticuloInventario;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\User;
use App\Support\Inventario\Stock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Registro de actividad y alertas (etapa 14).
 *
 * - Se llama desde los mismos servicios que usan las pantallas y el simulador
 *   (RegistroOrden, FlujoOrden, RegistroVentas, TallerOrden, movimientos de stock), así
 *   que todo evento corresponde a una operación que de verdad pasó. Si la operación se
 *   deshace (transacción revertida), el evento también.
 * - Usa la conexión por defecto: en modo simulación queda en la base demo.
 * - Nunca guarda contraseñas, PIN, patrones ni datos de pago sensibles: solo títulos y
 *   descripciones cortas pensadas para mostrarse.
 * - Las alertas con "clave" no se duplican mientras siguen vigentes (por ejemplo, el
 *   stock bajo de un módulo); al resolverse, la clave se libera.
 */
final class RegistroActividad
{
    /** Lo pone el simulador mientras ejecuta un paso: los eventos quedan marcados. */
    private static bool $simulando = false;

    /** Mientras se cargan los datos iniciales de la demo no se registra actividad. */
    private static bool $silencio = false;

    /**
     * @template T
     *
     * @param  callable(): T  $accion
     * @return T
     */
    public static function sinRegistro(callable $accion): mixed
    {
        $anterior = self::$silencio;
        self::$silencio = true;
        try {
            return $accion();
        } finally {
            self::$silencio = $anterior;
        }
    }

    /** Se están cargando los datos iniciales de la demo (tampoco se generan notificaciones). */
    public static function silenciado(): bool
    {
        return self::$silencio;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $accion
     * @return T
     */
    public static function comoSimulacion(callable $accion): mixed
    {
        $anterior = self::$simulando;
        self::$simulando = true;
        try {
            return $accion();
        } finally {
            self::$simulando = $anterior;
        }
    }

    /**
     * @param  array{descripcion?: ?string, sujeto?: ?Model, usuario?: ?User, clave?: ?string, solo_admin?: bool}  $extra
     */
    public static function registrar(string $modulo, string $accion, string $nivel, string $titulo, array $extra = []): ?Actividad
    {
        if (self::$silencio) {
            return null;
        }
        $usuario = $extra['usuario'] ?? Auth::user();
        $sujeto = $extra['sujeto'] ?? null;
        $datos = [
            'user_id' => $usuario?->id,
            'actor' => $usuario?->name,
            'modulo' => $modulo,
            'accion' => $accion,
            'nivel' => array_key_exists($nivel, Actividad::NIVELES) ? $nivel : 'info',
            'titulo' => Str::limit($titulo, 155),
            'descripcion' => isset($extra['descripcion']) ? Str::limit((string) $extra['descripcion'], 250) : null,
            'sujeto_type' => $sujeto?->getMorphClass(),
            'sujeto_id' => $sujeto?->getKey(),
            'simulada' => self::$simulando,
            'solo_admin' => (bool) ($extra['solo_admin'] ?? false),
            'created_at' => now(),
        ];

        $clave = $extra['clave'] ?? null;
        if ($clave !== null) {
            // Alerta vigente: si ya existe, no se repite.
            if (Actividad::query()->where('clave', $clave)->exists()) {
                return null;
            }
            $datos['clave'] = Str::limit($clave, 118, '');
        }

        return Actividad::query()->create($datos);
    }

    /** Libera las alertas vigentes que empiezan con un prefijo (se resolvieron). */
    public static function resolver(string $prefijo): void
    {
        Actividad::query()->where('clave', 'like', $prefijo.'%')->update(['clave' => null]);
    }

    /**
     * Movimiento de stock (cualquiera: venta, reparación, mercadería, ajuste o cambio
     * desde el formulario). Registra los movimientos que interesan por sí mismos y
     * controla el stock bajo / sin stock.
     */
    public static function movimientoStock(InventarioMovimiento $m): void
    {
        if (self::$silencio) {
            return;
        }
        $item = $m->inventariable_type === 'equipo' ? EquipoVenta::query()->find($m->inventariable_id) : ArticuloInventario::query()->find($m->inventariable_id);
        if ($item === null) {
            return;
        }
        $nombre = Stock::nombre($item);
        $usuario = $m->user_id ? User::query()->find($m->user_id) : null;
        $tipo = InventarioMovimiento::TIPOS[$m->tipo] ?? $m->tipo;
        $cambio = ($m->stock_anterior ?? '—').' → '.$m->stock_posterior;

        $relevante = match ($m->tipo) {
            'ingreso_mercaderia' => ['mercaderia_ingresada', 'Ingresó mercadería', 'info'],
            'ajuste_manual' => ['stock_ajustado', 'Ajuste de stock', 'info'],
            'recuento' => ['stock_recontado', 'Ajuste por recuento de stock', 'info'],
            'uso_reparacion' => ['modulo_usado', 'Se usó un módulo en una reparación', 'info'],
            default => null,
        };
        if ($relevante !== null) {
            self::registrar('inventario', $relevante[0], $relevante[2], $relevante[1], [
                'descripcion' => "{$nombre} — {$tipo}: ".($m->cantidad > 0 ? '+' : '').$m->cantidad." (stock {$cambio})",
                'sujeto' => $item,
                'usuario' => $usuario,
            ]);
        }

        self::controlarStock($item, $nombre, $usuario);
    }

    /** Alerta de stock bajo o sin stock, sin duplicar mientras siga así. */
    public static function controlarStock(ArticuloInventario|EquipoVenta $item, ?string $nombre = null, ?User $usuario = null): void
    {
        $stock = $item->stock;
        if ($stock === null || ($item instanceof ArticuloInventario && ! $item->activo)) {
            return;
        }
        $nombre ??= Stock::nombre($item);
        $base = $item->getMorphClass().':'.$item->getKey();
        $minimo = (int) ($item->stock_minimo ?? 0);

        if ((int) $stock === 0) {
            self::registrar('inventario', 'sin_stock', 'advertencia', 'Producto sin stock', [
                'descripcion' => $nombre, 'sujeto' => $item, 'usuario' => $usuario, 'clave' => "sin_stock:{$base}",
            ]);

            return;
        }
        self::resolver("sin_stock:{$base}");

        if ($minimo > 0 && (int) $stock <= $minimo) {
            self::registrar('inventario', 'stock_bajo', 'advertencia', 'Stock bajo', [
                'descripcion' => "{$nombre} — quedan {$stock} (mínimo {$minimo})", 'sujeto' => $item, 'usuario' => $usuario, 'clave' => "stock_bajo:{$base}",
            ]);

            return;
        }
        self::resolver("stock_bajo:{$base}");
    }

    /**
     * Error inesperado en una pantalla del panel. Se guarda sin detalles técnicos (esos
     * quedan en el log) y como mucho uno por pantalla y minuto.
     */
    public static function error(string $pantalla): void
    {
        try {
            DB::transaction(fn () => self::registrar('sistema', 'error', 'error', 'Error en una operación', [
                'descripcion' => "Falló una operación en {$pantalla}. El detalle quedó en el registro del sistema.",
                'clave' => 'error:'.$pantalla.':'.now()->format('YmdHi'),
            ]));
        } catch (Throwable $e) {
            Log::warning('No se pudo registrar el error en la actividad: '.$e->getMessage());
        }
    }
}
