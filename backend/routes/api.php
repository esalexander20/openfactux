<?php

use App\Http\Controllers\Api\ActivationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClienteController;
use App\Http\Controllers\Api\ContingenciaController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\CatalogoController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\ConfigController;
use App\Http\Controllers\Api\DteController;
use App\Http\Controllers\Api\DteEmisionController;
use App\Http\Controllers\Api\PuntoVentaController;
use App\Http\Controllers\Api\SucursalController;
use App\Http\Controllers\Api\UsuarioController;
use App\Http\Controllers\Api\InvalidacionController;
use App\Http\Controllers\Api\CertificadoController;
use App\Http\Controllers\Api\BitacoraController;
use App\Http\Controllers\Api\TurnoController;
use App\Http\Controllers\Api\InventarioController;
use App\Http\Controllers\Api\ExcelController;
use App\Http\Controllers\Api\CotizacionController;
use App\Http\Controllers\Api\CotizacionPublicaController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [ConfigController::class, 'index']);
Route::get('/catalogos', [CatalogoController::class, 'index'])->middleware('throttle:60,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/activar', [ActivationController::class, 'activar'])->middleware('throttle:5,1');

// The client's private link to a quote (no login): view, PDF, accept and sign, or reject.
Route::get('/cotizacion-publica/{token}', [CotizacionPublicaController::class, 'show'])->middleware('throttle:cotizacion-ver');
Route::get('/cotizacion-publica/{token}/pdf', [CotizacionPublicaController::class, 'pdf'])->middleware('throttle:cotizacion-ver');
Route::post('/cotizacion-publica/{token}/aceptar', [CotizacionPublicaController::class, 'aceptar'])->middleware('throttle:cotizacion-responder');
Route::post('/cotizacion-publica/{token}/rechazar', [CotizacionPublicaController::class, 'rechazar'])->middleware('throttle:cotizacion-responder');

