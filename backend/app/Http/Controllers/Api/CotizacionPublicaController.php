<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use App\Models\Company;
use App\Models\Cotizacion;
use Illuminate\Http\Request;

/**
 * The client's side, without login, by the private link token (only its SHA-256 is stored).
 * Acceptance is a simple electronic signature: name + document, date, IP, browser and the hash of the exact
 * sealed content the client saw. It can happen once, only while the quote is sent and not expired.
 */
class CotizacionPublicaController extends Controller
{
    public function show(string $token)
    {
        $q = $this->find($token);

        return [
            'documento' => $q->contenido, 'estado' => $q->estadoVisible(), 'hash' => $q->sello['hash_sha256'] ?? null,
            'firma_simulada' => (bool) ($q->sello['firma_simulada'] ?? false),
            'aceptacion' => isset($q->aceptacion) ? ['nombre' => $q->aceptacion['nombre'], 'fecha' => $q->aceptacion['fecha'], 'via' => $q->aceptacion['via']] : null,
            'rechazo' => isset($q->rechazo) ? ['fecha' => $q->rechazo['fecha']] : null,
        ];
    }

    public function pdf(string $token)
    {
        $q = $this->find($token);

        return response(CotizacionController::renderPdf($q, Company::findOrFail($q->company_id)), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$q->numero.'-v'.$q->version.'.pdf"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function aceptar(Request $request, string $token)
    {
        $data = $request->validate([
            'nombre' => 'required|string|min:3|max:150', 'documento' => 'required|string|min:5|max:30',
            'acepto' => 'accepted', 'hash' => 'required|string|size:64',
        ]);
        $q = $this->abierta($token);
        // The client signs what they saw: if the content they loaded is not the sealed one, refuse.
        if (! hash_equals((string) $q->sello['hash_sha256'], $data['hash'])) {
            return response()->json(['message' => 'El documento que está viendo no coincide con el sellado. Recargue la página.'], 409);
        }
        $aceptacion = ['via' => 'enlace', 'nombre' => trim($data['nombre']), 'documento' => trim($data['documento']), 'fecha' => now()->toIso8601String(),
            'ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 300), 'hash_aceptado' => $data['hash']];
        $this->responder($q, ['estado' => Cotizacion::ACEPTADA, 'aceptacion' => $aceptacion]);
        $q->aceptacion = $aceptacion;
        Bitacora::registrarExterno((string) $q->company_id, trim($data['nombre']), 'cotizacion.aceptar', 'El cliente aceptó y firmó la cotización',
            "{$q->numero} v{$q->version} · documento {$q->aceptacion['documento']}", ['tipo' => 'cotizacion', 'id' => (string) $q->getKey(), 'ref' => $q->numero], $request);

        return $this->show($token);
    }

    public function rechazar(Request $request, string $token)
    {
        $data = $request->validate(['motivo' => 'required|string|min:3|max:500']);
        $q = $this->abierta($token);
        $q->rechazo = ['motivo' => trim($data['motivo']), 'fecha' => now()->toIso8601String(), 'ip' => $request->ip()];
        $this->responder($q, ['estado' => Cotizacion::RECHAZADA, 'rechazo' => $q->rechazo]);
        Bitacora::registrarExterno((string) $q->company_id, (string) ($q->cliente['nombre'] ?? 'Cliente'), 'cotizacion.rechazar', 'El cliente rechazó la cotización',
            "{$q->numero} · {$q->rechazo['motivo']}", ['tipo' => 'cotizacion', 'id' => (string) $q->getKey(), 'ref' => $q->numero], $request);

        return $this->show($token);
    }

    /** Atomic: only the first answer wins (two clicks, or the company recording an approval at the same moment). */
    private function responder(Cotizacion $q, array $cambios): void
    {
        abort_unless($q->cambiarSi($cambios), 409, 'Esta cotización ya fue respondida.');
    }

    /** Only a sent, unexpired quote can be accepted or rejected, and only once. */
    private function abierta(string $token): Cotizacion
    {
        $q = $this->find($token);
        abort_if($q->estado !== Cotizacion::ENVIADA, 409, 'Esta cotización ya fue respondida.');
        abort_if($q->vencida(), 409, 'Esta cotización venció. Pida una nueva a quien se la envió.');

        return $q;
    }

    private function find(string $token): Cotizacion
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $token), 404);
        $q = Cotizacion::where('token_hash', hash('sha256', $token))->first();
        abort_unless($q && $q->token_expira && now()->lt(\Carbon\Carbon::parse($q->token_expira)), 404, 'Enlace no válido o vencido.');
        // Module switched off by the company: its links stop working too (same answer as an unknown link).
        abort_unless((bool) Company::where('_id', $q->company_id)->value('modo_cotizaciones'), 404, 'Enlace no válido o vencido.');

        return $q;
    }
}
