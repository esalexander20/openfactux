<?php

namespace App\Services\Dte;

use App\Models\Company;
use App\Models\Contingencia;
use App\Models\MhDteReception;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use App\Services\MHService;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * build → validate → (emit: reserve número → sign → send → classify → store).
 * Everything version-specific comes from config('hacienda.dte') and the official schema files.
 */
class DtePipeline
{
    private const PLACEHOLDER_CORRELATIVO = 0;

    public function __construct(private SchemaValidator $schema, private BusinessRules $rules, private MHService $mh) {}

    public static function registry(string $tipo): ?array
    {
        return config("hacienda.dte.$tipo");
    }

    /** Pure: builds the full document from client input + server-trusted context. */
    public function build(string $tipo, array $input, Company $c, Sucursal $s, PuntoVenta $p, int $correlativo = self::PLACEHOLDER_CORRELATIVO, ?Contingencia $cont = null, ?Carbon $now = null): array
    {
        $reg = self::registry($tipo);
        $schema = $this->schemaJson($reg['schema']);
        $now ??= Carbon::now('America/El_Salvador');

        $known = [
            'version' => $reg['version'],
            'ambiente' => $c->ambiente ?? '00',
            'tipoDte' => $tipo,
            'numeroControl' => sprintf('DTE-%s-%s%s-%015d', $tipo, $s->codEstableMH, $p->codPuntoVentaMH, $correlativo),
            'codigoGeneracion' => strtoupper((string) Str::uuid()),
            // Contingency: diferido (2) / transmisión por contingencia (2) + CAT-005 type; these never change afterwards.
            'tipoModelo' => $cont ? 2 : 1, 'tipoOperacion' => $cont ? 2 : 1,
            'tipoContingencia' => $cont ? (int) $cont->tipo : null, 'motivoContin' => $cont && filled($cont->motivo) ? (string) $cont->motivo : null,
            'fecEmi' => $now->format('Y-m-d'), 'horEmi' => $now->format('H:i:s'), 'tipoMoneda' => 'USD',
        ];

        $dte = [];
        foreach ($schema['required'] ?? array_keys($schema['properties']) as $key) {
            $dte[$key] = match ($key) {
                'identificacion' => $this->fill($schema['properties']['identificacion'], $known),
                'emisor' => $this->fill($schema['properties']['emisor'], $this->emisorValues($c, $s, $p) + (array) ($input['emisor'] ?? [])),
                default => $input[$key] ?? null,
            };
        }

        return $dte;
    }

    /** @return list<array{path:string,message:string}> */
    public function errors(string $tipo, array $dte, Company $c): array
    {
        return [...$this->schema->errors($dte, self::registry($tipo)['schema']), ...$this->rules->errors($tipo, $dte, (string) $c->getKey())];
    }

    /**
     * Reserve a number, sign, send to Hacienda, classify and store. Returns the stored record.
     * Called only after errors() returned [] for the same input.
     */
    public function emit(string $tipo, array $input, Company $c, Sucursal $s, PuntoVenta $p, array $context): MhDteReception
    {
        MHService::assertAmbienteAllowed($c->ambiente ?? '00'); // before consuming a número
        $mh = $c->esLocal() ? app(HaciendaLocal::class) : $this->mh; // local mode: simulator, never Hacienda

        $cont = Contingencia::activa((string) $c->getKey(), (string) $p->getKey());
        if ($cont) {
            if (! in_array($tipo, config('hacienda.contingencia.tipos'), true)) {
                throw new HaciendaException('contingencia', "Este tipo de documento ($tipo) no se puede emitir en contingencia: emítalo cuando termine.");
            }
            if ($cont->documentos()->count() >= config('hacienda.contingencia.max_documentos')) {
                throw new HaciendaException('contingencia', 'La contingencia llegó a '.config('hacienda.contingencia.max_documentos').' documentos: termínela y active una nueva.');
            }
        }

        // Numbering is per ambiente (11 = local) and per year of fecEmi: reserve with the same instant build() uses.
        $now = Carbon::now('America/El_Salvador');
        $numeracion = [$c->esLocal() ? '11' : ($c->ambiente ?? '00'), (int) $now->format('Y')];
        $correlativo = $p->nextCorrelativo($tipo, ...$numeracion);
        $dte = $this->build($tipo, $input, $c, $s, $p, $correlativo, $cont, $now);
        if ($errors = $this->errors($tipo, $dte, $c)) { // defensive: must match the validated input
            throw new HaciendaException('firmador', 'El documento dejó de ser válido: '.$errors[0]['path'].' '.$errors[0]['message']);
        }

        $id = $dte['identificacion'];
        $record = new MhDteReception($context + [
            'codigo_generacion' => $id['codigoGeneracion'], 'numero_control' => $id['numeroControl'],
            'tipo_dte' => $tipo, 'version' => $id['version'], 'ambiente' => $id['ambiente'],
            'id_envio' => $correlativo, 'dte_json' => $dte, 'estado' => 'PENDIENTE',
        ]);

        try {
            $jws = $mh->sign((string) $c->nit, (string) $c->password_pri, $dte, $id['ambiente']);
        } catch (HaciendaException $e) {
            $p->releaseCorrelativo($tipo, $numeracion[0], $numeracion[1], $correlativo); // nothing signed or sent: the number can be reused
            throw $e;
        }
        $record->signed_dte = $jws;
        if ($mh instanceof HaciendaLocal) {
            $record->simulado = true;
            $record->firma_simulada = $mh->firmaSimulada;
        }
        if ($cont) { // signed and kept: it goes to Hacienda after the contingency event has a seal
            $record->estado = 'CONTINGENCIA';
            $record->contingencia_id = (string) $cont->getKey();
            $record->descripcion_msg = 'Emitido en contingencia: firmado, pendiente de enviar a Hacienda después del evento de contingencia.';
            $record->save();

            return $record;
        }
        $record->save(); // signed document is kept before sending, so a timeout can be retried with it

        try {
            $res = $mh->send(
                ['ambiente' => $id['ambiente'], 'idEnvio' => $correlativo, 'version' => $id['version'], 'tipoDte' => $tipo, 'documento' => $jws],
                (string) $c->mh_user, (string) $c->mh_password,
            );
        } catch (HaciendaException $e) {
            if ($e->kind !== 'unavailable') {
                $record->update(['estado' => 'ERROR', 'descripcion_msg' => $e->getMessage()]);
                throw $e;
            }
            $record->update(['descripcion_msg' => $e->getMessage()]); // stays PENDIENTE

            return $record;
        }

        return $this->classify($record, $res->status(), (array) $res->json());
    }

