<?php

namespace App\Support\Tesoreria;

use App\Models\ArticuloInventario;
use App\Models\CuentaFinanciera;
use App\Models\MedioPago;
use App\Models\User;
use App\Models\Venta;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\CuentaPorCategoria as Esquema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cuenta preferida para cobrar cada categoría del inventario con cada medio de pago (decisión del propietario, enero de
 * 2027): por ejemplo, los módulos cobrados en efectivo van a «Efectivo módulos» y por transferencia a «Transferencias
 * módulos». Solo en las ventas.
 *
 * - Se usa solo cuando la línea de pago no eligió una cuenta a mano (la elegida siempre se respeta).
 * - Una venta que mezcla categorías reparte cada pago según el importe de cada categoría; lo que no tiene cuenta
 *   configurada (otras categorías, equipos, líneas «Otro») va a la cuenta por defecto del medio, como hasta ahora.
 * - Cada parte se registra como un pago propio (RegistroVentas::guardarPago), así cada una tiene su movimiento de caja.
 */
final class CuentasPorCategoria
{
    /** Categoría de los artículos viejos sin categoría (como en la ficha del artículo). */
    private const SIN_CATEGORIA = 'modulo';

    /**
     * Lo configurado, para la pantalla de Cuentas: por categoría, la cuenta de cada medio (null = la del medio).
     *
     * @return list<array{categoria: string, texto: string, medios: array<string, ?int>}>
     */
    public static function configuracion(): array
    {
        if (! Esquema::migrada()) {
            return [];
        }
        $filas = DB::table('categoria_cuenta')->get(['categoria', 'medio', 'cuenta_financiera_id']);

        return collect(ArticuloInventario::CATEGORIAS)->map(fn (string $texto, string $categoria) => [
            'categoria' => $categoria, 'texto' => $texto,
            'medios' => $filas->where('categoria', $categoria)->mapWithKeys(fn ($f) => [$f->medio => (int) $f->cuenta_financiera_id])->all(),
        ])->values()->all();
    }

    /**
     * Medios de pago con alguna categoría que cobra en otra cuenta: en la venta, la cuenta sin elegir se lee «según lo
     * que se vende» en lugar de la cuenta por defecto.
     *
     * @return list<string>
     */
    public static function medios(): array
    {
        if (! Esquema::migrada()) {
            return [];
        }

        return DB::table('categoria_cuenta as cc')->join('cuentas_financieras as c', 'c.id', '=', 'cc.cuenta_financiera_id')
            ->where('c.activa', true)->distinct()->orderBy('cc.medio')->pluck('cc.medio')->all();
    }

    /** Guarda (o quita, con null) la cuenta de una categoría para un medio. */
    public static function asignar(string $categoria, string $medio, ?int $cuentaId, User $usuario): void
    {
        Esquema::exigir();
        if (! array_key_exists($categoria, ArticuloInventario::CATEGORIAS)) {
            throw ValidationException::withMessages(['categoria' => 'Elegí una categoría del inventario.']);
        }
        if (! in_array($medio, MedioPago::claves(), true)) {
            throw ValidationException::withMessages(['medio' => 'Elegí un medio de pago válido.']);
        }
        $nombre = ArticuloInventario::CATEGORIAS[$categoria];
        if ($cuentaId === null) {
            DB::table('categoria_cuenta')->where('categoria', $categoria)->where('medio', $medio)->delete();
            self::registrar("Cobros de {$nombre} con «".MedioPago::nombre($medio).'»: vuelven a la cuenta por defecto del medio', $usuario);

            return;
        }
        $c = CuentaFinanciera::query()->where('activa', true)->find($cuentaId);
        if ($c === null || $c->medio !== $medio) {
            throw ValidationException::withMessages(['cuenta_id' => 'Elegí una cuenta activa que opere con ese medio de pago.']);
        }
        if (Cuentas::enDivisa($c)) {
            throw ValidationException::withMessages(['cuenta_id' => "La cuenta «{$c->nombre}» es en {$c->moneda}: los cobros van a una cuenta en pesos."]);
        }
        DB::table('categoria_cuenta')->upsert([['categoria' => $categoria, 'medio' => $medio, 'cuenta_financiera_id' => $c->id, 'created_at' => now(), 'updated_at' => now()]],
            ['categoria', 'medio'], ['cuenta_financiera_id', 'updated_at']);
        self::registrar("Cobros de {$nombre} con «".MedioPago::nombre($medio)."»: a la cuenta «{$c->nombre}»", $usuario);
    }

