<?php

namespace App\Http\Middleware;

use App\Models\Bitacora;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes one bitácora entry for every successful write (non-GET) of an authenticated user. Known actions get a
 * Spanish description; unknown ones are still recorded with their route, so new features are never silently missed.
 * Only curated response fields are read (never the request body: it can carry passwords and Hacienda secrets).
 * A controller may add `$request->attributes->set('bitacora.detalle', '…')` for a better detail.
 */
class RegistrarBitacora
{
    /** "Controller@method" → [accion, descripcion, objeto tipo]. Validation-only routes are deliberately absent. */
    private const ACCIONES = [
        'DteEmisionController@emit' => ['dte.emitir', 'Emitió un documento', 'dte'],
        'DteEmisionController@emitLote' => ['dte.emitir_lote', 'Emitió documentos en lote (modo local)', 'dte'],
        'InvalidacionController@store' => ['dte.invalidar', 'Invalidó un documento', 'dte'],
        'DteController@enviar' => ['dte.enviar', 'Envió un documento al cliente', 'dte'],
        'ContingenciaController@store' => ['contingencia.activar', 'Activó una contingencia', 'contingencia'],
        'ContingenciaController@cerrar' => ['contingencia.terminar', 'Terminó una contingencia', 'contingencia'],
        'ContingenciaController@evento' => ['contingencia.evento', 'Envió el evento de contingencia a Hacienda', 'contingencia'],
        'ContingenciaController@transmitir' => ['contingencia.transmitir', 'Envió los documentos de la contingencia', 'contingencia'],
        'ClienteController@store' => ['cliente.crear', 'Guardó un cliente', 'cliente'],
        'ClienteController@update' => ['cliente.modificar', 'Modificó un cliente', 'cliente'],
        'ClienteController@destroy' => ['cliente.desactivar', 'Desactivó un cliente', 'cliente'],
        'ItemController@store' => ['item.crear', 'Guardó un producto o servicio', 'item'],
        'ItemController@update' => ['item.modificar', 'Modificó un producto o servicio', 'item'],
        'ItemController@destroy' => ['item.desactivar', 'Desactivó un producto o servicio', 'item'],
        'UsuarioController@store' => ['usuario.invitar', 'Invitó a un usuario', 'usuario'],
        'UsuarioController@update' => ['usuario.modificar', 'Modificó un usuario', 'usuario'],
        'UsuarioController@reenviar' => ['usuario.enlace', 'Generó un nuevo enlace de activación', 'usuario'],
        'CompanyController@update' => ['empresa.modificar', 'Modificó los datos de la empresa', 'empresa'],
        'OnboardingController@update' => ['empresa.configuracion_inicial', 'Completó un paso de la configuración inicial', 'empresa'],
        'CertificadoController@store' => ['certificado.subir', 'Subió el certificado de firma', 'empresa'],
        'CertificadoController@verificarAhora' => ['certificado.verificar', 'Verificó el certificado de firma', 'empresa'],
        'SucursalController@store' => ['sucursal.crear', 'Creó una sucursal', 'sucursal'],
        'SucursalController@update' => ['sucursal.modificar', 'Modificó una sucursal', 'sucursal'],
        'SucursalController@destroy' => ['sucursal.desactivar', 'Desactivó una sucursal', 'sucursal'],
        'PuntoVentaController@store' => ['punto_venta.crear', 'Creó un punto de venta', 'punto_venta'],
        'PuntoVentaController@update' => ['punto_venta.modificar', 'Modificó un punto de venta', 'punto_venta'],
        'PuntoVentaController@destroy' => ['punto_venta.desactivar', 'Desactivó un punto de venta', 'punto_venta'],
        'CotizacionController@store' => ['cotizacion.crear', 'Creó una cotización', 'cotizacion'],
        'CotizacionController@update' => ['cotizacion.modificar', 'Modificó una cotización (borrador)', 'cotizacion'],
        'CotizacionController@solicitar' => ['cotizacion.solicitar', 'Pidió aprobar una cotización', 'cotizacion'],
        'CotizacionController@aprobar' => ['cotizacion.aprobar', 'Aprobó una cotización', 'cotizacion'],
        'CotizacionController@devolver' => ['cotizacion.devolver', 'Devolvió una cotización para corregir', 'cotizacion'],
        'CotizacionController@enviar' => ['cotizacion.enviar', 'Selló y envió una cotización al cliente', 'cotizacion'],
        'CotizacionController@enlaceNuevo' => ['cotizacion.enlace', 'Generó un nuevo enlace de una cotización', 'cotizacion'],
        'CotizacionController@registrarAceptacion' => ['cotizacion.aceptar', 'Registró la aprobación del cliente', 'cotizacion'],
        'CotizacionController@anular' => ['cotizacion.anular', 'Anuló una cotización', 'cotizacion'],
        'CotizacionController@nuevaVersion' => ['cotizacion.version', 'Creó una nueva versión de una cotización', 'cotizacion'],
        'ExcelController@importar' => ['importar.excel', 'Importó desde Excel', null],
        'InventarioController@movimiento' => ['inventario.movimiento', 'Registró un movimiento de inventario', 'item'],
        'InventarioController@guardarFoto' => ['item.foto', 'Cambió la foto de un producto', 'item'],
        'InventarioController@borrarFoto' => ['item.foto_quitar', 'Quitó la foto de un producto', 'item'],
        'TurnoController@store' => ['turno.abrir', 'Abrió la caja', 'turno'],
        'TurnoController@movimiento' => ['turno.movimiento', 'Registró un movimiento de efectivo', 'turno'],
        'TurnoController@cerrar' => ['turno.cerrar', 'Cerró la caja (corte)', 'turno'],
        'AuthController@logout' => ['sesion.salir', 'Cerró sesión', null],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user(); // read before: logout revokes the token
        $response = $next($request);

        if ($request->isMethod('GET') || ! $user || ! $request->route()) {
            return $response;
        }
        $body = $response instanceof JsonResponse ? (array) $response->getData(true) : [];
        // A rejected DTE answers 422 but was signed and stored: that is an action too.
        if ($response->getStatusCode() >= 400 && ! isset($body['codigo_generacion'])) {
            return $response;
        }
        $clave = class_basename(explode('@', $request->route()->getActionName())[0]).'@'.$request->route()->getActionMethod();
        if ($request->route()->getActionMethod() === 'validate' || ($clave === 'ContingenciaController@evento' && $request->boolean('validar'))
            || ($clave === 'ExcelController@importar' && ! $request->boolean('confirmar'))) {
            return $response; // only validated, nothing changed or sent
        }
        [$accion, $descripcion, $tipo] = self::ACCIONES[$clave] ?? ['otro', 'Acción: '.$request->method().' /'.$request->route()->uri(), null];
        if ($clave === 'ExcelController@importar') {
            $descripcion .= ' ('.$request->route('tipo').')';
        }

        $params = $request->route()->parameters();
        $id = $body['codigo_generacion'] ?? $body['id'] ?? $params['codigo'] ?? $params['id'] ?? $params['cliente'] ?? $params['item']
            ?? $params['sucursale'] ?? $params['puntos_ventum'] ?? null;
        $ref = $body['numero_control'] ?? $body['numero'] ?? $body['nombre'] ?? $body['descripcion'] ?? $body['name'] ?? null;

        $detalle = $request->attributes->get('bitacora.detalle') ?? match (true) {
            isset($body['estado']) && $tipo === 'dte' => $body['estado'].(! empty($body['simulado']) ? ' · simulado' : ''),
            isset($body['resultados']) => count((array) $body['resultados']).' documentos',
            isset($body['role']) => 'rol: '.$body['role'],
            isset($body['estado']) => (string) $body['estado'],
            default => null,
        };

        Bitacora::registrar($user, $accion, $descripcion, $detalle,
            $tipo ? ['tipo' => $tipo, 'id' => is_scalar($id) ? (string) $id : null, 'ref' => is_scalar($ref) ? mb_substr((string) $ref, 0, 120) : null] : null,
            $request);

        return $response;
    }
}
