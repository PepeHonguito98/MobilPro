/**
 * Entrega estimada (etapa 15): opciones rápidas que respetan el horario del negocio
 * (Ajustes → Ajustes avanzados → Horarios del negocio).
 *
 * - «+1 h» / «+2 h»: horas de atención. Si el local cierra antes, el resto se cuenta desde
 *   la apertura del siguiente día hábil.
 * - «N días hábiles»: se saltean los días sin atención y los no laborables; la hora es la
 *   de cierre.
 * - Sin horario configurado: se cuentan de lunes a viernes, sin límite de hora, y los días
 *   hábiles quedan como fecha sola (sin hora).
 *
 * Etapa 21.6: cada día tiene su propia franja (por ejemplo, el sábado cierra antes); un día
 * sin franja está cerrado.
 *
 * Nunca se ofrece una hora pasada. El backend vuelve a validar que no sea pasada.
 */
export type Franja = { apertura: string; cierre: string };
export type Horarios = {
    configurado: boolean;
    /** 1 = lunes … 7 = domingo; null = cerrado. */
    semana?: Record<string, Franja | null>;
    dias: number[];
    apertura: string;
    cierre: string;
    no_laborables: string[];
};

const pad = (n: number) => String(n).padStart(2, '0');

export const fechaIso = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
export const fechaHoraIso = (d: Date) => `${fechaIso(d)}T${pad(d.getHours())}:${pad(d.getMinutes())}`;

/** 1 = lunes … 7 = domingo, como en Ajustes. */
const diaSemana = (d: Date) => (d.getDay() === 0 ? 7 : d.getDay());

const minutos = (hhmm: string) => {
    const [h, m] = hhmm.split(':').map(Number);
    return (h || 0) * 60 + (m || 0);
};

const aLas = (d: Date, mins: number) => {
    const r = new Date(d);
    r.setHours(Math.floor(mins / 60), mins % 60, 0, 0);
    return r;
};

/** Franja de atención de ese día de la semana (null si está cerrado). */
export function franja(d: Date, h: Horarios): Franja | null {
    if (h.semana) {
        return h.semana[String(diaSemana(d))] ?? null;
    }
    return h.dias.includes(diaSemana(d)) && h.apertura && h.cierre ? { apertura: h.apertura, cierre: h.cierre } : null;
}

export function esDiaHabil(d: Date, h: Horarios): boolean {
    if (h.no_laborables.includes(fechaIso(d))) {
        return false;
    }
    if (!h.configurado) {
        return [1, 2, 3, 4, 5].includes(diaSemana(d));
    }
    return franja(d, h) !== null;
}

const abre = (d: Date, h: Horarios) => minutos(franja(d, h)?.apertura ?? '00:00');
const cierra = (d: Date, h: Horarios) => minutos(franja(d, h)?.cierre ?? '23:59');

/** Próxima apertura a partir de `d` (inclusive), o null si no hay días hábiles. */
function proximaApertura(d: Date, h: Horarios): Date | null {
    let dia = new Date(d);
    for (let i = 0; i < 400; i++) {
        if (esDiaHabil(dia, h)) {
            const apertura = aLas(dia, abre(dia, h));
            if (i > 0 || d <= apertura) {
                return apertura;
            }
            if (d < aLas(dia, cierra(dia, h))) {
                return d;
            }
        }
        dia = new Date(dia.getFullYear(), dia.getMonth(), dia.getDate() + 1);
    }
    return null;
}

/** Redondea hacia arriba a múltiplos de 5 minutos (más fácil de leer y de cumplir). */
function redondear(d: Date): Date {
    const r = new Date(d);
    r.setSeconds(0, 0);
    const resto = r.getMinutes() % 5;
    if (resto) {
        r.setMinutes(r.getMinutes() + 5 - resto);
    }
    return r;
}

