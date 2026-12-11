<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Cotizacion;
use App\Services\Dte\Catalogos;
use App\Services\Dte\HaciendaException;
use App\Services\Dte\HaciendaLocal;
use App\Services\MHService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Quotes of the company (optional module `modo_cotizaciones`). See App\Models\Cotizacion for the lifecycle. */
class CotizacionController extends Controller
{
    public function index(Request $request)
    {
        $this->modulo($request);
        $f = $request->validate(['estado' => 'nullable|in:BORRADOR,POR_APROBAR,APROBADA,ENVIADA,ACEPTADA,FACTURADA,RECHAZADA,ANULADA,REEMPLAZADA', 'q' => 'nullable|string|max:50']);

        $page = Cotizacion::where('company_id', $request->user()->company_id)
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($f['q'] ?? null, function ($query, $t) {
                $re = '/'.preg_quote($t, '/').'/i';
                $query->where(fn ($w) => $w->orWhere('numero', 'regexp', $re)->orWhere('titulo', 'regexp', $re)->orWhere('cliente.nombre', 'regexp', $re));
            })
            ->orderBy('created_at', 'desc')->paginate(25);
        $page->getCollection()->transform(fn (Cotizacion $cot) => $this->presentar($cot));

        return $page;
    }

    public function show(Request $request, string $id)
    {
        return $this->presentar($this->find($request, $id));
    }

    public function store(Request $request)
    {
        $c = $this->modulo($request);
        $data = $this->validar($request);
        $q = new Cotizacion($data);
        $q->company_id = (string) $c->getKey();
        $q->numero = $c->nextCotizacion((int) now('America/El_Salvador')->format('Y'));
        $q->version = 1;
        $q->estado = Cotizacion::BORRADOR;
        $q->totales = Cotizacion::calcularTotales($data['items'], ($data['cliente']['tipo'] ?? null) === 'extranjero');
        $q->creado_por = $this->quien($request);
        $q->facturas = [];
        $q->save();
        $request->attributes->set('bitacora.detalle', $q->numero.' · $'.number_format($q->totales['total'], 2));

        return response()->json($this->presentar($q), 201);
    }

    public function update(Request $request, string $id)
    {
        $q = $this->find($request, $id);
        if (! in_array($q->estado, Cotizacion::EDITABLES, true)) {
            return response()->json(['message' => 'La cotización ya fue aprobada o enviada y no se puede editar: cree una nueva versión.'], 409);
        }
        $data = $this->validar($request);
        $campos = array_intersect_key($data, array_flip($q->getFillable())) + array_fill_keys($q->getFillable(), null);
        // an edit after asking for approval needs a new approval
        $this->o409($q->cambiarSi($campos + ['totales' => Cotizacion::calcularTotales($data['items'], ($data['cliente']['tipo'] ?? null) === 'extranjero'), 'estado' => Cotizacion::BORRADOR]));

        return $this->presentar($q);
    }

    /** Emisor asks an admin to approve it. */
    public function solicitar(Request $request, string $id)
    {
        $q = $this->enEstado($request, $id, [Cotizacion::BORRADOR]);
        $this->o409($q->cambiarSi(['estado' => Cotizacion::POR_APROBAR]));

        return $this->presentar($q);
    }

    public function aprobar(Request $request, string $id)
    {
        $q = $this->enEstado($request, $id, [Cotizacion::BORRADOR, Cotizacion::POR_APROBAR]);
        $this->o409($q->cambiarSi(['estado' => Cotizacion::APROBADA, 'aprobado_por' => $this->quien($request) + ['fecha' => now()->toIso8601String()]]));

        return $this->presentar($q);
    }

    public function devolver(Request $request, string $id)
    {
        $data = $request->validate(['comentario' => 'required|string|max:500']);
        $q = $this->enEstado($request, $id, [Cotizacion::POR_APROBAR, Cotizacion::APROBADA]);
        $this->o409($q->cambiarSi(['estado' => Cotizacion::BORRADOR,
            'devolucion' => ['comentario' => $data['comentario'], 'fecha' => now()->toIso8601String()] + $this->quien($request)], ['aprobado_por']));
        $request->attributes->set('bitacora.detalle', $data['comentario']);

        return $this->presentar($q);
    }

