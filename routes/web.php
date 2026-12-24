<?php

use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\LogoutController;
use App\Http\Controllers\Panel\Ajustes\AjustesController;
use App\Http\Controllers\Panel\Ajustes\AlicuotaController;
use App\Http\Controllers\Panel\Ajustes\IdentidadController;
use App\Http\Controllers\Panel\Ajustes\MarcaController;
use App\Http\Controllers\Panel\Ajustes\ModoVistaController;
use App\Http\Controllers\Panel\Ajustes\PreferenciasController;
use App\Http\Controllers\Panel\Ajustes\SonidoController;
use App\Http\Controllers\Panel\Avatar\AvatarController;
use App\Http\Controllers\Panel\Chat\ChatController;
use App\Http\Controllers\Panel\Clientes\AvisoIngresoController;
use App\Http\Controllers\Panel\Clientes\ClienteBusquedaController;
use App\Http\Controllers\Panel\Clientes\ClienteContactoController;
use App\Http\Controllers\Panel\Clientes\ClienteController;
use App\Http\Controllers\Panel\Clientes\ClienteMovimientoController;
use App\Http\Controllers\Panel\Clini\ChatController as CliniChatController;
use App\Http\Controllers\Panel\Clini\CliniController;
use App\Http\Controllers\Panel\Competencia\CompetenciaController;
use App\Http\Controllers\Panel\Compras\CompraController;
use App\Http\Controllers\Panel\Compras\OrdenCompraController;
use App\Http\Controllers\Panel\Compras\PedidoImportadorController;
use App\Http\Controllers\Panel\Dispositivos\CatalogoRapidoController;
use App\Http\Controllers\Panel\Dispositivos\DispositivoController;
use App\Http\Controllers\Panel\Dispositivos\PreferenciasDispositivosController;
use App\Http\Controllers\Panel\Equipos\EquipoVentaController;
use App\Http\Controllers\Panel\Equipos\PreferenciasEquiposController;
use App\Http\Controllers\Panel\Estadisticas\EquipoController;
use App\Http\Controllers\Panel\Finanzas\AperturaController;
use App\Http\Controllers\Panel\Finanzas\BalancesController;
use App\Http\Controllers\Panel\Finanzas\CajaController;
use App\Http\Controllers\Panel\Finanzas\ConciliacionController;
use App\Http\Controllers\Panel\Finanzas\ContabilidadController;
use App\Http\Controllers\Panel\Finanzas\CostoController;
use App\Http\Controllers\Panel\Finanzas\CuentasController;
use App\Http\Controllers\Panel\Finanzas\DivisaController;
use App\Http\Controllers\Panel\Finanzas\GastoController;
use App\Http\Controllers\Panel\Finanzas\ImpuestosController;
use App\Http\Controllers\Panel\Finanzas\InformeController;
use App\Http\Controllers\Panel\Finanzas\JornadaController;
use App\Http\Controllers\Panel\Finanzas\ModulosController;
use App\Http\Controllers\Panel\Finanzas\NominaController;
use App\Http\Controllers\Panel\Finanzas\PorPagarController;
use App\Http\Controllers\Panel\Finanzas\ProveedorCuentaController;
use App\Http\Controllers\Panel\Finanzas\RentabilidadController;
use App\Http\Controllers\Panel\Finanzas\TransferenciaController;
use App\Http\Controllers\Panel\Inventario\ArticuloInventarioController;
use App\Http\Controllers\Panel\Inventario\ColumnasInventarioController;
use App\Http\Controllers\Panel\Inventario\EtiquetasCajasController;
use App\Http\Controllers\Panel\Inventario\FaltanteController;
use App\Http\Controllers\Panel\Inventario\FotoArticuloController;
use App\Http\Controllers\Panel\Inventario\GarantiaProveedorController;
use App\Http\Controllers\Panel\Inventario\ImportacionHerramientasController;
use App\Http\Controllers\Panel\Inventario\InventarioController;
use App\Http\Controllers\Panel\Inventario\PlanillaController;
use App\Http\Controllers\Panel\Inventario\RecuentoController;
use App\Http\Controllers\Panel\NotificacionController;
use App\Http\Controllers\Panel\Novedades\NovedadesController;
use App\Http\Controllers\Panel\Operaciones\AnalisisController;
use App\Http\Controllers\Panel\Operaciones\FotosDemoController;
use App\Http\Controllers\Panel\Operaciones\OperacionesController;
use App\Http\Controllers\Panel\Operaciones\PresenciaController;
use App\Http\Controllers\Panel\Operaciones\RendimientoController;
use App\Http\Controllers\Panel\Ordenes\CronometroController;
use App\Http\Controllers\Panel\Ordenes\EstrellaController;
use App\Http\Controllers\Panel\Ordenes\MensajeClienteController;
use App\Http\Controllers\Panel\Ordenes\OrdenAccionController;
use App\Http\Controllers\Panel\Ordenes\OrdenControlController;
use App\Http\Controllers\Panel\Ordenes\OrdenController;
use App\Http\Controllers\Panel\Ordenes\OrdenCredencialController;
use App\Http\Controllers\Panel\Ordenes\OrdenSeguimientoController;
use App\Http\Controllers\Panel\Ordenes\PactadasController;
use App\Http\Controllers\Panel\Ordenes\PrecioReparacionController;
use App\Http\Controllers\Panel\Ordenes\PrestamoEquipoController;
use App\Http\Controllers\Panel\Ordenes\SolicitudesController;
use App\Http\Controllers\Panel\Ordenes\TableroController;
use App\Http\Controllers\Panel\Ordenes\TrabajoTecnicoController;
use App\Http\Controllers\Panel\Proveedores\ProveedorContactoController;
use App\Http\Controllers\Panel\Proveedores\ProveedorController;
use App\Http\Controllers\Panel\Proveedores\ProveedorRapidoController;
use App\Http\Controllers\Panel\Reseteo\ReseteoDatosController;
use App\Http\Controllers\Panel\Simulacion\CorridasController;
use App\Http\Controllers\Panel\Simulacion\InformesController;
use App\Http\Controllers\Panel\Simulacion\NegocioController;
use App\Http\Controllers\Panel\Simulacion\PersonalController;
use App\Http\Controllers\Panel\Simulacion\SimulacionController;
use App\Http\Controllers\Panel\Usuarios\ConfiguracionRolesController;
use App\Http\Controllers\Panel\Usuarios\UsuarioController;
use App\Http\Controllers\Panel\Ventas\PedidoController;
use App\Http\Controllers\Panel\Ventas\ProductoBusquedaController;
use App\Http\Controllers\Panel\Ventas\VentaController;
use App\Http\Controllers\Panel\VistaPreviaRolController;
use App\Http\Controllers\PanelController;
use App\Http\Controllers\UpdatePasswordController;
use App\Http\Controllers\UpdateProfileController;
use App\Support\Ajustes\LocalCerrado;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Etapa 17A: antes la condición era auth() (siempre verdadera): ahora se mira la sesión.
Route::get('/', function () {
    return auth()->check() ? redirect()->route('panel') : redirect()->route('login');
})->name('home');

// Rutas de autenticación (Authentication Routes)
Route::get('/auth/login', [LoginController::class, 'index'])->name('login');
Route::post('/auth/login', [LoginController::class, 'store'])->middleware('throttle:10,1')->name('login.store');
// Registro público (reabierto después de la etapa 16A): crea cuentas SIN rol (sin permisos)
// hasta que un administrador les asigne uno en Administración → Usuarios.
Route::get('/auth/register', [RegisterController::class, 'index'])->name('register');
Route::post('/auth/register', [RegisterController::class, 'store'])->middleware('throttle:5,1')->name('register.store');

//

// Rutas de verificación de correo electrónico (Email Verification Routes)
Route::get('email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
    $request->fulfill();

    // MobilPro: después de verificar se entra al panel (antes iba al tablero de CashTrackr).
    return redirect()->route('panel')->with('success', 'Tu cuenta ha sido verificada exitosamente.');
})->middleware(['auth', 'signed'])->name('verification.verify');

Route::get('email/verify', function (Request $request) {
    // Si ya está verificada, no tiene sentido mostrar el aviso.
    if ($request->user()->hasVerifiedEmail()) {
        return redirect()->route('panel');
    }

    return Inertia::render('Registro/VerificarEmail', ['email' => $request->user()->email]);
})->middleware('auth')->name('verification.notice');

Route::post('email/verification-notification', function (Request $request) {

    $request->user()->sendEmailVerificationNotification();

    return back()->with('success', 'Correo de verificación reenviado.');
})->middleware(['auth', 'throttle:1,1'])->name('verification.send');
//

// Olvidé mi contraseña (Forgot Password)
Route::get('/auth/forgot-password', [ForgotPasswordController::class, 'index'])->name('password.request');
Route::post('/auth/forgot-password', [ForgotPasswordController::class, 'store'])->middleware('throttle:5,1,password-email')->name('password.email');
Route::get('/auth/reset-password/{token}', [ResetPasswordController::class, 'index'])->name('password.reset');
Route::post('/auth/reset-password', [ResetPasswordController::class, 'store'])->middleware('throttle:10,1,password-update')->name('password.update');
//

// Cerrar sesión (Logout)
Route::post('/auth/logout', [LogoutController::class, 'store'])->name('logout.store');
// Sesión vencida (419 por token CSRF vencido): pantalla propia, sin depender de la sesión; no redirige (sin bucles).
Route::get('/auth/sesion-vencida', fn () => view('auth.sesion-vencida'))->name('sesion.vencida');
// Local cerrado (middleware LocalAbierto): quien ya puede entrar vuelve al panel.
Route::get('/auth/local-cerrado', fn () => LocalCerrado::activo() && ! LocalCerrado::puedePasar(auth()->user()) && auth()->check()
    ? view('auth.local-cerrado') : redirect()->route('panel'))->name('local.cerrado');

// Panel administrativo MobilPro (Inertia + AdminLayout)
Route::get('/panel', [PanelController::class, 'index'])->name('panel');
// Panel flotante del programador: vista previa de roles (solo superadministrador; se controla en el controlador).
Route::put('/panel/preferencias/vista-botones', [VistaPreviaRolController::class, 'botones'])->middleware('auth')->name('panel.preferencias.vista-botones');
Route::put('/panel/vista-previa-rol', [VistaPreviaRolController::class, 'update'])->middleware('auth')->name('panel.vista-previa-rol');
Route::get('/panel/inventario', [InventarioController::class, 'index'])->can('inventario.ver')->name('panel.inventario');
Route::get('/panel/inventario/exportar', [InventarioController::class, 'exportar'])->can('inventario.ver')->name('panel.inventario.exportar');
// Etiquetas de las cajas del estante (códigos de caja), para imprimir en A4 o guardar como PDF.
Route::get('/panel/inventario/etiquetas', [EtiquetasCajasController::class, 'index'])->can('inventario.editar')->name('panel.inventario.etiquetas');
Route::get('/panel/inventario/etiquetas/buscar', [EtiquetasCajasController::class, 'buscar'])->can('inventario.editar')->middleware('throttle:120,1')->name('panel.inventario.etiquetas.buscar');
// Códigos de caja desde la página de etiquetas (solo Programador): se simula y después se aplica.
Route::post('/panel/inventario/etiquetas/codigos/simular', [EtiquetasCajasController::class, 'simularCodigos'])->can('inventario.editar')->name('panel.inventario.etiquetas.codigos.simular');
Route::post('/panel/inventario/etiquetas/codigos', [EtiquetasCajasController::class, 'generarCodigos'])->can('inventario.editar')->name('panel.inventario.etiquetas.codigos.generar');

