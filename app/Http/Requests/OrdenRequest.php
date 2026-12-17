<?php

namespace App\Http\Requests;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\OrdenReparacion;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Ordenes\CredencialesEquipo;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\TiposEquipo;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Permisos\Jerarquia;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Alta de una orden de reparación (recepción del equipo).
 *
 * Etapa 15 (recepción rápida):
 * - «¿Enciende?» obligatorio: solo Sí o No (enciende / no_enciende).
 * - Elementos recibidos obligatorios, cada uno Sí o No: porta SIM, chip y memoria, funda.
 * - Precio estimado opcional: fijo (un importe), rango (desde < hasta) o máximo («menos de»).
 * - Entrega estimada con hora, no anterior a ahora.
 * - El tipo de equipo tiene que coincidir con el del modelo elegido del catálogo.
 * - Tipos de trabajo: hasta 6; «Backup de información» pide qué información.
 *
 * Correcciones funcionales:
 * - El tipo de cliente (minorista / mayorista) es el de la ficha del cliente: se aplica solo
 *   y no se puede cambiar desde la orden (si llega otro, se rechaza).
 * - Con permiso para ver importes, la modalidad de precio es obligatoria (la pantalla
 *   arranca en «Precio fijo»); vale también para solicitudes directas al servidor.
 * - «¿Cómo se dañó?» obligatorio, distinto de la falla declarada.
 */
class OrdenRequest extends FormRequest
{
    /** Tipo de cliente de la ficha (correcciones funcionales). */
    private ?string $categoriaFicha = null;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $texto = fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
        $datos = [];
        foreach (['equipo_no_catalogado', 'color', 'serie', 'identificacion_adicional', 'observaciones_identificacion', 'falla_declarada', 'falla_desde',
            'antecedentes', 'estado_general', 'observaciones_recepcion', 'fecha_estimada', 'medio_comunicacion', 'danos_observaciones',
            'checklist_observaciones', 'autorizacion_previa_detalle', 'dispositivo_id', 'tecnico_id', 'codigo_tecnico', 'precio_modalidad', 'reserva_token',
            'como_se_dano', 'categoria_cliente'] as $campo) {
            $datos[$campo] = $texto($this->input($campo));
        }
        foreach (['imei1', 'imei2'] as $campo) {
            $datos[$campo] = $texto(is_string($this->input($campo)) ? preg_replace('/[\s\-]/', '', $this->input($campo)) : $this->input($campo));
        }
        // Entrega estimada: con hora (AAAA-MM-DDTHH:MM). Solo el día = sin hora (00:00).
        if (is_string($datos['fecha_estimada']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $datos['fecha_estimada'])) {
            $datos['fecha_estimada'] .= 'T00:00';
        }
        // P01: «Modelo a confirmar» — se recibe sin el modelo exacto; el técnico lo confirma después.
        $datos['modelo_a_confirmar'] = $this->boolean('modelo_a_confirmar') && ($datos['dispositivo_id'] ?? null) === null;
        if ($datos['modelo_a_confirmar'] && $datos['equipo_no_catalogado'] === null) {
            $datos['equipo_no_catalogado'] = OrdenReparacion::MODELO_A_CONFIRMAR;
        }

        $previa = $texto($this->input('autorizacion_previa_importe'));
        $datos['autorizacion_previa_importe'] = $previa === null ? null : (self::importe($previa) ?? $previa);

        // Seña o pago inicial al recibir (opcional; vacío o cero = no paga ahora).
        $inicial = $texto($this->input('pago_inicial_importe'));
        $datos['pago_inicial_importe'] = $inicial === null ? null : (self::importe($inicial) ?? $inicial);

        // Precio estimado: solo los importes que corresponden a la modalidad elegida.
        $desde = $texto($this->input('precio_desde'));
        $hasta = $texto($this->input('precio_hasta'));
        $modalidad = $datos['precio_modalidad'];
        $datos['precio_desde'] = in_array($modalidad, ['fijo', 'rango'], true) && $desde !== null ? (self::importe($desde) ?? $desde) : null;
        $datos['precio_hasta'] = in_array($modalidad, ['rango', 'maximo'], true) && $hasta !== null ? (self::importe($hasta) ?? $hasta) : null;

        // Elementos recibidos: «si»/«no» (o true/false) → booleano; sin respuesta → null.
        foreach (array_keys(OrdenReparacion::ELEMENTOS) as $campo) {
            $v = $this->input($campo);
            $datos[$campo] = match (true) {
                $v === true, $v === 1, $v === '1', $v === 'si', $v === 'true' => true,
                $v === false, $v === 0, $v === '0', $v === 'no', $v === 'false' => false,
                default => null,
            };
        }

