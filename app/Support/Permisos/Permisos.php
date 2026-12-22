<?php

namespace App\Support\Permisos;

use App\Models\User;
use App\Models\UsuarioPermiso;
use App\Models\UsuarioRol;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use Illuminate\Support\Facades\DB;

/**
 * Roles y permisos de MobilPro (etapa 16A).
 *
 * - CAPACIDADES: cada acción protegida del sistema, con su módulo y su tipo (ver, crear,
 *   editar, eliminar, aprobar, anular, exportar, administrar). Cada una es un Gate de
 *   Laravel (AppServiceProvider) y las rutas la exigen con el middleware "can:".
 * - ROLES: qué capacidades trae cada uno de los cinco perfiles.
 * - Permisos individuales (usuario_permisos): agregan capacidades puntuales a una
 *   persona, por ejemplo ver credenciales de equipos. Nunca dan administración de
 *   usuarios.
 *
 * Denegación por defecto: sin rol (o con un rol desconocido) no hay ninguna capacidad.
 * Una cuenta desactivada tampoco tiene ninguna, aunque conserve el rol.
 */
final class Permisos
{
    public const ACCIONES = [
        'ver' => 'Ver', 'crear' => 'Crear', 'editar' => 'Editar', 'eliminar' => 'Eliminar',
        'aprobar' => 'Aprobar', 'anular' => 'Anular', 'exportar' => 'Exportar', 'administrar' => 'Administrar',
    ];