// Artículos de inventario (crear / editar con compatibilidades y proveedores).
// create y edit aceptan ?volver=URL-del-listado: al guardar se vuelve ahí con un cartel de éxito.
// Los controladores de /panel/* exigen sesión iniciada (atributos #[Middleware('auth')]).
// Importación del catálogo de herramientas (vista previa, correcciones y confirmación manual).
Route::prefix('/panel/inventario/importar-herramientas')->name('panel.inventario.importar-herramientas')->group(function () {
    Route::get('/', [ImportacionHerramientasController::class, 'index'])->can('inventario.editar');
    Route::post('/confirmar', [ImportacionHerramientasController::class, 'confirmar'])->can('inventario.editar')->name('.confirmar');
    Route::post('/restablecer', [ImportacionHerramientasController::class, 'restablecer'])->can('inventario.editar')->name('.restablecer');
    Route::put('/{id}', [ImportacionHerramientasController::class, 'corregir'])->can('inventario.editar')->where('id', '[A-Z]+-FILA-[0-9]+')->name('.corregir');
    Route::get('/{id}/foto', [ImportacionHerramientasController::class, 'foto'])->can('inventario.editar')->where('id', '[A-Z]+-FILA-[0-9]+')->name('.foto');
    Route::post('/{id}/foto', [ImportacionHerramientasController::class, 'subirFoto'])->can('inventario.editar')->where('id', '[A-Z]+-FILA-[0-9]+')->name('.foto.subir');
    Route::delete('/{id}/foto', [ImportacionHerramientasController::class, 'quitarFoto'])->can('inventario.editar')->where('id', '[A-Z]+-FILA-[0-9]+')->name('.foto.quitar');
    Route::post('/{id}/foto/restaurar', [ImportacionHerramientasController::class, 'restaurarFoto'])->can('inventario.editar')->where('id', '[A-Z]+-FILA-[0-9]+')->name('.foto.restaurar');
});
// Planillas de Google para clientes: enviar ahora y actualización automática.
Route::post('/panel/inventario/planilla/enviar', [PlanillaController::class, 'enviar'])->can('inventario.editar')->name('panel.inventario.planilla.enviar');
Route::put('/panel/inventario/planilla/automatica', [PlanillaController::class, 'automatica'])->can('inventario.editar')->name('panel.inventario.planilla.automatica');
Route::get('/panel/inventario/nuevo', [ArticuloInventarioController::class, 'create'])->can('inventario.editar')->name('panel.inventario.create');
// Recuento general de stock (rojo = sin contar, verde = contado). Abren y cierran socio y Programador; cuentan también
// los vendedores. Mientras está abierto, la venta pide contar.
Route::post('/panel/inventario/recuentos', [RecuentoController::class, 'abrir'])->can('inventario.recuento')->name('panel.inventario.recuentos.abrir');
Route::get('/panel/inventario/recuentos/{recuento}', [RecuentoController::class, 'show'])->whereNumber('recuento')->can('inventario.contar')->name('panel.inventario.recuentos.show');
// Modo edición de la tabla: precio de venta o costo de un artículo (doble clic en la celda). Socio y Programador.
Route::patch('/panel/inventario/{articulo}/valores', [InventarioController::class, 'valores'])->whereNumber('articulo')->can('inventario.valores')->name('panel.inventario.valores');
Route::put('/panel/inventario/{articulo}/proveedor', [InventarioController::class, 'proveedor'])->whereNumber('articulo')->can('inventario.editar')->name('panel.inventario.proveedor');
// Stock y precios por proveedor: precio de venta con cada proveedor y traspaso de unidades entre proveedores.
Route::patch('/panel/inventario/{articulo}/proveedor/precio', [InventarioController::class, 'precioProveedor'])->whereNumber('articulo')->can('inventario.valores')->name('panel.inventario.proveedor.precio');
Route::post('/panel/inventario/{articulo}/proveedores', [InventarioController::class, 'agregarProveedor'])->whereNumber('articulo')->can('inventario.editar')->name('panel.inventario.proveedor.agregar');
Route::get('/panel/inventario/proveedores/opciones', [ProveedorRapidoController::class, 'buscar'])->can('inventario.editar')->name('panel.inventario.proveedores');
Route::post('/panel/inventario/proveedores/rapido', [ProveedorRapidoController::class, 'crear'])->can('inventario.editar')->name('panel.inventario.proveedor_nuevo');
Route::post('/panel/inventario/{articulo}/pasar-stock', [InventarioController::class, 'pasarStock'])->whereNumber('articulo')->can('inventario.editar')->name('panel.inventario.pasar_stock');
Route::post('/panel/inventario/recuentos/{recuento}/conteos', [RecuentoController::class, 'contar'])->whereNumber('recuento')->can('inventario.contar')->name('panel.inventario.recuentos.contar');
Route::post('/panel/inventario/recuentos/{recuento}/cerrar', [RecuentoController::class, 'cerrar'])->whereNumber('recuento')->can('inventario.recuento')->name('panel.inventario.recuentos.cerrar');
Route::post('/panel/inventario', [ArticuloInventarioController::class, 'store'])->can('inventario.editar')->name('panel.inventario.store');
Route::get('/panel/inventario/{articulo}/editar', [ArticuloInventarioController::class, 'edit'])->can('inventario.editar')->name('panel.inventario.edit');
Route::put('/panel/inventario/{articulo}', [ArticuloInventarioController::class, 'update'])->can('inventario.editar')->name('panel.inventario.update');
// Fotos opcionales de un artículo (disco privado; una de otro artículo da 404).
Route::prefix('/panel/inventario/{articulo}/fotos')->whereNumber(['articulo', 'foto'])->name('panel.inventario.fotos.')->group(function () {
    Route::post('/', [FotoArticuloController::class, 'store'])->can('inventario.editar')->name('store');
    Route::get('/{foto}', [FotoArticuloController::class, 'show'])->can('inventario.ver')->name('show');
    Route::put('/{foto}/principal', [FotoArticuloController::class, 'principal'])->can('inventario.editar')->name('principal');
    Route::delete('/{foto}', [FotoArticuloController::class, 'destroy'])->can('inventario.editar')->name('destroy');
});

// Columnas visibles del listado de módulos (se guardan por usuario).
Route::put('/panel/preferencias/columnas-inventario', [ColumnasInventarioController::class, 'update'])->can('inventario.ver')->name('panel.preferencias.columnas-inventario');
// Vista y columnas de la pantalla Dispositivos (solo preferencias del usuario).
Route::put('/panel/preferencias/dispositivos', [PreferenciasDispositivosController::class, 'update'])->can('catalogo.ver')->name('panel.preferencias.dispositivos');
Route::put('/panel/preferencias/equipos', [PreferenciasEquiposController::class, 'update'])->can('equipos.ver')->name('panel.preferencias.equipos');

// Eliminar un artículo: sin uso se borra; con uso queda dado de baja (la confirmación lo dice antes).
Route::get('/panel/inventario/{articulo}/eliminar', [ArticuloInventarioController::class, 'antesDeEliminar'])->whereNumber('articulo')->can('inventario.eliminar')->name('panel.inventario.eliminar');
Route::delete('/panel/inventario/{articulo}', [ArticuloInventarioController::class, 'destroy'])->whereNumber('articulo')->can('inventario.eliminar')->name('panel.inventario.destroy');
// Faltantes para pedir al proveedor.
Route::get('/panel/faltantes', [FaltanteController::class, 'index'])->can('inventario.ver')->name('panel.faltantes');
Route::get('/panel/faltantes/exportar', [FaltanteController::class, 'exportar'])->can('inventario.ver')->name('panel.faltantes.exportar');
Route::post('/panel/faltantes', [FaltanteController::class, 'store'])->can('inventario.ver')->name('panel.faltantes.store');
// D2: repuestos devueltos al proveedor por garantía (apartar sale del stock); los gestiona quien gestiona faltantes.
Route::post('/panel/garantias-proveedor', [GarantiaProveedorController::class, 'store'])->can('faltantes.gestionar')->name('panel.garantias_proveedor.store');
Route::post('/panel/garantias-proveedor/{garantia}/resolver', [GarantiaProveedorController::class, 'resolver'])->whereNumber('garantia')->can('faltantes.gestionar')->name('panel.garantias_proveedor.resolver');
Route::post('/panel/faltantes/marcar', [FaltanteController::class, 'marcar'])->can('faltantes.gestionar')->name('panel.faltantes.marcar');
Route::patch('/panel/faltantes/{faltante}', [FaltanteController::class, 'update'])->whereNumber('faltante')->can('faltantes.gestionar')->name('panel.faltantes.update');
Route::delete('/panel/faltantes/{faltante}', [FaltanteController::class, 'destroy'])->whereNumber('faltante')->can('faltantes.gestionar')->name('panel.faltantes.destroy');

// Clini: lee mercadería de un texto o un PDF y arma el borrador de la carga. Mueve stock recién al confirmar.
Route::prefix('/panel/clini')->name('panel.clini.')->whereNumber('carga')->middleware('can:clini.usar')->group(function () {
    Route::get('/', [CliniController::class, 'index'])->name('index');
    Route::post('/', [CliniController::class, 'store'])->middleware('throttle:10,1')->name('store');
    Route::get('/proveedores/opciones', [ProveedorRapidoController::class, 'buscar'])->name('proveedores.opciones');
    Route::post('/proveedores/rapido', [ProveedorRapidoController::class, 'crear'])->name('proveedores.rapido');
    Route::post('/articulos', [CliniController::class, 'articuloNuevo'])->name('articulos.store');
    // Chat flotante (JSON).
    Route::get('/chat', [CliniChatController::class, 'estado'])->name('chat.estado');
    Route::put('/chat/mostrar', [CliniChatController::class, 'preferencia'])->name('chat.mostrar');
    Route::post('/chat', [CliniChatController::class, 'enviar'])->middleware('throttle:20,1')->name('chat.enviar');
    Route::post('/chat/nueva', [CliniChatController::class, 'nueva'])->name('chat.nueva');
    Route::post('/chat/reanudar', [CliniChatController::class, 'reanudar'])->name('chat.reanudar');
    Route::post('/chat/propuestas/{propuesta}/confirmar', [CliniChatController::class, 'confirmar'])->whereNumber('propuesta')->name('chat.propuestas.confirmar');
    Route::post('/chat/propuestas/{propuesta}/descartar', [CliniChatController::class, 'descartar'])->whereNumber('propuesta')->name('chat.propuestas.descartar');
    Route::get('/{carga}', [CliniController::class, 'show'])->name('show');
    Route::put('/{carga}', [CliniController::class, 'update'])->name('update');
    Route::post('/{carga}/confirmar', [CliniController::class, 'confirmar'])->name('confirmar');
    Route::post('/{carga}/descartar', [CliniController::class, 'descartar'])->name('descartar');
    Route::post('/{carga}/revertir', [CliniController::class, 'revertir'])->can('finanzas.anular')->name('revertir');
    Route::get('/{carga}/archivo', [CliniController::class, 'archivo'])->name('archivo');
});

// Equipos para la venta (inventario comercial, independiente de los módulos).
Route::get('/panel/equipos', [EquipoVentaController::class, 'index'])->can('equipos.ver')->name('panel.equipos.index');
Route::get('/panel/equipos/mensaje', [EquipoVentaController::class, 'mensaje'])->can('equipos.ver')->name('panel.equipos.mensaje');
Route::get('/panel/equipos/nuevo', [EquipoVentaController::class, 'create'])->can('equipos.editar')->name('panel.equipos.create');
Route::post('/panel/equipos', [EquipoVentaController::class, 'store'])->can('equipos.editar')->name('panel.equipos.store');
Route::get('/panel/equipos/{equipo}/editar', [EquipoVentaController::class, 'edit'])->can('equipos.editar')->name('panel.equipos.edit');
Route::put('/panel/equipos/{equipo}', [EquipoVentaController::class, 'update'])->can('equipos.editar')->name('panel.equipos.update');
// Proveedor de cada equipo: buscar y alta rápida desde el formulario (quien carga equipos).
Route::get('/panel/equipos/proveedores', [ProveedorRapidoController::class, 'buscar'])->can('equipos.editar')->name('panel.equipos.proveedores');
Route::post('/panel/equipos/proveedores', [ProveedorRapidoController::class, 'crear'])->can('equipos.editar')->name('panel.equipos.proveedor_nuevo');
Route::patch('/panel/equipos/{equipo}/valores', [EquipoVentaController::class, 'valores'])->whereNumber('equipo')->can('inventario.valores')->name('panel.equipos.valores');

// Catálogo de dispositivos
Route::get('/panel/dispositivos', [DispositivoController::class, 'index'])->can('catalogo.ver')->name('panel.dispositivos.index');
Route::get('/panel/dispositivos/buscar', [DispositivoController::class, 'buscar'])->can('catalogo.ver')->name('panel.dispositivos.buscar');
// Alta rápida (JSON) desde el formulario de artículo, con confirmación del usuario y sin duplicar.
Route::post('/panel/dispositivos/rapido', [CatalogoRapidoController::class, 'crearDispositivo'])->can('catalogo.crear')->name('panel.dispositivos.rapido');
Route::post('/panel/marcas/rapida', [CatalogoRapidoController::class, 'crearMarca'])->can('catalogo.crear')->name('panel.marcas.rapida');
Route::get('/panel/dispositivos/nuevo', [DispositivoController::class, 'create'])->can('catalogo.crear')->name('panel.dispositivos.create');
Route::post('/panel/dispositivos', [DispositivoController::class, 'store'])->can('catalogo.crear')->name('panel.dispositivos.store');
Route::get('/panel/dispositivos/{dispositivo}/editar', [DispositivoController::class, 'edit'])->can('catalogo.editar')->name('panel.dispositivos.edit');
Route::put('/panel/dispositivos/{dispositivo}', [DispositivoController::class, 'update'])->can('catalogo.editar')->name('panel.dispositivos.update');

