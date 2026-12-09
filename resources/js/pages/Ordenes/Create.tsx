/**
 * Nueva orden de reparación (recepción del equipo): /panel/ordenes/nueva.
 *
 * Etapa 15, recepción rápida. A la vista, en este orden: cliente, equipo (tipo y modelo
 * vinculados, con variante 4G/5G y código técnico), precio, falla y observaciones, tipo de
 * trabajo, elementos recibidos y ¿enciende?, entrega estimada y acceso al dispositivo. El
 * resto (técnico, color, IMEI, checklist, daños, accesorios…) va en «Opciones avanzadas»,
 * plegado: ahí nunca hay nada obligatorio.
 *
 * «Revisar y crear» valida en Laravel y reserva el número (vista previa). «Volver y
 * corregir» lo libera; «Confirmar» crea la orden con ese número (un doble clic no crea dos).
 * Después se puede mandar la orden por WhatsApp o seguir con otra (mismo cliente, otro
 * equipo…): nunca se copian credenciales, accesorios ni elementos recibidos.
 */
import { Link, router, useForm } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { mensajeError } from '@/components/inventario/catalogo';
import AccesoDispositivo, { errorPin, metodoConDato } from '@/components/ordenes/AccesoDispositivo';
import { errorDePatron, textoAPatron } from '@/components/ordenes/PatronDesbloqueo';
import {
    avisoHorario,
    esPasada,
    fechaHoraIso,
    franja,
    horaPersonalizada,
    sumarDiasHabiles,
    sumarHoras,
    textoEntrega,
} from '@/components/ordenes/recepcion/entrega';
import type { Negocio, OrdenParaCliente } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import ImagenWhatsApp from '@/components/ordenes/recepcion/ImagenWhatsApp';
import TiposTrabajoAgrupados from '@/components/ordenes/recepcion/TiposTrabajoAgrupados';
import BuscadorCliente from '@/components/operaciones/BuscadorCliente';
import SelectorDispositivo from '@/components/operaciones/SelectorDispositivo';
import AdminLayout from '@/layouts/AdminLayout';
import { enviarJson } from '@/lib/http';
import { usePuede } from '@/lib/permisos';
import type { DispositivoOpcion } from '@/types/inventario';
import type { ClienteElegido, OpcionesRecepcion, TipoTrabajoOpcion } from '@/types/operaciones';
import { normalizarImporte, soloImporte } from '@/lib/importe';
import { nombreEquipo } from '@/lib/nombreEquipo';

type Props = {
    opciones: OpcionesRecepcion;
    ahora: string;
    cliente: ClienteElegido | null;
    recibida: OrdenParaCliente | null;
    negocio: Negocio;
};

type Accesorio = { nombre: string; cantidad: number; observacion: string };

/** Lo que se recuerda de la última orden para cargar otra (nunca credenciales ni accesorios). */
type Recordado = {
    numero: string;
    cliente: ClienteElegido | null;
    tipos_trabajo: string[];
    tipos_detalle: Record<string, string>;
    falla_declarada: string;
    precio_modalidad: string;
    precio_desde: string;
    precio_hasta: string;
    fecha_estimada: string;
    medio_comunicacion: string;
    tecnico_id: string;
};

type Inicial = Partial<Omit<Recordado, 'numero' | 'cliente'>> & { cliente?: ClienteElegido | null; copiadoDe?: string; copiados?: string };

const CLAVE_RECORDADO = 'mobilpro.recepcion.ultima';

export default function Create({ opciones, ahora, cliente, recibida, negocio }: Props) {
    const [panel, setPanel] = useState(Boolean(recibida));
    const [inicial, setInicial] = useState<Inicial>({ cliente });
    const [vuelta, setVuelta] = useState(0);

    // Después de crear, Laravel vuelve a esta página con la orden recibida.
    useEffect(() => {
        if (recibida) {
            setPanel(true);
        }
    }, [recibida?.id]);

    const seguir = (como: 'cliente' | 'equipo' | 'comunes') => {
        const r = leerRecordado(recibida?.numero);
        if (!r) {
            // Sin lo recordado (otra pestaña, recarga): al menos el cliente, que viene del servidor.
            router.visit(route('panel.ordenes.create', recibida ? { cliente: recibida.cliente_id } : {}));
            return;
        }
        const entrega = esPasada(r.fecha_estimada, new Date()) ? '' : r.fecha_estimada;
        const precio = { precio_modalidad: r.precio_modalidad, precio_desde: r.precio_desde, precio_hasta: r.precio_hasta };
        const nueva: Inicial =
            como === 'cliente'
                ? { cliente: r.cliente }
                : como === 'equipo'
                  ? {
                        cliente: r.cliente,
                        tipos_trabajo: r.tipos_trabajo,
                        tipos_detalle: r.tipos_detalle,
                        falla_declarada: r.falla_declarada,
                        ...precio,
                        fecha_estimada: entrega,
                        copiadoDe: r.numero,
                        copiados: 'cliente, falla, tipo de trabajo, precio y entrega',
                    }
                  : {
                        cliente: r.cliente,
                        ...precio,
                        fecha_estimada: entrega,
                        medio_comunicacion: r.medio_comunicacion,
                        tecnico_id: r.tecnico_id,
                        copiadoDe: r.numero,
                        copiados: 'cliente, precio, entrega, medio de aviso y técnico',
                    };
        setInicial(nueva);
        setVuelta((v) => v + 1);
        setPanel(false);
        window.scrollTo({ top: 0 });
    };

    return (
        <AdminLayout title="Nueva orden de reparación">
            {panel && recibida ? (
                <PanelRecibida orden={recibida} negocio={negocio} onSeguir={seguir} />
            ) : (
                <Formulario key={vuelta} opciones={opciones} ahora={ahora} inicial={inicial} />
            )}
        </AdminLayout>
    );
}

function leerRecordado(numero?: string): Recordado | null {
    try {
        const r = JSON.parse(sessionStorage.getItem(CLAVE_RECORDADO) ?? 'null') as Recordado | null;
        return r && (!numero || r.numero === numero || r.numero === '') ? r : null;
    } catch {
        return null;
    }
}

/* ------------------------------------------------------------------ */
/* Formulario                                                           */
/* ------------------------------------------------------------------ */