    /**
     * Cómo se reparte un pago de la venta entre cuentas: lista de partes con su cuenta (null = la por defecto del medio)
     * y su importe. Las partes suman exactamente el importe. Sin nada configurado que aplique, una sola parte sin cuenta.
     *
     * @return list<array{cuenta: ?int, importe: string}>
     */
    public static function repartir(Venta $venta, string $medio, string $importe): array
    {
        $sola = [['cuenta' => null, 'importe' => $importe]];
        if (! Esquema::migrada() || ! Dinero::esPositivo($importe)) {
            return $sola;
        }
        // Cuenta de cada categoría para este medio (solo cuentas activas).
        $cuentas = DB::table('categoria_cuenta as cc')->join('cuentas_financieras as c', 'c.id', '=', 'cc.cuenta_financiera_id')
            ->where('cc.medio', $medio)->where('c.activa', true)->pluck('c.id', 'cc.categoria')->map(fn ($id) => (int) $id);
        if ($cuentas->isEmpty()) {
            return $sola;
        }

        // Importe de la venta por cuenta (0 = la por defecto del medio).
        $detalles = $venta->detalles()->get(['producto_tipo', 'producto_id', 'subtotal']);
        $categorias = ArticuloInventario::query()->whereIn('id', $detalles->where('producto_tipo', 'articulo')->pluck('producto_id')->filter()->unique())
            ->pluck('categoria', 'id');
        $bases = [];
        foreach ($detalles as $d) {
            $categoria = $d->producto_tipo === 'articulo' ? ($categorias[$d->producto_id] ?? null) ?? self::SIN_CATEGORIA : null;
            $clave = $categoria !== null ? ($cuentas[$categoria] ?? 0) : 0;
            $bases[$clave] = Dinero::sumar($bases[$clave] ?? '0.00', Dinero::normalizar((string) $d->getRawOriginal('subtotal')));
        }
        $total = array_reduce($bases, fn (string $s, string $b) => Dinero::sumar($s, $b), '0.00');
        if (! Dinero::esPositivo($total) || array_keys(array_filter($bases, fn (string $b) => Dinero::esPositivo($b))) === [0]) {
            return $sola;
        }

        // Proporcional; el redondeo lo absorbe la parte mayor para que la suma sea exacta.
        $partes = [];
        foreach ($bases as $clave => $base) {
            if (Dinero::esPositivo($base)) {
                $partes[$clave] = Dinero::prorratear($importe, $base, $total);
            }
        }
        $diferencia = Dinero::restar($importe, array_reduce($partes, fn (string $s, string $p) => Dinero::sumar($s, $p), '0.00'));
        if (Dinero::comparar($diferencia, '0') !== 0) {
            $mayor = collect($partes)->sort(fn (string $a, string $b) => Dinero::comparar($b, $a))->keys()->first();
            $partes[$mayor] = Dinero::sumar($partes[$mayor], $diferencia);
        }

        return collect($partes)->filter(fn (string $p) => Dinero::esPositivo($p))
            ->map(fn (string $p, int $clave) => ['cuenta' => $clave === 0 ? null : $clave, 'importe' => $p])->values()->all();
    }

    private static function registrar(string $texto, User $usuario): void
    {
        RegistroActividad::registrar('sistema', 'categoria_cuenta_asignada', 'info', $texto, ['usuario' => $usuario, 'solo_admin' => true]);
    }
}