// Proveedores
Route::get('/panel/proveedores', [ProveedorController::class, 'index'])->can('proveedores.ver')->name('panel.proveedores.index');
Route::post('/panel/proveedores', [ProveedorController::class, 'store'])->can('proveedores.editar')->name('panel.proveedores.store');
Route::put('/panel/proveedores/{proveedor}', [ProveedorController::class, 'update'])->can('proveedores.editar')->name('panel.proveedores.update');
Route::patch('/panel/proveedores/{proveedor}/activo', [ProveedorController::class, 'toggle'])->can('proveedores.editar')->name('panel.proveedores.toggle');
// Modo edición del listado (como una planilla): un campo por vez, en JSON.
Route::patch('/panel/proveedores/{proveedor}/campo', [ProveedorController::class, 'campo'])->can('proveedores.editar')->name('panel.proveedores.campo');
// Moneda del proveedor (peso o una divisa) y gastos en porcentaje que se suman al costo de sus artículos.
Route::put('/panel/proveedores/{proveedor}/costos', [ProveedorController::class, 'costos'])->can('proveedores.editar')->name('panel.proveedores.costos');
// Ficha del proveedor: datos, contactos, dirección, artículos y (con finanzas) su cuenta.
Route::get('/panel/proveedores/{proveedor}', [ProveedorController::class, 'show'])->whereNumber('proveedor')->can('proveedores.ver')->name('panel.proveedores.show');
Route::scopeBindings()->group(function () {
    Route::post('/panel/proveedores/{proveedor}/contactos', [ProveedorContactoController::class, 'store'])->can('proveedores.editar')->name('panel.proveedores.contactos.store');
    Route::put('/panel/proveedores/{proveedor}/contactos/{contacto}', [ProveedorContactoController::class, 'update'])->can('proveedores.editar')->name('panel.proveedores.contactos.update');
    Route::delete('/panel/proveedores/{proveedor}/contactos/{contacto}', [ProveedorContactoController::class, 'destroy'])->can('proveedores.editar')->name('panel.proveedores.contactos.destroy');
});
// Divisas: monedas y su valor en pesos argentinos (la moneda principal), con historial.
Route::get('/panel/divisas', [DivisaController::class, 'index'])->can('divisas.ver')->name('panel.divisas.index');
Route::post('/panel/divisas', [DivisaController::class, 'store'])->can('divisas.editar')->name('panel.divisas.store');
Route::put('/panel/divisas/{divisa}', [DivisaController::class, 'update'])->whereNumber('divisa')->can('divisas.editar')->name('panel.divisas.update');
Route::post('/panel/divisas/{divisa}/valores', [DivisaController::class, 'cotizar'])->whereNumber('divisa')->can('divisas.editar')->name('panel.divisas.cotizar');
// Complemento P01: buscar y dar de alta proveedores desde los repuestos de una orden (JSON), para quien registra repuestos.
Route::get('/panel/proveedores/opciones', [ProveedorRapidoController::class, 'buscar'])->can('ordenes.trabajar')->name('panel.proveedores.opciones');
Route::post('/panel/proveedores/rapido', [ProveedorRapidoController::class, 'crear'])->can('ordenes.trabajar')->name('panel.proveedores.rapido');

// Clientes y cuentas corrientes. Las rutas anidadas usan scopeBindings(): un contacto o un
// movimiento de otro cliente da 404 aunque se manipule la URL. Los dados de baja (baja lógica)
// solo se pueden ver y restaurar.
Route::get('/panel/clientes', [ClienteController::class, 'index'])->can('clientes.ver')->name('panel.clientes.index');
Route::get('/panel/clientes/nuevo', [ClienteController::class, 'create'])->can('clientes.crear')->name('panel.clientes.create');
Route::post('/panel/clientes', [ClienteController::class, 'store'])->can('clientes.crear')->name('panel.clientes.store');
Route::get('/panel/clientes/{cliente}', [ClienteController::class, 'show'])->withTrashed()->can('clientes.ver')->name('panel.clientes.show');
// K1: avisarle al cliente cuando entre mercadería o un equipo.
Route::post('/panel/avisos-ingreso', [AvisoIngresoController::class, 'store'])->can('clientes.editar')->name('panel.avisos_ingreso.store');
Route::post('/panel/avisos-ingreso/{aviso}/avisado', [AvisoIngresoController::class, 'avisado'])->whereNumber('aviso')->can('clientes.ver')->name('panel.avisos_ingreso.avisado');
Route::post('/panel/avisos-ingreso/{aviso}/cancelar', [AvisoIngresoController::class, 'cancelar'])->whereNumber('aviso')->can('clientes.editar')->name('panel.avisos_ingreso.cancelar');
Route::get('/panel/clientes/{cliente}/editar', [ClienteController::class, 'edit'])->can('clientes.editar')->name('panel.clientes.edit');
Route::put('/panel/clientes/{cliente}', [ClienteController::class, 'update'])->can('clientes.editar')->name('panel.clientes.update');
Route::delete('/panel/clientes/{cliente}', [ClienteController::class, 'destroy'])->can('clientes.eliminar')->name('panel.clientes.destroy');
Route::patch('/panel/clientes/{cliente}/restaurar', [ClienteController::class, 'restore'])->withTrashed()->can('clientes.eliminar')->name('panel.clientes.restore');
Route::patch('/panel/clientes/{cliente}/categoria', [ClienteController::class, 'categoria'])->can('clientes.editar')->name('panel.clientes.categoria');
Route::scopeBindings()->group(function () {
    Route::post('/panel/clientes/{cliente}/contactos', [ClienteContactoController::class, 'store'])->can('clientes.editar')->name('panel.clientes.contactos.store');
    Route::put('/panel/clientes/{cliente}/contactos/{contacto}', [ClienteContactoController::class, 'update'])->can('clientes.editar')->name('panel.clientes.contactos.update');
    Route::patch('/panel/clientes/{cliente}/contactos/{contacto}/principal', [ClienteContactoController::class, 'principal'])->can('clientes.editar')->name('panel.clientes.contactos.principal');
    Route::delete('/panel/clientes/{cliente}/contactos/{contacto}', [ClienteContactoController::class, 'destroy'])->can('clientes.editar')->name('panel.clientes.contactos.destroy');
    Route::post('/panel/clientes/{cliente}/movimientos', [ClienteMovimientoController::class, 'store'])->can('cuentas.cobrar')->name('panel.clientes.movimientos.store');
    Route::post('/panel/clientes/{cliente}/movimientos/{movimiento}/revertir', [ClienteMovimientoController::class, 'revertir'])->can('cuentas.anular')->name('panel.clientes.movimientos.revertir');
});

// Buscadores (JSON) para elegir cliente o producto sin salir del formulario, y alta rápida de cliente.
Route::get('/panel/buscar/clientes', [ClienteBusquedaController::class, 'buscar'])->can('clientes.ver')->name('panel.buscar.clientes');
// Billetera del cliente (dinero a favor, pendientes y señas): para Nueva venta, la ficha y el cobro de órdenes.
Route::get('/panel/clientes/{cliente}/billetera', [ClienteBusquedaController::class, 'billetera'])->whereNumber('cliente')->can('clientes.ver')->name('panel.clientes.billetera');
Route::post('/panel/clientes/rapido', [ClienteBusquedaController::class, 'rapido'])->can('clientes.crear')->name('panel.clientes.rapido');
Route::get('/panel/buscar/productos', ProductoBusquedaController::class)->can('inventario.ver')->name('panel.buscar.productos');

// Los ids de órdenes y ventas son numéricos: "/panel/ventas/abc" da 404 en lugar de un error de PostgreSQL.
foreach (['orden', 'venta', 'cotizacion', 'repuesto', 'adjunto'] as $parametro) {
    Route::pattern($parametro, '[0-9]+');
}

