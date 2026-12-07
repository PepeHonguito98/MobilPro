<?php

namespace App\Support\Demo;

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\TipoTrabajo;
use App\Support\Clientes\Contactos;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Datos ficticios para la base de demostración (seed y simulador). Solo se usa con la
 * conexión "demo" activa.
 *
 * - Nombres y apellidos frecuentes combinados: no corresponden a personas reales.
 * - Teléfonos +54 9 11 0000-xxxx (la característica 0000 no se asigna).
 * - Correos en example.com (dominio reservado para ejemplos).
 * - DNI desde 99.000.000 (rango no asignado).
 * - Equipos: modelos reales del catálogo que tienen módulos compatibles en la copia
 *   del inventario, para que el uso de repuestos sea coherente. No crea marcas ni
 *   dispositivos.
 */
final class GeneradorDemo
{
    public const NOMBRES = ['Lucía', 'Martín', 'Carla', 'Diego', 'Valeria', 'Julián', 'Sofía', 'Nicolás', 'Paula', 'Tomás',
        'Camila', 'Federico', 'Agustina', 'Matías', 'Florencia', 'Santiago', 'Micaela', 'Gonzalo', 'Rocío', 'Facundo',
        'Belén', 'Ezequiel', 'Antonella', 'Leandro', 'Milagros', 'Ramiro', 'Jimena', 'Franco', 'Daniela', 'Hernán'];

    public const APELLIDOS = ['Fernández', 'Sosa', 'Benítez', 'Romero', 'Acosta', 'Medina', 'Herrera', 'Castro', 'Ríos', 'Vega',
        'Giménez', 'Molina', 'Ortiz', 'Silva', 'Torres', 'Díaz', 'Ruiz', 'Álvarez', 'Pereyra', 'Luna',
        'Cabrera', 'Ferreyra', 'Godoy', 'Aguirre', 'Peralta', 'Ledesma', 'Navarro', 'Quiroga', 'Correa', 'Juárez'];

    /** Falla declarada, diagnóstico y conceptos de la cotización según el tipo de trabajo. */
    public const TRABAJOS = [
        'Cambio de módulo / pantalla' => [
            'fallas' => ['Pantalla rota tras una caída.', 'Líneas verdes en la pantalla.', 'El táctil no responde en la parte inferior.', 'Pantalla negra, pero suena y vibra.'],
            'diagnostico' => 'Módulo dañado (vidrio y display). Se recomienda reemplazo completo.',
            'repuesto' => true, 'mano_obra' => '15000.00', 'precio_repuesto' => '45000.00',
        ],
        'Cambio de batería' => [
            'fallas' => ['La batería dura muy poco.', 'Se apaga solo con 30 % de carga.', 'La batería está hinchada.'],
            'diagnostico' => 'Batería degradada (capacidad baja). Reemplazo recomendado.',
            'repuesto' => false, 'mano_obra' => '12000.00', 'precio_repuesto' => '22000.00',
        ],
        'Reparación de pin de carga' => [
            'fallas' => ['No carga; hay que mover el cable.', 'Carga muy lento.', 'No reconoce el cargador.'],
            'diagnostico' => 'Pin de carga con desgaste y suciedad. Se reemplaza la placa de carga.',
            'repuesto' => false, 'mano_obra' => '10000.00', 'precio_repuesto' => '12000.00',
        ],
        'Reparación de cámaras' => [
            'fallas' => ['Cámara trasera borrosa.', 'La cámara frontal no abre.'],
            'diagnostico' => 'Lente de cámara trasera rayado. Se reemplaza el vidrio de cámara.',
            'repuesto' => false, 'mano_obra' => '9000.00', 'precio_repuesto' => '8000.00',
        ],
        'Reparación de audio' => [
            'fallas' => ['No se escucha en las llamadas.', 'El parlante hace ruido.', 'No toma el micrófono.'],
            'diagnostico' => 'Auricular obstruido. Limpieza y reemplazo de la malla.',
            'repuesto' => false, 'mano_obra' => '8000.00', 'precio_repuesto' => '6000.00',
        ],
        'Reparación de botones' => [
            'fallas' => ['Botón de encendido trabado.', 'No funcionan las teclas de volumen.'],
            'diagnostico' => 'Flex de botones dañado. Se reemplaza.',
            'repuesto' => false, 'mano_obra' => '9000.00', 'precio_repuesto' => '7000.00',
        ],
        'Problema de señal o conectividad' => [
            'fallas' => ['No reconoce el chip.', 'Se corta el Wi-Fi.'],
            'diagnostico' => 'Bandeja SIM deformada. Se reemplaza.',
            'repuesto' => false, 'mano_obra' => '7000.00', 'precio_repuesto' => '4000.00',
        ],
        'Daño por humedad' => [
            'fallas' => ['Se mojó; enciende con intermitencias.', 'Cayó al agua y no enciende.'],
            'diagnostico' => 'Óxido en la placa. Limpieza por ultrasonido y control.',
            'repuesto' => false, 'mano_obra' => '20000.00', 'precio_repuesto' => '0.00',
        ],
        'Problema de software' => [
            'fallas' => ['Se reinicia solo.', 'Queda en el logo al encender.'],
            'diagnostico' => 'Sistema dañado. Reinstalación del firmware oficial (con respaldo si es posible).',
            'repuesto' => false, 'mano_obra' => '12000.00', 'precio_repuesto' => '0.00',
        ],
        'Mantenimiento' => [
            'fallas' => ['Limpieza general y revisión.'],
            'diagnostico' => 'Equipo en buen estado. Limpieza de conectores y revisión general.',
            'repuesto' => false, 'mano_obra' => '6000.00', 'precio_repuesto' => '0.00',
        ],
    ];

