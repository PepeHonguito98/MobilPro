/** Recepción: formulario de una orden nueva. */
import { Link, useForm } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase } from '@/components/clientes/ui';
import { mensajeError } from '@/components/inventario/catalogo';
import BuscadorCliente from '@/components/operaciones/BuscadorCliente';
import SelectorDispositivo from '@/components/operaciones/SelectorDispositivo';
import { errorPin, metodoConDato } from '@/components/ordenes/AccesoDispositivo';
import { errorDePatron, textoAPatron } from '@/components/ordenes/PatronDesbloqueo';
import { datosIniciales } from '@/components/ordenes/recepcion/datos';
import type { CamposRecepcion, Datos } from '@/components/ordenes/recepcion/datos';
import { esPasada, textoEntrega } from '@/components/ordenes/recepcion/entrega';
import { ANCLAS_AVANZADAS, ANCLAS_FALLA, ANCLAS_PRECIO, anclasPendientes, ETIQUETAS, primerPendiente } from '@/components/ordenes/recepcion/pendientes';
import { Bloque, Opcion } from '@/components/ordenes/recepcion/piezas';
import { importe, precioTexto } from '@/components/ordenes/recepcion/precio';
import { CLAVE_RECORDADO } from '@/components/ordenes/recepcion/recordado';
import type { Inicial, Recordado } from '@/components/ordenes/recepcion/recordado';
import { OpcionesAvanzadas } from '@/components/ordenes/recepcion/OpcionesAvanzadas';
import { SeccionFalla } from '@/components/ordenes/recepcion/SeccionFalla';
import { SeccionPrecio } from '@/components/ordenes/recepcion/SeccionPrecio';
import type { PrecioSugerido } from '@/components/ordenes/recepcion/SeccionPrecio';
import { VistaPrevia } from '@/components/ordenes/recepcion/VistaPrevia';
import { enviarJson } from '@/lib/http';
import { normalizarImporte } from '@/lib/importe';
import { nombreEquipo } from '@/lib/nombreEquipo';
import { usePuede } from '@/lib/permisos';
import type { DispositivoOpcion } from '@/types/inventario';
import type { ClienteElegido, OpcionesRecepcion } from '@/types/operaciones';

export function Formulario({ opciones, ahora, inicial }: { opciones: OpcionesRecepcion; ahora: string; inicial: Inicial }) {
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
    const [previa, setPrevia] = useState<{ numero: string; token: string } | null>(null);
    const [revisando, setRevisando] = useState(false);
    const [errorGeneral, setErrorGeneral] = useState('');
    const token = useRef<string | null>(null);
    const confirmando = useRef(false);
    const arriba = useRef<HTMLDivElement>(null);
    // Campo al que hay que llevar al usuario (se procesa después de dibujar, con «Opciones avanzadas» ya abierta).
    const [destino, setDestino] = useState<{ ancla: string; vez: number } | null>(null);

    const { data, setData, post, processing, errors, setError, clearErrors, transform } = useForm(datosIniciales(inicial, ahora, opciones));
    const err = errors as Record<string, string | undefined>;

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
    const porSerie = tipoElegido?.identificacion === 'serie';
    useEffect(() => {
        const validas = data.fallas.filter((f) => fallasTipo.some((o) => o.valor === f));
        if (validas.length !== data.fallas.length) {
            setData('fallas', validas);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data.tipo_dispositivo]);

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

    // Pendientes en el orden de la pantalla: cada uno se resalta y se puede ir de uno al siguiente.
    const pendientes = anclasPendientes(Object.keys(err));
    const errorAvanzados = pendientes.some((a) => ANCLAS_AVANZADAS.has(a));
    /** Clases y marca de un campo al que se puede llevar al usuario. */
    const marca = (ancla: string, extra = '') =>
        `scroll-mt-28 rounded-lg transition-shadow ${pendientes.includes(ancla) ? 'ring-2 ring-red-400 ring-offset-4 ring-offset-white' : ''} ${extra}`;
    const campos: CamposRecepcion = { opciones, data, cambiar: setData, poner, clearErrors, err, marca };

    // O4: precio de lista de los tipos de trabajo elegidos (del modelo o general), según la categoría del cliente.
    const [sugerido, setSugerido] = useState<PrecioSugerido | null>(null);
    const clavesSugerencia = `${data.tipos_trabajo.join(',')}|${data.dispositivo_id ?? ''}|${data.categoria_cliente}`;
    useEffect(() => {
        if (!verImportes || data.tipos_trabajo.length === 0 || !data.categoria_cliente) {
            setSugerido(null);
            return;
        }
        let vigente = true;
        const url = route('panel.precios_reparacion.sugerencia', {
            tipos: data.tipos_trabajo,
            categoria: data.categoria_cliente,
            ...(data.dispositivo_id ? { dispositivo_id: data.dispositivo_id } : {}),
        });
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? (r.json() as Promise<{ sugerido: PrecioSugerido | null }>) : { sugerido: null }))
            .then((r) => vigente && setSugerido(r.sugerido))
            .catch(() => vigente && setSugerido(null));
        return () => {
            vigente = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [clavesSugerencia, verImportes]);
    const textoPrecio = precioTexto(data.precio_modalidad, data.precio_desde, data.precio_hasta);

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
            <SeccionFalla campos={campos} fallas={fallasTipo} tipo={tipoElegido?.texto} abierto={masFalla} onAbrir={setMasFalla} />

            {/* P01 v2: precio, modalidad, autorización y seña en un solo recuadro. */}
            {verImportes && (
                <SeccionPrecio
                    campos={campos}
                    puedeCobrar={puedeCobrar}
                    tipoOrden={tipoOrden}
                    onTipoOrden={setTipoOrden}
                    texto={textoPrecio}
                    abierto={masPrecio}
                    onAbrir={setMasPrecio}
                    onIrA={irA}
                    sugerido={sugerido}
                />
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
                    <OpcionesAvanzadas campos={campos} porSerie={porSerie} errorAcceso={errorAccesoLocal} />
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
