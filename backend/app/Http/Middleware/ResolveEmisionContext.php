<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use App\Services\Dte\DtePipeline;
use Closure;
use Illuminate\Http\Request;

/**
 * Resolves the server-trusted emission context (company → sucursal → punto de venta)
 * for /dtes/{tipo}/validate|emit, scoped to the user's company, and blocks production.
 */
class ResolveEmisionContext
{
    public function handle(Request $request, Closure $next)
    {
        $tipo = (string) $request->route('tipo');
        if (! DtePipeline::registry($tipo)) {
            return response()->json(['message' => "Tipo de DTE $tipo no soportado en la normativa vigente."], 422);
        }

        $request->validate(['punto_venta_id' => 'required|string|size:24', 'dte' => 'required|array']);
        $cid = $request->user()->company_id;

        $pos = PuntoVenta::where('_id', $request->input('punto_venta_id'))->where('company_id', $cid)->where('activo', true)->first();
        $sucursal = $pos ? Sucursal::where('_id', $pos->sucursal_id)->where('company_id', $cid)->where('activo', true)->first() : null;
        $company = $sucursal ? Company::find($cid) : null;

        if (! $company) {
            return response()->json(['message' => 'Punto de venta no válido'], 403);
        }
        if (! $company->onboardingCompleted()) {
            return response()->json(['message' => 'Complete la configuración inicial de la empresa.'], 409);
        }
        if (($company->ambiente ?? '00') === '01' && ! config('hacienda.allow_production')) {
            return response()->json(['message' => 'El ambiente de producción está deshabilitado en este servidor.'], 403);
        }

        $request->attributes->add(['company' => $company, 'sucursal' => $sucursal, 'pos' => $pos]);

        return $next($request);
    }
}