        $datos['acepta_riesgo_apagado'] = $this->boolean('acepta_riesgo_apagado');

        // P01c: «¿Enciende?», el acceso y el tipo de equipo pasan a «Opciones avanzadas».
        // Sin respuesta quedan como «No probado» / «No proporcionado» (los valores de siempre
        // en la base) y el tipo sale del modelo elegido; la recepción no pide datos técnicos.
        $datos['estado_encendido'] = $texto($this->input('estado_encendido')) ?? 'no_probado';
        $datos['desbloqueo'] = $texto($this->input('desbloqueo')) ?? 'no_informado';
        $tipo = $texto($this->input('tipo_dispositivo'));
        if ($tipo === null && is_numeric($this->input('dispositivo_id'))) {
            // P01 v3: gana el tipo cargado en el catálogo; si no tiene, el que dice el nombre.
            $tipo = Dispositivo::query()->find((int) $this->input('dispositivo_id'))?->tipoEfectivo();
            $tipo = $tipo === 'otro' ? null : $tipo;
        }
        $datos['tipo_dispositivo'] = $tipo ?? 'celular';

        // Detalle de los tipos de trabajo: solo los de los tipos elegidos.
        $elegidos = array_map('strval', (array) $this->input('tipos_trabajo', []));
        $datos['tipos_detalle'] = collect((array) $this->input('tipos_detalle', []))
            ->filter(fn ($v, $id) => in_array((string) $id, $elegidos, true) && is_string($v) && trim($v) !== '')
            ->map(fn ($v) => trim($v))->all();

        $datos['accesorios'] = collect((array) $this->input('accesorios', []))->filter(fn ($a) => is_array($a) && trim((string) ($a['nombre'] ?? '')) !== '')
            ->map(fn ($a) => ['nombre' => trim($a['nombre']), 'cantidad' => (int) ($a['cantidad'] ?? 1) ?: 1, 'observacion' => $texto($a['observacion'] ?? null)])->values()->all();

