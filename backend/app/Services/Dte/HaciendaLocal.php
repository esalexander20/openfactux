<?php

namespace App\Services\Dte;

use App\Models\Contingencia;
use App\Models\MhDteReception;
use App\Services\MHService;
use Carbon\Carbon;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Local mode (config hacienda.local.enabled + company envio_local): a stand-in for Hacienda's reception, invalidation and
 * contingency services (event, lote, lote query). It NEVER makes an HTTP request to Hacienda. Signing still goes to the
 * real firmador; only when the firmador is unreachable (or no certificate is installed) is a labelled unsigned JWS
 * ("alg":"none") used.
 *
 * Its checks approximate what Hacienda verifies (envelope consistency, official schema of the signed payload,
 * emisor NIT, duplicates, dates, signature against the installed certificate, contingency documents listed in an
 * accepted event). They are not Hacienda's full rules: a document accepted here can still be rejected by Hacienda.
 */
class HaciendaLocal extends MHService
{
    public bool $firmaSimulada = false;

    private string $motivoSimulada = '';

    private string $nit = '';

    public function __construct(private SchemaValidator $schema) {}

    public function sign(string $nit, string $passwordPri, array $dte, string $ambiente = '00'): string
    {
        $this->nit = preg_replace('/\D/', '', $nit);
        $this->firmaSimulada = false;
        try {
            if ($motivo = request()->attributes->get('firmador_caido')) { // a batch tries the firmador once, not once per copy
                throw new HaciendaException('unavailable', $motivo);
            }
            // Local mode needs no certificate: with no {NIT}.crt installed a running firmador could only refuse
            // (always the case in the container install, where the firmador is always up), so simulate instead.
            // Only needs to read the folder (carpeta() also requires it writable, for installing).
            $dir = rtrim((string) config('hacienda.firmador_uploads'), '/');
            if ($dir !== '' && is_dir($dir) && ! is_file("$dir/{$this->nit}.crt")) {
                throw new HaciendaException('unavailable', 'no hay certificado de firma instalado para este NIT (en modo local no es necesario)');
            }

            return parent::sign($nit, $passwordPri, $dte, '00');
        } catch (HaciendaException $e) {
            if ($e->kind !== 'unavailable') {
                throw $e; // the firmador answered and refused: that is exactly what local mode must show
            }
            $this->motivoSimulada = request()->attributes->get('firmador_caido')
                ?? (str_starts_with($e->getMessage(), 'no hay certificado') ? $e->getMessage() : 'el firmador no estaba disponible');
            request()->attributes->set('firmador_caido', $this->motivoSimulada);
            $this->firmaSimulada = true;

            return self::b64(json_encode(['alg' => 'none', 'simulado' => true])).'.'
                .self::b64(json_encode($dte, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)).'.';
        }
    }

    /** Same contract as MHService::send(), answered locally. $user/$password are ignored. */
    public function send(array $envelope, string $user, string $password, string $endpoint = 'reception_url'): Response
    {
        if (($envelope['ambiente'] ?? null) !== '00') {
            throw new HaciendaException('production_blocked', 'El modo local solo simula el ambiente 00 (pruebas).');
        }
        if ($endpoint === 'lote_url') {
            return $this->recibirLote($envelope);
        }

        [$errores, $obs, $doc] = $endpoint === 'contingencia_url'
            ? $this->revisarEvento((string) ($envelope['documento'] ?? ''))
            : $this->revisarDocumento((string) ($envelope['documento'] ?? ''), $endpoint, $envelope);
        $body = $this->respuesta(! $errores, $doc['identificacion']['codigoGeneracion'] ?? null, $errores, $obs, $endpoint === 'contingencia_url' ? 'RECIBIDO' : 'PROCESADO');
        Log::info('MH local '.$endpoint, ['tipoDte' => $envelope['tipoDte'] ?? null, 'estado' => $body['estado'], 'firma_simulada' => $this->firmaSimulada]);

        return self::json($body);
    }