    public const COLORES = ['Negro', 'Azul', 'Blanco', 'Verde', 'Gris', 'Violeta'];

    private Randomizer $azar;

    public function __construct(int $semilla)
    {
        $this->azar = new Randomizer(new Mt19937($semilla));
    }

    public static function exigirDemo(): void
    {
        if (! ModoDemo::activo()) {
            throw new RuntimeException('Los datos ficticios solo se generan en la base de demostración.');
        }
    }

    public function entero(int $min, int $max): int
    {
        return $this->azar->getInt($min, $max);
    }

    public function probabilidad(int $porcentaje): bool
    {
        return $this->azar->getInt(1, 100) <= $porcentaje;
    }

    /** @template T @param array<T> $lista @return T */
    public function elegir(array $lista): mixed
    {
        $lista = array_values($lista);

        return $lista[$this->azar->getInt(0, count($lista) - 1)];
    }

    /** Elige una clave según pesos: ['a' => 30, 'b' => 70]. */
    public function ponderado(array $pesos): string
    {
        $total = array_sum($pesos);
        $tirada = $this->azar->getInt(1, max(1, $total));
        foreach ($pesos as $clave => $peso) {
            $tirada -= $peso;
            if ($tirada <= 0) {
                return (string) $clave;
            }
        }

        return (string) array_key_first($pesos);
    }

    /**
     * Crea un cliente ficticio número $n (1, 2, 3…): el mismo $n da siempre los mismos datos.
     * Perfiles: uno o varios contactos, con o sin datos fiscales.
     */
    public static function crearCliente(int $n): Cliente
    {
        self::exigirDemo();
        $nombre = self::NOMBRES[($n - 1) % count(self::NOMBRES)];
        $apellido = self::APELLIDOS[(int) (($n - 1) / count(self::NOMBRES) * 7 + $n * 3) % count(self::APELLIDOS)];
        $telefono = sprintf('+54 9 11 0000-%04d', 1000 + $n);

        return DB::transaction(function () use ($n, $nombre, $apellido, $telefono) {
            $cliente = Cliente::create([
                'nombre' => $nombre,
                'apellido' => $apellido,
                'observaciones' => 'Cliente ficticio de demostración.',
            ]);
            $contactos = [['tipo' => 'whatsapp', 'valor' => $telefono, 'principal' => true]];
            if ($n % 3 === 0) {
                $contactos[] = ['tipo' => 'email', 'valor' => self::correo($nombre, $apellido, $n), 'etiqueta' => 'Personal'];
            }
            if ($n % 7 === 0) {
                $contactos[] = ['tipo' => 'telefono', 'valor' => sprintf('+54 11 0000-%04d', 5000 + $n), 'etiqueta' => 'Trabajo'];
            }
            if ($n % 11 === 0) {
                $contactos[] = ['tipo' => 'instagram', 'valor' => '@'.self::usuario($nombre, $apellido, $n)];
            }
            Contactos::crearIniciales($cliente, $contactos);

            if ($n % 4 === 0) {
                $cliente->datosFiscales()->create([
                    'tipo_identificacion' => 'DNI',
                    'numero_identificacion' => (string) (99000000 + $n),
                    'condicion_iva' => 'consumidor_final',
                    'localidad' => $n % 8 === 0 ? 'Ciudad Autónoma de Buenos Aires' : null,
                    'pais' => 'Argentina',
                ]);
            } elseif ($n % 10 === 5) {
                $cliente->datosFiscales()->create([
                    'tipo_identificacion' => 'CUIT',
                    'numero_identificacion' => '2099'.sprintf('%06d', $n).'0',
                    'razon_social' => "Comercio Demo {$n}",
                    'condicion_iva' => 'monotributista',
                    'email_facturacion' => "facturacion{$n}@example.com",
                    'pais' => 'Argentina',
                ]);
            }

            return $cliente;
        });
    }

