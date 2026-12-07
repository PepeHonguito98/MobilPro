<?php

namespace Database\Seeders;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\Contactos;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\ModoDemo;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\FlujoAutomatico;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\TallerOrden;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Datos de demostración: ~10 clientes y ~20 órdenes de reparación en distintos estados.
 *
 *   php artisan db:seed --class=ClientesYOrdenesDemoSeeder   (cargar; se puede repetir)
 *   php artisan demo:retirar                                  (quitar solo lo de la demo)
 *
 * Reglas:
 * - Nunca en producción.
 * - Desde la etapa 13, SOLO en la base de demostración (mobilpro_demo): ejecutado
 *   contra la base real se niega y no escribe nada. La demo completa se carga con
 *   php artisan demo:preparar + php artisan demo:cargar.
 * - Solo clientes y órdenes: NO crea ventas, NO mueve stock, NO registra pagos ni cargos
 *   (las cotizaciones quedan sin aprobar; las reparaciones usan autorización previa, que
 *   es un dato de la orden y no un movimiento de dinero).
 * - Usa modelos reales del catálogo (por marca y modelo); si uno no existe, esa orden no
 *   se crea y se avisa. No crea modelos.
 * - Idempotente: cada registro tiene una clave estable en datos_demo ("cliente-01",
 *   "orden-07"); si ya existe, no se vuelve a crear.
 * - Todo pasa por los mismos servicios que usa la aplicación (numeración, historial…).
 */
class ClientesYOrdenesDemoSeeder extends Seeder
{
    private const CLIENTES = [
        ['Lucía', 'Fernández', '11 0000-0101', 'Prefiere WhatsApp por la tarde.'],
        ['Martín', 'Sosa', '11 0000-0102', null],
        ['Carla', 'Benítez', '11 0000-0103', null],
        ['Diego', 'Romero', '11 0000-0104', 'Cliente del barrio.'],
        ['Valeria', 'Acosta', '11 0000-0105', null],
        ['Julián', 'Medina', '11 0000-0106', null],
        ['Sofía', 'Herrera', '11 0000-0107', null],
        ['Nicolás', 'Castro', '11 0000-0108', 'Trae equipos de la familia.'],
        ['Paula', 'Ríos', '11 0000-0109', null],
        ['Tomás', 'Vega', '11 0000-0110', null],
    ];

    /**
     * [ref, cliente (1-10), marca, modelo, estado final, falla, días desde el ingreso, días de atraso (o null)].
     */
    private const ORDENES = [
        ['orden-01', 1, 'SAMSUNG', 'Galaxy A13', 'recibido', 'No carga; hay que mover el cable.', 0, null],
        ['orden-02', 2, 'MOTOROLA', 'moto e13', 'recibido', 'Pantalla rota tras una caída.', 0, null],
        ['orden-03', 3, 'APPLE', 'iPhone 11', 'pendiente_diagnostico', 'Se apaga solo con 30 % de batería.', 1, null],
        ['orden-04', 4, 'REDMI', 'Redmi Note 10', 'pendiente_diagnostico', 'No se escucha en las llamadas.', 2, null],
        ['orden-05', 5, 'SAMSUNG', 'Galaxy A32', 'en_diagnostico', 'Se mojó; enciende con intermitencias.', 2, null],
        ['orden-06', 6, 'APPLE', 'iPhone XR', 'en_diagnostico', 'Face ID no funciona.', 3, 2],
        ['orden-07', 7, 'MOTOROLA', 'moto g54 5G', 'esperando_aprobacion', 'Táctil no responde en la parte inferior.', 3, null],
        ['orden-08', 8, 'SAMSUNG', 'Galaxy A04', 'esperando_aprobacion', 'Cámara trasera borrosa.', 4, null],
        ['orden-09', 9, 'REDMI', 'Redmi Note 12', 'esperando_repuesto', 'Módulo roto: líneas verdes.', 5, null],
        ['orden-10', 10, 'OPPO', 'A57', 'esperando_repuesto', 'Pin de carga flojo.', 6, 3],
        ['orden-11', 1, 'APPLE', 'iPhone 12', 'pendiente_reparacion', 'Batería hinchada.', 4, null],
        ['orden-12', 2, 'MOTOROLA', 'moto g32', 'en_reparacion', 'No enciende.', 5, null],
        ['orden-13', 3, 'SAMSUNG', 'Galaxy A54 5G', 'en_reparacion', 'Vidrio trasero roto.', 6, 1],
        ['orden-14', 4, 'REDMI', 'Redmi 9A', 'en_control_calidad', 'No reconoce el chip.', 7, null],
        ['orden-15', 5, 'APPLE', 'iPhone 13', 'listo_para_retirar', 'Parlante con ruido.', 8, null],
        ['orden-16', 6, 'SAMSUNG', 'Galaxy A13', 'listo_para_retirar', 'Botón de encendido trabado.', 9, null],
        ['orden-17', 7, 'APPLE', 'iPhone 11', 'entregado', 'Cambio de batería.', 15, null],
        ['orden-18', 8, 'MOTOROLA', 'moto e13', 'entregado', 'Limpieza de pin de carga.', 20, null],
        ['orden-19', 9, 'APPLE', 'iPhone XR', 'sin_reparacion', 'Placa dañada por humedad.', 10, null],
        ['orden-20', 10, 'SAMSUNG', 'Galaxy A32', 'cancelado', 'Cambio de módulo.', 12, null],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Los datos de demostración no se cargan en producción.');

            return;
        }
        if (! ModoDemo::activo()) {
            $this->command?->error('Los datos de demostración no se cargan en la base real: usá php artisan demo:preparar y php artisan demo:cargar.');

            return;
        }
        $usuario = User::query()->orderBy('id')->first();
        if ($usuario === null) {
            $this->command?->error('No hay usuarios: creá uno antes de cargar la demo.');

            return;
        }

