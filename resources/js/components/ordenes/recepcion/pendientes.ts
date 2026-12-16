/** Recepción: lugar de la pantalla y nombre de cada dato, para llevar a lo que falta completar. */

const ANCLAS = [
    'cliente_id',
    'categoria_cliente',
    'tipo_dispositivo',
    'dispositivo_id',
    'falla_declarada',
    'tipos_trabajo',
    'como_se_dano',
    'fallas',
    'precio_desde',
    'precio_avanzado',
    'autorizacion',
    'pago_inicial_importe',
    'pago_inicial_medio',
    // P01c: desde acá, dentro de «Opciones avanzadas».
    'porta_sim',
    'chip_memoria',
    'funda',
    'estado_encendido',
    'fecha_estimada',
    'desbloqueo',
    'avanzados_generales',
    'observaciones_recepcion',
    'color',
    'identificacion',
    'detalles_falla',
    'checklist',
    'danos',
    'accesorios',
];

export const ANCLAS_AVANZADAS = new Set(ANCLAS.slice(ANCLAS.indexOf('porta_sim')));

/** P01 v2: anclas dentro de los desplegables de «Falla» y de «Precio». */
export const ANCLAS_FALLA = new Set(['como_se_dano', 'fallas']);

export const ANCLAS_PRECIO = new Set(['precio_avanzado', 'autorizacion', 'pago_inicial_importe', 'pago_inicial_medio']);

const ANCLA_DE: Record<string, string> = {
    codigo_tecnico: 'dispositivo_id',
    equipo_no_catalogado: 'dispositivo_id',
    tipos_detalle: 'tipos_trabajo',
    credencial_valor: 'desbloqueo',
    credencial_consentimiento: 'desbloqueo',
    tecnico_id: 'avanzados_generales',
    medio_comunicacion: 'avanzados_generales',
    fecha_ingreso: 'avanzados_generales',
    imei1: 'identificacion',
    imei2: 'identificacion',
    serie: 'identificacion',
    identificacion_adicional: 'identificacion',
    observaciones_identificacion: 'identificacion',
    falla_desde: 'detalles_falla',
    antecedentes: 'detalles_falla',
    estado_general: 'detalles_falla',
    checklist_observaciones: 'checklist',
    danos_observaciones: 'danos',
    autorizacion_previa_importe: 'autorizacion',
    autorizacion_previa_detalle: 'autorizacion',
    precio_hasta: 'precio_avanzado',
};

export const ETIQUETAS: Record<string, string> = {
    cliente_id: 'Cliente',
    categoria_cliente: 'Tipo de cliente',
    tipo_dispositivo: 'Tipo de equipo',
    dispositivo_id: 'Modelo',
    precio_desde: 'Precio',
    precio_avanzado: 'Precio aproximado o máximo',
    fallas: 'Fallas frecuentes',
    pago_inicial_importe: 'Seña',
    pago_inicial_medio: 'Medio de pago de la seña',
    falla_declarada: 'Descripción de la falla',
    como_se_dano: '¿Cómo se dañó?',
    observaciones_recepcion: 'Observaciones',
    tipos_trabajo: 'Tipo de trabajo',
    porta_sim: '¿Con porta SIM?',
    chip_memoria: '¿Con chip y memoria?',
    funda: '¿Con funda?',
    estado_encendido: '¿Enciende?',
    fecha_estimada: 'Entrega estimada',
    desbloqueo: 'Acceso al dispositivo',
    avanzados_generales: 'Técnico / aviso / ingreso',
    color: 'Color',
    identificacion: 'Identificación',
    detalles_falla: 'Detalles de la falla',
    checklist: 'Checklist',
    danos: 'Daños',
    accesorios: 'Accesorios',
    autorizacion: 'Autorización previa',
};

/** Lugares con error, sin repetir y en el orden de la pantalla. */
export function anclasPendientes(claves: string[]): string[] {
    const con = new Set(
        claves.map((k) => {
            const base = k.split('.')[0];
            return ANCLA_DE[base] ?? base;
        }),
    );
    return ANCLAS.filter((a) => con.has(a));
}

export function primerPendiente(claves: string[]): string | null {
    return anclasPendientes(claves)[0] ?? null;
}