        // Correcciones funcionales: el tipo de cliente sale de la ficha. Si el navegador no lo
        // manda se completa; si manda otro distinto, after() lo rechaza.
        $this->categoriaFicha = null;
        if (is_numeric($this->input('cliente_id'))) {
            $cliente = Cliente::query()->find((int) $this->input('cliente_id'), ['id', 'categoria']);
            $this->categoriaFicha = $cliente ? ($cliente->categoria ?: 'minorista') : null;
        }
        if ($datos['categoria_cliente'] === null && $this->categoriaFicha !== null) {
            $datos['categoria_cliente'] = $this->categoriaFicha;
        }
        $this->merge($datos);
    }

    /** «15000», «15000,50», «15.000» o «15.000,50» → «15000.00»; null si no es un importe. */
    /** ¿Trae una seña mayor a cero? (un importe mal escrito no cuenta: lo rechaza su regla). */
    private function senaPositiva(): bool
    {
        $v = Dinero::desdeEntrada($this->input('pago_inicial_importe'));

        return $v !== null && Dinero::esPositivo($v);
    }

    private static function importe(string $valor): ?string
    {
        $v = str_replace(' ', '', $valor);
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $v)) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        }

        return Dinero::desdeEntrada($v);
    }

    public function rules(): array
    {
        $importe = ['nullable', 'regex:/^\d{1,12}\.\d{2}$/'];

        return [
            'cliente_id' => ['required', 'integer', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            // Correcciones funcionales: el de la ficha del cliente (antes, etapa 16B, se elegía
            // en cada orden). Define la serie: OR-F minorista, OR-M mayorista.
            'categoria_cliente' => ['required', Rule::in(array_keys(Cliente::CATEGORIAS))],
            // Falla declarada y «¿Cómo se dañó?»: alcanza con uno de los dos (cada uno se guarda por separado).
            'como_se_dano' => ['nullable', 'required_without_all:falla_declarada,fallas', 'string', 'min:2', 'max:2000'],
            'dispositivo_id' => ['nullable', 'integer', 'exists:dispositivos,id'],
            'codigo_tecnico' => ['nullable', 'string', 'max:50'],
            'equipo_no_catalogado' => ['nullable', 'required_without:dispositivo_id', 'string', 'max:150'],
            // Etapa 22: tipos configurables (solo los activos para una orden nueva) y fallas del catálogo.
            'tipo_dispositivo' => ['required', Rule::in(TiposEquipo::claves())],
            'fallas' => ['nullable', 'array', 'max:10'],
            'fallas.*' => ['integer'],
            'color' => ['nullable', 'string', 'max:60'],
            'imei1' => ['nullable', 'regex:/^\d{14,16}$/'],
            'imei2' => ['nullable', 'regex:/^\d{14,16}$/', 'different:imei1'],
            'serie' => ['nullable', 'string', 'max:60'],
            'identificacion_adicional' => ['nullable', 'string', 'max:100'],
            // P01c: opcionales (sin respuesta, «No probado» y elementos sin registrar).
            'estado_encendido' => ['required', Rule::in([...array_keys(OrdenReparacion::ENCENDIDO_RECEPCION), 'no_probado'])],
            'porta_sim' => ['nullable', 'boolean'],
            'chip_memoria' => ['nullable', 'boolean'],
            'funda' => ['nullable', 'boolean'],
            'acepta_riesgo_apagado' => ['boolean'],
            'observaciones_identificacion' => ['nullable', 'string', 'max:2000'],
            'desbloqueo' => ['required', Rule::in(array_keys(OrdenReparacion::METODOS_ACCESO))],
            'credencial_valor' => ['nullable', 'string', 'max:128'],
            'credencial_consentimiento' => ['nullable', 'boolean'],
            'tipos_trabajo' => ['array', 'max:6'],
            'tipos_trabajo.*' => ['integer', 'distinct', Rule::exists('tipos_trabajo', 'id')->where('activo', true)],
            'tipos_detalle' => ['array'],
            'tipos_detalle.*' => ['string', 'max:255'],
            'fecha_ingreso' => ['required', 'date_format:Y-m-d\TH:i'],
            'falla_declarada' => ['nullable', 'required_without_all:como_se_dano,fallas', 'string', 'min:3', 'max:5000'],
            'falla_desde' => ['nullable', 'string', 'max:100'],
            'antecedentes' => ['nullable', 'string', 'max:5000'],
            'estado_general' => ['nullable', 'string', 'max:5000'],
            'observaciones_recepcion' => ['nullable', 'string', 'max:5000'],
            'fecha_estimada' => ['nullable', 'date_format:Y-m-d\TH:i'],
            // Correcciones funcionales: obligatoria para quien carga precios (predeterminada «fijo» en pantalla).
            // Con una vista de trabajo que oculta importes el campo no está en pantalla: no se exige.
            // P01: «A cotizar» es una elección explícita (se guarda sin precio): la orden no exige un importe.
            'precio_modalidad' => ['nullable', Rule::requiredIf(fn () => DatosEconomicos::mostrarImportes($this->user())),
                Rule::in([...array_keys(OrdenReparacion::PRECIO_MODALIDADES), OrdenReparacion::PRECIO_A_COTIZAR])],
            'modelo_a_confirmar' => ['boolean'],
            'precio_desde' => [...$importe, Rule::requiredIf(in_array($this->input('precio_modalidad'), ['fijo', 'rango'], true))],
            'precio_hasta' => [...$importe, Rule::requiredIf(in_array($this->input('precio_modalidad'), ['rango', 'maximo'], true))],
            'medio_comunicacion' => ['nullable', Rule::in(array_keys(OrdenReparacion::MEDIOS_COMUNICACION))],
            'danos' => ['array'],
            'danos.*' => [Rule::in(array_keys(config('taller.danos')))],
            'danos_observaciones' => ['nullable', 'string', 'max:2000'],
            'checklist' => ['array'],
            'checklist.*.item' => ['required', Rule::in(array_keys(config('taller.checklist')))],
            'checklist.*.resultado' => ['required', Rule::in(array_keys(OrdenReparacion::RESULTADOS_CHECKLIST))],
            'checklist.*.observacion' => ['nullable', 'string', 'max:255'],
            'checklist_observaciones' => ['nullable', 'string', 'max:2000'],
            'accesorios' => ['array', 'max:30'],
            'accesorios.*.nombre' => ['required', 'string', 'max:80'],
            'accesorios.*.cantidad' => ['integer', 'min:1', 'max:99'],
            'accesorios.*.observacion' => ['nullable', 'string', 'max:255'],
            'autorizacion_previa_importe' => $importe,
            'autorizacion_previa_detalle' => ['nullable', 'required_with:autorizacion_previa_importe', 'string', 'max:255'],
            'tecnico_id' => ['nullable', 'integer'],
            'reserva_token' => ['nullable', 'string', 'size:40'],
            // Seña / pago inicial: se registra con PagosOrden (dinero real, distinto del precio informado).
            'pago_inicial_importe' => $importe,
            'pago_inicial_medio' => ['nullable', 'string', Rule::requiredIf(fn () => $this->senaPositiva())],
        ];
    }

    public function attributes(): array
    {
        return [
            'cliente_id' => 'cliente', 'dispositivo_id' => 'modelo', 'equipo_no_catalogado' => 'equipo', 'falla_declarada' => 'falla declarada',
            'fecha_ingreso' => 'fecha de ingreso', 'imei1' => 'IMEI 1', 'imei2' => 'IMEI 2', 'autorizacion_previa_importe' => 'importe autorizado',
            'autorizacion_previa_detalle' => 'detalle de la autorización', 'fecha_estimada' => 'entrega estimada', 'precio_desde' => 'importe',
            'precio_hasta' => 'importe', 'tipos_trabajo' => 'tipos de trabajo',
        ];
    }

    public function messages(): array
    {
        return [
            'cliente_id.required' => 'Elegí el cliente (o crealo).',
            'categoria_cliente.required' => RegistroOrden::SIN_CATEGORIA,
            'categoria_cliente.in' => RegistroOrden::SIN_CATEGORIA,
            'equipo_no_catalogado.required_without' => 'Elegí el modelo del catálogo o, si no está, escribí marca y modelo.',
            'falla_declarada.required_without' => 'Escribí la falla que informa el cliente o elegí cómo se dañó el equipo.',
            'como_se_dano.required_without' => 'Indicá cómo se dañó el equipo (o «No sabe») o escribí la falla que informa el cliente.',
            'imei1.regex' => 'El IMEI tiene 15 dígitos (14 a 16).',
            'imei2.regex' => 'El IMEI tiene 15 dígitos (14 a 16).',
            'autorizacion_previa_importe.regex' => 'Escribí un importe válido (ej.: 30000).',
            'estado_encendido.required' => 'Seleccioná si el equipo enciende o no.',
            'estado_encendido.in' => 'Seleccioná si el equipo enciende o no.',
            'porta_sim.required' => 'Indicá si trae el porta SIM: Sí o No.',
            'chip_memoria.required' => 'Indicá si trae chip y memoria: Sí o No.',
            'funda.required' => 'Indicá si trae funda: Sí o No.',
            'precio_desde.required' => 'Escribí el importe.',
            'precio_hasta.required' => 'Escribí el importe.',
            'precio_desde.regex' => 'Escribí un importe válido (ej.: 15000 o 15.000,50).',
            'precio_hasta.regex' => 'Escribí un importe válido (ej.: 15000 o 15.000,50).',
            'fecha_estimada.date_format' => 'Elegí la fecha y la hora de entrega.',
            'tipos_trabajo.max' => 'Elegí hasta 6 tipos de trabajo.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            // Correcciones funcionales: la clasificación no se cambia desde la orden.
            if ($this->categoriaFicha !== null && ! $v->errors()->has('categoria_cliente') && $this->input('categoria_cliente') !== $this->categoriaFicha) {
                $v->errors()->add('categoria_cliente', RegistroOrden::categoriaDistinta($this->categoriaFicha));
            }
            // Etapa 17A: solo un técnico activo recibe la orden, y asignar exige su permiso.
            if ($this->input('tecnico_id') !== null && ! $v->errors()->has('tecnico_id')) {
                if (! $this->user()?->can('ordenes.asignar')) {
                    $v->errors()->add('tecnico_id', 'No tenés permiso para asignar técnicos.');
                } elseif (! Tecnicos::puedeTomar(User::query()->find((int) $this->input('tecnico_id')))) {
                    $v->errors()->add('tecnico_id', 'Solo se puede asignar a un técnico con la cuenta activa.');
                } elseif (! Jerarquia::puedeAsignarA($this->user(), User::query()->find((int) $this->input('tecnico_id')))) {
                    // Etapa 22: se asigna a alguien de nivel igual o inferior, salvo autorización especial.
                    $v->errors()->add('tecnico_id', 'Solo podés asignar a alguien de tu nivel o inferior.');
                }
            }
            $ahora = Carbon::now(CuentaCorriente::ZONA);
            if (! $v->errors()->has('fecha_ingreso')
                && Carbon::createFromFormat('Y-m-d\TH:i', $this->input('fecha_ingreso'), CuentaCorriente::ZONA)->gt($ahora->copy()->addMinutes(5))) {
                $v->errors()->add('fecha_ingreso', 'La fecha de ingreso no puede ser futura.');
            }
            // La entrega no puede quedar en el pasado (un día sin hora vale hasta el final del día).
            if ($this->input('fecha_estimada') !== null && ! $v->errors()->has('fecha_estimada')) {
                $entrega = Carbon::createFromFormat('Y-m-d\TH:i', $this->input('fecha_estimada'), CuentaCorriente::ZONA);
                $limite = $entrega->format('H:i') === '00:00' ? $entrega->copy()->endOfDay() : $entrega;
                if ($limite->lt($ahora->copy()->subMinutes(5))) {
                    $v->errors()->add('fecha_estimada', 'La entrega estimada no puede ser anterior a ahora.');
                }
            }
            // Cobrar al recibir exige el permiso de cobro de órdenes.
            if ($this->senaPositiva() && ! $this->user()->can('ordenes.cobrar')) {
                $v->errors()->add('pago_inicial_importe', 'No tenés permiso para registrar pagos de órdenes.');
            }
            // Etapa 16B: quien no ve importes (técnico, asistente) tampoco puede cargarlos.
            if (! DatosEconomicos::verImportes($this->user())) {
                foreach (['precio_modalidad', 'precio_desde', 'precio_hasta', 'autorizacion_previa_importe', 'autorizacion_previa_detalle'] as $campo) {
                    if ($this->input($campo) !== null) {
                        $v->errors()->add($campo, 'No tenés permiso para cargar precios ni importes.');
                    }
                }
            }
            // Precio: importes positivos y un rango coherente.
            foreach (['precio_desde', 'precio_hasta'] as $campo) {
                if ($this->input($campo) !== null && ! $v->errors()->has($campo) && bccomp((string) $this->input($campo), '0', 2) <= 0) {
                    $v->errors()->add($campo, 'El importe tiene que ser mayor que cero.');
                }
            }
            if ($this->input('precio_modalidad') === 'rango' && ! $v->errors()->has('precio_desde') && ! $v->errors()->has('precio_hasta')
                && bccomp((string) $this->input('precio_hasta'), (string) $this->input('precio_desde'), 2) <= 0) {
                $v->errors()->add('precio_hasta', 'El «hasta» tiene que ser mayor que el «desde».');
            }
            // Tipo de equipo y modelo del catálogo coherentes; el código técnico, de ese modelo.
            if ($this->input('dispositivo_id') !== null && ! $v->errors()->has('dispositivo_id')) {
                $dispositivo = Dispositivo::query()->with('codigos:id,dispositivo_id,codigo')->find($this->input('dispositivo_id'));
                $tipo = $dispositivo?->tipoEfectivo();
                // Etapa 22: un modelo que el catálogo no clasifica («otro») sirve para cualquier tipo nuevo (laptop, consola…).
                if ($tipo !== null && $tipo !== 'otro' && $tipo !== $this->input('tipo_dispositivo')) {
                    $v->errors()->add('tipo_dispositivo', 'El modelo elegido es '.mb_strtolower((string) TiposEquipo::nombre($tipo)).': cambiá el tipo o elegí otro modelo.');
                }
                $codigo = $this->input('codigo_tecnico');
                if ($dispositivo && $codigo !== null && ! $dispositivo->codigos->contains(fn ($c) => strcasecmp($c->codigo, $codigo) === 0)) {
                    $v->errors()->add('codigo_tecnico', 'Ese código técnico no corresponde al modelo elegido.');
                }
            } elseif ($this->input('codigo_tecnico') !== null) {
                $v->errors()->add('codigo_tecnico', 'El código técnico se elige junto con el modelo del catálogo.');
            }
            // Tipos de trabajo que piden aclaración.
            $tipos = TipoTrabajo::query()->whereIn('id', (array) $this->input('tipos_trabajo', []))->whereNotNull('detalle')->get(['id', 'nombre', 'detalle']);
            foreach ($tipos as $t) {
                $detalle = $this->input("tipos_detalle.{$t->id}");
                $opciones = TipoTrabajo::DETALLES[$t->detalle]['opciones'] ?? null;
                if ($opciones !== null && ! array_key_exists((string) $detalle, $opciones)) {
                    $v->errors()->add("tipos_detalle.{$t->id}", "«{$t->nombre}»: elegí ".mb_strtolower(implode(' o ', $opciones)).'.');
                }
            }
            $metodo = (string) $this->input('desbloqueo');
            if (in_array($metodo, CredencialesEquipo::METODOS_CON_DATO, true)) {
                if ($error = CredencialesEquipo::errorDeValor($metodo, $this->input('credencial_valor'))) {
                    $v->errors()->add('credencial_valor', $error);
                }
                if (! $this->boolean('credencial_consentimiento')) {
                    $v->errors()->add('credencial_consentimiento', 'Hace falta el consentimiento del cliente para registrar el desbloqueo.');
                }
            }
        }];
    }
}
