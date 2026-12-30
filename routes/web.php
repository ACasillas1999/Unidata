<?php

use App\Http\Controllers\ArticulosController;
use App\Http\Controllers\ClientesController;
use App\Http\Controllers\ClientesHomologacionController;
use App\Http\Controllers\ClientesSaldosController;
use App\Http\Controllers\ConexionesController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HomologacionController;
use App\Http\Controllers\HomologacionLineasController;
use App\Http\Controllers\ProveedoresController;
use App\Http\Controllers\EstadisticasController;
use App\Http\Controllers\DownloadsController;
use App\Http\Controllers\DBMasterController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PowerSalesController;
use App\Http\Controllers\InventarioController;
use Illuminate\Support\Facades\Route;

// Autenticación
Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->name('login.post');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

Route::middleware('auth')->group(function () {
    // Redirect raiz a dashboard
    Route::redirect('/', '/dashboard');

// Módulo: Dashboard
Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard.index');

// Módulo: Estadísticas
Route::get('/estadisticas', [EstadisticasController::class, 'index'])->name('estadisticas.index');
Route::get('/estadisticas/export-pendientes', [EstadisticasController::class, 'exportPendientes'])->name('estadisticas.export_pendientes');
Route::post('/estadisticas/export-pendientes/bg', [EstadisticasController::class, 'exportPendientesBgStart'])->name('estadisticas.export_pendientes.bg');


// Módulo: Artículos
Route::get('/articulos', [ArticulosController::class, 'index'])->name('articulos.index');
Route::get('/articulos/crear', [ArticulosController::class, 'crear'])->name('articulos.crear');
Route::post('/articulos/crear', [ArticulosController::class, 'storeManual'])->name('articulos.storeManual');
Route::get('/articulos/inventario', [InventarioController::class, 'index'])->name('inventario.index');
Route::get('/articulos/inventario/export', [InventarioController::class, 'export'])->name('inventario.export');
Route::get('/articulos/inventario/plantilla', [InventarioController::class, 'descargarPlantillaCsv'])->name('inventario.plantilla');
Route::post('/articulos/inventario/actualizar-item', [InventarioController::class, 'updateItem'])->name('inventario.update_item');
Route::post('/articulos/inventario/actualizar-masivo', [InventarioController::class, 'updateMasivo'])->name('inventario.update_masivo');
Route::get('/articulos/subir', [ArticulosController::class, 'subirForm'])->name('articulos.subir');
Route::get('/articulos/subir/machote', [ArticulosController::class, 'descargarMachote'])->name('articulos.subir.machote');
Route::post('/articulos/subir/proceso', [ArticulosController::class, 'procesarSubida'])->name('articulos.subir.proceso');
Route::get('/articulos/subir/estado', [ArticulosController::class, 'estadoSubida'])->name('articulos.subir.estado');
Route::post('/articulos/subir/cancelar', [ArticulosController::class, 'cancelarSubida'])->name('articulos.subir.cancelar');
Route::get('/articulos/historial/{id}/resultados', [ArticulosController::class, 'historialResultados'])->name('articulos.historial.resultados');
Route::get('/articulos/historial/{id}/resultados/descargar', [ArticulosController::class, 'descargarResultados'])->name('articulos.historial.resultados.descargar');
Route::get('/articulos/export', [ArticulosController::class, 'export'])->name('articulos.export');
Route::post('/articulos/subir/preview', [ArticulosController::class, 'previewSubida'])->name('articulos.subir.preview');
Route::get('/articulos/historial', [ArticulosController::class, 'historialSubidas'])->name('articulos.historial');
Route::get('/articulos/historial/{id}/detalles', [ArticulosController::class, 'historialDetalles'])->name('articulos.historial.detalles');
Route::get('/articulos/historial/{id}/descargar', [ArticulosController::class, 'descargarCsv'])->name('articulos.historial.descargar');
Route::post('/articulos/revertir/{id}', [ArticulosController::class, 'revertirSubida'])->name('articulos.revertir');

// Módulo: Homologación
Route::get('/homologacion', [HomologacionController::class, 'index'])->name('homologacion.index');
Route::post('/homologacion/sync', [HomologacionController::class, 'sync'])->name('homologacion.sync');
Route::post('/homologacion/sync/cancel', [HomologacionController::class, 'cancelSync'])->name('homologacion.sync.cancel');
Route::get('/homologacion/sync/status', [HomologacionController::class, 'syncStatus'])->name('homologacion.sync.status');
Route::get('/homologacion/export', [HomologacionController::class, 'export'])->name('homologacion.export');
Route::post('/homologacion/export/bg', [HomologacionController::class, 'exportBgStart'])->name('homologacion.export.bg');
Route::get('/homologacion/export/status/{job_id}', [HomologacionController::class, 'exportBgStatus'])->name('homologacion.export.status');
Route::get('/homologacion/historial', [HomologacionController::class, 'historial'])->name('homologacion.historial');
Route::get('/homologacion/campos', [HomologacionController::class, 'campos'])->name('homologacion.campos');
Route::post('/homologacion/campos', [HomologacionController::class, 'updateCampos'])->name('homologacion.campos.update');

// Líneas de homologación
Route::get('/homologacion/lineas',          [HomologacionLineasController::class, 'index'])->name('homologacion.lineas');
Route::get('/homologacion/rechazados',      [HomologacionLineasController::class, 'rechazados'])->name('homologacion.rechazados');
Route::get('/homologacion/pendientes',      [HomologacionLineasController::class, 'pendientes'])->name('homologacion.pendientes');
Route::post('/homologacion/lineas',         [HomologacionLineasController::class, 'store'])->name('homologacion.lineas.store');
Route::delete('/homologacion/lineas/{id}',  [HomologacionLineasController::class, 'destroy'])->name('homologacion.lineas.destroy');
Route::post('/homologacion/lineas/import',  [HomologacionLineasController::class, 'importCsv'])->name('homologacion.lineas.import');

// Módulo: DB Master
Route::get('/db-master', [DBMasterController::class, 'index'])->name('db_master.index');
Route::get('/db-master/export', [DBMasterController::class, 'export'])->name('db_master.export');
Route::get('/db-master/export-powersales', [DBMasterController::class, 'exportPowerSales'])->name('db_master.export_powersales');
Route::post('/db-master/item/{id}', [DBMasterController::class, 'updateManual'])->name('db_master.update_item');
Route::post('/db-master/sync', [DBMasterController::class, 'sync'])->name('db_master.sync');
Route::get('/db-master/sync/status', [DBMasterController::class, 'syncStatus'])->name('db_master.sync.status');
Route::get('/db-master/history', [DBMasterController::class, 'history'])->name('db_master.history');

// Módulo: Descargas Globales
Route::get('/descargas', [DownloadsController::class, 'index'])->name('descargas.index');
Route::delete('/descargas/{id}', [DownloadsController::class, 'destroy'])->name('descargas.destroy');
// Módulo: Clientes
Route::get('/clientes',                                    [ClientesController::class, 'index'])->name('clientes.index');
Route::get('/clientes/crear',                              [ClientesController::class, 'create'])->name('clientes.create');
Route::post('/clientes',                                   [ClientesController::class, 'store'])->name('clientes.store');
Route::get('/clientes/campos',                             [ClientesController::class, 'campos'])->name('clientes.campos');
Route::post('/clientes/campos',                            [ClientesController::class, 'updateCampos'])->name('clientes.campos.update');
Route::get('/clientes/campos-sucursal',                    [ClientesController::class, 'camposSucursal'])->name('clientes.campos_sucursal');
Route::post('/clientes/campos-sucursal',                   [ClientesController::class, 'updateCamposSucursal'])->name('clientes.campos_sucursal.update');
Route::post('/clientes/sync',                              [ClientesController::class, 'sync'])->name('clientes.sync');
Route::get('/clientes/sync/status',                        [ClientesController::class, 'syncStatus'])->name('clientes.sync.status');
// Saldos Clientes: desglose de saldo por sucursal + suma total + consolidación PowerSales (BranchId 99)
Route::get('/clientes/saldos',                             [ClientesSaldosController::class, 'index'])->name('clientes.saldos');
Route::post('/clientes/saldos/sync',                       [ClientesSaldosController::class, 'sync'])->name('clientes.saldos.sync');
Route::get('/clientes/saldos/sync/status',                 [ClientesSaldosController::class, 'syncStatus'])->name('clientes.saldos.sync.status');
Route::get('/clientes/saldos/export',                      [ClientesSaldosController::class, 'export'])->name('clientes.saldos.export');
Route::get('/clientes/homologacion',                       [ClientesHomologacionController::class, 'index'])->name('clientes.homologacion');
Route::get('/clientes/homologacion/plan',                  [ClientesHomologacionController::class, 'plan'])->name('clientes.homologacion.plan');
Route::post('/clientes/homologacion/homologar',            [ClientesHomologacionController::class, 'homologar'])->name('clientes.homologacion.homologar');
Route::post('/clientes/homologacion/powersales',           [ClientesHomologacionController::class, 'powersales'])->name('clientes.homologacion.powersales');
Route::get('/clientes/{rfc}/editar',                       [ClientesController::class, 'edit'])->name('clientes.edit')->where('rfc', '.+');
// rfc sin "/": con '.+' esta ruta también atrapaba PUT /clientes/{rfc}/sucursal/{id} (404 en Editar por sucursal)
Route::put('/clientes/{rfc}',                              [ClientesController::class, 'update'])->name('clientes.update')->where('rfc', '[^/]+');
Route::delete('/clientes/{rfc}',                           [ClientesController::class, 'destroy'])->name('clientes.destroy')->where('rfc', '.+');
Route::get('/clientes/{rfc}/estado',                       [ClientesController::class, 'estadoSucursales'])->name('clientes.estado')->where('rfc', '.+');
Route::get('/clientes/{rfc}/sucursal/{branchId}',          [ClientesController::class, 'editSucursal'])->name('clientes.edit_sucursal')->where('rfc', '.+')->where('branchId', '[0-9]+');
Route::put('/clientes/{rfc}/sucursal/{branchId}',          [ClientesController::class, 'updateSucursal'])->name('clientes.update_sucursal')->where('rfc', '.+')->where('branchId', '[0-9]+');

// Módulo: PowerSales (auditoria de sync y mapeos)
Route::get('/powersales/auditoria', [PowerSalesController::class, 'index'])->name('powersales.auditoria');
Route::get('/powersales/mapeo', [PowerSalesController::class, 'mapeo'])->name('powersales.mapeo');
Route::get('/powersales/geografia', [PowerSalesController::class, 'geografia'])->name('powersales.geografia');
Route::post('/powersales/geografia/estado', [PowerSalesController::class, 'mapEstado'])->name('powersales.geografia.estado');
Route::post('/powersales/geografia/ciudad', [PowerSalesController::class, 'mapCiudad'])->name('powersales.geografia.ciudad');
Route::post('/powersales/geografia/auto-match', [PowerSalesController::class, 'autoMatchGeografia'])->name('powersales.geografia.auto_match');
Route::post('/powersales/geografia/refresh', [PowerSalesController::class, 'refreshGeografiaCatalogs'])->name('powersales.geografia.refresh');

// Módulo: Proveedores
Route::get('/proveedores', [ProveedoresController::class, 'index'])->name('proveedores.index');

// Módulo: Conexiones
Route::get('/conexiones', [ConexionesController::class, 'index'])->name('conexiones.index');
Route::post('/conexiones', [ConexionesController::class, 'store'])->name('conexiones.store');
Route::post('/conexiones/test-all', [ConexionesController::class, 'testAll'])->name('conexiones.test-all');
Route::post('/conexiones/{id}/test', [ConexionesController::class, 'test'])->name('conexiones.test');
Route::put('/conexiones/{id}', [ConexionesController::class, 'update'])->name('conexiones.update');
Route::delete('/conexiones/{id}', [ConexionesController::class, 'destroy'])->name('conexiones.destroy');

// Módulo: Usuarios
Route::get('/usuarios', [\App\Http\Controllers\UsuariosController::class, 'index'])->name('usuarios.index');
Route::post('/usuarios', [\App\Http\Controllers\UsuariosController::class, 'store'])->name('usuarios.store');
Route::put('/usuarios/{id}', [\App\Http\Controllers\UsuariosController::class, 'update'])->name('usuarios.update');
Route::delete('/usuarios/{id}', [\App\Http\Controllers\UsuariosController::class, 'destroy'])->name('usuarios.destroy');

// Módulo: Roles y Permisos
Route::get('/roles', [RolesController::class, 'index'])->name('roles.index');
Route::post('/roles', [RolesController::class, 'store'])->name('roles.store');
Route::post('/roles/{id}/duplicate', [RolesController::class, 'duplicate'])->name('roles.duplicate');
Route::put('/roles/{id}', [RolesController::class, 'update'])->name('roles.update');
Route::delete('/roles/{id}', [RolesController::class, 'destroy'])->name('roles.destroy');
});