// Órdenes de reparación. Lo que cuelga de una orden (cotización, repuesto, foto) se comprueba
// en el controlador contra la orden de la URL: uno de otra orden da 404.
Route::get('/panel/ordenes', [OrdenController::class, 'index'])->can('ordenes.ver')->name('panel.ordenes.index');
// O4: lista de precios estándar de reparaciones (la editan Programador y socios) y el precio sugerido en la recepción.
Route::get('/panel/precios-reparacion', [PrecioReparacionController::class, 'index'])->can('inventario.valores')->name('panel.precios_reparacion.index');
Route::post('/panel/precios-reparacion', [PrecioReparacionController::class, 'guardar'])->can('inventario.valores')->name('panel.precios_reparacion.guardar');
Route::get('/panel/precios-reparacion/sugerencia', [PrecioReparacionController::class, 'sugerencia'])->can('ordenes.crear')->name('panel.precios_reparacion.sugerencia');
Route::get('/panel/ordenes/nueva', [OrdenController::class, 'create'])->can('ordenes.crear')->name('panel.ordenes.create');
Route::post('/panel/ordenes', [OrdenController::class, 'store'])->can('ordenes.crear')->name('panel.ordenes.store');
// Etapa 15: vista previa (valida y reserva el número) y volver a corregir (lo libera).
Route::post('/panel/ordenes/vista-previa', [OrdenController::class, 'vistaPrevia'])->middleware('throttle:60,1')->can('ordenes.crear')->name('panel.ordenes.vista-previa');
Route::post('/panel/ordenes/vista-previa/liberar', [OrdenController::class, 'liberarReserva'])->middleware('throttle:60,1')->can('ordenes.crear')->name('panel.ordenes.vista-previa.liberar');
// Etapa 17B: tablero del taller, disponibles y «mis órdenes»; tomar y liberar (quién libera lo decide Tecnicos::liberar).
Route::get('/panel/tablero', [TableroController::class, 'index'])->can('ordenes.ver')->name('panel.tablero');
Route::post('/panel/ordenes/{orden}/tomar', [TableroController::class, 'tomar'])->can('ordenes.tomar')->name('panel.ordenes.tomar');
Route::post('/panel/ordenes/{orden}/estrella', [EstrellaController::class, 'store'])->can('ordenes.pactar')->name('panel.ordenes.estrella');
Route::delete('/panel/ordenes/{orden}/estrella', [EstrellaController::class, 'destroy'])->can('ordenes.pactar')->name('panel.ordenes.estrella.quitar');
Route::post('/panel/ordenes/{orden}/liberar', [TableroController::class, 'liberar'])->can('ordenes.ver')->name('panel.ordenes.liberar');
// Etapa 18: órdenes pactadas y solicitudes de cambio.
Route::get('/panel/pactadas', [PactadasController::class, 'index'])->can('ordenes.ver')->name('panel.pactadas');
Route::put('/panel/ordenes/{orden}/pacto', [PactadasController::class, 'update'])->can('ordenes.pactar')->name('panel.ordenes.pacto');
Route::post('/panel/ordenes/{orden}/solicitudes', [PactadasController::class, 'solicitar'])->can('ordenes.solicitar_cambio')->name('panel.ordenes.solicitudes.store');
// Etapa 22: bandeja única; quién resuelve cada solicitud lo decide el servidor según su ámbito y nivel.
Route::get('/panel/solicitudes', [SolicitudesController::class, 'index'])->can('ordenes.ver')->name('panel.solicitudes');
Route::post('/panel/solicitudes/{solicitud}/resolver', [PactadasController::class, 'resolver'])->can('ordenes.ver')->name('panel.solicitudes.resolver');
Route::post('/panel/solicitudes/{solicitud}/aclarar', [PactadasController::class, 'aclarar'])->can('ordenes.ver')->name('panel.solicitudes.aclarar');
// Etapa 17D: cronómetro por orden.
Route::post('/panel/ordenes/{orden}/cronometro/{accion}', CronometroController::class)->whereIn('accion', CronometroController::ACCIONES)->can('ordenes.trabajar')->name('panel.ordenes.cronometro');
Route::get('/panel/ordenes/{orden}', [OrdenController::class, 'show'])->can('ordenes.ver')->name('panel.ordenes.show');
Route::get('/panel/ordenes/{orden}/comprobante/{tipo}', [OrdenController::class, 'comprobante'])->can('ordenes.ver')->name('panel.ordenes.comprobante');
Route::post('/panel/ordenes/{orden}/estado', [OrdenAccionController::class, 'estado'])->can('ordenes.trabajar')->name('panel.ordenes.estado');
// Correcciones funcionales: verificación del equipo, checklist de calidad, orden lista y sin reparación.
Route::post('/panel/ordenes/{orden}/equipo/confirmar', [OrdenControlController::class, 'confirmarEquipo'])->can('ordenes.trabajar')->name('panel.ordenes.equipo.confirmar');
Route::put('/panel/ordenes/{orden}/equipo', [OrdenControlController::class, 'modificarEquipo'])->can('ordenes.trabajar')->name('panel.ordenes.equipo.modificar');
Route::post('/panel/ordenes/{orden}/control-calidad', [OrdenControlController::class, 'controlCalidad'])->can('ordenes.control_calidad')->name('panel.ordenes.control-calidad');
Route::post('/panel/ordenes/{orden}/lista', [OrdenControlController::class, 'lista'])->can('ordenes.trabajar')->name('panel.ordenes.lista');
Route::post('/panel/ordenes/{orden}/sin-reparacion', [OrdenControlController::class, 'sinReparacion'])->can('ordenes.trabajar')->name('panel.ordenes.sin-reparacion');
Route::patch('/panel/ordenes/{orden}/datos', [OrdenAccionController::class, 'datos'])->can('ordenes.editar')->name('panel.ordenes.datos');
Route::put('/panel/ordenes/{orden}/tipos-trabajo', [OrdenAccionController::class, 'tiposTrabajo'])->can('ordenes.editar')->name('panel.ordenes.tipos');
Route::patch('/panel/ordenes/{orden}/dispositivo', [OrdenAccionController::class, 'dispositivo'])->can('ordenes.ver')->name('panel.ordenes.dispositivo');
// Etapa 22: datos protegidos (se aplican o se piden según la autoría) y observaciones internas.
Route::patch('/panel/ordenes/{orden}/dato-protegido', [OrdenAccionController::class, 'datoProtegido'])->can('ordenes.ver')->name('panel.ordenes.dato-protegido');
Route::put('/panel/ordenes/{orden}/fallas', [OrdenAccionController::class, 'fallas'])->whereNumber('orden')->can('ordenes.ver')->name('panel.ordenes.fallas');
Route::post('/panel/ordenes/{orden}/notas', [OrdenAccionController::class, 'nota'])->can('ordenes.ver')->name('panel.ordenes.notas');
// P01 v2: chat interno (global y por orden). El de la orden usa sus observaciones internas.
Route::get('/panel/chat', [ChatController::class, 'index'])->can('ordenes.ver')->name('panel.chat');
Route::get('/panel/chat/mensajes', [ChatController::class, 'mensajes'])->can('ordenes.ver')->name('panel.chat.mensajes');
Route::post('/panel/chat/mensajes', [ChatController::class, 'enviar'])->can('ordenes.ver')->middleware('throttle:60,1')->name('panel.chat.enviar');
Route::get('/panel/ordenes/{orden}/chat', [ChatController::class, 'orden'])->can('ordenes.ver')->name('panel.ordenes.chat');
Route::post('/panel/ordenes/{orden}/chat', [ChatController::class, 'enviarEnOrden'])->can('ordenes.ver')->middleware('throttle:60,1')->name('panel.ordenes.chat.enviar');
Route::post('/panel/ordenes/{orden}/diagnostico', [OrdenAccionController::class, 'diagnostico'])->can('ordenes.trabajar')->name('panel.ordenes.diagnostico');
Route::put('/panel/ordenes/{orden}/reparacion', [OrdenAccionController::class, 'reparacion'])->can('ordenes.trabajar')->name('panel.ordenes.reparacion');
Route::post('/panel/ordenes/{orden}/cotizaciones', [OrdenAccionController::class, 'cotizacion'])->can('cotizaciones.crear')->name('panel.ordenes.cotizaciones.store');
Route::put('/panel/ordenes/{orden}/cotizaciones/{cotizacion}', [OrdenAccionController::class, 'cotizacion'])->can('cotizaciones.crear')->name('panel.ordenes.cotizaciones.update');
Route::patch('/panel/ordenes/{orden}/cotizaciones/{cotizacion}/marcar', [OrdenAccionController::class, 'marcarCotizacion'])->can('cotizaciones.crear')->name('panel.ordenes.cotizaciones.marcar');
Route::post('/panel/ordenes/{orden}/cotizaciones/{cotizacion}/decision', [OrdenAccionController::class, 'decidirCotizacion'])->can('cotizaciones.aprobar')->name('panel.ordenes.cotizaciones.decidir');
Route::post('/panel/ordenes/{orden}/cotizaciones/{cotizacion}/version', [OrdenAccionController::class, 'nuevaVersion'])->can('cotizaciones.crear')->name('panel.ordenes.cotizaciones.version');
// O3: equipo de «Equipos en venta» prestado al cliente mientras se repara el suyo (quien entrega equipos).
Route::post('/panel/ordenes/{orden}/prestamos', [PrestamoEquipoController::class, 'store'])->can('ordenes.entregar')->name('panel.ordenes.prestamos.store');
Route::post('/panel/ordenes/{orden}/prestamos/{prestamo}/devolver', [PrestamoEquipoController::class, 'devolver'])->whereNumber('prestamo')->can('ordenes.entregar')->name('panel.ordenes.prestamos.devolver');
Route::post('/panel/ordenes/{orden}/repuestos', [OrdenAccionController::class, 'repuesto'])->can('ordenes.trabajar')->name('panel.ordenes.repuestos.store');
Route::post('/panel/ordenes/{orden}/repuestos/guardar', [TrabajoTecnicoController::class, 'guardarRepuestos'])->can('ordenes.trabajar')->name('panel.ordenes.repuestos.guardar');
Route::post('/panel/ordenes/{orden}/repuestos/{repuesto}/confirmar', [OrdenAccionController::class, 'confirmarRepuesto'])->can('ordenes.trabajar')->name('panel.ordenes.repuestos.confirmar');
Route::post('/panel/ordenes/{orden}/repuestos/{repuesto}/baja', [OrdenAccionController::class, 'bajaRepuesto'])->can('ordenes.trabajar')->name('panel.ordenes.repuestos.baja');
Route::post('/panel/ordenes/{orden}/repuestos/{repuesto}/devolver', [OrdenAccionController::class, 'devolverRepuesto'])->can('ordenes.trabajar')->name('panel.ordenes.repuestos.devolver');
Route::post('/panel/ordenes/{orden}/pruebas', [OrdenAccionController::class, 'pruebas'])->can('ordenes.trabajar')->name('panel.ordenes.pruebas');
Route::post('/panel/ordenes/{orden}/adjuntos', [OrdenAccionController::class, 'adjuntos'])->can('ordenes.editar')->name('panel.ordenes.adjuntos.store');
Route::get('/panel/ordenes/{orden}/adjuntos/{adjunto}', [OrdenAccionController::class, 'verAdjunto'])->can('ordenes.ver')->name('panel.ordenes.adjuntos.show');
Route::post('/panel/ordenes/{orden}/pagos', [OrdenAccionController::class, 'pago'])->can('ordenes.cobrar')->name('panel.ordenes.pagos');
Route::post('/panel/ordenes/{orden}/devolucion-dinero', [OrdenAccionController::class, 'devolucionDinero'])->can('ordenes.devolver_dinero')->name('panel.ordenes.devolucion');
Route::post('/panel/ordenes/{orden}/entrega', [OrdenAccionController::class, 'entrega'])->can('ordenes.entregar')->name('panel.ordenes.entrega');
// Reingreso por garantía: reabre la misma orden entregada (lo hace quien recibe equipos).
Route::post('/panel/ordenes/{orden}/reingreso', [OrdenAccionController::class, 'reingreso'])->can('ordenes.crear')->name('panel.ordenes.reingreso');
// El permiso se controla en el controlador: cada intento rechazado también queda registrado.
Route::post('/panel/ordenes/{orden}/credencial', [OrdenCredencialController::class, 'registrar'])->can('ordenes.ver')->name('panel.ordenes.credencial.store');
Route::post('/panel/ordenes/{orden}/credencial/ver', [OrdenCredencialController::class, 'ver'])->middleware('throttle:60,1')->name('panel.ordenes.credencial.ver');
Route::delete('/panel/ordenes/{orden}/credencial', [OrdenCredencialController::class, 'eliminar'])->can('credenciales.registrar')->name('panel.ordenes.credencial.destroy');
// P01: trabajo del técnico (cerrar, falta repuesto, retomar, checklist opcional) y estadísticas del taller.
Route::post('/panel/ordenes/{orden}/cerrar', [TrabajoTecnicoController::class, 'cerrar'])->can('ordenes.trabajar')->name('panel.ordenes.cerrar');
// Cerrar como lista la orden que tomó otro técnico: firma el control de calidad y la reparación queda de ese técnico.
Route::post('/panel/ordenes/{orden}/cerrar-con-control', [TrabajoTecnicoController::class, 'cerrarConControl'])->can('ordenes.control_calidad')->name('panel.ordenes.cerrar_con_control');
// P01c: diagnóstico y precio en un paso (el permiso de cada parte lo controla el servicio) y aprobación del cliente.
Route::post('/panel/ordenes/{orden}/diagnostico-precio', [TrabajoTecnicoController::class, 'diagnosticoPrecio'])->can('ordenes.ver')->name('panel.ordenes.diagnostico-precio');
// P01 v3: mensaje al cliente (preparado → enviado). Mismo permiso de ruta que diagnóstico y precio; el resto lo controla el servicio.
Route::post('/panel/ordenes/{orden}/mensajes-cliente', [MensajeClienteController::class, 'guardar'])->can('ordenes.ver')->name('panel.ordenes.mensajes-cliente.guardar');
Route::post('/panel/ordenes/{orden}/mensajes-cliente/{mensaje}/enviado', [MensajeClienteController::class, 'enviado'])->whereNumber('mensaje')->can('ordenes.ver')->name('panel.ordenes.mensajes-cliente.enviado');
Route::post('/panel/ordenes/{orden}/aprobar', [TrabajoTecnicoController::class, 'aprobar'])->can('cotizaciones.aprobar')->name('panel.ordenes.aprobar');
Route::post('/panel/ordenes/{orden}/falta-repuesto', [TrabajoTecnicoController::class, 'faltaRepuesto'])->can('ordenes.trabajar')->name('panel.ordenes.falta-repuesto');
Route::post('/panel/ordenes/{orden}/retomar', [OrdenSeguimientoController::class, 'retomar'])->can('ordenes.ver')->name('panel.ordenes.retomar');
// Pausa, pase a otro técnico, riesgo de apagado y aviso al cliente: quién puede en cada orden lo controla el servicio.
Route::post('/panel/ordenes/{orden}/pausar', [OrdenSeguimientoController::class, 'pausar'])->can('ordenes.ver')->name('panel.ordenes.pausar');
Route::post('/panel/ordenes/{orden}/traspasar', [OrdenSeguimientoController::class, 'traspasar'])->can('ordenes.ver')->name('panel.ordenes.traspasar');
Route::patch('/panel/ordenes/{orden}/riesgo-apagado', [OrdenSeguimientoController::class, 'riesgoApagado'])->can('ordenes.ver')->name('panel.ordenes.riesgo-apagado');
Route::patch('/panel/ordenes/{orden}/cliente-informado', [OrdenSeguimientoController::class, 'clienteInformado'])->can('ordenes.ver')->name('panel.ordenes.cliente-informado');
Route::post('/panel/ordenes/{orden}/checklist-tecnico', [TrabajoTecnicoController::class, 'comprobacion'])->can('ordenes.trabajar')->name('panel.ordenes.checklist-tecnico.store');
Route::patch('/panel/ordenes/{orden}/checklist-tecnico/{item}', [TrabajoTecnicoController::class, 'marcar'])->whereNumber('item')->can('ordenes.trabajar')->name('panel.ordenes.checklist-tecnico.marcar');
Route::get('/panel/taller/estadisticas', [TrabajoTecnicoController::class, 'estadisticas'])->can('ordenes.ver')->name('panel.taller.estadisticas');

// Módulos usados en órdenes: plata por apartar (mueve dinero entre cuentas) y reposición (solo una marca).
Route::get('/panel/modulos', [ModulosController::class, 'index'])->can('modulos.apartar')->name('panel.modulos');
Route::post('/panel/modulos/apartar', [ModulosController::class, 'apartar'])->can('modulos.apartar')->name('panel.modulos.apartar');
Route::post('/panel/modulos/reponer', [ModulosController::class, 'reponer'])->can('modulos.apartar')->name('panel.modulos.reponer');
Route::post('/panel/modulos/deshacer', [ModulosController::class, 'deshacer'])->can('modulos.apartar')->name('panel.modulos.deshacer');

