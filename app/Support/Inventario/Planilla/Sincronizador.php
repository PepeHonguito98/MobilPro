<?php

namespace App\Support\Inventario\Planilla;

use App\Models\Ajuste;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\Entorno;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Envía las listas de clientes a Google solo cuando cambiaron. Compara cada lista completa, así que no importa por dónde
 * cambió el inventario (venta, orden, ajuste, recuento, compra) y ninguna operación del panel depende de Google. Los
 * documentos son independientes: si uno falla, el otro se actualiza igual.
 *
 * El estado de cada envío vive en la caché: si se borra, el único efecto es un envío de más. Que la actualización automática
 * esté encendida se guarda en Ajuste, porque tiene que sobrevivir a un reinicio.
 *
 * @phpstan-import-type Hoja from ListaClientes
 */
final class Sincronizador
{
    /** Nombre que ven los clientes en las planillas: decisión del propietario, distinto del nombre comercial de Ajustes. */
    private const LOCAL = 'La Clínica del Celular';

    private const ESTADO = 'inventario.planillas.estado.';

    private const LATIDO = 'inventario.planillas.latido';

    private const ENVIANDO = 'inventario.planillas.enviando';

    private const REANUDADA = 'inventario.planillas.reanudada';

    private const AJUSTE = 'inventario.planillas';

    /** Sin latido en este tiempo, el proceso se considera detenido (supera lo que puede tardar un envío). */
    private const SEGUNDOS_LATIDO = 150;

    private const ESPERA_INICIAL = 10;

    private const ESPERA_MAXIMA = 60;

    /** @var array<string, array{segundos: int, hasta: int}> documentos que fallaron: cuándo volver a intentar */
    private array $esperas = [];

    public function __construct(private readonly GoogleSheets $google) {}

    /**
     * Envía los documentos configurados que cambiaron. Con $forzar, todos y sin esperar.
     *
     * @return array{enviados: list<string>, errores: array<string, string>} por documento; vacío si no hubo nada que enviar
     */
    public function enviar(bool $forzar = false): array
    {
        if (Entorno::dePrueba()) {
            throw new RuntimeException('Las planillas de clientes solo se envían desde la base real, nunca desde la demo.');
        }
        $configurados = array_filter(array_keys(GoogleSheets::DOCUMENTOS), fn (string $d) => GoogleSheets::planillaId($d) !== null);
        if ($configurados === []) {
            throw new RuntimeException('Falta configurar el enlace de la planilla (GOOGLE_SHEETS_PLANILLA).');
        }

        // Un envío a la vez: el botón del panel y el proceso automático no se pisan.
        $turno = Cache::lock(self::ENVIANDO, 180);
        if (! $turno->get()) {
            if (! $forzar) {
                return ['enviados' => [], 'errores' => []];
            }
            throw new RuntimeException('Las planillas ya se están actualizando en este momento: probá de nuevo en un minuto.');
        }
        try {
            $listas = ListaClientes::documentos();
            $resultado = ['enviados' => [], 'errores' => []];
            foreach ($configurados as $documento) {
                try {
                    if ($this->enviarDocumento($documento, $listas[$documento], $forzar)) {
                        $resultado['enviados'][] = $documento;
                    }
                } catch (Throwable $e) {
                    $resultado['errores'][$documento] = $this->anotarError($documento, $e);
                }
            }

            return $resultado;
        } finally {
            $turno->release();
        }
    }

    /** @param  array<string, Hoja>  $hojas */
    private function enviarDocumento(string $documento, array $hojas, bool $forzar): bool
    {
        if (! $forzar && time() < ($this->esperas[$documento]['hasta'] ?? 0)) {
            return false;
        }
        if ($documento === 'equipos' && GoogleSheets::planillaId('equipos') === GoogleSheets::planillaId('repuestos')) {
            throw new RuntimeException('El enlace es el mismo que el de repuestos: usá otra planilla para los equipos (GOOGLE_SHEETS_PLANILLA_EQUIPOS).');
        }
        $viejas = $documento === 'repuestos' ? self::hojasViejas() : [];
        $local = self::LOCAL;
        $huella = hash('sha256', json_encode([GoogleSheets::planillaId($documento), $local, $viejas, $hojas], JSON_THROW_ON_ERROR));
        $estado = self::estado($documento);
        if (! $forzar && $estado['huella'] === $huella && $estado['error'] === null) {
            return false;
        }
        $this->google->escribir($documento, $hojas, $local, now(CuentaCorriente::ZONA)->format('d/m/Y H:i'), $viejas);
        Cache::forever(self::ESTADO.$documento, ['huella' => $huella, 'enviado_en' => now()->toIso8601String(), 'error' => null]);
        unset($this->esperas[$documento]);

        return true;
    }