    /**
     * Freezes the quote: hash of the exact content + seal (JWS) with the company's certificate through the firmador,
     * and a private link for the client. An admin sending a draft approves it at the same time.
     */
    public function enviar(Request $request, string $id)
    {
        $c = $this->modulo($request);
        $q = $this->find($request, $id);
        $admin = $request->user()->role === 'admin';
        if (! ($q->estado === Cotizacion::APROBADA || ($admin && in_array($q->estado, Cotizacion::EDITABLES, true)))) {
            return response()->json(['message' => $q->estado === Cotizacion::POR_APROBAR || $q->estado === Cotizacion::BORRADOR
                ? 'Un administrador debe aprobar la cotización antes de enviarla.' : 'Esta cotización ya fue enviada.'], 409);
        }
        if ($q->valida_hasta < now('America/El_Salvador')->format('Y-m-d')) {
            return response()->json(['message' => 'La fecha de validez ya pasó: cámbiela antes de enviar.'], 422);
        }
        $contenido = $q->contenidoParaSellar($c);
        $hash = Cotizacion::hash($contenido);
        $firmador = $c->esLocal() ? app(HaciendaLocal::class) : app(MHService::class);
        try {
            $jws = $firmador->sign((string) $c->nit, (string) $c->password_pri, ['tipo' => 'COTIZACION', 'hash' => $hash, 'cotizacion' => $contenido], $c->ambiente ?? '00');
        } catch (HaciendaException $e) {
            return response()->json(['tipo' => 'configuracion', 'message' => 'No se pudo sellar la cotización con su certificado: '.$e->getMessage()], 422);
        }

        $token = bin2hex(random_bytes(32));
        // Compare-and-set: a double click seals once; the second one gets 409.
        $this->o409($q->cambiarSi([
            'contenido' => $contenido, 'sello' => ['hash_sha256' => $hash, 'jws' => $jws, 'firma_simulada' => $firmador instanceof HaciendaLocal && $firmador->firmaSimulada],
            'token_hash' => hash('sha256', $token), 'token_expira' => $this->expira($q), 'estado' => Cotizacion::ENVIADA, 'enviada_en' => now()->toIso8601String(),
            'aprobado_por' => $q->aprobado_por ?: $this->quien($request) + ['fecha' => now()->toIso8601String()],
        ]));

        $enlace = self::enlace($token);
        $correo = $q->cliente['correo'] ?? null;
        $enviado = false;
        if ($correo && config('mail.default') !== 'log') {
            try {
                Mail::to($correo)->send(new \App\Mail\CotizacionEnviada($q, $c, $enlace, self::renderPdf($q, $c)));
                $enviado = true;
            } catch (\Throwable $e) {
                Log::warning('quote email failed', ['numero' => $q->numero, 'error' => class_basename($e)]);
            }
        }
        $request->attributes->set('bitacora.detalle', "{$q->numero} v{$q->version} · sello ".substr($hash, 0, 12).($enviado ? ' · correo enviado' : ''));

        // The raw link is answered only now (and when regenerated); only its hash is stored.
        return $this->presentar($q) + ['enlace' => $enlace, 'correo_enviado' => $enviado];
    }

    /** A new private link (the previous one stops working), e.g. if it was lost. */
    public function enlaceNuevo(Request $request, string $id)
    {
        $q = $this->enEstado($request, $id, [Cotizacion::ENVIADA, Cotizacion::ACEPTADA, Cotizacion::FACTURADA]);
        $token = bin2hex(random_bytes(32));
        $this->o409($q->cambiarSi(['token_hash' => hash('sha256', $token), 'token_expira' => $this->expira($q)]));

        return $this->presentar($q) + ['enlace' => self::enlace($token)];
    }