function Formulario({ opciones, ahora, inicial }: { opciones: OpcionesRecepcion; ahora: string; inicial: Inicial }) {
    const [cliente, setCliente] = useState<ClienteElegido | null>(inicial.cliente ?? null);
    // Etapa 16B: sin "ordenes.importes" no se carga precio ni autorización previa (Laravel los rechaza).
    const verImportes = usePuede()('ordenes.importes');
    const puedeCobrar = usePuede()('ordenes.cobrar') && verImportes;
    const [dispositivo, setDispositivo] = useState<DispositivoOpcion | null>(null);
    const [noCatalogado, setNoCatalogado] = useState(false);
    // P01: el modelo se confirma después (el técnico lo vincula desde la ficha).
    const [modeloAConfirmar, setModeloAConfirmar] = useState(false);
    // P01: diagnóstico y cotización (predeterminado) o reparación ya autorizada por el cliente.
    const [tipoOrden, setTipoOrden] = useState<'cotizar' | 'autorizada'>('cotizar');
    const [avisoTipo, setAvisoTipo] = useState('');
    const [avanzados, setAvanzados] = useState(false);
    // P01 v2: desplegables dentro de los recuadros de falla y de precio.
    const [masFalla, setMasFalla] = useState(false);
    const [masPrecio, setMasPrecio] = useState(false);
    // P01b: «¿Cómo se dañó?» con texto libre solo si no es una de las opciones.
    const [danoOtro, setDanoOtro] = useState(false);
    const [previa, setPrevia] = useState<{ numero: string; token: string } | null>(null);
    const [revisando, setRevisando] = useState(false);
    const [errorGeneral, setErrorGeneral] = useState('');
    const token = useRef<string | null>(null);
    const confirmando = useRef(false);
    const arriba = useRef<HTMLDivElement>(null);
    // Campo al que hay que llevar al usuario (se procesa después de dibujar, con «Opciones avanzadas» ya abierta).
    const [destino, setDestino] = useState<{ ancla: string; vez: number } | null>(null);

    const { data, setData, post, processing, errors, setError, clearErrors, transform } = useForm({
        cliente_id: inicial.cliente?.id ?? (null as number | null),
        // Correcciones funcionales: el tipo de cliente es el de su ficha (no se elige en la orden).
        categoria_cliente: (inicial.cliente?.categoria ?? '') as '' | 'minorista' | 'mayorista',
        dispositivo_id: null as number | null,
        codigo_tecnico: '',
        equipo_no_catalogado: '',
        tipo_dispositivo: '',
        color: '',
        imei1: '',
        imei2: '',
        serie: '',
        identificacion_adicional: '',
        estado_encendido: '',
        observaciones_identificacion: '',
        porta_sim: '',
        chip_memoria: '',
        funda: '',
        desbloqueo: 'no_informado',
        credencial_valor: '',
        credencial_consentimiento: false,
        tipos_trabajo: inicial.tipos_trabajo ?? ([] as string[]),
        tipos_detalle: inicial.tipos_detalle ?? ({} as Record<string, string>),
        fecha_ingreso: ahora,
        falla_declarada: inicial.falla_declarada ?? '',
        // Etapa 22: fallas del catálogo del tipo de equipo (varias; no reemplazan el texto del cliente).
        fallas: [] as string[],
        // Correcciones funcionales: cómo se dañó (distinto de la falla declarada).
        como_se_dano: '',
        falla_desde: '',
        antecedentes: '',
        estado_general: '',
        observaciones_recepcion: '',
        fecha_estimada: inicial.fecha_estimada ?? '',
        medio_comunicacion: inicial.medio_comunicacion ?? '',
        danos: [] as string[],
        danos_observaciones: '',
        checklist: opciones.checklist.map((c) => ({ item: c.valor, resultado: 'no_probado', observacion: '' })),
        checklist_observaciones: '',
        accesorios: [] as Accesorio[],
        autorizacion_previa_importe: '',
        autorizacion_previa_detalle: '',
        tecnico_id: inicial.tecnico_id ?? '',
        // P01: «A cotizar» (sin precio) predeterminado; elegir una modalidad sigue siendo obligatorio.
        precio_modalidad: inicial.precio_modalidad || 'cotizar',
        precio_desde: inicial.precio_desde ?? '',
        precio_hasta: inicial.precio_hasta ?? '',
        // Seña o pago inicial (dinero real; vacío o 0 = no paga al recibir).
        pago_inicial_importe: '',
        pago_inicial_medio: '',
    });
    const err = errors as Record<string, string | undefined>;
    type Datos = typeof data;

    /** Cambia un campo y borra su error (el aviso no queda después de corregirlo). */
    const poner = <K extends keyof Datos>(campo: K, valor: Datos[K]) => {
        setData((d) => ({ ...d, [campo]: valor }));
        if (err[campo as string]) {
            clearErrors(campo);
        }
    };

    const armar = (d: Datos) => ({
        ...d,
        dispositivo_id: noCatalogado || modeloAConfirmar ? null : d.dispositivo_id,
        codigo_tecnico: noCatalogado || modeloAConfirmar ? '' : d.codigo_tecnico,
        equipo_no_catalogado: noCatalogado && !modeloAConfirmar ? d.equipo_no_catalogado : '',
        modelo_a_confirmar: modeloAConfirmar,
        // Sin PIN/patrón/contraseña no viaja ningún dato de desbloqueo.
        credencial_valor: metodoConDato(d.desbloqueo) ? d.credencial_valor : '',
        credencial_consentimiento: metodoConDato(d.desbloqueo) ? d.credencial_consentimiento : false,
        precio_modalidad: verImportes ? d.precio_modalidad : '',
        precio_desde: verImportes && ['fijo', 'rango'].includes(d.precio_modalidad) ? d.precio_desde : '',
        precio_hasta: verImportes && ['rango', 'maximo'].includes(d.precio_modalidad) ? d.precio_hasta : '',
        autorizacion_previa_importe: verImportes && tipoOrden === 'autorizada' && d.precio_modalidad !== 'fijo' ? d.autorizacion_previa_importe : '',
        autorizacion_previa_detalle: verImportes && tipoOrden === 'autorizada' && d.precio_modalidad !== 'fijo' ? d.autorizacion_previa_detalle : '',
        pago_inicial_importe: puedeCobrar ? normalizarImporte(d.pago_inicial_importe) : '',
        pago_inicial_medio: puedeCobrar && (importe(d.pago_inicial_importe) ?? 0) > 0 ? d.pago_inicial_medio : '',
        reserva_token: token.current,
    });
    transform(armar);

    // Validación inmediata del desbloqueo (el backend vuelve a validar).
    const errorAccesoLocal = (() => {
        if (!metodoConDato(data.desbloqueo) || data.credencial_valor === '') {
            return null;
        }
        if (data.desbloqueo === 'pin') {
            return errorPin(data.credencial_valor, null);
        }
        if (data.desbloqueo === 'patron') {
            return errorDePatron(textoAPatron(data.credencial_valor));
        }
        return null;
    })();

    /**
     * Lleva al usuario al campo pendiente: abre la sección plegable que lo contiene, desplaza
     * la pantalla (dejándolo debajo del encabezado fijo) y pone el foco en él, sin tocar
     * ningún valor cargado.
     */
    const irA = (ancla: string | null) => {
        if (!ancla) {
            arriba.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            return;
        }
        if (ANCLAS_AVANZADAS.has(ancla)) {
            setAvanzados(true);
        }
        if (ANCLAS_FALLA.has(ancla)) {
            setMasFalla(true);
        }
        if (ANCLAS_PRECIO.has(ancla)) {
            setMasPrecio(true);
        }
        setDestino({ ancla, vez: Date.now() });
    };

    useEffect(() => {
        if (!destino) {
            return;
        }
        const el = document.querySelector<HTMLElement>(`[data-campo="${destino.ancla}"]`);
        if (!el) {
            arriba.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            return;
        }
        const suave = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        el.scrollIntoView({ behavior: suave ? 'smooth' : 'auto', block: 'start' });
        // Foco en el primer control del campo (botón de opción, buscador o texto), sin otro salto.
        el.querySelector<HTMLElement>('[role=radio], input:not([type=hidden]):not([disabled]), textarea, select, button:not([disabled])')?.focus({
            preventScroll: true,
        });
    }, [destino]);

    /** Lo obligatorio, antes de ir al servidor (mismos textos que Laravel). */
    const faltantes = (): Record<string, string> => {
        const e: Record<string, string> = {};
        if (!data.cliente_id) {
            e.cliente_id = 'Elegí o creá el cliente.';
        }
        if (data.cliente_id && !data.categoria_cliente) {
            e.categoria_cliente = TEXTO_SIN_CATEGORIA;
        }
        if (!modeloAConfirmar && (noCatalogado ? data.equipo_no_catalogado.trim() === '' : !data.dispositivo_id)) {
            e[noCatalogado ? 'equipo_no_catalogado' : 'dispositivo_id'] = noCatalogado
                ? 'Escribí la marca y el modelo.'
                : 'Elegí el modelo del equipo.';
        }
        // Alcanza con la falla escrita o con «¿Cómo se dañó?» (cada dato se guarda por separado).
        const falla = data.falla_declarada.trim();
        const comoSeDano = data.como_se_dano.trim();
        if (falla === '' && comoSeDano === '' && data.fallas.length === 0) {
            e.falla_declarada = 'Escribí la falla que informa el cliente, elegí una falla frecuente o cómo se dañó el equipo.';
            e.como_se_dano = 'Indicá cómo se dañó el equipo (o «No sabe») o escribí la falla.';
        } else {
            if (falla !== '' && falla.length < 3) {
                e.falla_declarada = 'Escribí al menos 3 caracteres.';
            }
            if (comoSeDano !== '' && comoSeDano.length < 2) {
                e.como_se_dano = 'Escribí al menos 2 caracteres.';
            }
        }
        if (verImportes && !data.precio_modalidad) {
            e.precio_desde = 'Elegí la modalidad de precio.';
        }
        if (
            verImportes &&
            tipoOrden === 'autorizada' &&
            data.precio_modalidad !== 'fijo' &&
            !((importe(data.autorizacion_previa_importe) ?? 0) > 0)
        ) {
            e.autorizacion_previa_importe = 'Escribí hasta qué importe autorizó el cliente.';
        }
        const desde = importe(data.precio_desde);
        const hasta = importe(data.precio_hasta);
        if (verImportes && ['fijo', 'rango'].includes(data.precio_modalidad) && !(desde && desde > 0)) {
            e.precio_desde = 'Escribí un importe mayor a cero.';
        }
        if (verImportes && ['rango', 'maximo'].includes(data.precio_modalidad) && !(hasta && hasta > 0)) {
            e.precio_hasta = 'Escribí un importe mayor a cero.';
        }
        if (verImportes && data.precio_modalidad === 'rango' && desde && hasta && hasta <= desde) {
            e.precio_hasta = 'El «hasta» tiene que ser mayor que el «desde».';
        }
        const sena = importe(data.pago_inicial_importe) ?? 0;
        const referencia = data.precio_modalidad === 'fijo' ? desde : hasta;
        if (puedeCobrar && sena > 0 && !data.pago_inicial_medio) {
            e.pago_inicial_medio = 'Elegí el medio de pago de la seña.';
        }
        if (puedeCobrar && sena > 0 && referencia && sena > referencia) {
            e.pago_inicial_importe = 'La seña no puede superar el precio informado.';
        }
        if (esPasada(data.fecha_estimada, new Date())) {
            e.fecha_estimada = 'La entrega estimada no puede ser en el pasado.';
        }
        if (errorAccesoLocal) {
            e.credencial_valor = errorAccesoLocal;
        }
        return e;
    };

    const revisar = async (ev?: FormEvent) => {
        ev?.preventDefault();
        if (revisando || previa) {
            return;
        }
        setErrorGeneral('');
        clearErrors();
        const locales = faltantes();
        if (Object.keys(locales).length > 0) {
            setError(locales as never);
            irA(primerPendiente(Object.keys(locales)));
            return;
        }
        setRevisando(true);
        try {
            const r = await enviarJson<{ numero: string; token: string; errors?: Record<string, string[]> }>(
                route('panel.ordenes.vista-previa'),
                'POST',
                { ...armar(data), reserva_token: null },
            );
            if (r.ok) {
                token.current = r.datos.token;
                setPrevia({ numero: r.datos.numero, token: r.datos.token });
                return;
            }
            if (r.status === 422 && r.datos.errors) {
                setError(Object.fromEntries(Object.entries(r.datos.errors).map(([k, v]) => [k, v[0]])) as never);
                irA(primerPendiente(Object.keys(r.datos.errors)));
                return;
            }
            setErrorGeneral(mensajeError({ ...r.datos, status: r.status }));
        } catch {
            setErrorGeneral('No hay conexión con el servidor. Revisá la red y volvé a intentar.');
        } finally {
            setRevisando(false);
        }
    };

    const volverACorregir = () => {
        const t = token.current;
        token.current = null;
        setPrevia(null);
        if (t) {
            // Se libera el número para la próxima vista previa (no quedan huecos).
            void enviarJson(route('panel.ordenes.vista-previa.liberar'), 'POST', { token: t });
        }
    };

    const confirmar = () => {
        if (confirmando.current || processing || !previa) {
            return;
        }
        confirmando.current = true;
        recordar(previa.numero);
        post(route('panel.ordenes.store'), {
            preserveScroll: false,
            onSuccess: () => setData((d) => ({ ...d, credencial_valor: '' })),
            onError: (e) => {
                // La reserva sigue siendo de este usuario: la próxima vista previa la reutiliza.
                setPrevia(null);
                const errores = e as Record<string, string>;
                if (errores.reserva_token) {
                    token.current = null;
                    setErrorGeneral(errores.reserva_token);
                }
                irA(primerPendiente(Object.keys(errores)));
            },
            onFinish: () => {
                confirmando.current = false;
            },
        });
    };

    const recordar = (numero: string) => {
        const r: Recordado = {
            numero,
            cliente,
            tipos_trabajo: data.tipos_trabajo,
            tipos_detalle: data.tipos_detalle,
            falla_declarada: data.falla_declarada,
            precio_modalidad: data.precio_modalidad,
            precio_desde: data.precio_desde,
            precio_hasta: data.precio_hasta,
            fecha_estimada: data.fecha_estimada,
            medio_comunicacion: data.medio_comunicacion,
            tecnico_id: data.tecnico_id,
        };
        try {
            sessionStorage.setItem(CLAVE_RECORDADO, JSON.stringify(r));
        } catch {
            // sin almacenamiento: «otra orden» solo conserva el cliente
        }
    };

    // Ctrl+Enter (o Cmd+Enter): revisar y crear desde cualquier campo.
    useEffect(() => {
        const tecla = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && !previa) {
                e.preventDefault();
                void revisar();
            }
        };
        window.addEventListener('keydown', tecla);
        return () => window.removeEventListener('keydown', tecla);
    });

    const elegirCliente = (c: ClienteElegido | null) => {
        setCliente(c);
        poner('cliente_id', c?.id ?? null);
        setData((x) => ({ ...x, cliente_id: c?.id ?? null, categoria_cliente: c?.categoria ?? '' }));
        clearErrors('categoria_cliente');
    };

    const elegirDispositivo = (d: DispositivoOpcion | null) => {
        setDispositivo(d);
        setAvisoTipo('');
        setData((x) => ({ ...x, dispositivo_id: d?.id ?? null, codigo_tecnico: d?.codigo ?? '', tipo_dispositivo: d?.tipo ?? x.tipo_dispositivo }));
        if (d) {
            clearErrors('dispositivo_id', 'codigo_tecnico', 'tipo_dispositivo');
        }
    };

    // Etapa 22: identificación y fallas según el tipo de equipo elegido.
    const tipoElegido = opciones.tipos_dispositivo.find((o) => o.valor === data.tipo_dispositivo);
    const fallasTipo = tipoElegido?.fallas ?? [];
    const esOtroId = (id: string) => esOtroDe(opciones.tipos_trabajo, id);
    const fallaConTipos = (falla: string, antes: string[], despues: string[], detalle: Record<string, string>) =>
        fallaConTiposDe(opciones.tipos_trabajo, falla, antes, despues, detalle);
    const porSerie = tipoElegido?.identificacion === 'serie';
    useEffect(() => {
        const validas = data.fallas.filter((f) => fallasTipo.some((o) => o.valor === f));
        if (validas.length !== data.fallas.length) {
            setData('fallas', validas);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data.tipo_dispositivo]);
    const alternarFalla = (v: string) => setData('fallas', data.fallas.includes(v) ? data.fallas.filter((x) => x !== v) : [...data.fallas, v]);

    const elegirTipo = (t: string) => {
        if (dispositivo?.tipo && dispositivo.tipo !== t) {
            const actual = opciones.tipos_dispositivo.find((o) => o.valor === dispositivo.tipo)?.texto.toLowerCase();
            setAvisoTipo(
                `«${nombreEquipo(dispositivo.marca, dispositivo.etiqueta ?? dispositivo.modelo)}» es ${actual}: se quitó el modelo. Elegí uno del tipo nuevo.`,
            );
            setDispositivo(null);
            setData((x) => ({ ...x, tipo_dispositivo: t, dispositivo_id: null, codigo_tecnico: '' }));
            return;
        }
        setAvisoTipo('');
        poner('tipo_dispositivo', data.tipo_dispositivo === t && !dispositivo ? '' : t);
    };

    const setChecklist = (i: number, campo: 'resultado' | 'observacion', valor: string) =>
        setData(
            'checklist',
            data.checklist.map((c, j) => (j === i ? { ...c, [campo]: valor } : c)),
        );

    const agregarAccesorio = (nombre = '') => {
        if (nombre && data.accesorios.some((a) => a.nombre === nombre)) {
            return;
        }
        setData('accesorios', [...data.accesorios, { nombre, cantidad: 1, observacion: '' }]);
    };

    // Pendientes en el orden de la pantalla: cada uno se resalta y se puede ir de uno al siguiente.
    const pendientes = anclasPendientes(Object.keys(err));
    const errorAvanzados = pendientes.some((a) => ANCLAS_AVANZADAS.has(a));
    /** Clases y marca de un campo al que se puede llevar al usuario. */
    const marca = (ancla: string, extra = '') =>
        `scroll-mt-28 rounded-lg transition-shadow ${pendientes.includes(ancla) ? 'ring-2 ring-red-400 ring-offset-4 ring-offset-white' : ''} ${extra}`;
    const textoPrecio = precioTexto(data.precio_modalidad, data.precio_desde, data.precio_hasta);
    const erroresDetalle = Object.fromEntries(
        Object.entries(err)
            .filter(([k]) => k.startsWith('tipos_detalle.'))
            .map(([k, v]) => [k.slice('tipos_detalle.'.length), v]),
    );

    return (
        <form onSubmit={revisar} className="mx-auto max-w-3xl space-y-3 pb-24" noValidate>
            <div ref={arriba} className="flex scroll-mt-24 items-center justify-between gap-3">
                <div>
                    <h2 className="text-lg font-semibold text-gray-800">Nueva orden de reparación</h2>
                    <p className="text-sm text-gray-500">El número se reserva al revisar y se asigna al confirmar.</p>
                </div>
                <Link href={route('panel.ordenes.index')} className={botonSecundario}>
                    Volver
                </Link>
            </div>

            {inicial.copiadoDe && (
                <p className="rounded-xl border border-brand-200 bg-brand-50 px-4 py-2 text-sm text-brand-800">
                    Datos copiados de <strong>{inicial.copiadoDe}</strong>: {inicial.copiados}. Revisalos antes de crear.
                </p>
            )}

            {(pendientes.length > 0 || errorGeneral) && (
                <div role="alert" className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    {errorGeneral && <p>{errorGeneral}</p>}
                    {pendientes.length > 0 && (
                        <>
                            <p className="font-medium">
                                {pendientes.length === 1 ? 'Falta completar 1 dato:' : `Faltan completar ${pendientes.length} datos:`}
                            </p>
                            <div className="mt-1.5 flex flex-wrap gap-1.5">
                                {pendientes.map((a) => (
                                    <button
                                        key={a}
                                        type="button"
                                        onClick={() => irA(a)}
                                        className="rounded-full border border-red-300 bg-white px-2.5 py-0.5 text-xs font-medium text-red-700 hover:bg-red-100"
                                    >
                                        {ETIQUETAS[a] ?? a}
                                    </button>
                                ))}
                            </div>
                        </>
                    )}
                </div>
            )}

            <Bloque titulo="Cliente" obligatorio>
                <div data-campo="cliente_id" className={marca('cliente_id')}>
                    <BuscadorCliente valor={cliente} onChange={elegirCliente} error={err.cliente_id} />
                </div>
                {cliente && (
                    <div data-campo="categoria_cliente" className={marca('categoria_cliente', 'mt-2')}>
                        <p className="text-xs text-gray-500">
                            {CATEGORIAS_ORDEN.find((c) => c.valor === data.categoria_cliente)?.texto ?? 'Tipo sin definir en la ficha'} (de la ficha
                            del cliente)
                        </p>
                        {err.categoria_cliente && <p className="mt-1 text-xs text-red-500">{err.categoria_cliente}</p>}
                    </div>
                )}
            </Bloque>

            <Bloque titulo="Equipo" obligatorio>
                <div data-campo="tipo_dispositivo" className={marca('tipo_dispositivo', 'mb-3')}>
                    <div role="radiogroup" aria-label="Tipo de equipo" className="flex flex-wrap gap-2">
                        {opciones.tipos_dispositivo.map((t) => (
                            <Opcion key={t.valor} activo={data.tipo_dispositivo === t.valor} onClick={() => elegirTipo(t.valor)}>
                                {t.texto}
                            </Opcion>
                        ))}
                    </div>
                    {err.tipo_dispositivo && <p className="mt-1 text-xs text-red-500">{err.tipo_dispositivo}</p>}
                </div>
                {avisoTipo && (
                    <p role="status" className="mb-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        {avisoTipo}
                    </p>
                )}
                <div data-campo="dispositivo_id" className={marca('dispositivo_id')}>
                    {modeloAConfirmar ? (
                        <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                            <p className="font-medium">Modelo a confirmar</p>
                            <p className="text-xs">
                                El técnico confirma el modelo desde la orden. Podés anotar lo que se sepa en «Falla» u observaciones.
                            </p>
                            <button
                                type="button"
                                onClick={() => setModeloAConfirmar(false)}
                                className="mt-1 text-sm font-medium text-brand-600 underline"
                            >
                                Elegir el modelo ahora
                            </button>
                        </div>
                    ) : !noCatalogado ? (
                        <>
                            <SelectorDispositivo
                                valor={dispositivo}
                                onChange={elegirDispositivo}
                                tipo={data.tipo_dispositivo || undefined}
                                detalle
                                error={err.dispositivo_id ?? err.codigo_tecnico}
                            />
                            <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1">
                                <button type="button" onClick={() => setNoCatalogado(true)} className="text-sm font-medium text-brand-600 underline">
                                    El modelo no está en el catálogo
                                </button>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setModeloAConfirmar(true);
                                        clearErrors('dispositivo_id');
                                    }}
                                    className="text-sm font-medium text-brand-600 underline"
                                >
                                    No sé el modelo: confirmarlo después
                                </button>
                            </div>
                        </>
                    ) : (
                        <>
                            <Campo
                                label="Marca y modelo"
                                ayuda="Se registra tal cual y queda como solicitud de alta en el catálogo (no se crea solo)."
                                error={err.equipo_no_catalogado}
                            >
                                <input
                                    value={data.equipo_no_catalogado}
                                    onChange={(e) => poner('equipo_no_catalogado', e.target.value)}
                                    placeholder="Ej.: Motorola Moto G100"
                                    className={inputClase}
                                />
                            </Campo>
                            <button
                                type="button"
                                onClick={() => setNoCatalogado(false)}
                                className="mt-2 text-sm font-medium text-brand-600 underline"
                            >
                                Buscar en el catálogo
                            </button>
                        </>
                    )}
                </div>
            </Bloque>

            {/* P01 v2: la falla primero. Los tipos de trabajo la completan; el resto, opcional y plegado en el mismo recuadro. */}
            <Bloque titulo="Falla" obligatorio>
                <div data-campo="falla_declarada" className={marca('falla_declarada')}>
                    <Campo
                        label="Descripción de la falla"
                        ayuda="Lo que cuenta el cliente, con sus palabras. Los tipos de trabajo de abajo la completan."
                        error={err.falla_declarada}
                    >
                        <textarea
                            value={data.falla_declarada}
                            onChange={(e) => poner('falla_declarada', e.target.value)}
                            rows={3}
                            aria-invalid={Boolean(err.falla_declarada)}
                            className={`${inputClase} h-auto py-2 text-base`}
                        />
                    </Campo>
                </div>
                <div data-campo="tipos_trabajo" className={marca('tipos_trabajo', 'mt-3')}>
                    <p className="mb-2 text-xs font-medium text-gray-500">Tipo de trabajo (opcional, hasta 6)</p>
                    <TiposTrabajoAgrupados
                        tipos={opciones.tipos_trabajo}
                        grupos={opciones.grupos_trabajo}
                        detalles={opciones.detalles_trabajo}
                        valor={data.tipos_trabajo}
                        onChange={(v) =>
                            setData((x) => ({
                                ...x,
                                tipos_trabajo: v,
                                tipos_detalle: Object.fromEntries(Object.entries(x.tipos_detalle).filter(([k]) => v.includes(k))),
                                falla_declarada: fallaConTipos(x.falla_declarada, x.tipos_trabajo, v, x.tipos_detalle),
                            }))
                        }
                        detalle={data.tipos_detalle}
                        onDetalle={(id, texto) =>
                            setData((x) => ({
                                ...x,
                                tipos_detalle: { ...x.tipos_detalle, [id]: texto },
                                falla_declarada: esOtroId(id)
                                    ? cambiarSegmento(x.falla_declarada, x.tipos_detalle[id] ?? '', texto)
                                    : x.falla_declarada,
                            }))
                        }
                        error={err.tipos_trabajo ?? Object.entries(err).find(([k]) => k.startsWith('tipos_trabajo.'))?.[1]}
                        erroresDetalle={erroresDetalle}
                    />
                </div>
                <Desplegable
                    abierto={masFalla}
                    onToggle={() => setMasFalla(!masFalla)}
                    titulo="Más sobre la falla (opcional)"
                    resumen={[data.como_se_dano, ...data.fallas.map((f) => fallasTipo.find((x) => x.valor === f)?.texto ?? '')]
                        .filter(Boolean)
                        .join(' · ')}
                    conError={Boolean(err.como_se_dano || err.fallas)}
                >
                    <div data-campo="como_se_dano" className={marca('como_se_dano')}>
                        <Campo label="¿Cómo se dañó?" ayuda="Lo que pasó (caída, líquido…), no la falla." error={err.como_se_dano}>
                            <div className="flex flex-wrap gap-2">
                                {COMO_SE_DANO.map((t) => (
                                    <Opcion
                                        key={t}
                                        activo={!danoOtro && data.como_se_dano === t}
                                        onClick={() => {
                                            setDanoOtro(false);
                                            poner('como_se_dano', data.como_se_dano === t ? '' : t);
                                        }}
                                    >
                                        {t}
                                    </Opcion>
                                ))}
                                <Opcion
                                    activo={danoOtro}
                                    onClick={() => {
                                        setDanoOtro(true);
                                        if (COMO_SE_DANO.includes(data.como_se_dano)) poner('como_se_dano', '');
                                    }}
                                >
                                    Otro
                                </Opcion>
                            </div>
                            {danoOtro && (
                                <textarea
                                    value={data.como_se_dano}
                                    onChange={(e) => poner('como_se_dano', e.target.value)}
                                    rows={2}
                                    maxLength={2000}
                                    placeholder="Contá qué le pasó al equipo"
                                    aria-label="Cómo se dañó"
                                    aria-invalid={Boolean(err.como_se_dano)}
                                    className={`${inputClase} mt-2 h-auto py-2`}
                                />
                            )}
                        </Campo>
                    </div>
                    {fallasTipo.length > 0 && (
                        <div data-campo="fallas" className="mt-3">
                            <p className="mb-1.5 text-sm font-medium text-gray-700">Fallas frecuentes de {tipoElegido?.texto.toLowerCase()}</p>
                            <div className="flex flex-wrap gap-2" role="group" aria-label="Fallas frecuentes">
                                {fallasTipo.map((f) => (
                                    <Opcion key={f.valor} activo={data.fallas.includes(f.valor)} onClick={() => alternarFalla(f.valor)} multiple>
                                        {f.texto}
                                    </Opcion>
                                ))}
                            </div>
                            {err.fallas && <p className="mt-1 text-xs text-red-500">{err.fallas}</p>}
                        </div>
                    )}
                </Desplegable>
            </Bloque>

            {/* P01 v2: precio, modalidad, autorización y seña en un solo recuadro. */}
            {verImportes && (
                <Bloque titulo="Precio" ayuda="Vacío: a cotizar con el diagnóstico. Con precio fijo, el cliente ya aceptó.">
                    <div data-campo="precio_desde" className={marca('precio_desde')}>
                        {data.precio_modalidad === 'rango' || data.precio_modalidad === 'maximo' ? (
                            <p className="text-sm text-gray-700">
                                <span className="font-semibold">{textoPrecio}</span>{' '}
                                <button type="button" onClick={() => irA('precio_avanzado')} className="font-medium text-brand-600 underline">
                                    Cambiar
                                </button>
                            </p>
                        ) : (
                            <Importe
                                valor={data.precio_modalidad === 'fijo' ? data.precio_desde : ''}
                                onChange={(v) => {
                                    setData((d) => ({ ...d, precio_desde: v, precio_modalidad: v.trim() === '' ? 'cotizar' : 'fijo' }));
                                    clearErrors('precio_desde');
                                }}
                                error={err.precio_desde}
                                etiqueta="Precio"
                            />
                        )}
                    </div>
                    <p className="mt-2 text-sm font-semibold text-gray-800">
                        {tipoOrden === 'autorizada' || data.precio_modalidad === 'fijo' ? 'Reparación autorizada' : 'Diagnóstico y cotización'}
                        <span className="ml-1 font-normal text-gray-500">
                            {tipoOrden === 'autorizada' || data.precio_modalidad === 'fijo'
                                ? '· el técnico repara sin esperar otra aprobación.'
                                : '· el técnico diagnostica y cotiza; no repara sin aprobación.'}
                        </span>
                    </p>
                    <Desplegable
                        abierto={masPrecio}
                        onToggle={() => setMasPrecio(!masPrecio)}
                        titulo={puedeCobrar ? 'Aproximado, máximo, autorización y seña (opcional)' : 'Aproximado, máximo y autorización (opcional)'}
                        resumen={[
                            data.precio_modalidad === 'rango' || data.precio_modalidad === 'maximo' ? textoPrecio : '',
                            tipoOrden === 'autorizada' ? 'Autorizada' : '',
                            (importe(data.pago_inicial_importe) ?? 0) > 0 ? `Seña $ ${data.pago_inicial_importe}` : '',
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                        conError={Boolean(
                            err.precio_hasta ||
                            err.autorizacion_previa_importe ||
                            err.autorizacion_previa_detalle ||
                            err.pago_inicial_importe ||
                            err.pago_inicial_medio,
                        )}
                    >
                        <div data-campo="precio_avanzado" className={marca('precio_avanzado')}>
                            <p className="mb-1.5 text-sm font-medium text-gray-700">Cómo se informa el precio</p>
                            <div role="radiogroup" aria-label="Modalidad del precio" className="flex flex-wrap gap-2">
                                {opciones.precio_modalidades.map((m) => (
                                    <Opcion
                                        key={m.valor}
                                        activo={data.precio_modalidad === m.valor}
                                        onClick={() => setData('precio_modalidad', m.valor)}
                                    >
                                        {m.valor === 'cotizar'
                                            ? 'A cotizar'
                                            : m.valor === 'fijo'
                                              ? 'Fijo'
                                              : m.valor === 'rango'
                                                ? 'Aproximado'
                                                : 'Máximo'}
                                    </Opcion>
                                ))}
                            </div>
                            {data.precio_modalidad === 'fijo' && <p className="mt-2 text-xs text-gray-500">Cargá el importe arriba, en «Precio».</p>}
                            {(data.precio_modalidad === 'rango' || data.precio_modalidad === 'maximo') && (
                                <div className="mt-3 flex flex-wrap items-start gap-2 text-sm text-gray-700">
                                    {data.precio_modalidad === 'rango' && <span className="pt-2.5">Entre</span>}
                                    {data.precio_modalidad === 'maximo' && <span className="pt-2.5">Hasta</span>}
                                    {data.precio_modalidad !== 'maximo' && (
                                        <div>
                                            <Importe
                                                valor={data.precio_desde}
                                                onChange={(v) => poner('precio_desde', v)}
                                                error={err.precio_desde}
                                                etiqueta="Importe"
                                            />
                                        </div>
                                    )}
                                    {data.precio_modalidad === 'rango' && <span className="pt-2.5">y</span>}
                                    <div>
                                        <Importe
                                            valor={data.precio_hasta}
                                            onChange={(v) => poner('precio_hasta', v)}
                                            error={err.precio_hasta}
                                            etiqueta={data.precio_modalidad === 'rango' ? 'Hasta' : 'Importe máximo'}
                                        />
                                    </div>
                                </div>
                            )}
                            {textoPrecio && data.precio_modalidad !== 'fijo' && (
                                <p className="mt-2 text-sm font-semibold text-brand-700">{textoPrecio}</p>
                            )}
                        </div>
                        {data.precio_modalidad !== 'fijo' && (
                            <div data-campo="autorizacion" className={marca('autorizacion', 'mt-4 border-t border-gray-100 pt-3')}>
                                <p className="mb-1.5 text-sm font-medium text-gray-700">Tipo de orden</p>
                                <div role="radiogroup" aria-label="Tipo de orden" className="flex flex-wrap gap-2">
                                    <Opcion activo={tipoOrden === 'cotizar'} onClick={() => setTipoOrden('cotizar')}>
                                        Diagnóstico y cotización
                                    </Opcion>
                                    <Opcion activo={tipoOrden === 'autorizada'} onClick={() => setTipoOrden('autorizada')}>
                                        Reparación autorizada
                                    </Opcion>
                                </div>
                                {tipoOrden === 'autorizada' && (
                                    <div className="mt-3">
                                        <p className="mb-2 text-xs text-gray-500">
                                            El cliente autoriza reparar hasta un importe sin esperar el presupuesto.
                                        </p>
                                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-[12rem_1fr]">
                                            <Campo label="Hasta $" error={err.autorizacion_previa_importe}>
                                                <input
                                                    value={data.autorizacion_previa_importe}
                                                    onChange={(e) => poner('autorizacion_previa_importe', soloImporte(e.target.value))}
                                                    inputMode="decimal"
                                                    placeholder="0"
                                                    className={inputClase}
                                                />
                                            </Campo>
                                            <Campo label="Qué autoriza" error={err.autorizacion_previa_detalle}>
                                                <input
                                                    value={data.autorizacion_previa_detalle}
                                                    onChange={(e) => poner('autorizacion_previa_detalle', e.target.value)}
                                                    placeholder="Ej.: cambio de módulo"
                                                    className={inputClase}
                                                />
                                            </Campo>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}
                        {puedeCobrar && (
                            <div className="mt-4 border-t border-gray-100 pt-3">
                                <p className="text-sm font-medium text-gray-700">Seña o pago al recibir</p>
                                <p className="mb-2 text-xs text-gray-500">
                                    Dinero que deja el cliente ahora. No es el precio. Vacío o 0: no paga al recibir; el resto queda pendiente en la
                                    orden.
                                </p>
                                <div className="flex flex-wrap items-start gap-2">
                                    <div data-campo="pago_inicial_importe" className={marca('pago_inicial_importe')}>
                                        <Importe
                                            valor={data.pago_inicial_importe}
                                            onChange={(v) => poner('pago_inicial_importe', v)}
                                            error={err.pago_inicial_importe}
                                            etiqueta="Seña"
                                        />
                                    </div>
                                    {(importe(data.pago_inicial_importe) ?? 0) > 0 && (
                                        <div data-campo="pago_inicial_medio" className={marca('pago_inicial_medio')}>
                                            <select
                                                value={data.pago_inicial_medio}
                                                onChange={(e) => poner('pago_inicial_medio', e.target.value)}
                                                aria-label="Medio de pago de la seña"
                                                className={`${inputClase} w-48`}
                                            >
                                                <option value="">Medio de pago…</option>
                                                {(opciones.medios_pago ?? []).map((m) => (
                                                    <option key={m.valor} value={m.valor}>
                                                        {m.texto}
                                                    </option>
                                                ))}
                                            </select>
                                            {err.pago_inicial_medio && <p className="mt-1 text-xs text-red-500">{err.pago_inicial_medio}</p>}
                                        </div>
                                    )}
                                </div>
                                {(() => {
                                    const ref = importe(data.precio_modalidad === 'fijo' ? data.precio_desde : data.precio_hasta);
                                    const sena = importe(data.pago_inicial_importe) ?? 0;
                                    return ref && ref > 0 ? (
                                        <p className="mt-2 text-sm text-gray-700">
                                            {sena >= ref ? 'Paga el total.' : sena > 0 ? 'Saldo restante' : 'Sin seña: saldo'}
                                            {sena < ref && (
                                                <span className="font-semibold">
                                                    {' '}
                                                    {(ref - sena).toLocaleString('es-AR', { style: 'currency', currency: 'ARS' })}
                                                </span>
                                            )}
                                            {data.precio_modalidad !== 'fijo' && (
                                                <span className="text-xs text-gray-500"> (sobre el máximo informado)</span>
                                            )}
                                        </p>
                                    ) : null;
                                })()}
                            </div>
                        )}
                    </Desplegable>
                </Bloque>
            )}

            <section className={`rounded-2xl border bg-white ${errorAvanzados ? 'border-red-300' : 'border-gray-200'}`}>
                <button
                    type="button"
                    onClick={() => setAvanzados(!avanzados)}
                    aria-expanded={avanzados}
                    className="flex w-full items-center justify-between gap-3 px-4 py-3 text-left sm:px-5"
                >
                    <span>
                        <span className="block text-base font-semibold text-gray-800">Opciones avanzadas</span>
                        <span className="block text-xs text-gray-500">
                            Qué trae, si enciende, acceso, entrega, técnico, IMEI, checklist… Todo opcional.
                        </span>
                    </span>
                    <ChevronDown className={`size-5 shrink-0 text-gray-500 transition-transform ${avanzados ? 'rotate-180' : ''}`} />
                </button>
                {avanzados && (
                    <div className="space-y-5 border-t border-gray-100 px-4 py-4 sm:px-5">
                        <Bloque plano titulo="Recepción">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <p className="mb-2 text-sm font-medium text-gray-700">Elementos recibidos</p>
                                    <div className="space-y-2">
                                        {opciones.elementos.map((el) => {
                                            const campo = el.valor as 'porta_sim' | 'chip_memoria' | 'funda';
                                            return (
                                                <div key={el.valor} data-campo={campo} className={marca(campo, 'px-1 py-0.5')}>
                                                    <div className="flex items-center justify-between gap-3">
                                                        <span className="text-sm text-gray-700">¿Con {el.texto.toLowerCase()}?</span>
                                                        <div
                                                            role="radiogroup"
                                                            aria-label={`¿Con ${el.texto.toLowerCase()}?`}
                                                            className="flex gap-1.5"
                                                        >
                                                            {(['si', 'no'] as const).map((v) => (
                                                                <Opcion key={v} activo={data[campo] === v} onClick={() => poner(campo, v)} chico>
                                                                    {v === 'si' ? 'Sí' : 'No'}
                                                                </Opcion>
                                                            ))}
                                                        </div>
                                                    </div>
                                                    {err[campo] && <p className="text-right text-xs text-red-500">{err[campo]}</p>}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                                <div data-campo="estado_encendido" className={marca('estado_encendido', 'px-1 py-0.5')}>
                                    <p className="mb-2 text-sm font-medium text-gray-700">¿Enciende?</p>
                                    <div role="radiogroup" aria-label="¿Enciende?" className="flex gap-1.5">
                                        {opciones.encendido_recepcion.map((o) => (
                                            <Opcion
                                                key={o.valor}
                                                activo={data.estado_encendido === o.valor}
                                                onClick={() => poner('estado_encendido', o.valor)}
                                            >
                                                {o.texto}
                                            </Opcion>
                                        ))}
                                    </div>
                                    <p className="mt-2 text-xs font-medium text-amber-700">⚠ Esta acción implica responsabilidades.</p>
                                    {err.estado_encendido && <p className="mt-1 text-xs text-red-500">{err.estado_encendido}</p>}
                                </div>
                            </div>
                        </Bloque>

                        <Bloque plano titulo="Entrega estimada" ayuda="Opcional.">
                            <div data-campo="fecha_estimada" className={marca('fecha_estimada')}>
                                <Entrega
                                    valor={data.fecha_estimada}
                                    onChange={(v) => poner('fecha_estimada', v)}
                                    horarios={opciones.horarios}
                                    error={err.fecha_estimada}
                                />
                            </div>
                        </Bloque>

                        <Bloque
                            plano
                            titulo="Acceso al dispositivo"
                            ayuda="Cómo se desbloquea para probarlo. Si el cliente no lo da, elegí «No proporcionado»."
                        >
                            <div data-campo="desbloqueo" className={marca('desbloqueo')}>
                                <AccesoDispositivo
                                    opciones={opciones.desbloqueo}
                                    metodo={data.desbloqueo}
                                    valor={data.credencial_valor}
                                    consentimiento={data.credencial_consentimiento}
                                    onMetodo={(m) => setData('desbloqueo', m)}
                                    onValor={(v) => setData('credencial_valor', v)}
                                    onConsentimiento={(c) => setData('credencial_consentimiento', c)}
                                    errores={{
                                        metodo: err.desbloqueo,
                                        valor: errorAccesoLocal ?? err.credencial_valor,
                                        consentimiento: err.credencial_consentimiento,
                                    }}
                                />
                            </div>
                        </Bloque>

                        <div data-campo="avanzados_generales" className={marca('avanzados_generales', 'grid grid-cols-1 gap-3 sm:grid-cols-3')}>
                            <Campo label="Técnico asignado" error={err.tecnico_id}>
                                <Select
                                    valor={data.tecnico_id}
                                    onChange={(v) => poner('tecnico_id', v)}
                                    opciones={[{ valor: '', texto: 'Sin asignar' }, ...opciones.tecnicos]}
                                />
                            </Campo>
                            <Campo label="Avisarle por" error={err.medio_comunicacion}>
                                <Select
                                    valor={data.medio_comunicacion}
                                    onChange={(v) => poner('medio_comunicacion', v)}
                                    opciones={[{ valor: '', texto: 'Sin preferencia' }, ...opciones.medios_comunicacion]}
                                />
                            </Campo>
                            <Campo label="Ingreso" ayuda="Ahora, salvo que lo cambies." error={err.fecha_ingreso}>
                                <input
                                    type="datetime-local"
                                    value={data.fecha_ingreso}
                                    onChange={(e) => poner('fecha_ingreso', e.target.value)}
                                    className={inputClase}
                                />
                            </Campo>
                        </div>

                        <div data-campo="observaciones_recepcion" className={marca('observaciones_recepcion')}>
                            <Campo
                                label="Observaciones de recepción"
                                ayuda="Lo que ves al recibirlo (marcas, faltantes…). No es el diagnóstico."
                                error={err.observaciones_recepcion}
                            >
                                <textarea
                                    value={data.observaciones_recepcion}
                                    onChange={(e) => poner('observaciones_recepcion', e.target.value)}
                                    rows={2}
                                    className={`${inputClase} h-auto py-2`}
                                />
                            </Campo>
                        </div>

                        <div data-campo="color" className={marca('color')}>
                            <Color colores={opciones.colores} valor={data.color} onChange={(v) => poner('color', v)} error={err.color} />
                        </div>

                        <div data-campo="identificacion" className={marca('identificacion')}>
                            <Subtitulo>Identificación de la unidad</Subtitulo>
                            {porSerie && <p className="mb-2 text-xs text-gray-500">Este tipo de equipo se identifica por número de serie.</p>}
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                {porSerie && (
                                    <Campo label="Número de serie" error={err.serie}>
                                        <input value={data.serie} onChange={(e) => poner('serie', e.target.value)} className={inputClase} />
                                    </Campo>
                                )}
                                {(!porSerie || data.imei1 !== '' || data.imei2 !== '') && (
                                    <>
                                        <Campo label="IMEI 1" error={err.imei1}>
                                            <input
                                                value={data.imei1}
                                                onChange={(e) => poner('imei1', e.target.value)}
                                                inputMode="numeric"
                                                className={inputClase}
                                            />
                                        </Campo>
                                        <Campo label="IMEI 2" error={err.imei2}>
                                            <input
                                                value={data.imei2}
                                                onChange={(e) => poner('imei2', e.target.value)}
                                                inputMode="numeric"
                                                className={inputClase}
                                            />
                                        </Campo>
                                    </>
                                )}
                                {!porSerie && (
                                    <Campo label="Número de serie" error={err.serie}>
                                        <input value={data.serie} onChange={(e) => poner('serie', e.target.value)} className={inputClase} />
                                    </Campo>
                                )}
                                <Campo
                                    label="Otra identificación"
                                    ayuda="Etiqueta, marca física…"
                                    error={err.identificacion_adicional}
                                    className="sm:col-span-3"
                                >
                                    <input
                                        value={data.identificacion_adicional}
                                        onChange={(e) => poner('identificacion_adicional', e.target.value)}
                                        className={inputClase}
                                    />
                                </Campo>
                                <Campo label="Observaciones de identificación" error={err.observaciones_identificacion} className="sm:col-span-3">
                                    <input
                                        value={data.observaciones_identificacion}
                                        onChange={(e) => poner('observaciones_identificacion', e.target.value)}
                                        className={inputClase}
                                    />
                                </Campo>
                            </div>
                        </div>

                        <div data-campo="detalles_falla" className={marca('detalles_falla')}>
                            <Subtitulo>Detalles de la falla</Subtitulo>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <Campo label="¿Desde cuándo?" error={err.falla_desde}>
                                    <input
                                        value={data.falla_desde}
                                        onChange={(e) => poner('falla_desde', e.target.value)}
                                        placeholder="Ej.: desde ayer"
                                        className={inputClase}
                                    />
                                </Campo>
                                <Campo label="Antecedentes" ayuda="Golpes, humedad, reparaciones anteriores." error={err.antecedentes}>
                                    <input value={data.antecedentes} onChange={(e) => poner('antecedentes', e.target.value)} className={inputClase} />
                                </Campo>
                                <Campo label="Estado general" error={err.estado_general}>
                                    <input
                                        value={data.estado_general}
                                        onChange={(e) => poner('estado_general', e.target.value)}
                                        className={inputClase}
                                    />
                                </Campo>
                            </div>
                        </div>

                        <div data-campo="checklist" className={marca('checklist')}>
                            <Subtitulo>Checklist de ingreso</Subtitulo>
                            <div className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                                {data.checklist.map((c, i) => (
                                    <div key={c.item} className="grid grid-cols-1 gap-2 px-3 py-2 sm:grid-cols-[1fr_11rem_1fr] sm:items-center">
                                        <span className="text-sm text-gray-700">{opciones.checklist[i]?.texto}</span>
                                        <select
                                            value={c.resultado}
                                            onChange={(e) => setChecklist(i, 'resultado', e.target.value)}
                                            aria-label={`Resultado: ${opciones.checklist[i]?.texto}`}
                                            className={`${inputClase} h-9`}
                                        >
                                            {opciones.resultados_checklist.map((r) => (
                                                <option key={r.valor} value={r.valor}>
                                                    {r.texto}
                                                </option>
                                            ))}
                                        </select>
                                        <input
                                            value={c.observacion}
                                            onChange={(e) => setChecklist(i, 'observacion', e.target.value)}
                                            placeholder="Observación"
                                            aria-label={`Observación: ${opciones.checklist[i]?.texto}`}
                                            className={`${inputClase} h-9`}
                                        />
                                    </div>
                                ))}
                            </div>
                            <Campo label="Observaciones del checklist" error={err.checklist_observaciones} className="mt-3">
                                <input
                                    value={data.checklist_observaciones}
                                    onChange={(e) => poner('checklist_observaciones', e.target.value)}
                                    className={inputClase}
                                />
                            </Campo>
                        </div>

                        <div data-campo="danos" className={marca('danos')}>
                            <Subtitulo>Daños visibles</Subtitulo>
                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                {opciones.danos.map((d) => (
                                    <label key={d.valor} className="flex items-center gap-2 text-sm text-gray-700">
                                        <input
                                            type="checkbox"
                                            checked={data.danos.includes(d.valor)}
                                            onChange={(e) =>
                                                setData(
                                                    'danos',
                                                    e.target.checked ? [...data.danos, d.valor] : data.danos.filter((x) => x !== d.valor),
                                                )
                                            }
                                            className="size-4 rounded border-gray-300"
                                        />
                                        {d.texto}
                                    </label>
                                ))}
                            </div>
                            <Campo label="Detalle de los daños" error={err.danos_observaciones} className="mt-3">
                                <input
                                    value={data.danos_observaciones}
                                    onChange={(e) => poner('danos_observaciones', e.target.value)}
                                    className={inputClase}
                                />
                            </Campo>
                            <p className="mt-1 text-xs text-gray-500">Las fotos se agregan desde la ficha de la orden, una vez creada.</p>
                        </div>

                        <div data-campo="accesorios" className={marca('accesorios')}>
                            <Subtitulo>Otros accesorios</Subtitulo>
                            <div className="flex flex-wrap gap-2">
                                {opciones.accesorios.map((a) => (
                                    <button
                                        key={a}
                                        type="button"
                                        onClick={() => agregarAccesorio(a)}
                                        disabled={data.accesorios.some((x) => x.nombre === a)}
                                        className="rounded-full border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-40"
                                    >
                                        + {a}
                                    </button>
                                ))}
                                <button
                                    type="button"
                                    onClick={() => agregarAccesorio()}
                                    className="rounded-full border border-dashed border-gray-400 px-3 py-1 text-xs font-medium text-gray-700"
                                >
                                    + Otro
                                </button>
                            </div>
                            {err.accesorios && <p className="mt-1 text-xs text-red-500">{err.accesorios}</p>}
                            {data.accesorios.length > 0 && (
                                <div className="mt-3 space-y-2">
                                    {data.accesorios.map((a, i) => (
                                        <div key={i} className="grid grid-cols-[1fr_5rem_auto] gap-2 sm:grid-cols-[1fr_5rem_1fr_auto]">
                                            <input
                                                value={a.nombre}
                                                onChange={(e) =>
                                                    setData(
                                                        'accesorios',
                                                        data.accesorios.map((x, j) => (j === i ? { ...x, nombre: e.target.value } : x)),
                                                    )
                                                }
                                                placeholder="Accesorio"
                                                aria-label="Accesorio"
                                                className={inputClase}
                                            />
                                            <input
                                                type="number"
                                                min={1}
                                                value={a.cantidad}
                                                onChange={(e) =>
                                                    setData(
                                                        'accesorios',
                                                        data.accesorios.map((x, j) =>
                                                            j === i ? { ...x, cantidad: Number(e.target.value) || 1 } : x,
                                                        ),
                                                    )
                                                }
                                                aria-label="Cantidad"
                                                className={inputClase}
                                            />
                                            <input
                                                value={a.observacion}
                                                onChange={(e) =>
                                                    setData(
                                                        'accesorios',
                                                        data.accesorios.map((x, j) => (j === i ? { ...x, observacion: e.target.value } : x)),
                                                    )
                                                }
                                                placeholder="Observación"
                                                aria-label="Observación del accesorio"
                                                className={`${inputClase} hidden sm:block`}
                                            />
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setData(
                                                        'accesorios',
                                                        data.accesorios.filter((_, j) => j !== i),
                                                    )
                                                }
                                                className={botonSecundario}
                                                aria-label={`Quitar ${a.nombre || 'accesorio'}`}
                                            >
                                                ✕
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                )}
            </section>

            <div className="sticky bottom-0 z-10 -mx-4 flex items-center justify-end gap-2 border-t border-gray-200 bg-white/95 px-4 py-3 backdrop-blur sm:mx-0 sm:rounded-2xl sm:border">
                {pendientes.length > 0 ? (
                    <button
                        type="button"
                        onClick={() => irA(pendientes[0])}
                        className="mr-auto min-w-0 truncate text-left text-sm font-medium text-red-600 underline"
                    >
                        Falta: {ETIQUETAS[pendientes[0]] ?? pendientes[0]}
                        {pendientes.length > 1 ? ` (+${pendientes.length - 1})` : ''}
                    </button>
                ) : (
                    <span className="mr-auto hidden text-xs text-gray-500 sm:block">Ctrl + Enter para revisar</span>
                )}
                <Link href={route('panel.ordenes.index')} className={botonSecundario}>
                    Cancelar
                </Link>
                <button type="submit" disabled={revisando || processing} className={botonPrimario}>
                    {revisando ? 'Revisando…' : 'Revisar y crear'}
                </button>
            </div>

            {previa && (
                <VistaPrevia
                    numero={previa.numero}
                    procesando={processing}
                    onVolver={volverACorregir}
                    onConfirmar={confirmar}
                    filas={[
                        ['Cliente', cliente?.nombre ?? '—'],
                        ['Tipo de cliente', CATEGORIAS_ORDEN.find((c) => c.valor === data.categoria_cliente)?.texto ?? '—'],
                        [
                            'Equipo',
                            modeloAConfirmar
                                ? 'Modelo a confirmar (lo confirma el técnico)'
                                : noCatalogado
                                  ? `${data.equipo_no_catalogado} (no catalogado)`
                                  : dispositivo
                                    ? `${nombreEquipo(dispositivo.marca, dispositivo.etiqueta ?? dispositivo.modelo)}${dispositivo.variante ? '' : ' (4G/5G sin confirmar)'}${data.codigo_tecnico ? ` · ${data.codigo_tecnico}` : ''}`
                                    : '—',
                        ],
                        ...(data.fallas.length
                            ? ([
                                  [
                                      'Fallas frecuentes',
                                      fallasTipo
                                          .filter((f) => data.fallas.includes(f.valor))
                                          .map((f) => f.texto)
                                          .join(', '),
                                  ],
                              ] as [string, string][])
                            : []),
                        ['Falla', data.falla_declarada.trim() || 'No escrita'],
                        ['¿Cómo se dañó?', data.como_se_dano.trim() || '—'],
                        ...(data.tipos_trabajo.length
                            ? ([
                                  [
                                      'Trabajo',
                                      data.tipos_trabajo
                                          .map((id) => {
                                              const t = opciones.tipos_trabajo.find((x) => x.valor === id);
                                              const det = data.tipos_detalle[id];
                                              const texto = t?.detalle && det ? (opciones.detalles_trabajo[t.detalle]?.opciones?.[det] ?? det) : '';
                                              // P01d: con «Otro», el trabajo detallado es lo que se muestra.
                                              if (t?.detalle === 'otro' && texto) return texto;
                                              return `${t?.texto ?? id}${texto ? ` (${texto})` : ''}`;
                                          })
                                          .join(', '),
                                  ],
                              ] as [string, string][])
                            : []),
                        [
                            'Recibido con',
                            opciones.elementos
                                .filter((el) => data[el.valor as 'porta_sim'] !== '')
                                .map((el) => `${el.texto}: ${data[el.valor as 'porta_sim'] === 'si' ? 'Sí' : 'No'}`)
                                .join(' · ') || 'Sin registrar',
                        ],
                        ['¿Enciende?', opciones.encendido_recepcion.find((o) => o.valor === data.estado_encendido)?.texto ?? 'No probado'],
                        [
                            'Acceso',
                            `${opciones.desbloqueo.find((o) => o.valor === data.desbloqueo)?.texto ?? '—'}${metodoConDato(data.desbloqueo) ? ' (el dato no se muestra)' : ''}`,
                        ],
                        ['Entrega estimada', data.fecha_estimada ? textoEntrega(data.fecha_estimada, new Date()) : 'Sin fecha'],
                    ]}
                    precio={verImportes ? textoPrecio : null}
                    pago={
                        verImportes && puedeCobrar
                            ? (() => {
                                  const sena = importe(data.pago_inicial_importe) ?? 0;
                                  const ref = importe(data.precio_modalidad === 'fijo' ? data.precio_desde : data.precio_hasta);
                                  return {
                                      sena,
                                      medio:
                                          sena > 0
                                              ? ((opciones.medios_pago ?? []).find((m) => m.valor === data.pago_inicial_medio)?.texto ?? null)
                                              : null,
                                      referencia: ref && ref > 0 ? ref : null,
                                      sobreMaximo: data.precio_modalidad !== 'fijo',
                                  };
                              })()
                            : null
                    }
                />
            )}
        </form>
    );
}

/** Etapa 16B: tipo de cliente de la orden (mismo texto de error que Laravel). */
const CATEGORIAS_ORDEN: { valor: 'minorista' | 'mayorista'; texto: string }[] = [
    { valor: 'minorista', texto: 'Minorista (F)' },
    { valor: 'mayorista', texto: 'Mayorista (M)' },
];
const TEXTO_SIN_CATEGORIA = 'El cliente no tiene tipo (minorista o mayorista): definilo en su ficha. El número de la orden depende de eso.';

/**
 * Lugares de la pantalla a los que se lleva al usuario, en el orden en que aparecen. Varios
 * campos comparten un lugar (el código técnico va con el modelo; el IMEI y la serie con la
 * identificación…). Los de «Opciones avanzadas» abren esa sección antes de desplazarse.
 */
/** P01b: respuestas rápidas de «¿Cómo se dañó?» (cualquier otra va con «Otro»). */
const COMO_SE_DANO = ['No sabe', 'Caída', 'Golpe', 'Contacto con líquido', 'Desgaste por uso', 'Dejó de funcionar solo'];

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

const ANCLAS_AVANZADAS = new Set(ANCLAS.slice(ANCLAS.indexOf('porta_sim')));
/** P01 v2: anclas dentro de los desplegables de «Falla» y de «Precio». */
const ANCLAS_FALLA = new Set(['como_se_dano', 'fallas']);
const ANCLAS_PRECIO = new Set(['precio_avanzado', 'autorizacion', 'pago_inicial_importe', 'pago_inicial_medio']);

/** Agrega un texto a la falla (separado por coma) si todavía no está. */
function agregarSegmento(falla: string, texto: string): string {
    const t = texto.trim();
    if (t === '' || falla.toLowerCase().includes(t.toLowerCase())) return falla;
    return falla.trim() === '' ? t : `${falla.trimEnd()}, ${t}`;
}

/** Quita un texto agregado por un tipo de trabajo (con su coma), sin tocar el resto. */
function quitarSegmento(falla: string, texto: string): string {
    const t = texto.trim();
    if (t === '') return falla;
    const partes = falla.split(',').map((x) => x.trim());
    const i = partes.findIndex((x) => x.toLowerCase() === t.toLowerCase());
    if (i === -1) return falla;
    partes.splice(i, 1);
    return partes.filter((x) => x !== '').join(', ');
}

function cambiarSegmento(falla: string, viejo: string, nuevo: string): string {
    return agregarSegmento(quitarSegmento(falla, viejo), nuevo);
}

/** P01 v2: «Otro» usa su aclaración como texto de la falla (su clave de detalle es 'otro'). */
function esOtroDe(tipos: TipoTrabajoOpcion[], id: string): boolean {
    return tipos.find((t) => t.valor === id)?.detalle === 'otro';
}

/** Texto de la falla al marcar o desmarcar tipos de trabajo. */
function fallaConTiposDe(tipos: TipoTrabajoOpcion[], falla: string, antes: string[], despues: string[], detalle: Record<string, string>): string {
    const texto = (id: string) => (esOtroDe(tipos, id) ? (detalle[id] ?? '') : (tipos.find((t) => t.valor === id)?.texto ?? ''));
    let f = falla;
    antes.filter((id) => !despues.includes(id)).forEach((id) => (f = quitarSegmento(f, texto(id))));
    despues.filter((id) => !antes.includes(id)).forEach((id) => (f = agregarSegmento(f, texto(id))));
    return f;
}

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

const ETIQUETAS: Record<string, string> = {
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
function anclasPendientes(claves: string[]): string[] {
    const con = new Set(
        claves.map((k) => {
            const base = k.split('.')[0];
            return ANCLA_DE[base] ?? base;
        }),
    );
    return ANCLAS.filter((a) => con.has(a));
}

function primerPendiente(claves: string[]): string | null {
    return anclasPendientes(claves)[0] ?? null;
}

/* ------------------------------------------------------------------ */
/* Piezas                                                               */
/* ------------------------------------------------------------------ */

function Bloque({
    titulo,
    obligatorio = false,
    ayuda,
    plano = false,
    children,
}: {
    titulo: string;
    obligatorio?: boolean;
    ayuda?: string;
    /** P01c: dentro de «Opciones avanzadas», sin tarjeta propia. */
    plano?: boolean;
    children: ReactNode;
}) {
    return (
        <section className={plano ? '' : 'rounded-2xl border border-gray-200 bg-white px-4 py-3 sm:px-5 sm:py-4'}>
            <h3 className="mb-2 text-sm font-semibold text-gray-800">
                {titulo}
                {obligatorio && <span className="ml-1 text-red-500">*</span>}
                {ayuda && <span className="ml-2 text-xs font-normal text-gray-500">{ayuda}</span>}
            </h3>
            {children}
        </section>
    );
}

/** P01 v2: opciones secundarias plegadas dentro del mismo recuadro (con resumen de lo elegido). */
function Desplegable({
    abierto,
    onToggle,
    titulo,
    resumen,
    conError = false,
    children,
}: {
    abierto: boolean;
    onToggle: () => void;
    titulo: string;
    resumen?: string;
    conError?: boolean;
    children: ReactNode;
}) {
    return (
        <div className={`mt-3 rounded-xl border ${conError ? 'border-red-300' : 'border-gray-200'} bg-gray-50/60`}>
            <button
                type="button"
                onClick={onToggle}
                aria-expanded={abierto}
                className="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-left"
            >
                <span className="min-w-0">
                    <span className="block text-sm font-medium text-gray-700">{titulo}</span>
                    {!abierto && resumen && <span className="block truncate text-xs text-gray-500">{resumen}</span>}
                </span>
                <ChevronDown className={`size-4 shrink-0 text-gray-500 transition-transform ${abierto ? 'rotate-180' : ''}`} aria-hidden />
            </button>
            {abierto && <div className="border-t border-gray-200 px-3 py-3">{children}</div>}
        </div>
    );
}

function Subtitulo({ children }: { children: ReactNode }) {
    return <h4 className="mb-2 text-xs font-semibold tracking-wide text-gray-500 uppercase">{children}</h4>;
}

function Opcion({
    activo,
    onClick,
    children,
    chico = false,
    multiple = false,
}: {
    activo: boolean;
    onClick: () => void;
    children: ReactNode;
    chico?: boolean;
    multiple?: boolean;
}) {
    return (
        <button
            type="button"
            role={multiple ? 'checkbox' : 'radio'}
            aria-checked={activo}
            onClick={onClick}
            className={`rounded-lg border font-medium transition-colors ${chico ? 'h-9 min-w-12 px-3 text-sm' : 'h-10 px-3.5 text-sm'} ${
                activo
                    ? 'border-brand-500 bg-brand-500 text-white'
                    : 'border-gray-300 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50'
            }`}
        >
            {children}
        </button>
    );
}

function Select({ valor, onChange, opciones }: { valor: string; onChange: (v: string) => void; opciones: { valor: string; texto: string }[] }) {
    return (
        <select value={valor} onChange={(e) => onChange(e.target.value)} className={inputClase}>
            {opciones.map((o) => (
                <option key={o.valor} value={o.valor}>
                    {o.texto}
                </option>
            ))}
        </select>
    );
}

function Importe({ valor, onChange, error, etiqueta }: { valor: string; onChange: (v: string) => void; error?: string; etiqueta: string }) {
    return (
        <div className="w-40">
            <div className="relative">
                <span className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-sm text-gray-500">$</span>
                <input
                    value={valor}
                    onChange={(e) => onChange(soloImporte(e.target.value))}
                    inputMode="decimal"
                    placeholder="0"
                    aria-label={etiqueta}
                    aria-invalid={Boolean(error)}
                    className={`${inputClase} pl-7 ${error ? 'border-red-400' : ''}`}
                />
            </div>
            {error && <p className="mt-1 text-xs text-red-500">{error}</p>}
        </div>
    );
}

/** «15000», «15.000», «15.000,50» o «15000.5» → número (null si no se entiende). */
function importe(texto: string): number | null {
    const t = texto.trim();
    if (t === '') {
        return null;
    }
    let normal = t;
    if (t.includes(',')) {
        normal = t.replace(/\./g, '').replace(',', '.');
    } else if (/^\d{1,3}(\.\d{3})+$/.test(t)) {
        normal = t.replace(/\./g, '');
    }
    const n = Number(normal);
    return Number.isFinite(n) ? n : null;
}

const pesos = (n: number) => `$ ${n.toLocaleString('es-AR', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 })}`;

function precioTexto(modalidad: string, desde: string, hasta: string): string {
    const d = importe(desde);
    const h = importe(hasta);
    if (modalidad === 'cotizar') {
        return 'A cotizar: sin precio hasta el diagnóstico';
    }
    if (modalidad === 'fijo' && d) {
        return pesos(d);
    }
    if (modalidad === 'rango' && d && h) {
        return `Entre ${pesos(d)} y ${pesos(h)}`;
    }
    if (modalidad === 'maximo' && h) {
        return `Hasta ${pesos(h)}`;
    }
    return '';
}

function Color({
    colores,
    valor,
    onChange,
    error,
}: {
    colores: { nombre: string; hex: string }[];
    valor: string;
    onChange: (v: string) => void;
    error?: string;
}) {
    const conocido = colores.some((c) => c.nombre === valor);
    const [otro, setOtro] = useState(valor !== '' && !conocido);
    return (
        <div>
            <Subtitulo>Color</Subtitulo>
            <div role="radiogroup" aria-label="Color" className="flex flex-wrap gap-2">
                {colores.map((c) => {
                    const activo = valor === c.nombre;
                    return (
                        <button
                            key={c.nombre}
                            type="button"
                            role="radio"
                            aria-checked={activo}
                            onClick={() => {
                                setOtro(false);
                                onChange(activo ? '' : c.nombre);
                            }}
                            className={`inline-flex items-center gap-1.5 rounded-full border py-1 pr-3 pl-1 text-xs font-medium ${
                                activo ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                            }`}
                        >
                            <span className="size-5 rounded-full border border-gray-300" style={{ backgroundColor: c.hex }} aria-hidden />
                            {c.nombre}
                        </button>
                    );
                })}
                <button
                    type="button"
                    role="radio"
                    aria-checked={otro}
                    onClick={() => {
                        setOtro(true);
                        if (conocido) {
                            onChange('');
                        }
                    }}
                    className={`rounded-full border border-dashed px-3 py-1 text-xs font-medium ${otro ? 'border-brand-500 text-brand-700' : 'border-gray-400 text-gray-700'}`}
                >
                    Otro
                </button>
            </div>
            {otro && (
                <input
                    value={valor}
                    onChange={(e) => onChange(e.target.value)}
                    placeholder="Ej.: Verde menta"
                    aria-label="Otro color"
                    maxLength={60}
                    autoFocus
                    className={`${inputClase} mt-2 max-w-xs`}
                />
            )}
            {error && <p className="mt-1 text-xs text-red-500">{error}</p>}
        </div>
    );
}

function Entrega({
    valor,
    onChange,
    horarios,
    error,
}: {
    valor: string;
    onChange: (v: string) => void;
    horarios: OpcionesRecepcion['horarios'];
    error?: string;
}) {
    const [modo, setModo] = useState<'' | 'hora' | 'fecha'>('');
    const [hora, setHora] = useState('');
    const ahora = new Date();
    const rapidas = useMemo(() => {
        const base = new Date();
        const opciones: { clave: string; texto: string; valor: string | null }[] = [];
        for (const h of [1, 2]) {
            const d = sumarHoras(base, h, horarios);
            opciones.push({ clave: `h${h}`, texto: `+${h} h`, valor: d ? fechaHoraIso(d) : null });
        }
        for (const n of [1, 2, 3]) {
            opciones.push({ clave: `d${n}`, texto: n === 1 ? '1 día hábil' : `${n} días hábiles`, valor: sumarDiasHabiles(base, n, horarios).valor });
        }
        return opciones;
        // se recalculan al abrir la página y al cambiar de valor (la hora avanza)
    }, [horarios, valor]);

    const aviso = avisoHorario(valor, horarios);

    return (
        <div>
            <div className="flex flex-wrap gap-2">
                {rapidas.map((o) => (
                    <Opcion
                        key={o.clave}
                        activo={!modo && o.valor !== null && valor === o.valor}
                        onClick={() => {
                            if (o.valor) {
                                setModo('');
                                onChange(o.valor);
                            }
                        }}
                    >
                        <span title={o.valor ? textoEntrega(o.valor, ahora) : 'Sin días de atención configurados'}>{o.texto}</span>
                    </Opcion>
                ))}
                <Opcion activo={modo === 'hora'} onClick={() => setModo('hora')}>
                    Hora…
                </Opcion>
                <Opcion activo={modo === 'fecha'} onClick={() => setModo('fecha')}>
                    Calendario
                </Opcion>
                {valor && (
                    <button
                        type="button"
                        onClick={() => {
                            setModo('');
                            onChange('');
                        }}
                        className="h-10 px-2 text-sm text-gray-500 underline"
                    >
                        Quitar
                    </button>
                )}
            </div>
            {modo === 'hora' && (
                <input
                    type="time"
                    value={hora}
                    step={300}
                    onChange={(e) => {
                        setHora(e.target.value);
                        if (e.target.value) {
                            onChange(fechaHoraIso(horaPersonalizada(new Date(), e.target.value, horarios)));
                        }
                    }}
                    aria-label="Hora de entrega"
                    className={`${inputClase} mt-2 w-40`}
                />
            )}
            {modo === 'fecha' && (
                <input
                    type="datetime-local"
                    value={
                        valor.includes('T')
                            ? valor
                            : valor
                              ? `${valor}T${franja(new Date(`${valor}T12:00`), horarios)?.cierre || horarios.cierre || '18:00'}`
                              : ''
                    }
                    min={fechaHoraIso(ahora)}
                    onChange={(e) => onChange(e.target.value)}
                    aria-label="Fecha y hora de entrega"
                    className={`${inputClase} mt-2 max-w-xs`}
                />
            )}
            {valor && (
                <p className="mt-2 text-sm text-gray-700">
                    Entrega: <strong>{textoEntrega(valor, ahora)}</strong>
                </p>
            )}
            {aviso && <p className="mt-1 text-xs text-amber-700">{aviso}</p>}
            {error && <p className="mt-1 text-xs text-red-500">{error}</p>}
            {!horarios.configurado && (
                <p className="mt-1 text-xs text-gray-500">
                    Sin horario del negocio: los días hábiles se cuentan de lunes a viernes. Configuralo en Ajustes → Ajustes avanzados.
                </p>
            )}
        </div>
    );
}

function VistaPrevia({
    numero,
    filas,
    precio,
    pago,
    procesando,
    onVolver,
    onConfirmar,
}: {
    numero: string;
    filas: [string, string][];
    precio: string | null; // null = sin permiso "ordenes.importes" (etapa 16B)
    // Seña cargada en el formulario (solo se muestra; el pago lo registra PagosOrden al confirmar). null = sin permiso de cobro.
    pago: { sena: number; medio: string | null; referencia: number | null; sobreMaximo: boolean } | null;
    procesando: boolean;
    onVolver: () => void;
    onConfirmar: () => void;
}) {
    return (
        <Modal abierto titulo="Revisá la orden antes de crearla" onClose={procesando ? () => undefined : onVolver}>
            <div className="space-y-4">
                <div className="rounded-xl bg-gray-50 px-4 py-3">
                    <p className="text-xs font-medium tracking-wide text-gray-500 uppercase">Número reservado</p>
                    <p className="text-2xl font-bold text-gray-800">{numero}</p>
                </div>
                <dl className="divide-y divide-gray-100 text-sm">
                    {filas.map(([e, v]) => (
                        <div key={e} className="grid grid-cols-[8rem_1fr] gap-2 py-1.5">
                            <dt className="text-gray-500">{e}</dt>
                            <dd className="break-words text-gray-800">{v}</dd>
                        </div>
                    ))}
                </dl>
                {precio !== null && (
                    <div className="rounded-xl border border-brand-200 bg-brand-50 px-4 py-3">
                        <p className="text-xs font-medium tracking-wide text-brand-700 uppercase">Precio{pago ? ' total' : ''}</p>
                        <p className="text-xl font-bold text-brand-800">{precio || 'Sin precio informado'}</p>
                        {pago && (
                            <dl className="mt-2 space-y-1 border-t border-brand-200 pt-2 text-sm">
                                <div className="flex justify-between gap-2">
                                    <dt className="text-gray-600">Seña</dt>
                                    <dd className="font-semibold text-gray-800">
                                        {pago.sena > 0 ? `${pesos(pago.sena)}${pago.medio ? ` · ${pago.medio}` : ''}` : 'Sin seña'}
                                    </dd>
                                </div>
                                {pago.referencia !== null && (
                                    <div className="flex justify-between gap-2">
                                        <dt className="text-gray-600">Saldo pendiente{pago.sobreMaximo ? ' (sobre el máximo)' : ''}</dt>
                                        <dd className="font-semibold text-gray-800">{pesos(Math.max(pago.referencia - pago.sena, 0))}</dd>
                                    </div>
                                )}
                            </dl>
                        )}
                    </div>
                )}
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onVolver} disabled={procesando} className={botonSecundario}>
                        Volver a corregir
                    </button>
                    <button type="button" onClick={onConfirmar} disabled={procesando} autoFocus className={botonPrimario}>
                        {procesando ? 'Creando…' : 'Confirmar creación'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/* ------------------------------------------------------------------ */
/* Después de crear                                                     */
/* ------------------------------------------------------------------ */

function PanelRecibida({
    orden,
    negocio,
    onSeguir,
}: {
    orden: OrdenParaCliente;
    negocio: Negocio;
    onSeguir: (como: 'cliente' | 'equipo' | 'comunes') => void;
}) {
    const [whatsapp, setWhatsapp] = useState(false);

    // Atajos: 1, 2, 3 = otra orden; W = WhatsApp; V = ver la orden.
    useEffect(() => {
        const tecla = (e: KeyboardEvent) => {
            if (whatsapp || e.ctrlKey || e.metaKey || e.altKey || (e.target as HTMLElement).closest('input, textarea, select')) {
                return;
            }
            const k = e.key.toLowerCase();
            if (k === '1') onSeguir('cliente');
            if (k === '2') onSeguir('equipo');
            if (k === '3') onSeguir('comunes');
            if (k === 'w') setWhatsapp(true);
            if (k === 'v') router.visit(route('panel.ordenes.show', orden.id));
        };
        window.addEventListener('keydown', tecla);
        return () => window.removeEventListener('keydown', tecla);
    }, [whatsapp, onSeguir, orden.id]);

    const opcion =
        'flex w-full items-center gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 text-left text-sm hover:border-brand-300 hover:bg-brand-50';
    const tecla = 'flex size-7 shrink-0 items-center justify-center rounded-md border border-gray-300 bg-gray-50 font-mono text-xs text-gray-600';

    return (
        <div className="mx-auto max-w-2xl space-y-4">
            <div className="rounded-2xl border border-green-200 bg-green-50 px-5 py-4">
                <p className="text-sm text-green-800">Orden creada</p>
                <p className="text-2xl font-bold text-green-900">{orden.numero}</p>
                <p className="mt-1 text-sm text-green-900">
                    {orden.cliente} · {orden.equipo}
                </p>
                {orden.precio && <p className="text-sm font-semibold text-green-900">{orden.precio}</p>}
            </div>

            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <button type="button" onClick={() => setWhatsapp(true)} className={`${botonPrimario} py-3`} autoFocus>
                    Enviar orden por WhatsApp
                </button>
                <Link href={route('panel.ordenes.show', orden.id)} className={`${botonSecundario} py-3`}>
                    Ver la orden
                </Link>
            </div>

            <div>
                <p className="mb-2 text-sm font-semibold text-gray-700">¿Recibís otro equipo?</p>
                <div className="space-y-2">
                    <button type="button" onClick={() => onSeguir('cliente')} className={opcion}>
                        <span className={tecla}>1</span>
                        <span>
                            <span className="block font-medium text-gray-800">Otra orden para el mismo cliente</span>
                            <span className="block text-xs text-gray-500">Solo se conserva el cliente.</span>
                        </span>
                    </button>
                    <button type="button" onClick={() => onSeguir('equipo')} className={opcion}>
                        <span className={tecla}>2</span>
                        <span>
                            <span className="block font-medium text-gray-800">Otra cambiando solo el equipo</span>
                            <span className="block text-xs text-gray-500">Se conservan cliente, falla, tipo de trabajo, precio y entrega.</span>
                        </span>
                    </button>
                    <button type="button" onClick={() => onSeguir('comunes')} className={opcion}>
                        <span className={tecla}>3</span>
                        <span>
                            <span className="block font-medium text-gray-800">Otra conservando los datos comunes</span>
                            <span className="block text-xs text-gray-500">Cliente, precio, entrega, medio de aviso y técnico.</span>
                        </span>
                    </button>
                </div>
                <p className="mt-2 text-xs text-gray-500">
                    Siempre se vuelven a cargar: equipo, IMEI, color, ¿enciende?, elementos recibidos, acceso y observaciones. Cada equipo lleva su
                    propia orden y su propio número.
                </p>
            </div>

            <div className="flex justify-end">
                <Link href={route('panel.ordenes.index')} className={botonSecundario}>
                    Finalizar
                </Link>
            </div>

            <ImagenWhatsApp abierto={whatsapp} onClose={() => setWhatsapp(false)} orden={orden} negocio={negocio} />
        </div>
    );
}