// Ventas: no se borran; se anulan (con motivo) o se devuelven en parte.
// Pedidos: el cliente encarga algo que no hay y deja una seña; la venta se crea al entregar (Support\Ventas\Pedidos).
Route::get('/panel/pedidos', [PedidoController::class, 'index'])->can('ventas.ver')->name('panel.pedidos.index');
Route::post('/panel/pedidos', [PedidoController::class, 'store'])->can('ventas.crear')->name('panel.pedidos.store');
// Proveedor de una línea de venta o de pedido: buscar cualquiera o darlo de alta ahí mismo.
Route::get('/panel/pedidos/proveedores', [ProveedorRapidoController::class, 'buscar'])->can('ventas.crear')->name('panel.pedidos.proveedores');
Route::post('/panel/pedidos/proveedores', [ProveedorRapidoController::class, 'crear'])->can('ventas.crear')->name('panel.pedidos.proveedor_nuevo');
Route::post('/panel/pedidos/articulos', [PedidoController::class, 'articuloNuevo'])->can('ventas.crear')->name('panel.pedidos.articulo_nuevo');
Route::get('/panel/pedidos/{pedido}', [PedidoController::class, 'show'])->whereNumber('pedido')->can('ventas.ver')->name('panel.pedidos.show');
Route::post('/panel/pedidos/{pedido}/senia', [PedidoController::class, 'senia'])->whereNumber('pedido')->can('ventas.cobrar')->name('panel.pedidos.senia');
Route::put('/panel/pedidos/{pedido}/precios', [PedidoController::class, 'precios'])->whereNumber('pedido')->can('ventas.crear')->name('panel.pedidos.precios');
Route::post('/panel/pedidos/{pedido}/reservar', [PedidoController::class, 'reservar'])->whereNumber('pedido')->can('ventas.crear')->name('panel.pedidos.reservar');
Route::post('/panel/pedidos/{pedido}/entregar', [PedidoController::class, 'entregar'])->whereNumber('pedido')->can('ventas.crear')->name('panel.pedidos.entregar');
Route::post('/panel/pedidos/{pedido}/cancelar', [PedidoController::class, 'cancelar'])->whereNumber('pedido')->can('ventas.anular')->name('panel.pedidos.cancelar');
// Compras de mercadería (menú: «Nueva compra» en Acciones y «Compras» en Finanzas).
// Precios de la competencia: los ve quien ve precios de venta; las listas las carga quien usa Clini (las lee con IA).
Route::get('/panel/competencia', [CompetenciaController::class, 'index'])->can('inventario.precios')->name('panel.competencia.index');
Route::post('/panel/competencia', [CompetenciaController::class, 'store'])->middleware(['can:clini.usar', 'throttle:10,1'])->name('panel.competencia.store');
Route::get('/panel/competencia/listas/{lista}', [CompetenciaController::class, 'show'])->whereNumber('lista')->can('inventario.precios')->name('panel.competencia.show');
Route::delete('/panel/competencia/listas/{lista}', [CompetenciaController::class, 'destroy'])->whereNumber('lista')->can('clini.usar')->name('panel.competencia.destroy');
Route::put('/panel/competencia/precios/{precio}', [CompetenciaController::class, 'elegir'])->whereNumber('precio')->can('clini.usar')->name('panel.competencia.elegir');
// Pedidos a importadores (no tocan la deuda: controlan lo que llega y «En camino»).
Route::get('/panel/compras/importadores', [PedidoImportadorController::class, 'index'])->can('compras.registrar')->name('panel.compras.importadores.index');
Route::post('/panel/compras/importadores', [PedidoImportadorController::class, 'store'])->can('compras.registrar')->name('panel.compras.importadores.store');
Route::get('/panel/compras/importadores/{pedido}', [PedidoImportadorController::class, 'show'])->whereNumber('pedido')->can('compras.registrar')->name('panel.compras.importadores.show');
Route::post('/panel/compras/importadores/{pedido}/recibir', [PedidoImportadorController::class, 'recibir'])->whereNumber('pedido')->can('compras.registrar')->name('panel.compras.importadores.recibir');
Route::post('/panel/compras/importadores/{pedido}/cancelar', [PedidoImportadorController::class, 'cancelar'])->whereNumber('pedido')->can('compras.registrar')->name('panel.compras.importadores.cancelar');
Route::get('/panel/compras', [CompraController::class, 'index'])->can('compras.registrar')->name('panel.compras.index');
Route::get('/panel/compras/nueva', [CompraController::class, 'create'])->can('compras.registrar')->name('panel.compras.create');
Route::post('/panel/compras', [CompraController::class, 'store'])->can('compras.registrar')->name('panel.compras.store');
Route::post('/panel/compras/articulos', [CompraController::class, 'articuloNuevo'])->can('compras.registrar')->name('panel.compras.articulo_nuevo');
Route::get('/panel/compras/precios-proveedor', [CompraController::class, 'preciosProveedor'])->can('compras.registrar')->name('panel.compras.precios_proveedor');
Route::get('/panel/compras/proveedores', [ProveedorRapidoController::class, 'buscar'])->can('compras.registrar')->name('panel.compras.proveedores');
Route::post('/panel/compras/proveedores', [ProveedorRapidoController::class, 'crear'])->can('compras.registrar')->name('panel.compras.proveedor_nuevo');
// Órdenes de compra (la listita): ponerla en curso, verla, cerrarla al volver y anularla.
Route::get('/panel/compras/anotar', [CompraController::class, 'anotar'])->can('compras.registrar')->name('panel.compras.anotar');
Route::post('/panel/compras/lista', [OrdenCompraController::class, 'agregar'])->can('compras.registrar')->name('panel.compras.lista.agregar');
Route::put('/panel/compras/lista/{faltante}', [OrdenCompraController::class, 'editar'])->whereNumber('faltante')->can('compras.registrar')->name('panel.compras.lista.editar');
Route::delete('/panel/compras/lista/{faltante}', [OrdenCompraController::class, 'quitar'])->whereNumber('faltante')->can('compras.registrar')->name('panel.compras.lista.quitar');
// Quien ve el pedido; además, en el controlador: quien registra compras o quien crea pedidos.
Route::post('/panel/pedidos/{pedido}/a-la-lista', [OrdenCompraController::class, 'desdePedido'])->whereNumber('pedido')->can('ventas.ver')->name('panel.pedidos.a_la_lista');
Route::get('/panel/compras/ordenes', [OrdenCompraController::class, 'index'])->can('compras.registrar')->name('panel.compras.ordenes.index');
// Repuesto comprado para una orden que quedó en el inventario: lo carga quien hace de cajero (por ahora, los socios).
Route::post('/panel/compras/ordenes/items/{item}/a-la-orden', [OrdenCompraController::class, 'aLaOrden'])->whereNumber('item')->can('compras.registrar')->name('panel.compras.ordenes.a_la_orden');
// Orden de compra cerrada: el proveedor de un artículo comprado pasa a ser su favorito (además, «inventario.editar» en el controlador).
Route::post('/panel/compras/ordenes/items/{item}/favorito', [OrdenCompraController::class, 'favorito'])->whereNumber('item')->can('compras.registrar')->name('panel.compras.ordenes.favorito');
Route::post('/panel/compras/ordenes', [OrdenCompraController::class, 'store'])->can('compras.registrar')->name('panel.compras.ordenes.store');
Route::get('/panel/compras/ordenes/{ordenCompra}', [OrdenCompraController::class, 'show'])->whereNumber('ordenCompra')->can('compras.registrar')->name('panel.compras.ordenes.show');
Route::post('/panel/compras/ordenes/{ordenCompra}/cerrar', [OrdenCompraController::class, 'cerrar'])->whereNumber('ordenCompra')->can('compras.registrar')->name('panel.compras.ordenes.cerrar');
Route::post('/panel/compras/ordenes/{ordenCompra}/anular', [OrdenCompraController::class, 'anular'])->whereNumber('ordenCompra')->can('compras.registrar')->name('panel.compras.ordenes.anular');
Route::post('/panel/compras/ordenes/{ordenCompra}/items', [OrdenCompraController::class, 'agregarItem'])->whereNumber('ordenCompra')->can('compras.registrar')->name('panel.compras.ordenes.items.store');
Route::post('/panel/ordenes/{orden}/pedir-repuesto', [OrdenCompraController::class, 'pedirDesdeOrden'])->whereNumber('orden')->can('ordenes.trabajar')->name('panel.ordenes.pedir_repuesto');
Route::get('/panel/ventas', [VentaController::class, 'index'])->can('ventas.ver')->name('panel.ventas.index');
Route::get('/panel/ventas/historial', [VentaController::class, 'historial'])->can('ventas.ver')->name('panel.ventas.historial');
Route::get('/panel/ventas/nueva', [VentaController::class, 'create'])->can('ventas.crear')->name('panel.ventas.create');
Route::post('/panel/ventas/articulos', [VentaController::class, 'articuloNuevo'])->can('ventas.crear')->name('panel.ventas.articulo_nuevo');
Route::post('/panel/ventas', [VentaController::class, 'store'])->can('ventas.crear')->name('panel.ventas.store');
// Aviso de costo mientras se arma la venta (JSON, solo lee).
Route::post('/panel/ventas/margen', [VentaController::class, 'margen'])->can('ventas.crear')->name('panel.ventas.margen');
Route::get('/panel/ventas/{venta}', [VentaController::class, 'show'])->can('ventas.ver')->name('panel.ventas.show');
// Buscar ventas (JSON) desde otras pantallas, p. ej. la Caja.
Route::get('/panel/buscar/ventas', [VentaController::class, 'buscar'])->can('ventas.ver')->name('panel.buscar.ventas');
Route::get('/panel/ventas/{venta}/comprobante', [VentaController::class, 'comprobante'])->can('ventas.ver')->name('panel.ventas.comprobante');
Route::post('/panel/ventas/{venta}/pagos', [VentaController::class, 'pago'])->can('ventas.cobrar')->name('panel.ventas.pagos');
Route::post('/panel/ventas/{venta}/anular', [VentaController::class, 'anular'])->can('ventas.anular')->name('panel.ventas.anular');
Route::post('/panel/ventas/{venta}/devoluciones', [VentaController::class, 'devolucion'])->can('ventas.devolver')->name('panel.ventas.devoluciones');
Route::put('/panel/ventas/{venta}/devoluciones/items/{item}', [VentaController::class, 'resolverItem'])->whereNumber(['venta', 'item'])->can('ventas.devolver')->name('panel.ventas.devoluciones.resolver');