    /** clave => [módulo, acción, descripción] */
    public const CAPACIDADES = [
        'clientes.ver' => ['Clientes', 'ver', 'Ver clientes y su ficha'],
        'clientes.crear' => ['Clientes', 'crear', 'Crear clientes'],
        'clientes.editar' => ['Clientes', 'editar', 'Editar clientes, contactos y categoría'],
        'clientes.eliminar' => ['Clientes', 'eliminar', 'Dar de baja y restaurar clientes'],

        'cuentas.ver' => ['Cuentas corrientes', 'ver', 'Ver saldos y movimientos de cuenta corriente'],
        'cuentas.cobrar' => ['Cuentas corrientes', 'crear', 'Registrar pagos de clientes en cuenta corriente'],
        'cuentas.ajustar' => ['Cuentas corrientes', 'editar', 'Registrar créditos, cargos, devoluciones y ajustes manuales'],
        'cuentas.anular' => ['Cuentas corrientes', 'anular', 'Revertir movimientos de cuenta corriente'],

        'ordenes.ver' => ['Órdenes', 'ver', 'Ver órdenes de reparación y sus comprobantes'],
        // Etapa 16B: sin esta capacidad el servidor no envía importes de la orden.
        'ordenes.importes' => ['Órdenes', 'ver', 'Ver precio informado, presupuestos, pagos e importes de entrega'],
        'ordenes.crear' => ['Órdenes', 'crear', 'Recibir equipos y crear órdenes'],
        'ordenes.editar' => ['Órdenes', 'editar', 'Corregir datos de recepción, equipo, tipos de trabajo y adjuntos'],
        'ordenes.trabajar' => ['Órdenes', 'editar', 'Diagnóstico, cambios de estado, reparación, repuestos y pruebas'],
        // Etapa 17A: saltar requisitos del flujo de estados (con motivo). Solo Admin programador.
        'ordenes.excepciones' => ['Órdenes', 'aprobar', 'Usar excepciones administrativas en los estados (saltar requisitos)'],
        'ordenes.asignar' => ['Órdenes', 'editar', 'Asignar, cambiar o quitar el técnico de una orden'],
        // Etapa 17B: el técnico toma y libera trabajos disponibles.
        'ordenes.tomar' => ['Órdenes', 'editar', 'Tomar y liberar trabajos disponibles (y recibir órdenes asignadas)'],
        // Correcciones funcionales: checklist de control de calidad (primer o segundo control).
        'ordenes.control_calidad' => ['Órdenes', 'editar', 'Registrar el control de calidad (checklist) de una orden reparada'],
        'ordenes.reparacion_propia' => ['Órdenes', 'editar', 'Quedarse con la reparación al cerrar con control de calidad la orden de otro técnico'],
        // Etapa 18: órdenes pactadas (fecha pactada, prioridad, posición, responsable).
        'ordenes.pactar' => ['Órdenes', 'editar', 'Cambiar el pacto de una orden y resolver solicitudes de cambio'],
        'ordenes.solicitar_cambio' => ['Órdenes', 'crear', 'Pedir cambios de prioridad, posición o fecha pactada'],
        'ordenes.entregar' => ['Órdenes', 'crear', 'Registrar la entrega del equipo'],
        'ordenes.cobrar' => ['Órdenes', 'crear', 'Registrar pagos de órdenes'],
        'ordenes.devolver_dinero' => ['Órdenes', 'anular', 'Devolver dinero cobrado en una orden'],
        // Etapa 22: supervisión, aprobaciones y asignación a niveles superiores.
        'ordenes.supervisar' => ['Órdenes', 'ver', 'Supervisar órdenes de otros y las que requieren intervención'],
        'ordenes.asignar_superior' => ['Órdenes', 'aprobar', 'Asignar órdenes a usuarios de un nivel mayor al propio'],
        'solicitudes.resolver' => ['Órdenes', 'aprobar', 'Resolver solicitudes de cambio de datos protegidos'],
        'cotizaciones.crear' => ['Órdenes', 'crear', 'Preparar, enviar y versionar cotizaciones'],
        'cotizaciones.aprobar' => ['Órdenes', 'aprobar', 'Registrar la aprobación o el rechazo del cliente'],
        'credenciales.registrar' => ['Órdenes', 'crear', 'Registrar o quitar el desbloqueo de un equipo (sin verlo)'],
        // El desbloqueo lo ve todo el que ve la orden (CredencialesEquipo::puedeVer): queda por los permisos ya otorgados.
        'credenciales.ver' => ['Órdenes', 'ver', 'Ver credenciales de desbloqueo (hoy las ve todo el que ve la orden)'],

        'ventas.ver' => ['Ventas', 'ver', 'Ver ventas'],
        // Caja, etapa D: sin esta capacidad solo se ven las ventas del día y las que tienen pago pendiente.
        'ventas.historial' => ['Ventas', 'ver', 'Ver el historial completo de ventas (todas las fechas)'],
        'ventas.crear' => ['Ventas', 'crear', 'Registrar ventas'],
        'ventas.cobrar' => ['Ventas', 'crear', 'Registrar pagos de ventas'],
        'ventas.anular' => ['Ventas', 'anular', 'Anular ventas'],
        'ventas.devolver' => ['Ventas', 'anular', 'Registrar devoluciones de ventas'],

        'inventario.ver' => ['Inventario', 'ver', 'Ver módulos y stock'],
        // Etapa 16B: sin esta capacidad el servidor no envía precios de módulos ni de equipos.
        'inventario.precios' => ['Inventario', 'ver', 'Ver precios de venta de módulos y equipos'],
        'inventario.editar' => ['Inventario', 'editar', 'Crear y editar módulos (incluye ajustes de stock)'],
        // Sin esta capacidad el servidor no envía el costo ni la ganancia de los módulos.
        'inventario.costos' => ['Inventario', 'ver', 'Ver el costo y la ganancia de los módulos'],
        'inventario.recuento' => ['Inventario', 'editar', 'Abrir y cerrar el recuento de stock'],
        // Diciembre de 2026: contar es de todo el equipo de ventas (vendedor, socio y Programador).
        'inventario.contar' => ['Inventario', 'editar', 'Contar stock en un recuento abierto (sin ver costos ni cambiar precios)'],
        'inventario.valores' => ['Inventario', 'editar', 'Cambiar precio de venta y costo desde la tabla y el recuento'],
        'inventario.eliminar' => ['Inventario', 'eliminar', 'Eliminar artículos (si tienen uso quedan dados de baja)'],
        'faltantes.gestionar' => ['Inventario', 'editar', 'Marcar faltantes como pedidos, recibidos o descartados'],
        'clini.usar' => ['Inventario', 'crear', 'Clini: leer mercadería con IA y confirmar la carga (stock, compra a proveedor y artículos nuevos)'],
        'equipos.ver' => ['Inventario', 'ver', 'Ver equipos a la venta'],
        'equipos.editar' => ['Inventario', 'editar', 'Crear y editar equipos a la venta'],
        'catalogo.ver' => ['Catálogo', 'ver', 'Ver y buscar el catálogo de dispositivos'],
        'catalogo.crear' => ['Catálogo', 'crear', 'Agregar modelos y marcas al catálogo'],
        'catalogo.editar' => ['Catálogo', 'editar', 'Editar modelos del catálogo'],
        'proveedores.ver' => ['Proveedores', 'ver', 'Ver proveedores'],
        'proveedores.editar' => ['Proveedores', 'editar', 'Crear, editar y activar proveedores'],
        'divisas.ver' => ['Divisas', 'ver', 'Ver las divisas y su valor en pesos'],
        'divisas.editar' => ['Divisas', 'editar', 'Crear, editar y activar divisas y cargar su valor en pesos'],

        'actividad.ver' => ['Actividad', 'ver', 'Centro de operaciones: actividad y presencia del equipo'],

        // Etapa 19: finanzas y contabilidad de gestión.
        'finanzas.ver' => ['Finanzas', 'ver', 'Ver caja, gastos, costos, cuentas de proveedores e informes'],
        'finanzas.registrar' => ['Finanzas', 'crear', 'Registrar gastos, movimientos de caja, compras y pagos a proveedores'],
        'compras.registrar' => ['Finanzas', 'crear', 'Registrar compras de mercadería y ver el listado de compras'],
        'finanzas.anular' => ['Finanzas', 'anular', 'Anular gastos y movimientos, revertir movimientos de proveedores'],
        'modulos.apartar' => ['Finanzas', 'editar', 'Apartar la plata de los módulos usados en órdenes (mueve dinero entre cuentas) y marcar su reposición'],
        'personal.gestionar' => ['Finanzas', 'editar', 'Personal: sueldos y precio por hora, cargar horas trabajadas y pagarlas'],
        'finanzas.costos' => ['Finanzas', 'editar', 'Registrar costos de módulos, equipos y reparaciones'],
        // Etapa 1: tesorería. Las operaciones del día (transferir, acreditar, cerrar caja) usan finanzas.registrar.
        'tesoreria.cuentas' => ['Finanzas', 'administrar', 'Entidades, cuentas financieras, medios por defecto y socios'],
        'tesoreria.socios' => ['Finanzas', 'crear', 'Registrar aportes y retiros de socios'],
        'tesoreria.conciliar' => ['Finanzas', 'crear', 'Importar extractos y conciliar cuentas'],
        'tesoreria.retiro_desconocida' => ['Finanzas', 'crear', 'Registrar retiros propios desde «Cuenta desconocida» (cobros por transferencia sin cuenta indicada)'],
        // Caja, etapa B: la caja física del día (decisiones del propietario: retiran y cierran vendedor, socio y
        // Programador; solo socio y Programador desbloquean, reabren, concilian y rinden).
        'caja.retirar' => ['Caja del día', 'crear', 'Retirar efectivo de la caja (importe, motivo y comprobante opcional)'],
        'caja.cerrar' => ['Caja del día', 'crear', 'Abrir la caja e iniciar y terminar su cierre'],
        'caja.supervisar' => ['Caja del día', 'aprobar', 'Desbloquear un cierre, reabrir un día cerrado, conciliar medios y rendir o anular retiros'],
        'contabilidad.ver' => ['Contabilidad', 'ver', 'Ver libro diario, mayor, plan de cuentas y balances'],
        'contabilidad.administrar' => ['Contabilidad', 'administrar', 'Asientos manuales, reversiones, plan de cuentas y cierre de períodos'],
        'analisis.ver' => ['Análisis', 'ver', 'Análisis e informes'],
        'ajustes.negocio' => ['Ajustes', 'administrar', 'Datos y horarios del negocio, tipos de trabajo'],
        'ajustes.sistema' => ['Ajustes', 'administrar', 'Apariencia (logos y colores)'],
        // Etapa 3A: alícuotas del desglose impositivo (neto, impuesto y total).
        'ajustes.impuestos' => ['Ajustes', 'administrar', 'Alícuotas del desglose impositivo'],
        'simulacion.usar' => ['Ajustes', 'administrar', 'Modo simulación y simulador'],
        'usuarios.administrar' => ['Usuarios', 'administrar', 'Crear cuentas, asignar roles, activar o desactivar y cerrar sesiones'],
        'auditoria.ver' => ['Usuarios', 'ver', 'Ver la auditoría y los eventos reservados a administración'],
    ];