    /** Local answer of a lote, kept by recibirLote(). */
    public function consultarLote(string $codigoLote, string $ambiente, string $user, string $password): Response
    {
        return self::json(Cache::get("hacienda-local-lote:$codigoLote") ?? ['estado' => 'NO_ENCONTRADO', 'procesados' => [], 'rechazados' => []]);
    }

    /** Every document of the lote is checked like a single reception; the answers are read with consultarLote(). */
    private function recibirLote(array $envelope): Response
    {
        $procesados = $rechazados = [];
        foreach ((array) ($envelope['documentos'] ?? []) as $jws) {
            [$errores, $obs, $doc] = $this->revisarDocumento((string) $jws, 'reception_url', null);
            if (preg_replace('/\D/', '', (string) ($envelope['nitEmisor'] ?? '')) !== preg_replace('/\D/', '', (string) ($doc['emisor']['nit'] ?? ''))) {
                $errores[] = 'nitEmisor del lote no coincide con el emisor del documento.';
            }
            $r = $this->respuesta(! $errores, $doc['identificacion']['codigoGeneracion'] ?? null, $errores, $obs, 'PROCESADO');
            $errores ? $rechazados[] = $r : $procesados[] = $r;
        }
        $codigo = strtoupper((string) Str::uuid());
        Cache::put("hacienda-local-lote:$codigo", ['estado' => 'PROCESADO', 'codigoLote' => $codigo, 'procesados' => $procesados, 'rechazados' => $rechazados], now()->addDays(3));
        Log::info('MH local lote_url', ['documentos' => count($procesados) + count($rechazados), 'rechazados' => count($rechazados)]);

        return self::json([
            'version' => 2, 'ambiente' => '00', 'versionApp' => 2, 'estado' => 'RECIBIDO', 'idEnvio' => $envelope['idEnvio'] ?? null,
            'fhProcesamiento' => Carbon::now('America/El_Salvador')->format('d/m/Y H:i:s'), 'codigoLote' => $codigo,
            'codigoMsg' => '001', 'descripcionMsg' => 'Lote recibido (SIMULADO LOCAL, NO ENVIADO A HACIENDA)',
        ]);
    }

    /**
     * Checks of one signed DTE (or invalidation event). $envelope is null for a document inside a lote.
     *
     * @return array{0: list<string>, 1: list<string>, 2: ?array} errors, observations, decoded document
     */
    private function revisarDocumento(string $jws, string $endpoint, ?array $envelope): array
    {
        $partes = explode('.', $jws);
        $doc = count($partes) === 3 ? json_decode((string) self::unb64($partes[1]), true) : null;
        if (! is_array($doc)) {
            return [['El documento firmado no se puede leer (JWS inválido).'], [], null];
        }
        $id = (array) ($doc['identificacion'] ?? []);
        $evento = $endpoint === 'anular_url';
        $tipoDte = $envelope['tipoDte'] ?? ($id['tipoDte'] ?? null);
        // Documents of a lote were signed in an earlier request: the signer is the document's own emisor.
        $nit = $this->nit !== '' ? $this->nit : preg_replace('/\D/', '', (string) ($doc['emisor']['nit'] ?? ''));
        $schema = $evento ? config('hacienda.eventos.invalidacion.schema') : config("hacienda.dte.$tipoDte.schema");
        $errores = $obs = [];

        if (($id['ambiente'] ?? null) !== '00') {
            $errores[] = 'identificacion.ambiente no coincide con el envío.';
        }
        if (! $evento && $envelope !== null && (($id['tipoDte'] ?? null) !== $envelope['tipoDte'] || (int) ($id['version'] ?? 0) !== (int) $envelope['version'])) {
            $errores[] = 'tipoDte o versión del documento no coinciden con el envío.';
        }
        if (! $schema) {
            $errores[] = "Tipo de documento $tipoDte no soportado.";
        } else {
            foreach (array_slice($this->schema->errors($doc, $schema), 0, 5) as $e) {
                $errores[] = "Esquema: {$e['path']} {$e['message']}";
            }
        }
        if ($nit !== '' && preg_replace('/\D/', '', (string) ($doc['emisor']['nit'] ?? '')) !== $nit) {
            $errores[] = 'El NIT del emisor no corresponde al NIT que firmó el documento.';
        }
        if (! empty($id['fecEmi']) && $id['fecEmi'] > Carbon::now('America/El_Salvador')->format('Y-m-d')) {
            $errores[] = 'La fecha de emisión es posterior a hoy.';
        }
        $codigo = (string) ($id['codigoGeneracion'] ?? '');
        if (! $evento && MhDteReception::where('codigo_generacion', $codigo)->where('estado', 'PROCESADO')->exists()) {
            $errores[] = 'Documento ya procesado con este código de generación.';
        }
        if (! $evento && (int) ($id['tipoOperacion'] ?? 1) === 2) {
            array_push($errores, ...$this->revisarContingencia($id, $codigo, $obs));
        }
        if ($evento) {
            $orig = MhDteReception::where('codigo_generacion', (string) ($doc['documento']['codigoGeneracion'] ?? ''))->first();
            if (! $orig || ! $orig->simulado || $orig->estado !== 'PROCESADO' || $orig->invalidado) {
                $errores[] = 'El documento a invalidar no existe como documento simulado procesado y vigente.';
            }
        }

        [$firmaOk, $nota] = $this->verificarFirma($partes, $nit);
        $obs[] = $nota;
        if ($firmaOk === false) {
            $errores[] = $nota;
        }

        return [$errores, $obs, $doc];
    }