Route::middleware(['auth:sanctum', 'bitacora'])->group(function () { // bitácora: every write is recorded
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Company → Sucursales → Puntos de venta (reads: any user of the company; writes: admin)
    Route::get('/company', [CompanyController::class, 'show']);
    Route::get('/sucursales', [SucursalController::class, 'index']);
    Route::get('/sucursales/{id}', [SucursalController::class, 'show']);
    Route::get('/puntos-venta', [PuntoVentaController::class, 'index']);

    // Saved clients and products/services: every role reads, admin/emisor write
    Route::get('/clientes', [ClienteController::class, 'index']);
    Route::get('/clientes/{cliente}', [ClienteController::class, 'show']);
    Route::get('/items', [ItemController::class, 'index']);
    Route::middleware('can:emitir')->group(function () {
        Route::apiResource('clientes', ClienteController::class)->only(['store', 'update', 'destroy']);
        Route::apiResource('items', ItemController::class)->only(['store', 'update', 'destroy']);
    });

    Route::middleware('can:admin')->group(function () {
        Route::get('/usuarios', [UsuarioController::class, 'index']);
        Route::post('/usuarios', [UsuarioController::class, 'store']);
        Route::put('/usuarios/{id}', [UsuarioController::class, 'update']);
        Route::post('/usuarios/{id}/enlace', [UsuarioController::class, 'reenviar']);
        Route::put('/company', [CompanyController::class, 'update']);
        Route::get('/bitacora', [BitacoraController::class, 'index']);
        Route::get('/company/certificado', [CertificadoController::class, 'show']);
        Route::post('/company/certificado', [CertificadoController::class, 'store'])->middleware('throttle:10,1');
        Route::post('/company/certificado/verificar', [CertificadoController::class, 'verificarAhora'])->middleware('throttle:10,1');
        Route::put('/onboarding', [OnboardingController::class, 'update']);
        Route::apiResource('sucursales', SucursalController::class)->only(['store', 'update', 'destroy']);
        Route::apiResource('puntos-venta', PuntoVentaController::class)->only(['store', 'update', 'destroy']);
    });

    // Emitted DTEs, scoped to the user's company
    Route::get('/dtes', [DteController::class, 'index']);
    Route::get('/dtes/resumen', [DteController::class, 'resumen']);
    Route::get('/dtes/{codigo}', [DteController::class, 'show']);
    Route::get('/dtes/{codigo}/pdf', [DteController::class, 'pdf']);
    Route::get('/dtes/{codigo}/json', [DteController::class, 'json']);
    // Cotizaciones (optional module): every role reads; admin/emisor create and send; admin approves and voids
    Route::get('/cotizaciones', [CotizacionController::class, 'index']);
    Route::get('/cotizaciones/{id}', [CotizacionController::class, 'show']);
    Route::get('/cotizaciones/{id}/pdf', [CotizacionController::class, 'pdf']);
    Route::middleware('can:emitir')->group(function () {
        Route::post('/cotizaciones', [CotizacionController::class, 'store'])->middleware('throttle:30,1');
        Route::put('/cotizaciones/{id}', [CotizacionController::class, 'update']);
        Route::post('/cotizaciones/{id}/solicitar', [CotizacionController::class, 'solicitar']);
        Route::post('/cotizaciones/{id}/enviar', [CotizacionController::class, 'enviar'])->middleware('throttle:20,1');
        Route::post('/cotizaciones/{id}/enlace', [CotizacionController::class, 'enlaceNuevo'])->middleware('throttle:10,1');
        Route::post('/cotizaciones/{id}/registrar-aceptacion', [CotizacionController::class, 'registrarAceptacion']);
        Route::post('/cotizaciones/{id}/nueva-version', [CotizacionController::class, 'nuevaVersion']);
    });
    Route::middleware('can:admin')->group(function () {
        Route::post('/cotizaciones/{id}/aprobar', [CotizacionController::class, 'aprobar']);
        Route::post('/cotizaciones/{id}/devolver', [CotizacionController::class, 'devolver']);
        Route::post('/cotizaciones/{id}/anular', [CotizacionController::class, 'anular']);
    });

    // Excel: every role exports (recorded in the bitácora); admin/emisor import clientes and productos
    Route::get('/exportar/{tipo}', [ExcelController::class, 'exportar'])->middleware('throttle:20,1');
    Route::post('/importar/{tipo}', [ExcelController::class, 'importar'])->middleware(['can:emitir', 'throttle:20,1']);

    // Inventory (optional module): every role reads, admin/emisor move stock and manage photos
    Route::get('/inventario', [InventarioController::class, 'index']);
    Route::get('/inventario/{id}/movimientos', [InventarioController::class, 'movimientos']);
    Route::get('/items/{id}/foto', [InventarioController::class, 'foto']);
    Route::middleware('can:emitir')->group(function () {
        Route::post('/inventario/{id}/movimientos', [InventarioController::class, 'movimiento'])->middleware('throttle:60,1');
        Route::put('/items/{id}/foto', [InventarioController::class, 'guardarFoto'])->middleware('throttle:20,1');
        Route::delete('/items/{id}/foto', [InventarioController::class, 'borrarFoto']);
    });

    // Cash register shifts (caja): every role reads, admin/emisor operate
    Route::get('/turnos', [TurnoController::class, 'index']);
    Route::get('/turnos/{id}', [TurnoController::class, 'show']);
    Route::middleware('can:emitir')->group(function () {
        Route::post('/turnos', [TurnoController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/turnos/{id}/movimientos', [TurnoController::class, 'movimiento'])->middleware('throttle:30,1');
        Route::post('/turnos/{id}/cerrar', [TurnoController::class, 'cerrar'])->middleware('throttle:20,1');
    });
    Route::get('/contingencias', [ContingenciaController::class, 'index']);
    Route::get('/contingencias/{id}', [ContingenciaController::class, 'show']);
    Route::middleware('can:emitir')->group(function () {
        Route::post('/contingencias', [ContingenciaController::class, 'store'])->middleware('throttle:10,1');
        Route::post('/contingencias/{id}/cerrar', [ContingenciaController::class, 'cerrar']);
        Route::post('/contingencias/{id}/evento', [ContingenciaController::class, 'evento'])->middleware('throttle:10,1');
        Route::post('/contingencias/{id}/transmitir', [ContingenciaController::class, 'transmitir'])->middleware('throttle:10,1');
    });
    Route::middleware('can:emitir')->group(function () {
        Route::post('/dtes/{codigo}/invalidar/validate', [InvalidacionController::class, 'validate']);
        Route::post('/dtes/{codigo}/invalidar', [InvalidacionController::class, 'store'])->middleware('throttle:10,1');
        Route::post('/dtes/{codigo}/enviar', [DteController::class, 'enviar'])->middleware('throttle:10,1');
    });

    // DTE emission (Normativa v2.0): versions and schemas come from config/hacienda.php
    Route::middleware(['can:emitir', 'emision'])->group(function () {
        Route::post('/dtes/{tipo}/validate', [DteEmisionController::class, 'validate'])->where('tipo', '[0-9]{2}');
        Route::post('/dtes/{tipo}/emit', [DteEmisionController::class, 'emit'])->where('tipo', '[0-9]{2}')->middleware('throttle:30,1');
        Route::post('/dtes/{tipo}/emit-lote', [DteEmisionController::class, 'emitLote'])->where('tipo', '[0-9]{2}')->middleware('throttle:10,1'); // local mode only
    });
});
