<?php

namespace App\Services\Dte;

use App\Models\Company;
use App\Models\DteEvento;
use App\Models\MhDteReception;
use App\Services\MHService;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Evento de invalidación (schema v3): build → validate → sign → POST /fesv/anulardte → store.
 * Everything about the invalidated document comes from what we stored, never from the request.
 */
class Invalidacion
{
    public function __construct(private SchemaValidator $schema, private MHService $mh) {}

    /**
     * Can this document be invalidated now? Used by the detail page and as the first guard.
     *
     * @return array{permitida:bool, vence:?string, vencido:bool, motivo_bloqueo:?string}
     */
    public function estado(MhDteReception $r): array
    {
        $vence = $r->fh_procesamiento ? PlazoInvalidacion::vence((string) $r->tipo_dte, $r->fh_procesamiento) : null;
        $vencido = $vence !== null && now()->greaterThan($vence);

        $bloqueo = match (true) {
            (bool) $r->invalidado => 'El documento ya fue invalidado.',
            $r->estado !== 'PROCESADO' || ! $r->sello_recibido => 'Solo se pueden invalidar documentos procesados por Hacienda (con sello de recepción).',
            ! is_array($r->dte_json) => 'No se conserva el contenido del documento.',
            ! config('hacienda.invalidacion.plazos.'.$r->tipo_dte) => 'Este tipo de documento no se puede invalidar desde la aplicación.',
            $vencido => 'El plazo para invalidar venció el '.$vence->format('d/m/Y').'.',
            ($nota = $this->notaRelacionada($r)) !== null => "Tiene la nota {$nota->numero_control} relacionada: invalide primero la nota.",
            default => null,
        };

        return ['permitida' => $bloqueo === null, 'vence' => $vence?->toIso8601String(), 'vencido' => $vencido, 'motivo_bloqueo' => $bloqueo];
    }

    /** Default responsable/solicitante the form pre-fills. */
    public function sugerencias(MhDteReception $r, Company $c, string $nombreUsuario): array
    {
        $rec = $this->receptor($r);

        return [
            'nombreResponsable' => Str::limit($nombreUsuario, 100, ''), 'tipDocResponsable' => '36', 'numDocResponsable' => (string) $c->nit,
            'nombreSolicita' => $rec['nombre'] ? Str::limit($rec['nombre'], 100, '') : null,
            'tipDocSolicita' => $rec['tipoDocumento'], 'numDocSolicita' => $rec['numDocumento'],
        ];
    }

    /** @param array $motivo validated request: tipoAnulacion, motivoAnulacion, codigoGeneracionR, responsable/solicitante */
    public function build(MhDteReception $r, Company $c, array $motivo): array
    {
        $doc = $r->dte_json;
        $now = Carbon::now(PlazoInvalidacion::TZ);
        $nc = (string) $r->numero_control; // DTE-01-M001P001-000000000000001
        $tipo = (int) $motivo['tipoAnulacion'];

        return [
            'identificacion' => [
                'version' => (int) config('hacienda.eventos.invalidacion.version'), 'ambiente' => (string) $r->ambiente,
                'codigoGeneracion' => strtoupper((string) Str::uuid()), 'fecEmi' => $now->format('Y-m-d'), 'horEmi' => $now->format('H:i:s'),
                'fusion' => null,
            ],
            'emisor' => [
                'nit' => (string) $c->nit, 'nombre' => (string) $c->nombre,
                'codEstableMH' => substr($nc, 7, 4), 'codEstable' => $doc['emisor']['codEstable'] ?? null,
                'codPuntoVentaMH' => substr($nc, 11, 4), 'codPuntoVenta' => $doc['emisor']['codPuntoVenta'] ?? null,
                'telefono' => (string) $c->telefono, 'correo' => (string) $c->correo,
            ],
            'documento' => [
                'tipoDte' => (string) $r->tipo_dte, 'codigoGeneracion' => (string) $r->codigo_generacion,
                'selloRecibido' => (string) $r->sello_recibido, 'numeroControl' => $nc,
                'fecEmi' => (string) ($doc['identificacion']['fecEmi'] ?? ''),
                'codigoGeneracionR' => $tipo === 1 && filled($motivo['codigoGeneracionR'] ?? null) ? strtoupper($motivo['codigoGeneracionR']) : null,
            ] + $this->receptor($r),
            'motivo' => [
                'tipoAnulacion' => $tipo,
                'motivoAnulacion' => filled($motivo['motivoAnulacion'] ?? null) ? trim($motivo['motivoAnulacion']) : null,
                'nombreResponsable' => (string) $motivo['nombreResponsable'], 'tipDocResponsable' => (string) $motivo['tipDocResponsable'],
                'numDocResponsable' => (string) $motivo['numDocResponsable'], 'nombreSolicita' => (string) $motivo['nombreSolicita'],
                'tipDocSolicita' => (string) $motivo['tipDocSolicita'], 'numDocSolicita' => (string) $motivo['numDocSolicita'],
            ],
        ];
    }