    /** clave => [nombre, descripción, capacidades ('*' = todas)] */
    public const ROLES = [
        'admin_programador' => ['Admin programador', 'Superadministrador: acceso total al sistema.', '*'],
        // Etapa 22: el socio deja de ser solo de consulta en el taller (supervisa, asigna, trabaja,
        // corrige datos según su nivel y resuelve solicitudes). El resto del negocio sigue en consulta.
        'socio' => ['Socio', 'Propietario: supervisa el taller y consulta todo el negocio, sin administración técnica.', [
            'clientes.ver', 'cuentas.ver', 'ordenes.ver', 'ordenes.importes', 'ordenes.pactar', 'ventas.ver', 'ventas.historial', 'inventario.ver', 'inventario.precios', 'equipos.ver',
            'catalogo.ver', 'proveedores.ver', 'actividad.ver', 'analisis.ver', 'finanzas.ver', 'contabilidad.ver',
            'ordenes.editar', 'ordenes.trabajar', 'ordenes.tomar', 'ordenes.asignar', 'ordenes.supervisar', 'solicitudes.resolver',
            'caja.retirar', 'caja.cerrar', 'caja.supervisar', 'tesoreria.retiro_desconocida', 'divisas.ver', 'divisas.editar',
            'inventario.costos', 'inventario.recuento', 'inventario.contar', 'inventario.valores', 'inventario.eliminar', 'faltantes.gestionar', 'modulos.apartar', 'personal.gestionar', 'clini.usar',
            'compras.registrar', 'ordenes.control_calidad', 'ordenes.reparacion_propia',
        ]],
        'vendedor' => ['Vendedor', 'Ventas, clientes, recepción de órdenes y cotizaciones.', [
            'clientes.ver', 'clientes.crear', 'clientes.editar', 'cuentas.ver', 'cuentas.cobrar',
            'ordenes.ver', 'ordenes.importes', 'ordenes.crear', 'ordenes.editar', 'ordenes.asignar', 'ordenes.pactar', 'ordenes.entregar', 'ordenes.cobrar',
            'ordenes.control_calidad', 'cotizaciones.crear', 'cotizaciones.aprobar', 'credenciales.registrar',
            'ventas.ver', 'ventas.crear', 'ventas.cobrar',
            'inventario.ver', 'inventario.precios', 'equipos.ver', 'catalogo.ver', 'catalogo.crear',
            'caja.retirar', 'caja.cerrar', 'faltantes.gestionar', 'inventario.contar',
        ]],
        // Decisión del propietario (diciembre de 2026): el técnico ve los importes de la orden, cotiza y registra la
        // respuesta del cliente. No cobra ni entrega. Desde el 21/12/2026 ve los precios de venta del inventario (I1);
        // costos y ganancia, no.
        'tecnico' => ['Técnico', 'Diagnóstico, cotización, reparación, repuestos y pruebas.', [
            'ordenes.ver', 'ordenes.importes', 'cotizaciones.crear', 'cotizaciones.aprobar', 'ordenes.trabajar', 'ordenes.tomar', 'ordenes.control_calidad', 'ordenes.solicitar_cambio', 'inventario.ver', 'inventario.precios', 'equipos.ver', 'catalogo.ver',
        ]],
        'asistente' => ['Asistente', 'Recepción de equipos, clientes y entregas (sin cobros); toma órdenes disponibles.', [
            'clientes.ver', 'clientes.crear', 'clientes.editar',
            'ordenes.ver', 'ordenes.crear', 'ordenes.editar', 'ordenes.tomar', 'ordenes.asignar', 'ordenes.solicitar_cambio', 'ordenes.entregar', 'credenciales.registrar',
            'catalogo.ver', 'catalogo.crear',
        ]],
    ];

