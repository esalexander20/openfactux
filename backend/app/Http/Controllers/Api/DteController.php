<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MhDteReception;
use Illuminate\Http\Request;

class DteController extends Controller
{
    private const LIST_FIELDS = ['codigo_generacion', 'numero_control', 'tipo_dte', 'version', 'ambiente', 'estado', 'fh_procesamiento', 'sello_recibido', 'sello_recepcion', 'codigo_msg', 'descripcion_msg', 'punto_venta_id', 'sucursal_id', 'created_at', 'invalidado', 'simulado', 'contingencia_id', 'cotizacion_id'];

    public function index(Request $request)
    {
        $f = $request->validate([
            'tipo_dte' => 'nullable|in:01,03,05,06,07,11,14,15',
            'estado' => 'nullable|in:PROCESADO,RECHAZADO,PENDIENTE,ERROR,ACEPTADO,CONTINGENCIA,ENVIADO_LOTE',
            'punto_venta_id' => 'nullable|string|size:24',
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date',
        ]);

        return MhDteReception::where('company_id', $request->user()->company_id)
            ->when($f['tipo_dte'] ?? null, fn ($q, $v) => $q->where('tipo_dte', $v))
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($f['punto_venta_id'] ?? null, fn ($q, $v) => $q->where('punto_venta_id', $v))
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', \Carbon\Carbon::parse($v)->startOfDay()))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', \Carbon\Carbon::parse($v)->endOfDay()))
            ->orderBy('created_at', 'desc')
            ->paginate(25, self::LIST_FIELDS);
    }

    /** Dashboard numbers for the current month (El Salvador time). */
    public function resumen(Request $request)
    {
        $cid = $request->user()->company_id;
        $desde = now('America/El_Salvador')->startOfMonth()->utc();
        $mes = MhDteReception::where('company_id', $cid)->where('created_at', '>=', $desde)->get(['estado', 'sucursal_id', 'dte_json', 'tipo_dte', 'invalidado']);
        $ok = $mes->where('estado', 'PROCESADO')->reject(fn ($r) => (bool) $r->invalidado);
        $total = fn ($rows) => round($rows->sum(fn ($r) => (float) ($r->dte_json['resumen']['totalPagar'] ?? $r->dte_json['resumen']['montoTotalOperacion'] ?? 0)), 2);

        return [
            'mes' => ['documentos' => $ok->count(), 'facturado' => $total($ok), 'rechazados' => $mes->where('estado', 'RECHAZADO')->count(), 'pendientes' => $mes->where('estado', 'PENDIENTE')->count()],
            'por_sucursal' => $ok->groupBy('sucursal_id')->map(fn ($rows, $sid) => ['sucursal_id' => $sid, 'documentos' => $rows->count(), 'facturado' => $total($rows)])->values(),
            'clientes_activos' => \App\Models\Cliente::where('company_id', $cid)->where('activo', '!=', false)->count(),
            'top_clientes' => \App\Models\Cliente::where('company_id', $cid)->where('activo', '!=', false)->orderBy('usos', 'desc')->limit(5)->get(['nombre', 'usos', 'ultimo_uso', 'nit', 'numDocumento']),
        ];
    }

    /** Printable PDF of a stored document (any role of the same company). */
    public function pdf(Request $request, string $codigo, \App\Services\Dte\RepresentacionGrafica $grafica)
    {
        $dte = MhDteReception::where('company_id', $request->user()->company_id)
            ->where('codigo_generacion', strtoupper($codigo))->firstOrFail();
        abort_unless(is_array($dte->dte_json), 404, 'Documento sin contenido para representar.');

        return response($grafica->pdf($dte), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="DTE-'.$dte->codigo_generacion.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The JSON the client receives (DTE + firmaElectronica + selloRecibido), as a download. */
    public function json(Request $request, string $codigo)
    {
        $dte = $this->find($request, $codigo);
        $json = $dte->jsonReceptor();
        abort_unless($json !== null, 404, 'Este documento no tiene un archivo válido para entregar al cliente.');

        return response()->json($json, 200, [
            'Content-Disposition' => 'attachment; filename="'.$dte->codigo_generacion.'.json"',
            'Cache-Control' => 'private, no-store',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Emails the PDF and the JSON to the receptor (or to the address given). */
    public function enviar(Request $request, string $codigo, \App\Services\Dte\RepresentacionGrafica $grafica)
    {
        $data = $request->validate(['correo' => 'nullable|email:rfc|max:100']);
        $dte = $this->find($request, $codigo);
        $json = $dte->jsonReceptor();
        if ($json === null) {
            return response()->json(['message' => 'Solo se envían documentos procesados por Hacienda (o emitidos en contingencia) y no invalidados.'], 422);
        }
        $correo = $data['correo'] ?? (($json['receptor'] ?? $json['sujetoExcluido'] ?? [])['correo'] ?? null);
        if (! filled($correo)) {
            return response()->json(['message' => 'El cliente no tiene correo: escriba uno.', 'errors' => ['correo' => ['Escriba el correo del cliente.']]], 422);
        }
        if (config('mail.default') === 'log') {
            return response()->json(['tipo' => 'configuracion', 'message' => 'El servidor no tiene correo saliente configurado (variables MAIL_* del backend). Mientras tanto, descargue el PDF y el JSON y envíelos usted.'], 422);
        }

        $company = \App\Models\Company::findOrFail($dte->company_id);
        try {
            \Illuminate\Support\Facades\Mail::to($correo)->send(new \App\Mail\DocumentoDte($dte, $company, $json, $grafica->pdf($dte)));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('DTE email failed', ['codigo_generacion' => $dte->codigo_generacion, 'error' => class_basename($e)]);

            return response()->json(['message' => 'No se pudo enviar el correo. Revise la configuración de correo del servidor o intente más tarde.'], 502);
        }
        $envio = ['correo' => $correo, 'fecha' => now()->toIso8601String(), 'user_id' => (string) $request->user()->getKey()];
        $dte->push('envios', [$envio]);

        return response()->json(['message' => "Enviado a $correo", 'envio' => $envio]);
    }

    private function find(Request $request, string $codigo): MhDteReception
    {
        return MhDteReception::where('company_id', $request->user()->company_id)
            ->where('codigo_generacion', strtoupper($codigo))->firstOrFail();
    }

    public function show(Request $request, string $codigo, \App\Services\Dte\Invalidacion $inv)
    {
        $dte = MhDteReception::where('company_id', $request->user()->company_id)
            ->where('codigo_generacion', strtoupper($codigo))->firstOrFail();
        $evento = $dte->invalidacion_codigo ? \App\Models\DteEvento::where('codigo_generacion', $dte->invalidacion_codigo)->first() : null;

        return $dte->only([...self::LIST_FIELDS, 'observaciones', 'invalidado_en', 'demo', 'firma_simulada', 'envios']) + [
            'entregable' => $dte->jsonReceptor() !== null,
            'signed_dte' => $dte->signed_dte,
            'documento' => $dte->dte_json ?? $this->decode($dte->signed_dte),
            'invalidacion' => $inv->estado($dte) + [
                'sugerencias' => $inv->sugerencias($dte, \App\Models\Company::findOrFail($dte->company_id), (string) $request->user()->name),
                'evento' => $evento?->only(['codigo_generacion', 'estado', 'sello_recibido', 'fh_procesamiento', 'evento_json']),
            ],
        ];
    }

    private function decode(mixed $jwt): ?array
    {
        $parts = is_string($jwt) ? explode('.', $jwt) : [];
        if (count($parts) !== 3) {
            return null;
        }

        return json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    }
}