// Etapa 13: Ajustes (siempre sobre la base real), preferencias, logos y simulador.
Route::get('/panel/ajustes', [AjustesController::class, 'index'])->name('panel.ajustes');
// Novedades del sistema: modal con capturas (ver App\Support\Novedades). Se activan en Ajustes.
Route::get('/panel/novedades', [NovedadesController::class, 'index'])->name('panel.novedades');
Route::post('/panel/novedades/vistas', [NovedadesController::class, 'vistas'])->middleware('throttle:60,1')->name('panel.novedades.vistas');
Route::put('/panel/ajustes/novedades/{clave}', [NovedadesController::class, 'cambiar'])->where('clave', '[a-z0-9-]+')->can('ajustes.sistema')->name('panel.ajustes.novedades');
Route::put('/panel/ajustes/colores', [AjustesController::class, 'colores'])->can('ajustes.sistema')->name('panel.ajustes.colores');
Route::put('/panel/ajustes/negocio', [AjustesController::class, 'negocio'])->can('ajustes.negocio')->name('panel.ajustes.negocio');
Route::put('/panel/ajustes/telefonos', [AjustesController::class, 'telefonos'])->can('ajustes.negocio')->name('panel.ajustes.telefonos');
Route::delete('/panel/ajustes/colores', [AjustesController::class, 'restaurarColores'])->can('ajustes.sistema')->name('panel.ajustes.colores.restaurar');
Route::post('/panel/ajustes/logos/{tipo}', [AjustesController::class, 'logo'])->can('ajustes.sistema')->name('panel.ajustes.logo');
Route::delete('/panel/ajustes/logos/{tipo}', [AjustesController::class, 'quitarLogo'])->can('ajustes.sistema')->name('panel.ajustes.logo.quitar');
// P02: logos oficiales, tamaño de los logos y configuraciones de marca guardadas.
Route::put('/panel/ajustes/logos/{tipo}/oficial', [IdentidadController::class, 'logoOficial'])->can('ajustes.sistema')->name('panel.ajustes.logo.oficial');
Route::put('/panel/ajustes/logos/{tipo}/tamano', [IdentidadController::class, 'tamano'])->can('ajustes.sistema')->name('panel.ajustes.logo.tamano');
Route::post('/panel/ajustes/marcas', [IdentidadController::class, 'store'])->can('ajustes.sistema')->name('panel.ajustes.marcas.store');
Route::put('/panel/ajustes/marcas/{perfil}', [IdentidadController::class, 'renombrar'])->can('ajustes.sistema')->name('panel.ajustes.marcas.renombrar');
Route::put('/panel/ajustes/marcas/{perfil}/nombre-comercial', [IdentidadController::class, 'nombreComercial'])->can('ajustes.sistema')->name('panel.ajustes.marcas.nombre-comercial');
Route::put('/panel/ajustes/marcas/{perfil}/activar', [IdentidadController::class, 'activar'])->can('ajustes.sistema')->name('panel.ajustes.marcas.activar');
Route::delete('/panel/ajustes/marcas/{perfil}', [IdentidadController::class, 'destroy'])->can('ajustes.sistema')->name('panel.ajustes.marcas.destroy');
Route::put('/panel/ajustes/marcas/versiones/{version}', [IdentidadController::class, 'restaurarVersion'])->can('ajustes.sistema')->name('panel.ajustes.marcas.version');
Route::post('/panel/ajustes/tipos-trabajo', [AjustesController::class, 'tipoStore'])->can('ajustes.negocio')->name('panel.ajustes.tipos.store');
Route::put('/panel/ajustes/tipos-trabajo/{tipo}', [AjustesController::class, 'tipoUpdate'])->whereNumber('tipo')->can('ajustes.negocio')->name('panel.ajustes.tipos.update');
// Etapa 22: tipos de equipo y catálogo de fallas.
Route::post('/panel/ajustes/tipos-equipo', [AjustesController::class, 'equipoStore'])->can('ajustes.negocio')->name('panel.ajustes.equipos.store');
Route::put('/panel/ajustes/tipos-equipo/{tipo}', [AjustesController::class, 'equipoUpdate'])->whereNumber('tipo')->can('ajustes.negocio')->name('panel.ajustes.equipos.update');
Route::post('/panel/ajustes/tipos-equipo/{tipo}/fallas', [AjustesController::class, 'fallaStore'])->whereNumber('tipo')->can('ajustes.negocio')->name('panel.ajustes.fallas.store');
Route::put('/panel/ajustes/fallas/{falla}', [AjustesController::class, 'fallaUpdate'])->whereNumber('falla')->can('ajustes.negocio')->name('panel.ajustes.fallas.update');
Route::post('/panel/ajustes/alicuotas', [AlicuotaController::class, 'store'])->can('ajustes.impuestos')->name('panel.ajustes.alicuotas.store');
Route::put('/panel/ajustes/alicuotas/{alicuota}', [AlicuotaController::class, 'update'])->whereNumber('alicuota')->can('ajustes.impuestos')->name('panel.ajustes.alicuotas.update');
Route::post('/panel/ajustes/medios-pago', [AjustesController::class, 'medioStore'])->can('ajustes.negocio')->name('panel.ajustes.medios.store');
Route::put('/panel/ajustes/medios-pago/{medio}', [AjustesController::class, 'medioUpdate'])->whereNumber('medio')->can('ajustes.negocio')->name('panel.ajustes.medios.update');
Route::get('/panel/ajustes/preferencias', [PreferenciasController::class, 'index'])->name('panel.ajustes.preferencias');
// Local cerrado: solo socios y programadores (lo controla el controlador).
Route::put('/panel/ajustes/local', [PreferenciasController::class, 'local'])->name('panel.ajustes.local');
Route::put('/panel/ajustes/estrellas', [PreferenciasController::class, 'estrellas'])->name('panel.ajustes.estrellas');
// Etapa 20: modo simple / avanzado (preferencia de presentación de cada usuario; no da permisos).
Route::put('/panel/preferencias/modo', ModoVistaController::class)->name('panel.preferencias.modo');
Route::put('/panel/preferencias/sonido', SonidoController::class)->name('panel.preferencias.sonido');
// MODO AVATAR: exclusivo del Programador con el interruptor encendido (lo controla AvatarController en cada acción).
Route::put('/panel/preferencias/avatar', [AvatarController::class, 'preferencia'])->name('panel.preferencias.avatar');
Route::prefix('/panel/avatar')->name('panel.avatar.')->whereIn('modulo', ['orden', 'venta'])->whereNumber('id')->group(function () {
    Route::get('/', [AvatarController::class, 'index'])->name('index');
    Route::post('/huerfanos/{caja}/revertir', [AvatarController::class, 'revertirHuerfano'])->whereNumber('caja')->name('huerfanos.revertir');
    Route::post('/caja/{movimiento}/eliminar', [AvatarController::class, 'cajaEliminar'])->whereNumber('movimiento')->name('caja.eliminar');
    Route::post('/caja/{movimiento}/recuperar', [AvatarController::class, 'cajaRecuperar'])->whereNumber('movimiento')->name('caja.recuperar');
    Route::post('/caja/{movimiento}/mover', [AvatarController::class, 'cajaMover'])->whereNumber('movimiento')->name('caja.mover');
    // Cuentas financieras: eliminar (sin uso), cambiar tipo y medio (sin uso) y desactivar con saldo.
    Route::delete('/cuentas/{cuenta}', [AvatarController::class, 'cuentaEliminar'])->whereNumber('cuenta')->name('cuentas.eliminar');
    Route::delete('/socios/{socio}', [AvatarController::class, 'socioEliminar'])->whereNumber('socio')->name('socios.eliminar');
    Route::delete('/personal/{persona}', [AvatarController::class, 'personaEliminar'])->whereNumber('persona')->name('personal.eliminar');
    Route::put('/personal/horas/{hora}', [AvatarController::class, 'horasEditar'])->whereNumber('hora')->name('personal.horas.editar');
    Route::delete('/personal/horas/{hora}', [AvatarController::class, 'horasEliminar'])->whereNumber('hora')->name('personal.horas.eliminar');
    Route::put('/personal/costos/{costo}', [AvatarController::class, 'costoEditar'])->whereNumber('costo')->name('personal.costos.editar');
    Route::put('/modulos/{repuesto}', [AvatarController::class, 'moduloImporte'])->whereNumber('repuesto')->name('modulos.importe');
    Route::post('/clini/{carga}/reabrir', [AvatarController::class, 'cliniReabrir'])->whereNumber('carga')->name('clini.reabrir');
    Route::post('/clini/{carga}/eliminar', [AvatarController::class, 'cliniEliminar'])->whereNumber('carga')->name('clini.eliminar');
    Route::post('/importadores/{pedido}/reabrir', [AvatarController::class, 'importadorReabrir'])->whereNumber('pedido')->name('importadores.reabrir');
    Route::post('/importadores/{pedido}/eliminar', [AvatarController::class, 'importadorEliminar'])->whereNumber('pedido')->name('importadores.eliminar');
    Route::delete('/entidades/{entidad}', [AvatarController::class, 'entidadEliminar'])->whereNumber('entidad')->name('entidades.eliminar');
    Route::delete('/recuentos/conteos/{conteo}', [AvatarController::class, 'conteoDeshacer'])->whereNumber('conteo')->name('recuentos.conteos.deshacer');
    Route::delete('/recuentos/{recuento}', [AvatarController::class, 'recuentoEliminar'])->whereNumber('recuento')->name('recuentos.eliminar');
    Route::delete('/proveedores/{proveedor}', [AvatarController::class, 'proveedorEliminar'])->whereNumber('proveedor')->name('proveedores.eliminar');
    // Cuentas de usuario (por ejemplo, las de pruebas viejas): sus registros pasan a otra cuenta.
    Route::get('/usuarios/{usuario}/usos', [AvatarController::class, 'usuarioUsos'])->whereNumber('usuario')->name('usuarios.usos');
    Route::delete('/usuarios/{usuario}', [AvatarController::class, 'usuarioEliminar'])->whereNumber('usuario')->name('usuarios.eliminar');
    Route::delete('/divisas/{divisa}', [AvatarController::class, 'divisaEliminar'])->whereNumber('divisa')->name('divisas.eliminar');
    Route::delete('/divisas/valores/{cotizacion}', [AvatarController::class, 'cotizacionEliminar'])->whereNumber('cotizacion')->name('divisas.valores.eliminar');
    Route::put('/cuentas/{cuenta}/tipo', [AvatarController::class, 'cuentaTipo'])->whereNumber('cuenta')->name('cuentas.tipo');
    Route::post('/cuentas/{cuenta}/desactivar', [AvatarController::class, 'cuentaDesactivar'])->whereNumber('cuenta')->name('cuentas.desactivar');
    Route::post('/deshacer/{intervencion}', [AvatarController::class, 'deshacer'])->whereNumber('intervencion')->name('deshacer');
    Route::post('/orden/{id}/estado', [AvatarController::class, 'estado'])->name('estado');
    Route::get('/{modulo}/{id}', [AvatarController::class, 'show'])->name('show');
    Route::put('/{modulo}/{id}', [AvatarController::class, 'editar'])->name('editar');
    Route::put('/{modulo}/{id}/importe', [AvatarController::class, 'importe'])->name('importe');
    Route::put('/{modulo}/{id}/cobro', [AvatarController::class, 'cobro'])->name('cobro');
    Route::post('/{modulo}/{id}/revertir', [AvatarController::class, 'revertir'])->name('revertir');
    Route::post('/{modulo}/{id}/restaurar', [AvatarController::class, 'restaurar'])->name('restaurar');
    Route::delete('/{modulo}/{id}', [AvatarController::class, 'eliminar'])->name('eliminar');
    Route::get('/gastos/{gasto}/historial', [AvatarController::class, 'gastoHistorial'])->whereNumber('gasto')->name('gasto.historial');
    Route::put('/gastos/{gasto}/editar', [AvatarController::class, 'gastoEditar'])->whereNumber('gasto')->name('gasto.editar');
    Route::post('/gastos/{gasto}/anular', [AvatarController::class, 'gastoAnular'])->whereNumber('gasto')->name('gasto.anular');
    Route::post('/gastos/{gasto}/recuperar', [AvatarController::class, 'gastoRecuperar'])->whereNumber('gasto')->name('gasto.recuperar');
});
Route::put('/panel/ajustes/simulacion', [PreferenciasController::class, 'simulacion'])->can('simulacion.usar')->name('panel.ajustes.simulacion');
Route::post('/panel/ajustes/simulacion/copia', [PreferenciasController::class, 'copiar'])->can('simulacion.usar')->middleware('throttle:5,1')->name('panel.ajustes.simulacion.copia');
Route::get('/panel/marca/logo/{tipo}', [MarcaController::class, 'logo'])->name('panel.marca.logo');
Route::get('/panel/simulacion', [SimulacionController::class, 'estado'])->can('simulacion.usar')->name('panel.simulacion.estado');
Route::post('/panel/simulacion/control', [SimulacionController::class, 'control'])->can('simulacion.usar')->name('panel.simulacion.control');
Route::get('/panel/simulacion/reinicio', [SimulacionController::class, 'reinicio'])->can('simulacion.usar')->name('panel.simulacion.reinicio'); // etapa 21
// Etapa R0: el navegador ya no ejecuta pasos (el motor corre en el servidor); solo consulta el historial.
Route::get('/panel/simulacion/eventos', [SimulacionController::class, 'eventos'])->can('simulacion.usar')->name('panel.simulacion.eventos');
// Bloque 1 (R1–R2): reloj virtual, corridas, historial y puntos de control.
Route::post('/panel/simulacion/reloj', [SimulacionController::class, 'reloj'])->can('simulacion.usar')->name('panel.simulacion.reloj');
Route::get('/panel/simulacion/centro', [CorridasController::class, 'centro'])->can('simulacion.usar')->name('panel.simulacion.centro');
Route::get('/panel/simulacion/corridas', [CorridasController::class, 'index'])->can('simulacion.usar')->name('panel.simulacion.corridas');
Route::get('/panel/simulacion/corridas/formulario', [CorridasController::class, 'formulario'])->can('simulacion.usar')->name('panel.simulacion.corridas.formulario');
Route::get('/panel/simulacion/corridas/comparar', [CorridasController::class, 'comparar'])->can('simulacion.usar')->name('panel.simulacion.corridas.comparar');
Route::post('/panel/simulacion/corridas', [CorridasController::class, 'store'])->can('simulacion.usar')->name('panel.simulacion.corridas.store');
Route::get('/panel/simulacion/corridas/{corrida}', [CorridasController::class, 'show'])->whereNumber('corrida')->can('simulacion.usar')->name('panel.simulacion.corridas.show');
Route::post('/panel/simulacion/corridas/{corrida}/accion', [CorridasController::class, 'accion'])->whereNumber('corrida')->can('simulacion.usar')->name('panel.simulacion.corridas.accion');
Route::post('/panel/simulacion/puntos', [CorridasController::class, 'crearPunto'])->can('simulacion.usar')->name('panel.simulacion.puntos.store');
Route::get('/panel/simulacion/puntos/comparar', [CorridasController::class, 'compararPuntos'])->can('simulacion.usar')->name('panel.simulacion.puntos.comparar');
Route::get('/panel/simulacion/puntos/{punto}/verificar', [CorridasController::class, 'verificarPunto'])->whereNumber('punto')->can('simulacion.usar')->name('panel.simulacion.puntos.verificar');
Route::post('/panel/simulacion/puntos/{punto}/recuperar', [CorridasController::class, 'recuperarPunto'])->whereNumber('punto')->can('simulacion.usar')->name('panel.simulacion.puntos.recuperar');
// Bloque 2 (R3–R5): empleados virtuales, comportamiento y nómina de la simulación.
Route::get('/panel/simulacion/personal', [PersonalController::class, 'estado'])->can('simulacion.usar')->name('panel.simulacion.personal');
Route::put('/panel/simulacion/personal', [PersonalController::class, 'configurar'])->can('simulacion.usar')->name('panel.simulacion.personal.configurar');
Route::post('/panel/simulacion/personal/accion', [PersonalController::class, 'accion'])->can('simulacion.usar')->name('panel.simulacion.personal.accion');
Route::get('/panel/simulacion/nomina', [PersonalController::class, 'nomina'])->can('simulacion.usar')->name('panel.simulacion.nomina');
Route::post('/panel/simulacion/empleados', [PersonalController::class, 'store'])->can('simulacion.usar')->name('panel.simulacion.empleados.store');
Route::get('/panel/simulacion/empleados/{empleado}', [PersonalController::class, 'show'])->whereNumber('empleado')->can('simulacion.usar')->name('panel.simulacion.empleados.show');
Route::put('/panel/simulacion/empleados/{empleado}', [PersonalController::class, 'update'])->whereNumber('empleado')->can('simulacion.usar')->name('panel.simulacion.empleados.update');
Route::post('/panel/simulacion/empleados/{empleado}/estado', [PersonalController::class, 'estadoLaboral'])->whereNumber('empleado')->can('simulacion.usar')->name('panel.simulacion.empleados.estado');
// Bloque 3 (R6–R8): clientes virtuales, escenarios combinables e intervenciones (solo base demo).
Route::get('/panel/simulacion/negocio', [NegocioController::class, 'estado'])->can('simulacion.usar')->name('panel.simulacion.negocio');
Route::get('/panel/simulacion/clientes', [NegocioController::class, 'clientes'])->can('simulacion.usar')->name('panel.simulacion.clientes');
Route::post('/panel/simulacion/clientes', [NegocioController::class, 'crearCliente'])->can('simulacion.usar')->name('panel.simulacion.clientes.store');
Route::get('/panel/simulacion/clientes/{cliente}', [NegocioController::class, 'cliente'])->whereNumber('cliente')->can('simulacion.usar')->name('panel.simulacion.clientes.show');
Route::put('/panel/simulacion/clientes/{cliente}', [NegocioController::class, 'actualizarCliente'])->whereNumber('cliente')->can('simulacion.usar')->name('panel.simulacion.clientes.update');
Route::put('/panel/simulacion/perfiles', [NegocioController::class, 'perfiles'])->can('simulacion.usar')->name('panel.simulacion.perfiles');
Route::post('/panel/simulacion/escenarios', [NegocioController::class, 'crearEscenario'])->can('simulacion.usar')->name('panel.simulacion.escenarios.store');
Route::put('/panel/simulacion/escenarios/{escenario}', [NegocioController::class, 'actualizarEscenario'])->whereNumber('escenario')->can('simulacion.usar')->name('panel.simulacion.escenarios.update');
Route::post('/panel/simulacion/escenarios/{escenario}/estado', [NegocioController::class, 'estadoEscenario'])->whereNumber('escenario')->can('simulacion.usar')->name('panel.simulacion.escenarios.estado');
Route::post('/panel/simulacion/intervenciones', [NegocioController::class, 'intervenir'])->can('simulacion.usar')->name('panel.simulacion.intervenciones.store');
Route::post('/panel/simulacion/intervenciones/{intervencion}/cancelar', [NegocioController::class, 'cancelarIntervencion'])->whereNumber('intervencion')->can('simulacion.usar')->name('panel.simulacion.intervenciones.cancelar');
// Bloque 4 (R9–R10): informes, comparación avanzada y espectador (solo lectura).
Route::get('/panel/simulacion/informes', [InformesController::class, 'informe'])->can('simulacion.usar')->name('panel.simulacion.informes');
Route::get('/panel/simulacion/espectador', [InformesController::class, 'espectador'])->can('simulacion.usar')->name('panel.simulacion.espectador');
Route::get('/panel/simulacion/espectador/historial', [InformesController::class, 'espectadorHistorial'])->can('simulacion.usar')->name('panel.simulacion.espectador.historial');
Route::get('/panel/simulacion/espectador/empleados/{empleado}', [InformesController::class, 'espectadorEmpleado'])->whereNumber('empleado')->can('simulacion.usar')->name('panel.simulacion.espectador.empleado');
Route::get('/panel/simulacion/espectador/actividades/{tarea}', [InformesController::class, 'espectadorActividad'])->whereNumber('tarea')->can('simulacion.usar')->name('panel.simulacion.espectador.actividad');

