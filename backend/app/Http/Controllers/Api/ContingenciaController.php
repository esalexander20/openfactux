<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Contingencia;
use App\Models\MhDteReception;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use App\Services\Dte\Catalogos;
use App\Services\Dte\ContingenciaService;
use App\Services\Dte\HaciendaException;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Contingencias of the user's company (every query scoped by the authenticated user's company_id). */
class ContingenciaController extends Controller
{
    private const CAMPOS_DOC = ['codigo_generacion', 'numero_control', 'tipo_dte', 'estado', 'sello_recibido', 'descripcion_msg', 'observaciones', 'created_at'];

    public function __construct(private ContingenciaService $svc) {}

    public function index(Request $request)
    {
        return Contingencia::where('company_id', $request->user()->company_id)->orderBy('created_at', 'desc')->limit(50)->get()
            ->map(fn (Contingencia $k) => $this->presentar($k))->values();
    }

    public function show(Request $request, string $id)
    {
        $k = $this->find($request, $id);

        return $this->presentar($k) + [
            'documentos' => $k->documentos()->get(self::CAMPOS_DOC)->map(fn (MhDteReception $d) => $d->only(self::CAMPOS_DOC))->values(),
            'responsable_sugerido' => [
                'nombreResponsable' => Str::limit((string) $request->user()->name, 100, ''), 'tipoDocResponsable' => '36',
                'numeroDocResponsable' => (string) $this->company($request)->nit,
            ],
        ];
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'punto_venta_id' => 'required|string|size:24',
            'tipo' => 'required|integer|between:1,5',
            'motivo' => 'nullable|string|max:500|required_if:tipo,5',
            'inicio' => 'nullable|date|before_or_equal:now',
        ], ['motivo.required_if' => 'Describa el motivo cuando el tipo es «Otro».', 'inicio.before_or_equal' => 'El inicio no puede ser posterior a la hora actual.']);
        $c = $this->company($request);
        $p = PuntoVenta::where('_id', $data['punto_venta_id'])->where('company_id', (string) $c->getKey())->where('activo', true)->first();
        if (! $p) {
            return response()->json(['message' => 'Punto de venta no válido'], 403);
        }

        return $this->intentar(fn () => response()->json($this->presentar($this->svc->activar($c, $p, $data, (string) $request->user()->getKey())), 201), $c);
    }

    public function cerrar(Request $request, string $id)
    {
        $k = $this->find($request, $id);
        $data = $request->validate(['fin' => 'nullable|date|before_or_equal:now'], ['fin.before_or_equal' => 'El fin no puede ser posterior a la hora actual.']);
        if (filled($data['fin'] ?? null) && Carbon::parse($data['fin'], ContingenciaService::TZ)->lessThan($k->inicio)) {
            return response()->json(['message' => 'El fin no puede ser anterior al inicio.', 'errors' => ['fin' => ['El fin no puede ser anterior al inicio.']]], 422);
        }

        return $this->intentar(fn () => $this->presentar($this->svc->cerrar($k, $data['fin'] ?? null)), $this->company($request));
    }

    /** Builds and validates the evento de contingencia against schema v4, then signs and sends it (?validar=1: only validate). */
    public function evento(Request $request, string $id)
    {
        $k = $this->find($request, $id);
        $c = $this->company($request);
        $resp = $request->validate([
            'nombreResponsable' => 'required|string|max:100',
            'tipoDocResponsable' => ['required', 'string', Catalogos::rule('CAT-022')],
            'numeroDocResponsable' => 'required|string|max:25',
        ]);
        if ($k->estado !== Contingencia::CERRADA) {
            return response()->json(['message' => 'El evento se envía cuando la contingencia está terminada y aún no tiene sello.'], 409);
        }
        $evento = $this->svc->construirEvento($k, $c, $resp);
        if ($errors = $this->svc->erroresEvento($evento)) {
            return response()->json(['message' => 'El evento no cumple el esquema de Hacienda.', 'errors' => $errors], 422);
        }
        if ($request->boolean('validar')) {
            return ['valid' => true, 'evento' => $evento];
        }

        return $this->intentar(function () use ($k, $c, $evento) {
            $k = $this->svc->enviarEvento($k, $c, $evento);

            return response()->json($this->presentar($k), $k->estado === Contingencia::EVENTO_ACEPTADO ? 200 : 422);
        }, $c);
    }

    /** Send the documents not sent yet and read the answers of the open lotes. */
    public function transmitir(Request $request, string $id)
    {
        $k = $this->find($request, $id);
        $c = $this->company($request);

        return $this->intentar(function () use ($k, $c) {
            $resultado = $this->svc->transmitir($k, $c);

            return $this->presentar($k->fresh()) + ['resultado' => $resultado];
        }, $c);
    }

    private function intentar(callable $fn, Company $c)
    {
        try {
            return $fn();
        } catch (HaciendaException $e) {
            $status = match ($e->kind) { 'production_blocked' => 403, 'contingencia' => 409, 'firmador', 'auth' => 422, default => 502 };
            $msg = $e->kind === 'unavailable' ? $e->getMessage().' Vuelva a intentarlo cuando haya conexión: la contingencia queda como está.' : $e->getMessage();

            return response()->json(['message' => $msg, 'tipo' => in_array($e->kind, ['firmador', 'auth'], true) ? 'configuracion' : $e->kind,
                'ambiente' => $c->ambiente ?? '00'], $status);
        }
    }

    private function presentar(Contingencia $k): array
    {
        $p = PuntoVenta::where('company_id', $k->company_id)->find($k->punto_venta_id);
        $s = $p ? Sucursal::where('company_id', $k->company_id)->find($p->sucursal_id) : null;
        $conteo = $k->documentos()->get(['estado'])->countBy('estado');
        $tipos = collect(Catalogos::all()['catalogos']['CAT-005']['items'] ?? []);

        return [
            'id' => (string) $k->getKey(), 'estado' => $k->estado, 'tipo' => $k->tipo,
            'tipo_texto' => $tipos->firstWhere('codigo', (string) $k->tipo)['valor'] ?? null, 'motivo' => $k->motivo,
            'inicio' => $k->inicio?->toIso8601String(), 'fin' => $k->fin?->toIso8601String(),
            'punto_venta_id' => $k->punto_venta_id, 'punto_venta' => $p && $s ? "{$s->codEstableMH}{$p->codPuntoVentaMH} · {$s->nombre} / {$p->nombre}" : null,
            'simulado' => (bool) $k->simulado, 'documentos_total' => $conteo->sum(), 'documentos_por_estado' => $conteo,
            'evento' => $k->evento ? array_diff_key((array) $k->evento, ['json' => 1]) : null, // the signed event JSON stays server-side
            'lotes' => array_values((array) ($k->lotes ?? [])), 'plazos' => $this->svc->plazos($k),
        ];
    }

    private function find(Request $request, string $id): Contingencia
    {
        abort_unless((bool) preg_match('/^[a-f0-9]{24}$/', $id), 404);

        return Contingencia::where('_id', $id)->where('company_id', $request->user()->company_id)->firstOrFail();
    }

    private function company(Request $request): Company
    {
        return Company::findOrFail($request->user()->company_id);
    }
}