    /** Permisos individuales (usuario_permisos) => capacidades que agregan. */
    public const INDIVIDUALES = [
        'ver_credenciales' => ['credenciales.ver'],
        'administrar' => ['ajustes.negocio', 'ajustes.sistema', 'ajustes.impuestos', 'tesoreria.cuentas', 'tesoreria.socios', 'tesoreria.conciliar'],
        // Etapa 19: para delegar la carga de gastos, caja y proveedores sin dar administración.
        'finanzas' => ['finanzas.ver', 'finanzas.registrar', 'compras.registrar'],
    ];

    /**
     * Lo que el técnico sumó en diciembre de 2026 y los empleados virtuales de la demo no tienen: en el simulador la
     * cotización la sigue haciendo recepción o venta. El vendedor virtual tampoco cuenta stock (el simulador no recuenta).
     */
    private const NO_VIRTUALES = ['tecnico' => ['ordenes.importes', 'cotizaciones.crear', 'cotizaciones.aprobar'], 'vendedor' => ['inventario.contar']];

    /** Capacidades de un rol para un empleado virtual de la demo. @return list<string>|'*' */
    public static function delRolVirtual(string $rol): array|string
    {
        $delRol = self::ROLES[$rol][2] ?? [];

        return $delRol === '*' ? '*' : array_values(array_diff($delRol, self::NO_VIRTUALES[$rol] ?? []));
    }

