<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\MhDteReception;
use App\Services\Dte\HaciendaException;
use App\Services\Dte\Invalidacion;
use Illuminate\Http\Request;

/** Evento de invalidación of a sealed DTE of the user's company. */
class InvalidacionController extends Controller
{
    public function __construct(private Invalidacion $inv) {}

    /** Build + validate the event. Nothing is signed or sent. */
    public function validate(Request $request, string $codigo)
    {
        [$r, $c, $estado] = $this->context($request, $codigo);
        if (! $estado['permitida']) {
            return response()->json(['message' => $estado['motivo_bloqueo'], 'valid' => false, 'errors' => [], 'invalidacion' => $estado], 422);
        }
        $evento = $this->inv->build($r, $c, $this->motivo($request));
        $errors = $this->inv->errors($r, $evento);

        return response()->json(['valid' => ! $errors, 'errors' => $errors, 'evento' => $evento, 'vence' => $estado['vence'], 'faltantes' => $c->faltantesEnvio()]);
    }

    public function store(Request $request, string $codigo)
    {
        [$r, $c, $estado] = $this->context($request, $codigo);
        if (! $estado['permitida']) {
            return response()->json(['message' => $estado['motivo_bloqueo'], 'invalidacion' => $estado], 422);
        }
        if ($faltantes = $c->faltantesEnvio()) {
            return response()->json([
                'message' => 'Para enviar a Hacienda complete en «Mi negocio»: '.implode(', ', $faltantes).'.',
                'tipo' => 'configuracion', 'faltantes' => $faltantes, 'ambiente' => $c->ambiente ?? '00',
            ], 422);
        }
        $evento = $this->inv->build($r, $c, $this->motivo($request));
        if ($errors = $this->inv->errors($r, $evento)) {
            return response()->json(['message' => 'El evento no cumple las reglas de Hacienda.', 'valid' => false, 'errors' => $errors], 422);
        }

        try {
            $ev = $this->inv->enviar($r, $c, $evento, (string) $request->user()->getKey());
        } catch (HaciendaException $e) {
            $status = match ($e->kind) { 'production_blocked' => 403, 'firmador', 'auth', 'demo' => 422, default => 502 };

            return response()->json([
                'message' => $e->getMessage(),
                'tipo' => in_array($e->kind, ['firmador', 'auth'], true) ? 'configuracion' : $e->kind,
                'ambiente' => $r->ambiente,
            ], $status);
        }

        return response()->json(
            $ev->only(['codigo_generacion', 'estado', 'sello_recibido', 'codigo_msg', 'descripcion_msg', 'observaciones']),
            $ev->estado === 'PROCESADO' ? 200 : 422,
        );
    }

    private function context(Request $request, string $codigo): array
    {
        $cid = $request->user()->company_id;
        $r = MhDteReception::where('company_id', $cid)->where('codigo_generacion', strtoupper($codigo))->firstOrFail();

        return [$r, Company::findOrFail($cid), $this->inv->estado($r)];
    }

    private function motivo(Request $request): array
    {
        return $request->validate([
            'tipoAnulacion' => 'required|integer|in:1,2,3',
            'motivoAnulacion' => 'nullable|string|max:200|required_if:tipoAnulacion,3',
            'codigoGeneracionR' => 'nullable|string|size:36|required_if:tipoAnulacion,1',
            'nombreResponsable' => 'required|string|max:100',
            'tipDocResponsable' => 'required|string|max:2',
            'numDocResponsable' => 'required|string|max:20',
            'nombreSolicita' => 'required|string|max:100',
            'tipDocSolicita' => 'required|string|max:2',
            'numDocSolicita' => 'required|string|max:20',
        ], [
            'motivoAnulacion.required_if' => 'Describa el motivo.',
            'codigoGeneracionR.required_if' => 'Indique el documento que reemplaza al invalidado.',
        ]);
    }
}