    private static function correo(string $nombre, string $apellido, int $n): string
    {
        return self::usuario($nombre, $apellido, $n).'@example.com';
    }

    private static function usuario(string $nombre, string $apellido, int $n): string
    {
        $limpio = fn (string $s) => preg_replace('/[^a-z]/', '', mb_strtolower(strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u'])));

        return $limpio($nombre).'.'.$limpio($apellido).$n;
    }

    /**
     * Etapa 16B: tipo de cliente de una orden de demostración, asignado explícitamente (no se
     * toma de la categoría del cliente ni de un valor predeterminado): uno de cada cinco
     * clientes, mayorista. Fijo por cliente y sin usar el azar, así no cambia el resto de los
     * datos generados.
     */
    public static function categoriaOrden(int $clienteId): string
    {
        return $clienteId % 5 === 0 ? 'mayorista' : 'minorista';
    }

    /** Tipo de trabajo (de la lista configurable) que corresponde a una plantilla. */
    public static function tipoTrabajo(string $nombre): ?TipoTrabajo
    {
        // Etapa 15: la lista se reorganizó; las plantillas conservan sus nombres originales.
        $nombre = self::TIPO_DE_PLANTILLA[$nombre] ?? $nombre;

        return TipoTrabajo::query()->where('nombre', $nombre)->where('activo', true)->first();
    }

    /** Plantilla de la demo → tipo de trabajo vigente (etapa 15). */
    private const TIPO_DE_PLANTILLA = [
        'Cambio de módulo / pantalla' => 'Cambio de módulo',
        'Reparación de pin de carga' => 'Cambio de pin de carga',
        'Daño por humedad' => 'Mojado / Daño por humedad',
        'Problema de señal o conectividad' => 'Falla de señal',
        'Mantenimiento' => 'Mantenimiento de hardware',
        'Reparación de audio' => 'Falla de parlante',
        'Problema de software' => 'Flasheo',
        'Reparación de cámaras' => 'Reparación de placa',
        'Reparación de botones' => 'Mantenimiento de hardware',
    ];

    /**
     * Un modelo del catálogo que tenga módulos compatibles con stock en la copia del
     * inventario (los primeros 60, para que se repitan modelos populares).
     */
    public function dispositivoConModulos(): ?Dispositivo
    {
        $ids = DB::table('articulo_dispositivo')
            ->join('articulos_inventario', 'articulos_inventario.id', '=', 'articulo_dispositivo.articulo_inventario_id')
            ->where('articulos_inventario.stock', '>', 0)->where('articulos_inventario.activo', true)
            ->orderBy('articulo_dispositivo.dispositivo_id')->distinct()->limit(60)->pluck('articulo_dispositivo.dispositivo_id')->all();
        if ($ids === []) {
            $ids = Dispositivo::query()->orderBy('id')->limit(60)->pluck('id')->all();
        }

        return $ids === [] ? null : Dispositivo::with('marca')->find($this->elegir($ids));
    }

    /** Módulo compatible con stock para un modelo (o null). */
    public static function moduloPara(?int $dispositivoId): ?ArticuloInventario
    {
        if ($dispositivoId === null) {
            return null;
        }

        return ArticuloInventario::query()->where('activo', true)->where('stock', '>', 0)
            ->whereIn('id', DB::table('articulo_dispositivo')->where('dispositivo_id', $dispositivoId)->select('articulo_inventario_id'))
            ->orderBy('id')->first();
    }
}