// Etapa 14: presencia, centro de operaciones, análisis y roles.
Route::post('/panel/presencia/latido', [PresenciaController::class, 'latido'])->middleware('throttle:90,1')->name('panel.presencia.latido');
Route::post('/panel/presencia/salir', [PresenciaController::class, 'salir'])->middleware('throttle:90,1')->name('panel.presencia.salir');
Route::get('/panel/operaciones', [OperacionesController::class, 'index'])->can('actividad.ver')->name('panel.operaciones');
Route::get('/panel/operaciones/novedades', [OperacionesController::class, 'novedades'])->middleware('throttle:120,1')->can('actividad.ver')->name('panel.operaciones.novedades');
Route::get('/panel/operaciones/historial', [OperacionesController::class, 'historial'])->can('actividad.ver')->name('panel.operaciones.historial');
Route::post('/panel/operaciones/leidas', [OperacionesController::class, 'leidas'])->can('actividad.ver')->name('panel.operaciones.leidas');
// Tarea 23: notificaciones internas (cada usuario, las suyas; el programador, todas).
Route::get('/panel/notificaciones', [NotificacionController::class, 'index'])->can('ordenes.ver')->name('panel.notificaciones.index');
Route::get('/panel/notificaciones/recientes', [NotificacionController::class, 'recientes'])->middleware('throttle:120,1')->can('ordenes.ver')->name('panel.notificaciones.recientes');
Route::post('/panel/notificaciones/leidas', [NotificacionController::class, 'leidas'])->can('ordenes.ver')->name('panel.notificaciones.leidas');
Route::post('/panel/notificaciones/{notificacion}/leida', [NotificacionController::class, 'leida'])->can('ordenes.ver')->name('panel.notificaciones.leida');
Route::get('/panel/analisis', [AnalisisController::class, 'index'])->can('analisis.ver')->name('panel.analisis');
// Etapa 17E: rendimiento de técnicos, vendedores y del negocio.
Route::get('/panel/rendimiento', [RendimientoController::class, 'index'])->can('analisis.ver')->name('panel.rendimiento');
// Estadísticas del equipo: todo usuario con rol (el controlador lo exige); importes solo con analisis.ver.
Route::get('/panel/estadisticas-equipo', [EquipoController::class, 'index'])->name('panel.estadisticas.equipo');
Route::get('/panel/estadisticas-equipo/detalle', [EquipoController::class, 'detalle'])->middleware('throttle:120,1')->name('panel.estadisticas.equipo.detalle');

