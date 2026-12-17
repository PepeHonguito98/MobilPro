/**
 * Sonido de las notificaciones (notas breves generadas en el momento, sin archivos).
 *
 * - Cada latido trae el número del aviso más nuevo que tiene que sonar. Suena solo cuando ese
 *   número aumenta: al cargar la página se toma como punto de partida, así que lo que ya estaba
 *   no suena, y varios avisos que llegan juntos suenan una sola vez.
 * - La respuesta de un cliente a un presupuesto tiene su propia melodía (aprobado o rechazado) y prevalece si llega junto
 *   con otros avisos.
 * - Con varias pestañas abiertas suena en una sola (se anota en localStorage).
 * - Los navegadores no dejan sonar hasta que la persona toca la página: el audio se prepara con
 *   el primer clic, toque o tecla. Si no hubo ninguno, ese aviso queda en silencio.
 */
export type PreferenciaSonido = { activo: boolean; volumen: number };

/** Última respuesta de un cliente a un presupuesto, informada por el latido. */
export type RespuestaSonora = { id: number; aprobada: boolean } | null;

/** Notas de cada melodía: [frecuencia en Hz, segundo en que empieza, duración]. */
const MELODIAS = {
    aviso: [
        [880, 0, 0.32],
        [1318.5, 0.14, 0.32],
    ],
    // Sube: do, mi, sol y do agudo, que queda sonando.
    aprobado: [
        [523.25, 0, 0.2],
        [659.25, 0.12, 0.2],
        [783.99, 0.24, 0.2],
        [1046.5, 0.36, 0.6],
    ],
    // Baja: tres notas graves y más lentas.
    rechazado: [
        [440, 0, 0.3],
        [349.23, 0.24, 0.3],
        [261.63, 0.48, 0.6],
    ],
} as const;

export type Melodia = keyof typeof MELODIAS;

const CLAVE = 'mobilpro.ultimo_sonido';
const PAUSA_MS = 3_000;
const GESTOS = ['pointerup', 'touchend', 'click', 'keydown'] as const;

let preferencia: PreferenciaSonido = { activo: true, volumen: 70 };
let contexto: AudioContext | null = null;
let preparado = false;
let ultimaVez = -Infinity;
/** Último aviso visto por esta pestaña, por base (real o demostración). */
const vistos = new Map<string, number>();

/** Deja el audio en marcha. Devuelve false si el navegador todavía no lo permite. */
async function activarAudio(crear: boolean): Promise<boolean> {
    try {
        if (!contexto && crear && typeof AudioContext !== 'undefined') {
            contexto = new AudioContext();
        }
        if (!contexto) {
            return false;
        }
        if (contexto.state !== 'running') {
            // resume() puede quedar esperando un gesto para siempre: no se espera más que esto.
            await Promise.race([contexto.resume(), new Promise((listo) => setTimeout(listo, 500))]);
        }
        return contexto.state === 'running';
    } catch {
        return false;
    }
}

function tocar(audio: AudioContext, volumen: number, melodia: Melodia): void {
    // El oído no percibe el volumen en línea recta: al cuadrado, el 50 % se oye como la mitad.
    const maximo = 0.6 * (volumen / 100) ** 2;
    MELODIAS[melodia].forEach(([frecuencia, desde, duracion]) => {
        const inicio = audio.currentTime + 0.02 + desde;
        const nota = audio.createOscillator();
        const nivel = audio.createGain();
        nota.type = 'sine';
        nota.frequency.value = frecuencia;
        nivel.gain.setValueAtTime(0, inicio);
        nivel.gain.linearRampToValueAtTime(maximo, inicio + 0.015);
        nivel.gain.linearRampToValueAtTime(0, inicio + duracion);
        nota.connect(nivel).connect(audio.destination);
        nota.start(inicio);
        nota.stop(inicio + duracion + 0.02);
    });
}

export function configurarSonido(p: PreferenciaSonido): void {
    preferencia = p;
}

/** Prepara el audio con los gestos de la persona (una sola vez por pestaña). */
export function prepararSonido(): void {
    if (preparado || typeof window === 'undefined') {
        return;
    }
    preparado = true;
    for (const gesto of GESTOS) {
        // No se quita: el celular puede cortar el audio (una llamada, el bloqueo) y hay que retomarlo.
        window.addEventListener(
            gesto,
            () => {
                if (preferencia.activo && contexto?.state !== 'running') {
                    void activarAudio(true);
                }
            },
            { passive: true },
        );
    }
}

/** Aviso más nuevo informado por el latido. `base` distingue los datos reales de la demostración. */
export async function avisarConSonido(id: number, base: string, respuesta: RespuestaSonora = null): Promise<void> {
    const anterior = vistos.get(base);
    vistos.set(base, Math.max(id, anterior ?? 0));
    if (anterior === undefined || id <= anterior || !preferencia.activo || preferencia.volumen === 0) {
        return;
    }
    if (!(await activarAudio(false)) || !contexto) {
        return;
    }
    const marca = `${base}:${id}`;
    try {
        if (localStorage.getItem(CLAVE) === marca) {
            return; // ya sonó en otra pestaña
        }
        localStorage.setItem(CLAVE, marca);
    } catch {
        // almacenamiento bloqueado: suena igual
    }
    if (Date.now() - ultimaVez < PAUSA_MS) {
        return;
    }
    ultimaVez = Date.now();
    tocar(contexto, preferencia.volumen, respuesta && respuesta.id > anterior ? (respuesta.aprobada ? 'aprobado' : 'rechazado') : 'aviso');
}

/** «Probar sonido» (desde un clic). Devuelve false si el navegador no lo permitió. */
export async function probarSonido(volumen: number, melodia: Melodia = 'aviso'): Promise<boolean> {
    if (!(await activarAudio(true)) || !contexto) {
        return false;
    }
    tocar(contexto, volumen, melodia);
    return true;
}