export function sumarHoras(ahora: Date, horas: number, h: Horarios): Date | null {
    let resto = horas * 60;
    if (!h.configurado) {
        return redondear(new Date(ahora.getTime() + resto * 60000));
    }
    let cursor: Date | null = ahora;
    for (let i = 0; i < 60 && cursor; i++) {
        cursor = proximaApertura(cursor, h);
        if (!cursor) {
            return null;
        }
        const cierre = aLas(cursor, cierra(cursor, h));
        const disponible = (cierre.getTime() - cursor.getTime()) / 60000;
        if (resto <= disponible) {
            const fin = redondear(new Date(cursor.getTime() + resto * 60000));
            return fin > cierre ? cierre : fin;
        }
        resto -= disponible;
        cursor = new Date(cierre.getTime() + 60000);
    }
    return null;
}

/** N días hábiles después de hoy. Devuelve el valor para el campo y el texto. */
export function sumarDiasHabiles(ahora: Date, n: number, h: Horarios): { valor: string; fecha: Date } {
    let dia = new Date(ahora.getFullYear(), ahora.getMonth(), ahora.getDate());
    let contados = 0;
    for (let i = 0; i < 400 && contados < n; i++) {
        dia = new Date(dia.getFullYear(), dia.getMonth(), dia.getDate() + 1);
        if (esDiaHabil(dia, h)) {
            contados++;
        }
    }
    if (h.configurado) {
        const fecha = aLas(dia, cierra(dia, h));
        return { valor: fechaHoraIso(fecha), fecha };
    }
    return { valor: fechaIso(dia), fecha: dia };
}

/** Hora elegida a mano: hoy si todavía no pasó, si no el próximo día hábil. */
export function horaPersonalizada(ahora: Date, hhmm: string, h: Horarios): Date {
    let dia = aLas(ahora, minutos(hhmm));
    for (let i = 0; i < 400 && (dia <= ahora || (h.configurado && !esDiaHabil(dia, h))); i++) {
        dia = aLas(new Date(dia.getFullYear(), dia.getMonth(), dia.getDate() + 1), minutos(hhmm));
    }
    return dia;
}

/** Aviso (no bloquea) si la fecha elegida cae fuera del horario de atención. */
export function avisoHorario(valor: string, h: Horarios): string | null {
    if (!valor || !h.configurado) {
        return null;
    }
    const [f, hora] = valor.split('T');
    const d = new Date(`${f}T${hora ?? '12:00'}`);
    if (Number.isNaN(d.getTime())) {
        return null;
    }
    if (!esDiaHabil(d, h)) {
        return 'Ese día el negocio no atiende.';
    }
    const franjaDia = franja(d, h);
    if (hora && franjaDia && (minutos(hora) < minutos(franjaDia.apertura) || minutos(hora) > minutos(franjaDia.cierre))) {
        return `Fuera del horario de atención de ese día (${franjaDia.apertura} a ${franjaDia.cierre}).`;
    }
    return null;
}

const DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

/** «hoy 18:30», «mañana 10:00», «viernes 12/12 19:00», o solo la fecha. */
export function textoEntrega(valor: string, ahora: Date): string {
    if (!valor) {
        return '';
    }
    const [f, hora] = valor.split('T');
    const d = new Date(`${f}T00:00`);
    const hoy = new Date(ahora.getFullYear(), ahora.getMonth(), ahora.getDate());
    const dif = Math.round((d.getTime() - hoy.getTime()) / 86400000);
    const dia = dif === 0 ? 'hoy' : dif === 1 ? 'mañana' : `${DIAS[d.getDay()]} ${pad(d.getDate())}/${pad(d.getMonth() + 1)}`;
    return hora && hora !== '00:00' ? `${dia} ${hora}` : dia;
}

/** ¿El valor ya pasó? (una fecha sola vale hasta el fin del día, como en el backend). */
export function esPasada(valor: string, ahora: Date): boolean {
    if (!valor) {
        return false;
    }
    const [f, hora] = valor.split('T');
    const d = hora ? new Date(`${f}T${hora}`) : new Date(`${f}T23:59:59`);
    return d.getTime() < ahora.getTime() - 60000;
}
