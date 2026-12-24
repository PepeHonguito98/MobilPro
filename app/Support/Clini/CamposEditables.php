<?php

namespace App\Support\Clini;

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Clientes\CategoriaCliente;
use App\Support\Clientes\Dinero;
use App\Support\Equipos\ValoresEquipo;
use App\Support\Esquema\OrdenesCompra as OrdenesCompraEsquema;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\P01v3;
use App\Support\Esquema\ProveedorFicha;
use App\Support\Finanzas\Costos;
use App\Support\Inventario\Stock;
use App\Support\Inventario\ValoresArticulo;
use App\Support\Ordenes\Pactos;
use App\Support\Ordenes\TiposEquipo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Campos que Clini puede proponer cambiar (propuesta «editar_campos», que la persona confirma). Cada entidad pide la
 * capacidad de su formulario y cada campo usa sus mismas reglas; precio y costo pasan por ValoresArticulo/ValoresEquipo,
 * la categoría del cliente por CategoriaCliente y la fecha estimada de la orden por Pactos (todos dejan su registro).
 *
 * Quedan fuera, porque tienen su propio camino: el stock (proponer_ajuste_stock, Stock::mover), el estado de la orden
 * (proponer_estado_orden, FlujoOrden), dinero, cuenta corriente y caja, la numeración, usuarios, roles y permisos.
 */
final class CamposEditables
{
    /** @var array<string, array{texto: string, capacidad: string, personal: bool}> */
    public const ENTIDADES = [
        'articulo' => ['texto' => 'artículo del inventario', 'capacidad' => 'inventario.editar', 'personal' => false],
        'equipo' => ['texto' => 'equipo a la venta', 'capacidad' => 'equipos.editar', 'personal' => false],
        'cliente' => ['texto' => 'cliente', 'capacidad' => 'clientes.editar', 'personal' => true],
        'proveedor' => ['texto' => 'proveedor', 'capacidad' => 'proveedores.editar', 'personal' => false],
        'orden' => ['texto' => 'orden', 'capacidad' => 'ordenes.editar', 'personal' => false],
        'modelo' => ['texto' => 'modelo del catálogo', 'capacidad' => 'catalogo.editar', 'personal' => false],
    ];

