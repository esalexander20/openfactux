<?php

namespace App\Services\Dte;

use App\Http\Controllers\Api\ClienteController;
use App\Models\Company;
use App\Models\Contingencia;
use App\Models\MhDteReception;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use App\Services\MHService;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Contingencia (Normativa v2.0 §13.2): activate → emit offline (DtePipeline) → close → evento de contingencia (schema v4,
 * POST /fesv/contingencia, within 24 h of the end) → transmit the documents (lotes of ≤100 to /fesv/recepcionlote, or one by
 * one to recepciondte, within 72 h of the event's seal) → each document gets its own seal.
 */
class ContingenciaService
{
    public const TZ = 'America/El_Salvador';

    public function __construct(private SchemaValidator $schema, private MHService $mh, private DtePipeline $pipeline) {}

    public function activar(Company $c, PuntoVenta $p, array $data, string $userId): Contingencia
    {
        MHService::assertAmbienteAllowed($c->ambiente ?? '00');
        if (Contingencia::activa((string) $c->getKey(), (string) $p->getKey())) {
            throw new HaciendaException('contingencia', 'Este punto de venta ya está en contingencia.');
        }

        return Contingencia::create([
            'company_id' => (string) $c->getKey(), 'sucursal_id' => (string) $p->sucursal_id, 'punto_venta_id' => (string) $p->getKey(),
            'user_id' => $userId, 'ambiente' => $c->ambiente ?? '00', 'simulado' => $c->esLocal(),
            'tipo' => (int) $data['tipo'], 'motivo' => filled($data['motivo'] ?? null) ? trim($data['motivo']) : null,
            'inicio' => filled($data['inicio'] ?? null) ? Carbon::parse($data['inicio'], self::TZ) : now(),
            'fin' => null, 'estado' => Contingencia::ACTIVA, 'evento' => null, 'lotes' => [],
        ]);
    }

    /** The failure ended: from now on the punto de venta sends normally; the event is due within 24 h. */
    public function cerrar(Contingencia $k, ?string $fin): Contingencia
    {
        if ($k->estado !== Contingencia::ACTIVA) {
            throw new HaciendaException('contingencia', 'La contingencia ya fue terminada.');
        }
        $k->fin = filled($fin) ? Carbon::parse($fin, self::TZ) : now();
        $k->estado = $k->documentos()->exists() ? Contingencia::CERRADA : Contingencia::COMPLETADA; // nothing issued: nothing to report
        $k->save();

        return $k;
    }

    /** Evento de contingencia (schema v4) listing every document issued during it. */
    public function construirEvento(Contingencia $k, Company $c, array $responsable): array
    {
        $s = Sucursal::where('company_id', $k->company_id)->find($k->sucursal_id);
        $p = PuntoVenta::where('company_id', $k->company_id)->find($k->punto_venta_id);
        $ini = $k->inicio->copy()->tz(self::TZ);
        $fin = $k->fin->copy()->tz(self::TZ);
        $now = Carbon::now(self::TZ);

        return [
            'identificacion' => [
                'version' => (int) config('hacienda.eventos.contingencia.version'), 'ambiente' => (string) $k->ambiente,
                'codigoGeneracion' => strtoupper((string) Str::uuid()),
                'fTransmision' => $now->format('Y-m-d'), 'hTransmision' => $now->format('H:i:s'),
            ],
            'emisor' => [
                'nit' => (string) $c->nit, 'nombre' => (string) $c->nombre,
                'nombreResponsable' => trim((string) $responsable['nombreResponsable']),
                'tipoDocResponsable' => (string) $responsable['tipoDocResponsable'],
                'numeroDocResponsable' => trim((string) $responsable['numeroDocResponsable']),
                'tipoEstablecimiento' => (string) $s?->tipoEstablecimiento,
                'codEstableMH' => $s?->codEstableMH, 'codPuntoVentaMH' => $p?->codPuntoVentaMH,
                'telefono' => (string) ($s?->telefono ?: $c->telefono), 'correo' => (string) ($s?->correo ?: $c->correo),
            ],
            'detalleDTE' => $k->documentos()->get()->values()
                ->map(fn (MhDteReception $d, int $i) => ['noItem' => $i + 1, 'tipoDoc' => (string) $d->tipo_dte, 'codigoGeneracion' => (string) $d->codigo_generacion])
                ->all(),
            'motivo' => [
                'fInicio' => $ini->format('Y-m-d'), 'fFin' => $fin->format('Y-m-d'),
                'hInicio' => $ini->format('H:i:s'), 'hFin' => $fin->format('H:i:s'),
                'tipoContingencia' => (int) $k->tipo, 'motivoContingencia' => $k->motivo ?: null,
            ],
        ];
    }

    /** @return list<array{path:string,message:string}> */
    public function erroresEvento(array $evento): array
    {
        $errors = $this->schema->errors($evento, config('hacienda.eventos.contingencia.schema'));
        if (! Catalogos::has('CAT-022', $evento['emisor']['tipoDocResponsable'])) {
            $errors[] = ['path' => '/emisor/tipoDocResponsable', 'message' => 'Tipo de documento no está en el catálogo CAT-022.'];
        }
        if ($evento['motivo']['tipoContingencia'] === 5 && $evento['motivo']['motivoContingencia'] === null) {
            $errors[] = ['path' => '/motivo/motivoContingencia', 'message' => 'Describa el motivo cuando el tipo es «Otro».'];
        }

        return $errors;
    }

    /** Sign and send a validated event. Accepted (RECIBIDO/PROCESADO + sello) → EVENTO_ACEPTADO; otherwise it stays CERRADA. */
    public function enviarEvento(Contingencia $k, Company $c, array $evento): Contingencia
    {
        if ($k->estado !== Contingencia::CERRADA) {
            throw new HaciendaException('contingencia', 'El evento solo se envía cuando la contingencia está terminada y sin evento aceptado.');
        }
        $mh = $this->servicio($c, $k);
        $jws = $mh->sign((string) $c->nit, (string) $c->password_pri, $evento, (string) $k->ambiente);
        $primero = $evento['detalleDTE'][0]['tipoDoc'] ?? '01'; // [unverified] tipoDte of the envelope when the event mixes types

        try {
            $res = $mh->contingencia(
                ['ambiente' => $k->ambiente, 'idEnvio' => $c->nextEventoId(), 'version' => $evento['identificacion']['version'], 'tipoDte' => $primero, 'documento' => $jws],
                (string) $c->mh_user, (string) $c->mh_password,
            );
        } catch (HaciendaException $e) {
            $k->evento = ['estado' => 'PENDIENTE', 'mensaje' => $e->getMessage(), 'codigo_generacion' => $evento['identificacion']['codigoGeneracion'], 'json' => $evento];
            $k->save();
            throw $e;
        }

        $body = (array) $res->json();
        $ok = in_array($body['estado'] ?? null, ['RECIBIDO', 'PROCESADO'], true) && ! empty($body['selloRecibido']);
        $k->evento = [
            'estado' => $ok ? 'ACEPTADO' : 'RECHAZADO', 'codigo_generacion' => $evento['identificacion']['codigoGeneracion'],
            'sello' => $ok ? $body['selloRecibido'] : null, 'fh' => now()->toIso8601String(),
            'mensaje' => $body['descripcionMsg'] ?? $body['mensaje'] ?? null, 'observaciones' => array_values((array) ($body['observaciones'] ?? [])),
            'json' => $evento,
        ];
        if ($ok) {
            $k->estado = Contingencia::EVENTO_ACEPTADO;
        }
        $k->save();

        return $k;
    }

    /**
     * Send the documents not sent yet, then read the answer of every open lote. Safe to call again: a document is only sent
     * once per lote, and stored seals are never overwritten (DtePipeline::classify).
     *
     * @return array{enviados:int, respondidos:int, avisos:list<string>}
     */
    public function transmitir(Contingencia $k, Company $c): array
    {
        if ($k->estado !== Contingencia::EVENTO_ACEPTADO) {
            throw new HaciendaException('contingencia', 'Primero envíe el evento de contingencia y espere su sello.');
        }
        $mh = $this->servicio($c, $k);
        $avisos = [];
        $enviados = 0;
        $pendientes = $k->documentos()->where('estado', 'CONTINGENCIA')->get();

        if (config('hacienda.contingencia.envio') === 'individual' && ! $mh instanceof HaciendaLocal) {
            foreach ($pendientes as $d) {
                $res = $mh->send(['ambiente' => $d->ambiente, 'idEnvio' => $d->id_envio, 'version' => $d->version, 'tipoDte' => $d->tipo_dte, 'documento' => $d->signed_dte],
                    (string) $c->mh_user, (string) $c->mh_password);
                $this->recordar($this->pipeline->classify($d, $res->status(), (array) $res->json()));
                $enviados++;
            }
        } else {
            $lotes = (array) ($k->lotes ?? []);
            foreach ($pendientes->groupBy('tipo_dte') as $tipo => $docs) {
                foreach ($docs->chunk((int) config('hacienda.contingencia.lote_max')) as $grupo) {
                    $idEnvio = strtoupper((string) Str::uuid());
                    $res = $mh->enviarLote([
                        'ambiente' => $k->ambiente, 'idEnvio' => $idEnvio, 'version' => (int) config('hacienda.contingencia.lote_version'),
                        'nitEmisor' => (string) $c->nit, 'documentos' => $grupo->pluck('signed_dte')->values()->all(),
                    ], (string) $c->mh_user, (string) $c->mh_password);
                    $codigo = $res->json('codigoLote');
                    if (! $res->successful() || ! is_string($codigo) || $codigo === '') {
                        $avisos[] = "Hacienda no aceptó el lote de tipo $tipo: ".($res->json('descripcionMsg') ?? 'HTTP '.$res->status());
                        continue;
                    }
                    foreach ($grupo as $d) {
                        $d->update(['estado' => 'ENVIADO_LOTE', 'codigo_lote' => $codigo, 'descripcion_msg' => 'Enviado en lote; esperando la respuesta de Hacienda.']);
                    }
                    $lotes[] = ['codigo_lote' => $codigo, 'id_envio' => $idEnvio, 'tipo_dte' => (string) $tipo, 'documentos' => $grupo->pluck('codigo_generacion')->values()->all(),
                        'estado' => 'ENVIADO', 'enviado_en' => now()->toIso8601String()];
                    $enviados += $grupo->count();
                }
            }
            $k->lotes = $lotes;
            $k->save();
        }

        $respondidos = $this->consultarLotes($k, $c, $mh);
        if (! $k->documentos()->whereIn('estado', ['CONTINGENCIA', 'ENVIADO_LOTE', 'PENDIENTE'])->exists()) {
            $k->estado = Contingencia::COMPLETADA;
            $k->save();
        }

        return ['enviados' => $enviados, 'respondidos' => $respondidos, 'avisos' => $avisos];
    }

    /** Read each open lote; a document's answer is classified like any reception answer. Returns how many got an answer. */
    private function consultarLotes(Contingencia $k, Company $c, MHService $mh): int
    {
        $lotes = (array) ($k->lotes ?? []);
        $respondidos = 0;
        foreach ($lotes as $i => $lote) {
            if (($lote['estado'] ?? null) !== 'ENVIADO') {
                continue;
            }
            $res = $mh->consultarLote($lote['codigo_lote'], (string) $k->ambiente, (string) $c->mh_user, (string) $c->mh_password);
            $body = (array) $res->json();
            // [unverified] shape: {procesados: [...], rechazados: [...]}; a plain list of answers is accepted too.
            $respuestas = array_is_list($body) ? $body : [...(array) ($body['procesados'] ?? []), ...(array) ($body['rechazados'] ?? [])];
            foreach ($respuestas as $r) {
                $d = $k->documentos()->where('codigo_generacion', (string) ($r['codigoGeneracion'] ?? ''))->first();
                if ($d && $d->estado === 'ENVIADO_LOTE') {
                    $this->recordar($this->pipeline->classify($d, 200, (array) $r));
                    $respondidos++;
                }
            }
            if (! $k->documentos()->where('codigo_lote', $lote['codigo_lote'])->where('estado', 'ENVIADO_LOTE')->exists()) {
                $lotes[$i]['estado'] = 'RESPONDIDO';
            }
        }
        $k->lotes = $lotes;
        $k->save();

        return $respondidos;
    }

    /** Like a normal emission, the receptor is remembered in Clientes once Hacienda accepts the document. */
    private function recordar(MhDteReception $d): void
    {
        if ($d->estado === 'PROCESADO' && is_array($d->dte_json['receptor'] ?? null)) {
            ClienteController::recordarReceptor((string) $d->company_id, (string) $d->tipo_dte, $d->dte_json['receptor']);
        }
        if ($d->estado === 'RECHAZADO') { // its goods left stock when it was issued offline: put them back
            \App\Services\Inventario::revertirVenta($d, 'Documento de contingencia rechazado por Hacienda');
            if ($d->cotizacion_id) {
                \App\Models\Cotizacion::find($d->cotizacion_id)?->quitarFactura((string) $d->codigo_generacion);
            }
        }
    }

    /** Deadlines (Normativa v2.0 §13.2) for the UI; never block: sending late is still better than not sending. */
    public function plazos(Contingencia $k): array
    {
        $eventoVence = $k->fin?->copy()->addHours((int) config('hacienda.contingencia.plazo_evento_horas'));
        $sello = ($k->evento['estado'] ?? null) === 'ACEPTADO' ? Carbon::parse($k->evento['fh']) : null;
        $docsVence = $sello?->copy()->addHours((int) config('hacienda.contingencia.plazo_documentos_horas'));
        $duracion = $k->inicio->diffInDays($k->fin ?? now());

        return [
            'evento_vence' => $eventoVence?->toIso8601String(), 'evento_vencido' => $eventoVence !== null && $k->estado === Contingencia::CERRADA && now()->greaterThan($eventoVence),
            'documentos_vence' => $docsVence?->toIso8601String(), 'documentos_vencido' => $docsVence !== null && $k->estado === Contingencia::EVENTO_ACEPTADO && now()->greaterThan($docsVence),
            'informe_tecnico' => $duracion > (int) config('hacienda.contingencia.informe_tecnico_dias'),
        ];
    }

    /** Local mode answers with the simulator; a contingency started in local mode never goes to Hacienda. */
    private function servicio(Company $c, Contingencia $k): MHService
    {
        if ($c->esLocal() !== (bool) $k->simulado) {
            throw new HaciendaException('contingencia', $k->simulado
                ? 'Esta contingencia se hizo en modo local (simulado): sus documentos nunca pueden ir a Hacienda.'
                : 'Esta contingencia es de Hacienda: termine su envío fuera del modo local.');
        }

        return $c->esLocal() ? app(HaciendaLocal::class) : $this->mh;
    }
}