    /** @return list<array{path:string,message:string}> */
    public function errors(MhDteReception $r, array $evento): array
    {
        $errors = $this->schema->errors($evento, config('hacienda.eventos.invalidacion.schema'));
        $m = $evento['motivo'];

        foreach (['tipDocResponsable', 'tipDocSolicita'] as $k) {
            if (! Catalogos::has('CAT-022', $m[$k])) {
                $errors[] = ['path' => "/motivo/$k", 'message' => 'Tipo de documento no está en el catálogo CAT-022.'];
            }
        }
        if ($m['tipoAnulacion'] === 3 && $m['motivoAnulacion'] === null) {
            $errors[] = ['path' => '/motivo/motivoAnulacion', 'message' => 'Describa el motivo cuando el tipo es «Otro».'];
        }
        if ($m['tipoAnulacion'] === 1) {
            $codR = $evento['documento']['codigoGeneracionR'];
            $reemplazo = $codR ? MhDteReception::where('company_id', $r->company_id)->where('codigo_generacion', $codR)->first() : null;
            $ok = $reemplazo && $reemplazo->estado === 'PROCESADO' && $reemplazo->tipo_dte === $r->tipo_dte
                && $reemplazo->codigo_generacion !== $r->codigo_generacion && ! $reemplazo->invalidado;
            if (! $ok) {
                $errors[] = ['path' => '/documento/codigoGeneracionR', 'message' => 'Por error en el documento se requiere el documento de reemplazo: '
                    .'otro documento del mismo tipo, procesado por Hacienda, de su empresa.'];
            }
        }

        return $errors;
    }

    /** Sign and send a validated event; stores it and marks the document on PROCESADO. */
    public function enviar(MhDteReception $r, Company $c, array $evento, string $userId): DteEvento
    {
        MHService::assertAmbienteAllowed((string) $r->ambiente);
        if ($r->demo) {
            throw new HaciendaException('demo', 'Es un documento de demostración: nunca fue enviado a Hacienda y no se puede invalidar ante Hacienda.');
        }

        $mh = $c->esLocal() ? app(HaciendaLocal::class) : $this->mh;
        if (! $mh instanceof HaciendaLocal && $r->simulado) {
            throw new HaciendaException('demo', 'Es un documento simulado en modo local: nunca fue enviado a Hacienda y no se puede invalidar ante Hacienda.');
        }
        $jws = $mh->sign((string) $c->nit, (string) $c->password_pri, $evento, (string) $r->ambiente);
        $ev = DteEvento::create([
            'company_id' => (string) $r->company_id, 'user_id' => $userId, 'tipo' => 'invalidacion', 'ambiente' => $r->ambiente,
            'id_envio' => $c->nextEventoId(), 'codigo_generacion' => $evento['identificacion']['codigoGeneracion'],
            'documento_codigo' => $r->codigo_generacion, 'tipo_dte' => $r->tipo_dte, 'evento_json' => $evento,
            'signed' => $jws, 'estado' => 'PENDIENTE', 'simulado' => $mh instanceof HaciendaLocal,
        ]);

        try {
            $res = $mh->anular(
                ['ambiente' => $r->ambiente, 'idEnvio' => $ev->id_envio, 'version' => $evento['identificacion']['version'], 'tipoDte' => $r->tipo_dte, 'documento' => $jws],
                (string) $c->mh_user, (string) $c->mh_password,
            );
        } catch (HaciendaException $e) {
            $ev->update(['estado' => $e->kind === 'unavailable' ? 'PENDIENTE' : 'ERROR', 'descripcion_msg' => $e->getMessage()]);
            throw $e;
        }

        $body = (array) $res->json();
        $estado = match (true) {
            ($body['estado'] ?? null) === 'PROCESADO' && ! empty($body['selloRecibido']) => 'PROCESADO',
            ($body['estado'] ?? null) === 'RECHAZADO' => 'RECHAZADO',
            default => 'ERROR',
        };
        $ev->update([
            'estado' => $estado, 'sello_recibido' => $estado === 'PROCESADO' ? $body['selloRecibido'] : null, 'fh_procesamiento' => now(),
            'codigo_msg' => $body['codigoMsg'] ?? null, 'descripcion_msg' => $body['descripcionMsg'] ?? null,
            'observaciones' => (array) ($body['observaciones'] ?? []), 'status_code' => $res->status(),
        ]);

        if ($estado === 'PROCESADO') {
            $r->invalidado = true;
            $r->invalidado_en = now();
            $r->invalidacion_codigo = $ev->codigo_generacion;
            $r->save();
            \App\Services\Inventario::revertirVenta($r, 'Documento invalidado');
            if ($r->cotizacion_id) { // its quote counts this invoice no more
                \App\Models\Cotizacion::find($r->cotizacion_id)?->quitarFactura((string) $r->codigo_generacion);
            }
        }

        return $ev;
    }

    /** A sealed, still-valid nota (05/06) that points at this document (Hacienda rejects with 028). */
    private function notaRelacionada(MhDteReception $r): ?MhDteReception
    {
        return MhDteReception::where('company_id', $r->company_id)->whereIn('tipo_dte', ['05', '06'])
            ->where('estado', 'PROCESADO')->where('invalidado', '!=', true)
            ->where('dte_json.documentoRelacionado.numeroDocumento', $r->codigo_generacion)->first();
    }

    /** Receptor identification as the event expects it, per original type (CCF: NIT → tipo 36). */
    private function receptor(MhDteReception $r): array
    {
        $rec = (array) ($r->dte_json['receptor'] ?? []);
        $numDoc = $rec['numDocumento'] ?? ($rec['nit'] ?? null);
        $tipoDoc = $rec['tipoDocumento'] ?? (filled($rec['nit'] ?? null) ? '36' : null);
        $tel = $rec['telefono'] ?? null;

        return [
            'tipoDocumento' => filled($numDoc) ? $tipoDoc : null, 'numDocumento' => filled($numDoc) ? (string) $numDoc : null,
            'nombre' => filled($rec['nombre'] ?? null) ? (string) $rec['nombre'] : null,
            'telefono' => is_string($tel) && strlen($tel) >= 8 ? $tel : null,
            'correo' => filled($rec['correo'] ?? null) ? (string) $rec['correo'] : null,
        ];
    }
}