// Etapa 19: finanzas y contabilidad de gestión (las reglas y permisos se aplican aquí y en los servicios).
Route::get('/panel/finanzas/caja', [CajaController::class, 'index'])->can('finanzas.ver')->name('panel.finanzas.caja');
Route::post('/panel/finanzas/caja', [CajaController::class, 'store'])->can('finanzas.registrar')->name('panel.finanzas.caja.store');
Route::post('/panel/finanzas/caja/{movimiento}/anular', [CajaController::class, 'anular'])->can('finanzas.anular')->name('panel.finanzas.caja.anular');
// Transferencias que llegan más tarde: confirmar exige cobrar ventas u órdenes (según el origen, en el controlador).
Route::post('/panel/transferencias/{transferencia}/confirmar', [TransferenciaController::class, 'confirmar'])->whereNumber('transferencia')->name('panel.transferencias.confirmar');
Route::post('/panel/transferencias/{transferencia}/no-llego', [TransferenciaController::class, 'noLlego'])->whereNumber('transferencia')->can('cuentas.anular')->name('panel.transferencias.no_llego');
// Caja, etapa B: caja del día (apertura, cierre único por jornada con bloqueo, retiros del personal y su rendición).
Route::prefix('/panel/caja-del-dia')->name('panel.caja_dia.')->group(function () {
    // Con caja.cerrar, todo; sin ella, solo quien tiene un retiro pendiente a su nombre (lo controla el controlador).
    // inventario.ver: lo tienen todos los que abren la caja o cargan compras (vendedor, técnico, socio).
    Route::get('/', [JornadaController::class, 'index'])->can('inventario.ver')->name('index');
    Route::post('/apertura', [JornadaController::class, 'abrir'])->can('caja.cerrar')->name('apertura');
    // Cancelar lo hecho por error: quien lo hizo (el mismo día) o socio; el control fino está en Jornadas.
    Route::post('/jornadas/{jornada}/anular-apertura', [JornadaController::class, 'anularApertura'])->whereNumber('jornada')->can('caja.cerrar')->name('apertura.anular');
    Route::post('/cierre/iniciar', [JornadaController::class, 'iniciarCierre'])->can('caja.cerrar')->name('cierre.iniciar');
    Route::post('/cierre', [JornadaController::class, 'cerrar'])->can('caja.cerrar')->name('cierre');
    Route::post('/jornadas/{jornada}/desbloquear', [JornadaController::class, 'desbloquear'])->whereNumber('jornada')->can('caja.cerrar')->name('desbloquear');
    Route::post('/jornadas/{jornada}/reabrir', [JornadaController::class, 'reabrir'])->whereNumber('jornada')->can('caja.cerrar')->name('reabrir');
    Route::post('/medios/{medio}/conciliar', [JornadaController::class, 'conciliarMedio'])->whereNumber('medio')->can('caja.supervisar')->name('medios.conciliar');
    Route::post('/retiros', [JornadaController::class, 'retirar'])->can('caja.retirar')->name('retiros.store');
    Route::post('/retiros/{retiro}/anular', [JornadaController::class, 'anularRetiro'])->whereNumber('retiro')->can('caja.supervisar')->name('retiros.anular');
    Route::post('/retiros/{retiro}/rendir', [JornadaController::class, 'rendirRetiro'])->whereNumber('retiro')->can('caja.supervisar')->name('retiros.rendir');
    // Compras con el retiro: quien se llevó el dinero o un socio (Retiros::exigirResponsable).
    Route::post('/retiros/{retiro}/compra', [JornadaController::class, 'compra'])->whereNumber('retiro')->can('inventario.ver')->name('retiros.compra');
    Route::post('/retiros/{retiro}/articulo-nuevo', [JornadaController::class, 'articuloNuevo'])->whereNumber('retiro')->can('inventario.ver')->name('retiros.articulo_nuevo');
    // Proveedor de la compra: buscar o dar de alta por nombre (el mismo registro general de proveedores).
    Route::get('/proveedores/opciones', [ProveedorRapidoController::class, 'buscar'])->can('inventario.ver')->name('proveedores.opciones');
    Route::post('/proveedores/rapido', [ProveedorRapidoController::class, 'crear'])->can('inventario.ver')->name('proveedores.rapido');
    Route::post('/devoluciones/{devolucion}/revertir', [JornadaController::class, 'revertirDevolucion'])->whereNumber('devolucion')->can('caja.supervisar')->name('devoluciones.revertir');
    Route::post('/compras/{compra}/revertir', [JornadaController::class, 'revertirCompra'])->whereNumber('compra')->can('caja.supervisar')->name('compras.revertir');
    Route::get('/retiros/{retiro}/comprobante', [JornadaController::class, 'comprobante'])->whereNumber('retiro')->can('caja.cerrar')->name('retiros.comprobante');
});
Route::get('/panel/finanzas/gastos', [GastoController::class, 'index'])->can('finanzas.ver')->name('panel.finanzas.gastos');
Route::post('/panel/finanzas/gastos', [GastoController::class, 'store'])->can('finanzas.registrar')->name('panel.finanzas.gastos.store');
Route::post('/panel/finanzas/gastos/{gasto}/anular', [GastoController::class, 'anular'])->can('finanzas.anular')->name('panel.finanzas.gastos.anular');
Route::get('/panel/finanzas/gastos/{gasto}/comprobante', [GastoController::class, 'comprobante'])->can('finanzas.ver')->name('panel.finanzas.gastos.comprobante');
Route::post('/panel/finanzas/categorias', [GastoController::class, 'categoriaStore'])->can('contabilidad.administrar')->name('panel.finanzas.categorias.store');
Route::put('/panel/finanzas/categorias/{categoria}', [GastoController::class, 'categoriaUpdate'])->can('contabilidad.administrar')->name('panel.finanzas.categorias.update');
Route::get('/panel/finanzas/costos', [CostoController::class, 'index'])->can('finanzas.ver')->name('panel.finanzas.costos');
Route::post('/panel/finanzas/costos', [CostoController::class, 'store'])->can('finanzas.costos')->name('panel.finanzas.costos.store');
Route::post('/panel/ordenes/{orden}/costos', [CostoController::class, 'ordenStore'])->can('finanzas.costos')->name('panel.ordenes.costos.store');
Route::post('/panel/orden-costos/{costo}/revertir', [CostoController::class, 'ordenRevertir'])->can('finanzas.costos')->name('panel.ordenes.costos.revertir');
Route::get('/panel/finanzas/proveedores', [ProveedorCuentaController::class, 'index'])->can('finanzas.ver')->name('panel.finanzas.proveedores');
Route::get('/panel/finanzas/proveedores/{proveedor}', [ProveedorCuentaController::class, 'show'])->can('finanzas.ver')->name('panel.finanzas.proveedores.show');
Route::post('/panel/finanzas/proveedores/{proveedor}/movimientos', [ProveedorCuentaController::class, 'store'])->can('finanzas.registrar')->name('panel.finanzas.proveedores.store');
Route::post('/panel/finanzas/proveedor-movimientos/{movimiento}/revertir', [ProveedorCuentaController::class, 'revertir'])->can('finanzas.anular')->name('panel.finanzas.proveedores.revertir');
Route::get('/panel/finanzas/puesta-en-marcha', [AperturaController::class, 'index'])->can('contabilidad.administrar')->name('panel.finanzas.apertura');
Route::post('/panel/finanzas/puesta-en-marcha/inicio', [AperturaController::class, 'inicio'])->can('contabilidad.administrar')->name('panel.finanzas.apertura.inicio');
Route::post('/panel/finanzas/puesta-en-marcha/apertura', [AperturaController::class, 'store'])->can('contabilidad.administrar')->name('panel.finanzas.apertura.store');
Route::get('/panel/finanzas/por-pagar', [PorPagarController::class, 'index'])->can('finanzas.ver')->name('panel.finanzas.por_pagar');
Route::post('/panel/finanzas/gastos-recurrentes', [PorPagarController::class, 'store'])->can('finanzas.registrar')->name('panel.finanzas.recurrentes.store');
Route::put('/panel/finanzas/gastos-recurrentes/{gasto}/activo', [PorPagarController::class, 'activar'])->whereNumber('gasto')->can('finanzas.registrar')->name('panel.finanzas.recurrentes.activo');
Route::post('/panel/finanzas/gastos-recurrentes/{gasto}/registrar', [PorPagarController::class, 'registrar'])->whereNumber('gasto')->can('finanzas.registrar')->name('panel.finanzas.recurrentes.registrar');
Route::get('/panel/finanzas/impuestos', [ImpuestosController::class, 'index'])->can('finanzas.ver')->name('panel.finanzas.impuestos');
Route::get('/panel/finanzas/impuestos/exportar', [ImpuestosController::class, 'exportar'])->can('finanzas.ver')->name('panel.finanzas.impuestos.exportar');
Route::get('/panel/finanzas/personal', [NominaController::class, 'index'])->can('personal.gestionar')->name('panel.finanzas.nomina');
Route::post('/panel/finanzas/personal', [NominaController::class, 'personaStore'])->can('personal.gestionar')->name('panel.finanzas.nomina.persona');
Route::put('/panel/finanzas/personal/{persona}', [NominaController::class, 'personaUpdate'])->whereNumber('persona')->can('personal.gestionar')->name('panel.finanzas.nomina.persona.update');
Route::put('/panel/finanzas/personal/{persona}/activo', [NominaController::class, 'personaActivo'])->whereNumber('persona')->can('personal.gestionar')->name('panel.finanzas.nomina.activo');
Route::post('/panel/finanzas/personal/horas', [NominaController::class, 'horasStore'])->can('personal.gestionar')->name('panel.finanzas.nomina.horas.store');
Route::post('/panel/finanzas/personal/horas/pagar', [NominaController::class, 'horasPagar'])->can('personal.gestionar')->name('panel.finanzas.nomina.horas.pagar');
Route::put('/panel/finanzas/personal/horas/{hora}', [NominaController::class, 'horasUpdate'])->whereNumber('hora')->can('personal.gestionar')->name('panel.finanzas.nomina.horas.update');
Route::delete('/panel/finanzas/personal/horas/{hora}', [NominaController::class, 'horasAnular'])->whereNumber('hora')->can('personal.gestionar')->name('panel.finanzas.nomina.horas.anular');
Route::post('/panel/finanzas/costos-laborales', [NominaController::class, 'costoStore'])->can('finanzas.registrar')->can('finanzas.costos')->name('panel.finanzas.nomina.costo');
Route::post('/panel/finanzas/costos-laborales/{costo}/anular', [NominaController::class, 'costoAnular'])->whereNumber('costo')->can('finanzas.anular')->can('finanzas.costos')->name('panel.finanzas.nomina.anular');
Route::get('/panel/finanzas/balances', [BalancesController::class, 'index'])->can('contabilidad.ver')->name('panel.finanzas.balances');
Route::post('/panel/finanzas/balances/cierre', [BalancesController::class, 'cerrar'])->can('contabilidad.administrar')->name('panel.finanzas.balances.cierre');
Route::get('/panel/finanzas/rentabilidad', [RentabilidadController::class, 'index'])->can('finanzas.costos')->name('panel.finanzas.rentabilidad');
// Etapa 1: tesorería (cuentas financieras, acreditaciones, socios, cierres, extractos y conciliación).
Route::get('/panel/finanzas/cuentas', [CuentasController::class, 'index'])->can('finanzas.ver')->name('panel.finanzas.cuentas');
Route::post('/panel/finanzas/cuentas/entidades', [CuentasController::class, 'entidadStore'])->can('tesoreria.cuentas')->name('panel.finanzas.entidades.store');
Route::put('/panel/finanzas/cuentas/entidades/{entidad}', [CuentasController::class, 'entidadUpdate'])->whereNumber('entidad')->can('tesoreria.cuentas')->name('panel.finanzas.entidades.update');
Route::post('/panel/finanzas/cuentas', [CuentasController::class, 'cuentaStore'])->can('tesoreria.cuentas')->name('panel.finanzas.cuentas.store');
Route::put('/panel/finanzas/cuentas/{cuenta}', [CuentasController::class, 'cuentaUpdate'])->whereNumber('cuenta')->can('tesoreria.cuentas')->name('panel.finanzas.cuentas.update');
// Cuentas marcadas para los gráficos (preferencia del usuario).
Route::put('/panel/finanzas/cuentas-seleccion', [CuentasController::class, 'seleccion'])->can('finanzas.ver')->name('panel.finanzas.cuentas.seleccion');
Route::put('/panel/finanzas/cuentas-medios', [CuentasController::class, 'medioAsignar'])->can('tesoreria.cuentas')->name('panel.finanzas.cuentas.medio');
// Cuenta preferida para cobrar cada categoría del inventario con cada medio (ventas).
Route::put('/panel/finanzas/cuentas-categorias', [CuentasController::class, 'categoriaAsignar'])->can('tesoreria.cuentas')->name('panel.finanzas.cuentas.categoria');
Route::post('/panel/finanzas/socios', [CuentasController::class, 'socioStore'])->can('tesoreria.cuentas')->name('panel.finanzas.socios.store');
Route::put('/panel/finanzas/socios/{socio}', [CuentasController::class, 'socioUpdate'])->whereNumber('socio')->can('tesoreria.cuentas')->name('panel.finanzas.socios.update');
Route::post('/panel/finanzas/socios/movimientos', [CuentasController::class, 'socioMovimiento'])->can('tesoreria.socios')->name('panel.finanzas.socios.movimiento');
Route::post('/panel/finanzas/socios/devoluciones', [CuentasController::class, 'socioDevolver'])->can('tesoreria.socios')->name('panel.finanzas.socios.devolver');
Route::post('/panel/finanzas/cuentas-sistema/traspaso', [CuentasController::class, 'traspasoSistema'])->can('tesoreria.cuentas')->name('panel.finanzas.cuentas_sistema.traspaso');
Route::post('/panel/finanzas/cuenta-desconocida/retiros', [CuentasController::class, 'retiroDesconocida'])->can('tesoreria.retiro_desconocida')->name('panel.finanzas.cuenta_desconocida.retiro');
Route::post('/panel/finanzas/transferencias', [CuentasController::class, 'transferir'])->can('finanzas.registrar')->name('panel.finanzas.transferencias.store');
Route::post('/panel/finanzas/acreditaciones', [CuentasController::class, 'acreditar'])->can('finanzas.registrar')->name('panel.finanzas.acreditaciones.store');
Route::post('/panel/finanzas/cuentas/{cuenta}/cierre', [CuentasController::class, 'cierre'])->whereNumber('cuenta')->can('finanzas.registrar')->name('panel.finanzas.cuentas.cierre');
Route::get('/panel/finanzas/conciliacion', [ConciliacionController::class, 'index'])->can('tesoreria.conciliar')->name('panel.finanzas.conciliacion');
Route::post('/panel/finanzas/conciliacion/previsualizar', [ConciliacionController::class, 'previsualizar'])->can('tesoreria.conciliar')->name('panel.finanzas.conciliacion.previsualizar');
Route::post('/panel/finanzas/conciliacion/importar', [ConciliacionController::class, 'importar'])->can('tesoreria.conciliar')->name('panel.finanzas.conciliacion.importar');
Route::post('/panel/finanzas/conciliacion/lineas/{linea}/conciliar', [ConciliacionController::class, 'conciliar'])->whereNumber('linea')->can('tesoreria.conciliar')->name('panel.finanzas.conciliacion.conciliar');
Route::post('/panel/finanzas/conciliacion/lineas/{linea}/deshacer', [ConciliacionController::class, 'deshacer'])->whereNumber('linea')->can('tesoreria.conciliar')->name('panel.finanzas.conciliacion.deshacer');
Route::get('/panel/finanzas/informes', [InformeController::class, 'index'])->can('finanzas.ver')->name('panel.finanzas.informes');
Route::get('/panel/contabilidad', [ContabilidadController::class, 'index'])->can('contabilidad.ver')->name('panel.contabilidad');
Route::post('/panel/contabilidad/asientos', [ContabilidadController::class, 'store'])->can('contabilidad.administrar')->name('panel.contabilidad.asientos.store');
Route::post('/panel/contabilidad/asientos/{asiento}/revertir', [ContabilidadController::class, 'revertir'])->can('contabilidad.administrar')->name('panel.contabilidad.asientos.revertir');
Route::post('/panel/contabilidad/sincronizar', [ContabilidadController::class, 'sincronizar'])->can('contabilidad.administrar')->name('panel.contabilidad.sincronizar');
Route::put('/panel/contabilidad/cargos-manuales', [ContabilidadController::class, 'cargosManuales'])->can('contabilidad.administrar')->name('panel.contabilidad.cargos-manuales'); // etapa 21.9
Route::post('/panel/contabilidad/cuentas', [ContabilidadController::class, 'cuentaStore'])->can('contabilidad.administrar')->name('panel.contabilidad.cuentas.store');
Route::put('/panel/contabilidad/cuentas/{cuenta}', [ContabilidadController::class, 'cuentaUpdate'])->can('contabilidad.administrar')->name('panel.contabilidad.cuentas.update');
Route::post('/panel/contabilidad/periodos/cerrar', [ContabilidadController::class, 'cerrar'])->can('contabilidad.administrar')->name('panel.contabilidad.cerrar');
Route::post('/panel/contabilidad/periodos/reabrir', [ContabilidadController::class, 'reabrir'])->can('contabilidad.administrar')->name('panel.contabilidad.reabrir');

// Etapa 16A: Administración → Usuarios (roles, permisos individuales, estado y sesiones).
// Los permisos y roles pasaron de Ajustes a esta pantalla. Siempre sobre la base real.
Route::get('/panel/usuarios/configuracion', [ConfiguracionRolesController::class, 'index'])->can('usuarios.administrar')->name('panel.usuarios.configuracion');
Route::put('/panel/usuarios/configuracion/vistas', [ConfiguracionRolesController::class, 'vistas'])->can('usuarios.administrar')->name('panel.usuarios.configuracion.vistas');
Route::put('/panel/usuarios/configuracion/notificaciones', [ConfiguracionRolesController::class, 'notificaciones'])->can('usuarios.administrar')->name('panel.usuarios.configuracion.notificaciones');
Route::get('/panel/usuarios', [UsuarioController::class, 'index'])->can('usuarios.administrar')->name('panel.usuarios.index');
Route::post('/panel/usuarios', [UsuarioController::class, 'store'])->can('usuarios.administrar')->name('panel.usuarios.store');
Route::put('/panel/usuarios/{usuario}', [UsuarioController::class, 'update'])->whereNumber('usuario')->can('usuarios.administrar')->name('panel.usuarios.update');
Route::put('/panel/usuarios/{usuario}/permisos', [UsuarioController::class, 'permiso'])->whereNumber('usuario')->can('usuarios.administrar')->name('panel.usuarios.permisos');
Route::put('/panel/usuarios/{usuario}/nivel', [UsuarioController::class, 'nivel'])->whereNumber('usuario')->can('usuarios.administrar')->name('panel.usuarios.nivel');
Route::patch('/panel/usuarios/{usuario}/estado', [UsuarioController::class, 'estado'])->whereNumber('usuario')->can('usuarios.administrar')->name('panel.usuarios.estado');
Route::post('/panel/usuarios/{usuario}/sesiones', [UsuarioController::class, 'cerrarSesiones'])->whereNumber('usuario')->can('usuarios.administrar')->name('panel.usuarios.sesiones');
Route::post('/panel/usuarios/{usuario}/invitacion', [UsuarioController::class, 'invitacion'])->whereNumber('usuario')->middleware('throttle:10,1')->can('usuarios.administrar')->name('panel.usuarios.invitacion');

// Administración → Reseteo de datos: solo admin_programador (lo controla el controlador, que
// también mira la vista previa de roles). Opera sobre la base operativa (demo con simulación).
Route::get('/panel/reseteo-datos', [ReseteoDatosController::class, 'index'])->name('panel.reseteo.index');
Route::post('/panel/reseteo-datos', [ReseteoDatosController::class, 'ejecutar'])->middleware('throttle:5,1')->name('panel.reseteo.ejecutar');
Route::get('/panel/fotos-demo/{archivo}', [FotosDemoController::class, 'mostrar'])->where('archivo', '[a-z0-9-]+\.(jpg|jpeg|png|webp)')->name('panel.fotos-demo');

// Rutas de configuración (Settings Routes). Etapa 13: exigen sesión iniciada.
Route::middleware('auth')->group(function () {
    Route::get('/settings/profile', [UpdateProfileController::class, 'edit'])->name('settings.profile');
    Route::put('/settings/profile', [UpdateProfileController::class, 'update'])->name('settings.profile.update');
    Route::get('/settings/password', [UpdatePasswordController::class, 'edit'])->name('settings.password');
    Route::put('/settings/password', [UpdatePasswordController::class, 'update'])->name('settings.password.update');
});
