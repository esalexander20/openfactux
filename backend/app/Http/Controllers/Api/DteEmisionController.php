<?php

namespace App\Http\Controllers\Api;

use App\Models\Cotizacion;
use App\Services\Inventario;
use App\Http\Controllers\Controller;
use App\Services\Dte\DtePipeline;
use App\Services\Dte\HaciendaException;
use Illuminate\Http\Request;

class DteEmisionController extends Controller
{
    public function __construct(private DtePipeline $pipeline) {}

    /** Build + validate against Hacienda's schema and rules. No número consumed, nothing sent. */
    public function validate(Request $request, string $tipo)
    {
        [$c, $s, $p] = $this->context($request);
        $dte = $this->pipeline->build($tipo, $request->input('dte'), $c, $s, $p);
        $errors = $this->pipeline->errors($tipo, $dte, $c);

        return response()->json([
            'valid' => ! $errors, 'errors' => $errors, 'version' => DtePipeline::registry($tipo)['version'], 'dte' => $dte,
            'faltantes' => $c->faltantesEnvio(), // what is still needed to SEND (validation does not need it)
        ]);
    }

    public function emit(Request $request, string $tipo)
    {
        [$c, $s, $p] = $this->context($request);
        $input = $request->input('dte');
        if ($bloqueo = $this->bloqueo($tipo, $input, $c, $s, $p)) {
            return $bloqueo;
        }
        // Invoicing an accepted quote (all or part of it): checked before a número is used.
        $cot = null;
        if ($cotId = $request->input('cotizacion_id')) {
            if (! $c->modo_cotizaciones) {
                return response()->json(['message' => 'Las cotizaciones están desactivadas: actívelas en Empresa → Módulos opcionales.'], 409);
            }
            $cot = preg_match('/^[a-f0-9]{24}$/', (string) $cotId) ? Cotizacion::where('_id', $cotId)->where('company_id', (string) $c->getKey())->first() : null;
            if (! $cot) {
                return response()->json(['message' => 'Cotización no encontrada.'], 404);
            }
            if ($motivo = $cot->noFacturable($tipo, Cotizacion::baseSinIva((array) ($input['resumen'] ?? [])))) {
                return response()->json(['message' => $motivo], 422);
            }
        }

        try {
            $record = $this->pipeline->emit($tipo, $input, $c, $s, $p, $this->registro($request));
        } catch (HaciendaException $e) {
            return $this->falla($e, $c);
        }

        if ($record->estado === 'PROCESADO' && is_array($input['receptor'] ?? null)) {
            ClienteController::recordarReceptor((string) $c->getKey(), $tipo, $input['receptor']);
        }
        Inventario::aplicarVenta($record, (string) $request->user()->name); // only with the module on and a valid sale
        $avisoCotizacion = null;
        if ($cot && in_array($record->estado, ['PROCESADO', 'CONTINGENCIA'], true)) {
            // Amounts come from the stored document; the link is atomic (still ACEPTADA, within the subtotal).
            if ($cot->registrarFactura($record)) {
                $record->cotizacion_id = (string) $cot->getKey();
                $record->save();
            } else {
                $avisoCotizacion = "La factura es válida, pero no se enlazó a la cotización {$cot->numero}: cambió mientras se emitía (fue anulada o se facturó en paralelo).";
                \Illuminate\Support\Facades\Log::warning('quote link skipped', ['codigoGeneracion' => $record->codigo_generacion, 'cotizacion' => $cot->numero]);
            }
        }

        return response()->json($record->only([
            'codigo_generacion', 'numero_control', 'tipo_dte', 'version', 'estado', 'sello_recibido',
            'codigo_msg', 'descripcion_msg', 'observaciones', 'simulado', 'firma_simulada', 'contingencia_id',
        ]) + ['contingencia_sugerida' => $record->estado === 'PENDIENTE'] + ($avisoCotizacion ? ['aviso_cotizacion' => $avisoCotizacion] : []), // Hacienda did not answer: offer to start a contingency
            in_array($record->estado, ['PROCESADO', 'CONTINGENCIA'], true) ? 201 : ($record->estado === 'PENDIENTE' ? 202 : 422));
    }

    /** Local mode only: emit `cantidad` copies of one validated document (each with its own número and código). */
    public function emitLote(Request $request, string $tipo)
    {
        [$c, $s, $p] = $this->context($request);
        $cantidad = (int) $request->validate(['cantidad' => 'required|integer|min:1|max:20'])['cantidad'];
        if (! $c->esLocal()) {
            return response()->json(['message' => 'La emisión en lote solo está disponible en modo local (simulado).'], 409);
        }
        $input = $request->input('dte');
        if ($bloqueo = $this->bloqueo($tipo, $input, $c, $s, $p)) {
            return $bloqueo;
        }

        $resultados = [];
        try {
            for ($i = 0; $i < $cantidad; $i++) {
                $r = $this->pipeline->emit($tipo, $input, $c, $s, $p, $this->registro($request));
                Inventario::aplicarVenta($r, (string) $request->user()->name);
                $resultados[] = $r->only(['codigo_generacion', 'numero_control', 'estado', 'firma_simulada']);
            }
        } catch (HaciendaException $e) {
            return response()->json(['message' => $e->getMessage(), 'resultados' => $resultados], 422);
        }

        return response()->json(['resultados' => $resultados], 201);
    }

    /** Missing configuration or an invalid document: the response to return, or null to go ahead. */
    private function bloqueo(string $tipo, mixed $input, $c, $s, $p)
    {
        if ($faltantes = $c->faltantesEnvio()) {
            return response()->json([
                'message' => 'Para enviar a Hacienda complete en «Mi negocio»: '.implode(', ', $faltantes).'.',
                'tipo' => 'configuracion', 'faltantes' => $faltantes, 'ambiente' => $c->ambiente ?? '00',
            ], 422);
        }
        $errors = $this->pipeline->errors($tipo, $this->pipeline->build($tipo, (array) $input, $c, $s, $p), $c);

        return $errors ? response()->json(['message' => 'El documento no cumple las reglas de Hacienda.', 'valid' => false, 'errors' => $errors], 422) : null;
    }

    private function registro(Request $r): array
    {
        [$c, $s, $p] = $this->context($r);

        return ['company_id' => (string) $c->getKey(), 'sucursal_id' => (string) $s->getKey(),
            'punto_venta_id' => (string) $p->getKey(), 'user_id' => (string) $r->user()->getKey()];
    }

    private function falla(HaciendaException $e, $c)
    {
        $status = match ($e->kind) { 'production_blocked' => 403, 'contingencia' => 409, 'firmador', 'auth' => 422, default => 502 };

        return response()->json([
            'message' => $e->getMessage(),
            'tipo' => in_array($e->kind, ['firmador', 'auth'], true) ? 'configuracion' : $e->kind,
            'ambiente' => $c->ambiente ?? '00',
        ], $status);
    }

    private function context(Request $r): array
    {
        return [$r->attributes->get('company'), $r->attributes->get('sucursal'), $r->attributes->get('pos')];
    }
}