    /** Rol efectivo de un usuario (o null si no tiene uno válido). */
    public static function rol(User $usuario): ?string
    {
        return self::cache($usuario)['rol'];
    }

    /** @return list<string> capacidades efectivas */
    public static function capacidades(User $usuario): array
    {
        return self::cache($usuario)['capacidades'];
    }

    public static function tiene(User $usuario, string $capacidad): bool
    {
        return in_array($capacidad, self::capacidades($usuario), true);
    }

    /**
     * Superadministrador protegido: id en config('permisos.superadministradores') y rol
     * admin_programador guardado (no el implícito de los tests), con la cuenta activa.
     */
    public static function esSuperadmin(User $usuario): bool
    {
        return self::cache($usuario)['superadmin'];
    }

    /** Id protegido (no se le cambia rol ni estado), tenga o no el rol todavía. */
    public static function esProtegido(User|int $usuario): bool
    {
        $id = $usuario instanceof User ? $usuario->id : $usuario;

        return in_array($id, array_map('intval', (array) config('permisos.superadministradores', [])), true);
    }

    /**
     * Calcula de una vez el rol y los permisos de varios usuarios (listas de personas), con la misma regla que
     * para uno solo. Los que existen solo en la demo se siguen calculando de a uno.
     *
     * @param  iterable<User>  $usuarios
     */
    public static function precargar(iterable $usuarios): void
    {
        self::$calculados ??= new \WeakMap;
        $faltan = collect($usuarios)->filter(fn (User $u) => $u->exists && $u->id <= PreparadorDemo::ID_ACTORES && ! isset(self::$calculados[$u]));
        if ($faltan->isEmpty()) {
            return;
        }
        $ids = $faltan->pluck('id')->unique()->values()->all();
        $roles = UsuarioRol::query()->whereIn('user_id', $ids)->pluck('rol', 'user_id');
        $permisos = UsuarioPermiso::query()->whereIn('user_id', $ids)->get(['user_id', 'permiso'])->groupBy('user_id');
        foreach ($faltan as $u) {
            self::$calculados[$u] = self::calcular($u, $roles[$u->id] ?? null, false, fn () => $permisos->get($u->id)?->pluck('permiso')->all() ?? []);
        }
    }