        $clientes = [];
        $nuevosClientes = 0;
        foreach (self::CLIENTES as $i => [$nombre, $apellido, $telefono, $obs]) {
            $ref = sprintf('cliente-%02d', $i + 1);
            $existente = $this->existente('cliente', $ref, fn ($id) => Cliente::withTrashed()->find($id));
            if ($existente) {
                $clientes[$i + 1] = $existente;

                continue;
            }
            $clientes[$i + 1] = DB::transaction(function () use ($nombre, $apellido, $telefono, $obs, $ref) {
                $c = Cliente::create(['nombre' => $nombre, 'apellido' => $apellido, 'observaciones' => trim('Dato de demostración. '.($obs ?? ''))]);
                Contactos::crearIniciales($c, [['tipo' => 'whatsapp', 'valor' => $telefono, 'principal' => true]]);
                $this->registrar('cliente', $ref, $c->id);

                return $c;
            });
            $nuevosClientes++;
        }

        $nuevas = 0;
        $omitidas = [];
        foreach (self::ORDENES as [$ref, $nCliente, $marca, $modelo, $estado, $falla, $dias, $atraso]) {
            if ($this->existente('orden', $ref, fn ($id) => OrdenReparacion::find($id))) {
                continue;
            }
            $dispositivo = Dispositivo::query()->where('modelo', $modelo)
                ->whereHas('marca', fn ($q) => $q->whereRaw('UPPER(nombre) = ?', [mb_strtoupper($marca)]))->first();
            if ($dispositivo === null) {
                $omitidas[] = "{$ref} ({$marca} {$modelo}: no está en el catálogo)";

                continue;
            }
            DB::transaction(function () use ($ref, $clientes, $nCliente, $dispositivo, $estado, $falla, $dias, $atraso, $usuario) {
                $orden = $this->crearOrden($clientes[$nCliente], $dispositivo, $estado, $falla, $dias, $atraso, $usuario);
                $this->registrar('orden', $ref, $orden->id);
            });
            $nuevas++;
        }