    /** Approval that reached the company another way (email, WhatsApp, signed paper): recorded with a note. */
    public function registrarAceptacion(Request $request, string $id)
    {
        $data = $request->validate(['nombre' => 'required|string|max:150', 'documento' => 'nullable|string|max:30', 'nota' => 'required|string|min:5|max:500']);
        $q = $this->enEstado($request, $id, [Cotizacion::ENVIADA]);
        if ($q->vencida()) {
            return response()->json(['message' => 'La cotización venció: cree una nueva versión con otra fecha.'], 409);
        }
        // Atomic against the client answering through the link at the same moment: only the first answer stays.
        $this->o409($q->cambiarSi(['estado' => Cotizacion::ACEPTADA, 'aceptacion' => ['via' => 'registrada', 'nombre' => $data['nombre'],
            'documento' => $data['documento'] ?? null, 'nota' => $data['nota'], 'fecha' => now()->toIso8601String(), 'ip' => $request->ip(),
            'hash_aceptado' => $q->sello['hash_sha256'], 'registrado_por' => $this->quien($request)]]));
        $request->attributes->set('bitacora.detalle', "{$q->numero} · aceptó {$data['nombre']} · {$data['nota']}");

        return $this->presentar($q);
    }

    public function anular(Request $request, string $id)
    {
        $data = $request->validate(['motivo' => 'required|string|max:300']);
        $q = $this->find($request, $id);
        if ($q->facturas || in_array($q->estado, [Cotizacion::ANULADA, Cotizacion::REEMPLAZADA, Cotizacion::FACTURADA], true)) {
            return response()->json(['message' => 'No se puede anular: ya tiene facturas o ya fue cerrada.'], 409);
        }
        // Atomic: fails if the client accepted or an invoice was linked since it was read.
        $this->o409($q->cambiarSi(['estado' => Cotizacion::ANULADA, 'anulacion' => ['motivo' => $data['motivo'], 'fecha' => now()->toIso8601String()] + $this->quien($request)],
            ['token_hash', 'token_expira']));
        $request->attributes->set('bitacora.detalle', "{$q->numero} · {$data['motivo']}");

        return $this->presentar($q);
    }

    /** A sent quote is never edited: copy it to a new draft version; the old one stops being valid. */
    public function nuevaVersion(Request $request, string $id)
    {
        $vieja = $this->enEstado($request, $id, [Cotizacion::APROBADA, Cotizacion::ENVIADA, Cotizacion::ACEPTADA, Cotizacion::RECHAZADA]);
        if ($vieja->facturas) {
            return response()->json(['message' => 'Ya tiene facturas: no se puede reemplazar. Cree una cotización nueva para el trabajo adicional.'], 409);
        }
        // Retire the old one first (atomic: not if the client answered or an invoice arrived meanwhile), then copy it.
        $this->o409($vieja->cambiarSi(['estado' => Cotizacion::REEMPLAZADA], ['token_hash', 'token_expira']));
        $q = new Cotizacion($vieja->only($vieja->getFillable()));
        $q->forceFill(['company_id' => $vieja->company_id, 'numero' => $vieja->numero, 'version' => (int) $vieja->version + 1, 'reemplaza_id' => (string) $vieja->getKey(),
            'estado' => Cotizacion::BORRADOR, 'totales' => $vieja->totales, 'creado_por' => $this->quien($request), 'facturas' => []])->save();
        $vieja->reemplazada_por = (string) $q->getKey();
        $vieja->save();
        $request->attributes->set('bitacora.detalle', "{$q->numero} v{$q->version}");

        return response()->json($this->presentar($q), 201);
    }