    /** A contingency document (tipoOperacion 2) must be listed in an accepted (simulated) contingency event. */
    private function revisarContingencia(array $id, string $codigo, array &$obs): array
    {
        $errores = [];
        if ((int) ($id['tipoModelo'] ?? 1) !== 2 || empty($id['tipoContingencia'])) {
            $errores[] = 'Un documento de contingencia lleva tipoModelo 2 y tipoContingencia.';
        }
        if ((int) ($id['tipoContingencia'] ?? 0) === 5 && empty($id['motivoContin'])) {
            $errores[] = 'motivoContin es obligatorio cuando tipoContingencia es 5 (Otro).';
        }
        $k = Contingencia::where('evento.estado', 'ACEPTADO')->where('evento.json.detalleDTE.codigoGeneracion', $codigo)->first();
        if (! $k) {
            $errores[] = 'El documento no está en ningún evento de contingencia recibido: envíe primero el evento.';
        } elseif (Carbon::parse($k->evento['fh'])->addHours((int) config('hacienda.contingencia.plazo_documentos_horas'))->isPast()) {
            $obs[] = 'Transmitido después de las 72 horas siguientes al sello del evento de contingencia.';
        }

        return $errores;
    }

    /** Evento de contingencia: schema v4, signer's NIT, coherent dates, no repeated documents. */
    private function revisarEvento(string $jws): array
    {
        $partes = explode('.', $jws);
        $ev = count($partes) === 3 ? json_decode((string) self::unb64($partes[1]), true) : null;
        if (! is_array($ev)) {
            return [['El evento firmado no se puede leer (JWS inválido).'], [], null];
        }
        $errores = [];
        foreach (array_slice($this->schema->errors($ev, config('hacienda.eventos.contingencia.schema')), 0, 5) as $e) {
            $errores[] = "Esquema: {$e['path']} {$e['message']}";
        }
        if (($ev['identificacion']['ambiente'] ?? null) !== '00') {
            $errores[] = 'identificacion.ambiente debe ser 00.';
        }
        if ($this->nit !== '' && preg_replace('/\D/', '', (string) ($ev['emisor']['nit'] ?? '')) !== $this->nit) {
            $errores[] = 'El NIT del emisor no corresponde al NIT que firmó el evento.';
        }
        $m = (array) ($ev['motivo'] ?? []);
        $ini = ($m['fInicio'] ?? '').' '.($m['hInicio'] ?? '');
        $fin = ($m['fFin'] ?? '').' '.($m['hFin'] ?? '');
        if ($fin < $ini) {
            $errores[] = 'El fin de la contingencia es anterior a su inicio.';
        }
        if ($fin > Carbon::now('America/El_Salvador')->format('Y-m-d H:i:s')) {
            $errores[] = 'El fin de la contingencia es posterior a la hora actual.';
        }
        $codigos = array_column((array) ($ev['detalleDTE'] ?? []), 'codigoGeneracion');
        if (count($codigos) !== count(array_unique($codigos))) {
            $errores[] = 'detalleDTE repite un código de generación.';
        }
        [$firmaOk, $nota] = $this->verificarFirma($partes, $this->nit);
        if ($firmaOk === false) {
            $errores[] = $nota;
        }

        return [$errores, [$nota], $ev];
    }