        $this->command?->info("Demo: {$nuevosClientes} clientes y {$nuevas} órdenes nuevas (lo ya cargado no se duplica).");
        foreach ($omitidas as $o) {
            $this->command?->warn("Orden omitida: {$o}");
        }
    }

    private function crearOrden(Cliente $cliente, Dispositivo $dispositivo, string $estado, string $falla, int $dias, ?int $atraso, User $u): OrdenReparacion
    {
        $ahora = now(CuentaCorriente::ZONA);
        // Las que llegan a reparación usan autorización previa (sin dinero de por medio).
        $reparacion = in_array($estado, ['esperando_repuesto', 'pendiente_reparacion', 'en_reparacion', 'en_control_calidad', 'listo_para_retirar', 'entregado'], true);
        $orden = RegistroOrden::crear([
            'cliente_id' => $cliente->id,
            // Correcciones funcionales: la categoría es la de la ficha del cliente (RegistroOrden la aplica).
            'dispositivo_id' => $dispositivo->id,
            'como_se_dano' => FlujoAutomatico::COMO_SE_DANO[$dias % count(FlujoAutomatico::COMO_SE_DANO)],
            'tipo_dispositivo' => 'celular',
            'color' => ['Negro', 'Azul', 'Blanco', 'Verde'][$dispositivo->id % 4],
            'estado_encendido' => str_contains($falla, 'No enciende') ? 'no_enciende' : 'enciende',
            'desbloqueo' => 'cliente_presente',
            'fecha_ingreso' => $ahora->copy()->subDays($dias)->setTime(10 + $dias % 8, 15)->format('Y-m-d H:i:s'),
            'falla_declarada' => $falla,
            'fecha_estimada' => $atraso !== null ? $ahora->copy()->subDays($atraso)->format('Y-m-d') : $ahora->copy()->addDays(3)->format('Y-m-d'),
            'medio_comunicacion' => 'whatsapp',
            'checklist' => [['item' => 'enciende', 'resultado' => str_contains($falla, 'No enciende') ? 'falla' : 'funciona']],
            'accesorios' => $dias % 3 === 0 ? [['nombre' => 'Funda', 'cantidad' => 1]] : [],
            'autorizacion_previa_importe' => $reparacion ? '50000.00' : null,
            'autorizacion_previa_detalle' => $reparacion ? 'Autoriza reparar hasta este importe (demo)' : null,
            'observaciones_recepcion' => 'Orden de demostración.',
        ], $u);

        // Correcciones funcionales: «Sin reparación» exige motivo.
        $pasar = fn (string $nuevo) => $orden->fresh()->estado === $nuevo ? null : FlujoOrden::cambiar($orden->fresh(), $nuevo,
            $nuevo === 'sin_reparacion' ? 'El equipo no tiene reparación (demo).' : null, $u);
        $diagnosticar = fn () => TallerOrden::diagnosticar($orden->fresh(), ['diagnostico' => "Revisado: {$falla}", 'procedimiento' => 'Reemplazo de la pieza afectada.'], $u);

        match ($estado) {
            'recibido' => null,
            'pendiente_diagnostico' => $pasar('pendiente_diagnostico'),
            'en_diagnostico' => $pasar('en_diagnostico'),
            'esperando_aprobacion' => (function () use ($pasar, $diagnosticar, $orden, $u) {
                $pasar('en_diagnostico');
                $diagnosticar();
                $c = Cotizaciones::guardarBorrador($orden->fresh(), null, [
                    'lineas' => [['tipo' => 'repuesto', 'descripcion' => 'Repuesto (demo)', 'cantidad' => '1.00', 'precio_unitario' => '35000.00'],
                        ['tipo' => 'mano_obra', 'descripcion' => 'Mano de obra (demo)', 'cantidad' => '1.00', 'precio_unitario' => '10000.00']],
                    'descuento' => '0.00', 'sena' => '0.00', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
                ], $u);
                FlujoAutomatico::verificarEquipo($orden, $u); // correcciones funcionales: requisito para cotizar
                Cotizaciones::marcar($c, 'pendiente'); // sin respuesta: no genera deuda
                $pasar('esperando_aprobacion');
            })(),
            'sin_reparacion' => (function () use ($pasar, $diagnosticar) {
                $pasar('en_diagnostico');
                $diagnosticar();
                $pasar('sin_reparacion');
            })(),
            'cancelado' => $pasar('cancelado'),
            default => (function () use ($estado, $pasar, $diagnosticar, $orden, $u) {
                $pasar('en_diagnostico');
                $diagnosticar();
                $camino = match ($estado) {
                    'esperando_repuesto' => ['esperando_repuesto'],
                    'pendiente_reparacion' => ['pendiente_reparacion'],
                    'en_reparacion' => ['en_reparacion'],
                    default => ['en_reparacion', 'en_control_calidad'],
                };
                foreach ($camino as $e) {
                    $pasar($e);
                }
                if (in_array($estado, ['listo_para_retirar', 'entregado'], true)) {
                    FlujoAutomatico::controlAprobado($orden, $u); // correcciones funcionales: checklist
                    $pasar('listo_para_retirar');
                }
                if ($estado === 'entregado') {
                    // Sin cobro: la demo no registra dinero.
                    TallerOrden::entregar($orden->fresh(), ['retirado_por' => $orden->cliente_snapshot['nombre'], 'estado_final' => 'Funciona correctamente (demo).',
                        'trabajos_realizados' => 'Reparación de demostración.', 'conformidad' => true], $u);
                }
            })(),
        };

        return $orden->fresh();
    }

    /** Registro creado por una carga anterior de la demo (si todavía existe). */
    private function existente(string $tipo, string $ref, callable $buscar): mixed
    {
        $id = DB::table('datos_demo')->where('tipo', $tipo)->where('ref', $ref)->value('registro_id');
        if ($id === null) {
            return null;
        }
        $registro = $buscar($id);
        if ($registro === null) {
            // Se borró a mano: se libera la clave para volver a crearlo.
            DB::table('datos_demo')->where('tipo', $tipo)->where('ref', $ref)->delete();
        }

        return $registro;
    }

    private function registrar(string $tipo, string $ref, int $id): void
    {
        DB::table('datos_demo')->insert(['tipo' => $tipo, 'ref' => $ref, 'registro_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
    }
}