    public function pdf(Request $request, string $id)
    {
        $q = $this->find($request, $id);

        return response(self::renderPdf($q, Company::findOrFail($q->company_id)), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$q->numero.'-v'.$q->version.'.pdf"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The PDF shows the sealed content once sent (what the client accepts), the draft before. */
    public static function renderPdf(Cotizacion $q, Company $c): string
    {
        $doc = $q->contenido ?? $q->contenidoParaSellar($c);
        $html = view('cotizacion.pdf', ['q' => $q, 'doc' => $doc, 'estado' => $q->estadoVisible()])->render();
        $options = new Options();
        $options->setIsRemoteEnabled(false); // never fetch remote resources while rendering
        $options->setIsPhpEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('letter');
        $pdf->render();

        return $pdf->output();
    }

    public static function enlace(string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/c/'.$token;
    }

    private function presentar(Cotizacion $q): array
    {
        return $q->toArray() + [
            'estado_visible' => $q->estadoVisible(), 'facturado' => $q->facturado(), 'pendiente' => $q->pendiente(), // both without IVA
        ];
    }

    private function rules(): array
    {
        $hoy = now('America/El_Salvador')->format('Y-m-d');

        return [
            'cliente_id' => 'nullable|regex:/^[a-f0-9]{24}$/',
            'cliente' => 'required|array',
            'cliente.nombre' => 'required|string|max:250',
            'cliente.tipo' => 'required|in:consumidor,contribuyente,extranjero',
            'cliente.nit' => ['nullable', 'regex:/^(\d{9}|\d{14})$/'], // array form: the | inside the regex
            'cliente.nrc' => 'nullable|regex:/^\d{1,8}$/',
            'cliente.tipoDocumento' => ['nullable', 'string', Catalogos::rule('CAT-022')],
            'cliente.numDocumento' => 'nullable|string|max:25',
            'cliente.correo' => 'nullable|email|max:100',
            'cliente.telefono' => 'nullable|string|max:30',
            'titulo' => 'required|string|max:200',
            'alcance' => 'nullable|string|max:5000',
            'items' => 'required|array|min:1|max:100',
            'items.*.descripcion' => 'required|string|max:1000',
            'items.*.codigo' => 'nullable|string|max:25',
            'items.*.cantidad' => 'required|numeric|gt:0|max:99999999',
            'items.*.precioUni' => 'required|numeric|min:0|max:99999999',
            'items.*.montoDescu' => 'nullable|numeric|min:0',
            'items.*.tipoItem' => ['required', 'integer', Catalogos::rule('CAT-011')],
            'items.*.uniMedida' => ['required', 'integer', Catalogos::rule('CAT-014')],
            'condiciones' => 'nullable|string|max:2000',
            'valida_hasta' => "required|date_format:Y-m-d|after_or_equal:$hoy|before:".now('America/El_Salvador')->addYear()->format('Y-m-d'),
        ];
    }

    /** Rules + a discount never larger than its line (else the sealed total could be negative). */
    private function validar(Request $request): array
    {
        $data = $request->validate($this->rules());
        foreach ($data['items'] as $k => $i) {
            if ((float) ($i['montoDescu'] ?? 0) > round((float) $i['cantidad'] * (float) $i['precioUni'], 2)) {
                throw \Illuminate\Validation\ValidationException::withMessages(["items.$k.montoDescu" => 'El descuento no puede ser mayor que el valor de la línea.']);
            }
        }

        return $data;
    }

    private function o409(bool $hecho): void
    {
        abort_unless($hecho, 409, 'La cotización cambió mientras tanto (por ejemplo, el cliente ya respondió). Recargue la página.');
    }

    private function expira(Cotizacion $q): string
    {
        return \Carbon\Carbon::parse($q->valida_hasta, 'America/El_Salvador')->addDays(30)->endOfDay()->toIso8601String();
    }

    private function modulo(Request $request): Company
    {
        $c = Company::findOrFail($request->user()->company_id);
        abort_unless((bool) $c->modo_cotizaciones, 409, 'Las cotizaciones están desactivadas: actívelas en Empresa → Módulos opcionales.');

        return $c;
    }

    private function quien(Request $request): array
    {
        return ['user_id' => (string) $request->user()->getKey(), 'nombre' => (string) $request->user()->name];
    }

    private function enEstado(Request $request, string $id, array $estados): Cotizacion
    {
        $q = $this->find($request, $id);
        abort_unless(in_array($q->estado, $estados, true), 409, 'Esta acción no aplica a una cotización en estado '.$q->estadoVisible().'.');

        return $q;
    }

    /** Every action on an existing quote goes through here, so the module switch (409 when off) covers them all. */
    private function find(Request $request, string $id): Cotizacion
    {
        $this->modulo($request);
        abort_unless(preg_match('/^[a-f0-9]{24}$/', $id), 404);

        return Cotizacion::where('_id', $id)->where('company_id', $request->user()->company_id)->firstOrFail();
    }
}