    /** Se vuelve a calcular en el próximo uso (después de cambiar rol o permisos). */
    public static function olvidar(User $usuario): void
    {
        self::$calculados ??= new \WeakMap;
        unset(self::$calculados[$usuario]);
    }

    /** @var \WeakMap<User, array{rol: ?string, capacidades: list<string>, superadmin: bool}>|null */
    private static ?\WeakMap $calculados = null;

    /** @return array{rol: ?string, capacidades: list<string>, superadmin: bool} */
    private static function cache(User $usuario): array
    {
        self::$calculados ??= new \WeakMap;
        if (isset(self::$calculados[$usuario])) {
            return self::$calculados[$usuario];
        }

        // S6 (simulador): los actores y los empleados virtuales existen solo en la base demo; su rol
        // y sus permisos individuales están en las tablas de la demo, sin rol implícito. Fuera de la
        // demo no tienen ninguno (denegación por defecto).
        $demo = $usuario->id !== null && $usuario->id > PreparadorDemo::ID_ACTORES;
        $tabla = fn (string $t) => $demo && ModoDemo::activo() ? DB::connection(ModoDemo::CONEXION)->table($t) : null;
        if ($demo) {
            $guardado = $usuario->exists ? $tabla('usuario_roles')?->where('user_id', $usuario->id)->value('rol') : null;
        } else {
            $guardado = $usuario->exists ? UsuarioRol::query()->where('user_id', $usuario->id)->value('rol') : null;
        }
        $individuales = fn () => ! $usuario->exists ? []
            : ($demo ? ($tabla('usuario_permisos')?->where('user_id', $usuario->id)->pluck('permiso')->all() ?? [])
                : UsuarioPermiso::query()->where('user_id', $usuario->id)->pluck('permiso')->all());

        return self::$calculados[$usuario] = self::calcular($usuario, $guardado, $demo, $individuales);
    }

    /**
     * La regla: del rol guardado y los permisos individuales, a las capacidades.
     *
     * @param  callable(): list<string>  $individuales  se consulta solo si la cuenta está activa y tiene rol
     * @return array{rol: ?string, capacidades: list<string>, superadmin: bool}
     */
    private static function calcular(User $usuario, ?string $guardado, bool $demo, callable $individuales): array
    {
        $rol = $guardado !== null && isset(self::ROLES[$guardado]) ? $guardado : null;
        if ($rol === null && $guardado === null && ! $demo && config('permisos.rol_implicito') !== null) {
            $rol = config('permisos.rol_implicito');
        }
        $activo = $usuario->activo ?? true;

        $capacidades = [];
        if ($activo && $rol !== null) {
            $delRol = self::ROLES[$rol][2];
            $capacidades = $delRol === '*' ? array_keys(self::CAPACIDADES) : array_diff($delRol, $demo ? self::NO_VIRTUALES[$rol] ?? [] : []);
            foreach ($individuales() as $p) {
                $capacidades = array_merge($capacidades, self::INDIVIDUALES[$p] ?? []);
            }
        }

        return [
            'rol' => $rol,
            'capacidades' => array_values(array_unique($capacidades)),
            'superadmin' => $activo && $guardado === 'admin_programador' && self::esProtegido($usuario),
        ];
    }
}