    /**
     * Campos de una entidad (los que la base en uso tiene).
     *
     * @return array<string, array{texto: string, tipo: 'texto'|'entero'|'booleano'|'opcion'|'dinero'|'fecha'|'fecha_hora', reglas: list<mixed>, capacidad?: string}>
     */
    public static function campos(string $entidad): array
    {
        $texto = fn (string $t, int $max) => ['texto' => $t, 'tipo' => 'texto', 'reglas' => ['nullable', 'string', 'max:'.$max]];
        $entero = fn (string $t, int $min, int $max, bool $nulo = true) => ['texto' => $t, 'tipo' => 'entero', 'reglas' => [$nulo ? 'nullable' : 'required', 'integer', 'min:'.$min, 'max:'.$max]];
        $booleano = fn (string $t) => ['texto' => $t, 'tipo' => 'booleano', 'reglas' => ['required', 'boolean']];
        $opcion = fn (string $t, array $valores, bool $nulo = true) => ['texto' => $t, 'tipo' => 'opcion', 'reglas' => [$nulo ? 'nullable' : 'required', Rule::in($valores)]];
        $dinero = fn (string $t) => ['texto' => $t, 'tipo' => 'dinero', 'reglas' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'], 'capacidad' => 'inventario.valores'];

        return match ($entidad) {
            'articulo' => array_filter([
                'stock_minimo' => $entero('Stock mínimo', 0, 100000, false),
                'color' => $texto('Color', 50),
                'calidad' => $opcion('Calidad', ArticuloInventario::CALIDADES),
                'categoria' => P01Complemento::migrada() ? $opcion('Categoría', array_keys(ArticuloInventario::CATEGORIAS)) : null,
                'con_marco' => $booleano('Con marco'),
                'activo' => $booleano('Activo'),
                'descripcion' => $texto('Descripción', 5000),
                'precio_venta' => $dinero('Precio de venta'),
                'costo' => $dinero('Costo'),
            ]),
            'equipo' => [
                'stock_minimo' => $entero('Stock mínimo', 0, 100000),
                'condicion' => $opcion('Condición', EquipoVenta::CONDICIONES),
                'ram_gb' => $entero('RAM (GB)', 1, 64),
                'almacenamiento_gb' => $entero('Almacenamiento (GB)', 1, 4096),
                'estado_fisico' => $texto('Estado físico', 120),
                'bateria_porcentaje' => $entero('Batería (%)', 0, 100),
                'accesorios' => $texto('Accesorios', 255),
                'descripcion' => $texto('Descripción', 5000),
                'observaciones' => $texto('Observaciones', 5000),
                'requiere_revision' => $booleano('A revisar'),
                'motivo_revision' => $texto('Motivo de la revisión', 255),
                'precio_venta' => $dinero('Precio de venta'),
                'costo' => $dinero('Costo'),
            ],
            'cliente' => [
                'nombre' => ['texto' => 'Nombre', 'tipo' => 'texto', 'reglas' => ['required', 'string', 'max:80']],
                'apellido' => ['texto' => 'Apellido', 'tipo' => 'texto', 'reglas' => ['required', 'string', 'max:80']],
                'fecha_nacimiento' => ['texto' => 'Fecha de nacimiento', 'tipo' => 'fecha', 'reglas' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before_or_equal:today']],
                'observaciones' => $texto('Observaciones', 5000),
                'categoria' => $opcion('Clasificación', array_keys(Cliente::CATEGORIAS), false),
            ],
            'proveedor' => array_filter([
                'nombre' => ['texto' => 'Nombre', 'tipo' => 'texto', 'reglas' => ['required', 'string', 'max:100']],
                'categoria' => OrdenesCompraEsquema::categoriaProveedores() ? $opcion('Categoría', array_keys(Proveedor::CATEGORIAS), false) : null,
                'direccion' => ProveedorFicha::migrada() ? $texto('Dirección', 200) : null,
                'localidad' => ProveedorFicha::migrada() ? $texto('Localidad', 100) : null,
                'notas' => ProveedorFicha::migrada() ? $texto('Notas', 2000) : null,
            ]),
            'orden' => [
                'fecha_estimada' => ['texto' => 'Fecha estimada de entrega', 'tipo' => 'fecha_hora', 'reglas' => ['nullable', 'date_format:Y-m-d H:i']],
            ],
            'modelo' => array_filter([
                'observaciones' => $texto('Observaciones', 5000),
                'tipo_equipo' => P01v3::migrada() ? $opcion('Tipo de equipo', array_column(TiposEquipo::lista(false), 'clave')) : null,
            ]),
            default => [],
        };
    }

    /** Capacidad para confirmar un cambio de esa entidad (null si no existe). */
    public static function capacidad(string $entidad): ?string
    {
        return self::ENTIDADES[$entidad]['capacidad'] ?? null;
    }

    /** ¿La persona puede cambiar ese campo? (la capacidad de la entidad y, si el campo pide otra, también esa) */
    public static function puede(User $u, string $entidad, string $campo): bool
    {
        $c = self::campos($entidad)[$campo] ?? null;

        return $c !== null && $u->can(self::capacidad($entidad)) && (! isset($c['capacidad']) || $u->can($c['capacidad']));
    }

    /** El registro, por su id; la orden también por su número, el proveedor por su nombre y el equipo por su modelo (si hay uno solo). */
    public static function buscar(string $entidad, string $referencia): ?Model
    {
        $referencia = trim($referencia);
        $unico = fn ($consulta) => ($r = $consulta->limit(2)->get())->count() === 1 ? $r->first() : null;
        if ($entidad === 'orden') {
            return $referencia === '' ? null : $unico(OrdenReparacion::query()->buscar($referencia, 'orden'));
        }
        if ($entidad === 'proveedor' && $referencia !== '' && ! ctype_digit($referencia)) {
            return $unico(Proveedor::query()->whereRaw('UPPER(nombre) = ?', [mb_strtoupper(preg_replace('/\s+/u', ' ', $referencia))]));
        }
        if ($entidad === 'equipo' && $referencia !== '' && ! ctype_digit($referencia)) {
            return $unico(EquipoVenta::query()->whereHas('dispositivo', fn ($q) => $q->buscar($referencia)));
        }
        $modelo = match ($entidad) {
            'articulo' => ArticuloInventario::class, 'equipo' => EquipoVenta::class, 'cliente' => Cliente::class,
            'proveedor' => Proveedor::class, 'modelo' => Dispositivo::class, default => null,
        };

        return $modelo !== null && ctype_digit($referencia) ? $modelo::query()->find((int) $referencia) : null;
    }

    /** Nombre del registro, para el resumen de la propuesta. */
    public static function nombre(string $entidad, Model $m): string
    {
        return match ($entidad) {
            'articulo', 'equipo' => Stock::nombre($m),
            'cliente' => $m->nombreCompleto(),
            'proveedor' => (string) $m->nombre,
            'orden' => (string) $m->numero,
            'modelo' => Dispositivo::nombreVisible($m->marca?->nombre, $m->modelo),
            default => '#'.$m->getKey(),
        };
    }

    /** Valor actual, en la misma forma que normalizar(): texto, '1'/'0' o null. */
    public static function actual(string $entidad, Model $m, string $campo): ?string
    {
        $tipo = self::campos($entidad)[$campo]['tipo'] ?? 'texto';
        if ($campo === 'costo') {
            $costo = $entidad === 'equipo' ? Costos::actual('equipo', $m->getKey()) : (ValoresArticulo::edicion([$m->getKey()])[$m->getKey()]['costo_valor'] ?? null);

            return $costo === null ? null : Dinero::normalizar((string) $costo);
        }
        $crudo = $m->getRawOriginal($campo);

        return match (true) {
            $crudo === null => null,
            $tipo === 'booleano' => $crudo ? '1' : '0',
            $tipo === 'dinero' => Dinero::normalizar((string) $crudo),
            $tipo === 'fecha' => substr((string) $crudo, 0, 10),
            $tipo === 'fecha_hora' => substr(str_replace('T', ' ', (string) $crudo), 0, 16),
            $tipo === 'entero' => (string) (int) $crudo,
            default => (string) $crudo,
        };
    }

    /**
     * Valida el valor nuevo con las reglas del formulario y lo deja en la forma de actual().
     *
     * @throws ValidationException
     */
    public static function normalizar(string $entidad, Model $m, string $campo, mixed $valor): ?string
    {
        $c = self::campos($entidad)[$campo] ?? throw ValidationException::withMessages([$campo => "El campo «{$campo}» no se puede cambiar desde acá."]);
        $v = is_string($valor) ? trim(preg_replace('/\s+/u', ' ', $valor)) : $valor;
        if ($v === '' || $v === null) {
            $v = null;
        } else {
            $v = match ($c['tipo']) {
                'booleano' => filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (in_array(mb_strtolower((string) $v), ['si', 'sí'], true) ? true : $v),
                'dinero' => Dinero::desdeEntrada((string) $v) ?? $v,
                'fecha_hora' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? $v.' 00:00' : str_replace('T', ' ', (string) $v),
                'entero' => is_numeric($v) && (string) (int) $v === (string) $v ? (int) $v : $v,
                default => $v,
            };
        }
        if ($entidad === 'articulo' && $campo === 'color') {
            $v = ArticuloInventario::normalizarColor(is_string($v) ? $v : null); // «negro» es el de siempre: queda vacío
        }
        if ($entidad === 'proveedor' && $campo === 'nombre' && is_string($v)) {
            $v = mb_strtoupper($v);
        }
        $reglas = $c['reglas'];
        if ($entidad === 'proveedor' && $campo === 'nombre') {
            $reglas[] = Rule::unique('proveedores', 'nombre')->ignore($m->getKey());
        }
        Validator::make([$campo => $v], [$campo => $reglas], [], [$campo => mb_strtolower($c['texto'])])->validate();

        return match (true) {
            $v === null => null,
            is_bool($v) => $v ? '1' : '0',
            default => (string) $v,
        };
    }

    /** Valor para mostrar en el resumen. */
    public static function mostrar(string $entidad, string $campo, ?string $valor): string
    {
        $tipo = self::campos($entidad)[$campo]['tipo'] ?? 'texto';

        return match (true) {
            $valor === null => 'vacío',
            $tipo === 'booleano' => $valor === '1' ? 'sí' : 'no',
            $tipo === 'dinero' => '$'.$valor,
            default => "«{$valor}»",
        };
    }

    /**
     * Aplica los cambios ya confirmados, cada uno por su servicio. Lo llama Propuestas, dentro de su transacción.
     *
     * @param  array<string, ?string>  $cambios  campo => valor normalizado
     */
    public static function aplicar(string $entidad, Model $m, array $cambios, User $u, ?string $motivo): void
    {
        $directos = [];
        foreach ($cambios as $campo => $valor) {
            $tipo = self::campos($entidad)[$campo]['tipo'];
            match (true) {
                $entidad === 'articulo' && $campo === 'precio_venta' => ValoresArticulo::precio($m, $valor, $u),
                $entidad === 'articulo' && $campo === 'costo' => ValoresArticulo::costo($m, $valor, $u),
                $entidad === 'equipo' && $campo === 'precio_venta' => ValoresEquipo::precio($m, $valor, $u),
                $entidad === 'equipo' && $campo === 'costo' => ValoresEquipo::costo($m, $valor, $u),
                $entidad === 'cliente' && $campo === 'categoria' => CategoriaCliente::cambiar($m, (string) $valor, $u, $motivo),
                $entidad === 'orden' && $campo === 'fecha_estimada' => Pactos::actualizar($m, ['fecha_estimada' => $valor === null ? null : $valor.':00'], $u, null, $motivo),
                default => $directos[$campo] = match ($tipo) {
                    'booleano' => $valor === '1',
                    'entero' => $valor === null ? null : (int) $valor,
                    default => $valor,
                },
            };
        }
        if ($directos === []) {
            return;
        }
        $m->refresh()->forceFill($directos);
        if ($entidad === 'equipo') {
            if (! $m->requiere_revision) {
                $m->motivo_revision = null;
            }
            // Una variante no se repite (la misma regla que el formulario).
            $igual = EquipoVenta::varianteExistente($m->dispositivo_id, $m->condicion, $m->almacenamiento_gb, $m->ram_gb, $m->id);
            if ($igual) {
                throw ValidationException::withMessages(['propuesta' => "Ya existe esa variante (equipo #{$igual->id}): conviene editar esa."]);
            }
        }
        $m->save();
    }
}