    /**
     * Hojas que MobilPro creaba cuando todo iba en un solo documento. La de equipos se retira recién cuando su lista ya está
     * en el documento nuevo (que se envía primero).
     *
     * @return list<string>
     */
    private static function hojasViejas(): array
    {
        $equipos = self::estado('equipos');

        return GoogleSheets::planillaId('equipos') !== null && $equipos['enviado_en'] !== null && $equipos['error'] === null
            ? ['Repuestos', 'Equipos'] : ['Repuestos'];
    }

    /** Los avisos propios se muestran en el panel; el detalle de un error inesperado va solo al registro. */
    private function anotarError(string $documento, Throwable $e): string
    {
        $mensaje = $e->getMessage();
        if ($e::class !== RuntimeException::class) {
            rescue(fn () => report($e), report: false);
            $mensaje = 'Error interno al enviar la lista (ver el registro del sistema).';
        }
        $segundos = isset($this->esperas[$documento]) ? min(self::ESPERA_MAXIMA, $this->esperas[$documento]['segundos'] * 2) : self::ESPERA_INICIAL;
        $this->esperas[$documento] = ['segundos' => $segundos, 'hasta' => time() + $segundos];
        rescue(fn () => Cache::forever(self::ESTADO.$documento, ['error' => $mensaje] + self::estado($documento)), report: false);

        return $mensaje;
    }

    // ---- Actualización automática ----

    public static function encendida(): bool
    {
        return (bool) (((array) Ajuste::leer(self::AJUSTE, []))['encendida'] ?? false);
    }

    /** Enciende, inicia el proceso y espera a que confirme que está en marcha. */
    public static function encender(?User $usuario): void
    {
        $ocupado = LanzadorPlanilla::ocupado();
        if ($ocupado && ! self::activa()) {
            throw new RuntimeException('Hay una ventana de consola actualizando las planillas con la versión anterior: cerrala (Ctrl+C) y volvé a encender.');
        }
        self::guardar(true, $usuario);
        if ($ocupado) {
            return; // se apagó recién y el proceso todavía no terminó: sigue
        }
        self::detenida();
        $error = LanzadorPlanilla::lanzar();
        if ($error === null && ! LanzadorPlanilla::esperar(self::activa(...))) {
            $error = LanzadorPlanilla::salida() ?: 'el proceso no llegó a iniciarse.';
        }
        if ($error !== null) {
            self::guardar(false, $usuario);
            throw new RuntimeException('No se pudo encender la actualización automática: '.$error);
        }
    }

    /** El proceso lo ve en su próxima vuelta y termina solo. */
    public static function apagar(?User $usuario): void
    {
        self::guardar(false, $usuario);
    }

    /** Encendida pero sin proceso (se reinició la PC): lo inicia de nuevo, como máximo una vez por minuto. */
    public static function reanudar(): void
    {
        if (Entorno::dePrueba() || ! self::encendida() || LanzadorPlanilla::ocupado() || ! Cache::add(self::REANUDADA, true, 60)) {
            return;
        }
        self::detenida();
        LanzadorPlanilla::lanzar();
    }

    /** Se inició desde la consola: el panel la muestra encendida y la puede apagar. */
    public static function marcarEncendida(): void
    {
        self::guardar(true, null);
    }

    public static function latir(): void
    {
        Cache::put(self::LATIDO, true, self::SEGUNDOS_LATIDO);
    }

    public static function detenida(): void
    {
        Cache::forget(self::LATIDO);
    }

    private static function activa(): bool
    {
        return Cache::has(self::LATIDO);
    }

    private static function guardar(bool $encendida, ?User $usuario): void
    {
        Ajuste::guardar(self::AJUSTE, ['encendida' => $encendida], $usuario);
    }

    /**
     * Para el botón de Inventario; null sin ninguna planilla configurada o en la demo.
     *
     * @return array{encendida: bool, activa: bool, documentos: list<array{clave: string, nombre: string, url: ?string, enviado: ?string, error: ?string}>}|null
     */
    public static function resumen(): ?array
    {
        if (Entorno::dePrueba()) {
            return null;
        }
        $documentos = [];
        foreach (['repuestos', 'equipos'] as $clave) {
            $estado = self::estado($clave);
            $url = GoogleSheets::url($clave);
            $documentos[] = [
                'clave' => $clave,
                'nombre' => GoogleSheets::DOCUMENTOS[$clave]['nombre'],
                'url' => $url,
                'enviado' => $estado['enviado_en'] === null ? null : Carbon::parse($estado['enviado_en'])->timezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                'error' => $url === null ? 'Falta el enlace de esta planilla ('.GoogleSheets::DOCUMENTOS[$clave]['variable'].').' : $estado['error'],
            ];
        }
        if (array_filter(array_column($documentos, 'url')) === []) {
            return null;
        }

        return ['encendida' => self::encendida(), 'activa' => self::activa(), 'documentos' => $documentos];
    }

    /** @return array{huella: ?string, enviado_en: ?string, error: ?string} */
    private static function estado(string $documento): array
    {
        return (array) Cache::get(self::ESTADO.$documento, []) + ['huella' => null, 'enviado_en' => null, 'error' => null];
    }
}