    /** Doc §5: accepted only with PROCESADO + selloRecibido; decide on estado, not on HTTP code. */
    public function classify(MhDteReception $record, int $http, array $body): MhDteReception
    {
        if ($record->sello_recibido) {
            return $record; // never overwrite a stored seal
        }

        $estado = match (true) {
            ($body['estado'] ?? null) === 'PROCESADO' && ! empty($body['selloRecibido']) => 'PROCESADO',
            ($body['estado'] ?? null) === 'RECHAZADO' => 'RECHAZADO',
            $http >= 500 || in_array($http, [408, 429], true) => 'PENDIENTE',
            default => 'ERROR',
        };

        $fh = null;
        if (! empty($body['fhProcesamiento'])) {
            try {
                $fh = Carbon::createFromFormat('d/m/Y H:i:s', $body['fhProcesamiento'], 'America/El_Salvador');
            } catch (\Throwable) {
                $fh = null;
            }
        }

        $record->update([
            'estado' => $estado,
            'sello_recibido' => $estado === 'PROCESADO' ? $body['selloRecibido'] : null,
            'fh_procesamiento' => $fh ?? now(),
            'codigo_msg' => $body['codigoMsg'] ?? null,
            'descripcion_msg' => $body['descripcionMsg'] ?? null,
            'observaciones' => $body['observaciones'] ?? [],
            'status_code' => $http,
            'response_body' => $body,
        ]);

        return $record;
    }

    /** Values the server owns for any emisor key a schema may ask for. */
    private function emisorValues(Company $c, Sucursal $s, PuntoVenta $p): array
    {
        return [
            'nit' => $c->nit, 'nrc' => $c->nrc, 'nombre' => $c->nombre,
            'codActividad' => $c->codActividad, 'descActividad' => $c->descActividad,
            'nombreComercial' => $c->nombreComercial, 'tipoEstablecimiento' => $s->tipoEstablecimiento,
            'direccion' => $s->direccion ?: $c->direccion,
            'telefono' => $s->telefono ?: $c->telefono, 'correo' => $s->correo ?: $c->correo,
            'codEstableMH' => $s->codEstableMH, 'codEstable' => $s->codEstable,
            'codPuntoVentaMH' => $p->codPuntoVentaMH, 'codPuntoVenta' => $p->codPuntoVenta,
        ];
    }

    /** Exactly the keys the schema defines for this object; missing values are null. */
    private function fill(array $objectSchema, array $values): array
    {
        $out = [];
        foreach (array_keys($objectSchema['properties'] ?? []) as $k) {
            $out[$k] = $values[$k] ?? null;
        }

        return $out;
    }

    private function schemaJson(string $file): array
    {
        static $cache = [];

        return $cache[$file] ??= json_decode(file_get_contents(config('hacienda.schemas_path').'/'.basename($file)), true);
    }
}