    private function respuesta(bool $ok, ?string $codigo, array $errores, array $obs, string $estadoOk): array
    {
        $now = Carbon::now('America/El_Salvador');

        return [
            'version' => 2, 'ambiente' => '00', 'versionApp' => 2,
            'estado' => $ok ? $estadoOk : 'RECHAZADO',
            'codigoGeneracion' => $codigo,
            'selloRecibido' => $ok ? 'SIMULADO'.$now->format('Y').strtoupper(bin2hex(random_bytes(14))) : null, // 40 chars like Hacienda's (schema maxLength 40)
            'fhProcesamiento' => $now->format('d/m/Y H:i:s'),
            'clasificaMsg' => $ok ? '10' : '99',
            'codigoMsg' => $ok ? '001' : 'LOCAL',
            'descripcionMsg' => ($ok ? 'RECIBIDO' : 'RECHAZADO').' (SIMULADO LOCAL, NO ENVIADO A HACIENDA)',
            'observaciones' => array_values(array_unique([...$errores, ...$obs])),
        ];
    }

    /** @return array{0: ?bool, 1: string} true = verified, false = invalid (rejects), null = could not verify */
    private function verificarFirma(array $partes, string $nit): array
    {
        $header = json_decode((string) self::unb64($partes[0]), true);
        if ($this->firmaSimulada || (($header['alg'] ?? null) === 'none' && ($header['simulado'] ?? false) === true)) {
            $motivo = $this->firmaSimulada ? $this->motivoSimulada : 'se firmó sin firmador o sin certificado';

            return [null, "Firma simulada: $motivo; el documento no fue firmado."];
        }
        if (($header['alg'] ?? null) !== 'RS512') {
            return [false, 'La firma no usa el algoritmo RS512 que exige Hacienda.'];
        }
        $dir = Certificado::carpeta();
        $file = $dir && $nit !== '' ? "$dir/$nit.crt" : null;
        if (! $file || ! is_file($file)) {
            return [null, 'Firma no verificada: no hay certificado instalado en la carpeta del firmador para comparar.'];
        }
        try {
            $publica = app(Certificado::class)->inspeccionar((string) file_get_contents($file))['publica'];
        } catch (\InvalidArgumentException) {
            $publica = null;
        }
        $key = $publica ? openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split($publica, 64, "\n")."-----END PUBLIC KEY-----\n") : false;
        if ($key === false) {
            return [null, 'Firma no verificada: no se pudo leer la llave pública del certificado instalado.'];
        }

        return openssl_verify("{$partes[0]}.{$partes[1]}", (string) self::unb64($partes[2]), $key, OPENSSL_ALGO_SHA512) === 1
            ? [true, "Firma verificada con el certificado del NIT $nit."]
            : [false, "La firma no corresponde al certificado instalado del NIT $nit."];
    }

    private static function json(array $body): Response
    {
        return new Response(new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE)));
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function unb64(string $s): string|false
    {
        return base64_decode(strtr($s, '-_', '+/'), true);
    }
}
