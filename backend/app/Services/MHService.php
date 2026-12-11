<?php

namespace App\Services;

use App\Models\MhAccessToken;
use App\Services\Dte\HaciendaException;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The only code that talks to Hacienda and to the firmador.
 * Never logs passwords, tokens or document bodies (doc §11).
 */
class MHService
{
    /** Last line of defence: no request ever leaves for production unless explicitly enabled. */
    public static function assertAmbienteAllowed(string $ambiente): void
    {
        if (! in_array($ambiente, ['00', '01'], true)) {
            throw new HaciendaException('production_blocked', "Ambiente inválido: $ambiente");
        }
        if ($ambiente === '01' && ! config('hacienda.allow_production')) {
            throw new HaciendaException('production_blocked', 'El envío a producción (ambiente 01) está deshabilitado en este servidor.');
        }
    }

    /** Sign with the MH firmador. Returns the compact JWS. */
    public function sign(string $nit, string $passwordPri, array $dte, string $ambiente = '00'): string
    {
        self::assertAmbienteAllowed($ambiente);

        try {
            $res = $this->http()->post(config("hacienda.firmador.$ambiente"), [
                'nit' => $nit, 'activo' => true, 'passwordPri' => $passwordPri, 'dteJson' => $dte,
            ]);
        } catch (ConnectionException) {
            throw new HaciendaException('unavailable', 'No se pudo conectar con el firmador. Verifique que el servicio de firma esté encendido y accesible.');
        }

        // Business errors come back with HTTP 200: check status and the type of body.
        if ($res->json('status') !== 'OK' || ! is_string($res->json('body'))) {
            $detalle = implode(' ', array_filter((array) ($res->json('body.mensaje') ?? $res->json('body'))));
            Log::warning('Firmador refused', ['http' => $res->status(), 'codigo' => $res->json('body.codigo')]);
            throw new HaciendaException('firmador', self::mensajeFirmador($nit, $detalle));
        }

        return $res->json('body');
    }

    /** Translate the firmador's technical answers into something the user can act on. */
    public static function mensajeFirmador(string $nit, string $detalle): string
    {
        if (preg_match('/\.crt.*(No such file|no existe|not found)/i', $detalle)) {
            return "El firmador no tiene instalado el certificado de firma del NIT $nit. Descargue el certificado ($nit.crt) del portal de Hacienda, "
                .'cópielo en la carpeta «uploads» del firmador y vuelva a intentarlo. Verifique también que el NIT de «Mi negocio» sea el del certificado.';
        }
        if (preg_match('/contrase|password|clave|pwd/i', $detalle)) {
            return 'El firmador rechazó la contraseña de la llave privada. Revísela en «Mi negocio» → Credenciales de Hacienda.';
        }

        return 'El firmador rechazó el documento'.($detalle !== '' ? ": $detalle" : '.');
    }

    /**
     * POST /fesv/recepciondte. Returns the raw response; classification is the caller's job.
     * Retries once with a fresh token on 401. Connection errors throw 'unavailable'.
     */
    public function send(array $envelope, string $user, string $password, string $endpoint = 'reception_url'): Response
    {
        $ambiente = $envelope['ambiente'];
        self::assertAmbienteAllowed($ambiente);
        $url = config("hacienda.ambientes.$ambiente.$endpoint");

        try {
            $res = $this->http()->withHeaders(['Authorization' => $this->token($user, $password, $ambiente)])->post($url, $envelope);
            if ($res->status() === 401) {
                $res = $this->http()->withHeaders(['Authorization' => $this->token($user, $password, $ambiente, fresh: true)])->post($url, $envelope);
            }
        } catch (ConnectionException) {
            throw new HaciendaException('unavailable', 'Hacienda no respondió.');
        }

        Log::info('MH '.$endpoint, ['ambiente' => $ambiente, 'tipoDte' => $envelope['tipoDte'] ?? null, 'http' => $res->status(), 'estado' => $res->json('estado'), 'codigoMsg' => $res->json('codigoMsg')]);

        return $res;
    }

    /** POST /fesv/anulardte (evento de invalidación). Same auth, retry and classification rules as send(). */
    public function anular(array $envelope, string $user, string $password): Response
    {
        return $this->send($envelope, $user, $password, 'anular_url');
    }

    /** POST /fesv/contingencia (evento de contingencia, schema v4). Envelope as verified on 2026-10-30 (docs §8). */
    public function contingencia(array $envelope, string $user, string $password): Response
    {
        return $this->send($envelope, $user, $password, 'contingencia_url');
    }

    /** POST /fesv/recepcionlote: {ambiente, idEnvio, version, nitEmisor, documentos[]} → codigoLote. [unverified] */
    public function enviarLote(array $envelope, string $user, string $password): Response
    {
        return $this->send($envelope, $user, $password, 'lote_url');
    }

    /** GET /fesv/recepcion/consultadtelote/{codigoLote}: per-document answers of a lote. [unverified] */
    public function consultarLote(string $codigoLote, string $ambiente, string $user, string $password): Response
    {
        self::assertAmbienteAllowed($ambiente);
        $url = config("hacienda.ambientes.$ambiente.consulta_lote_url").rawurlencode($codigoLote);

        try {
            $res = $this->http()->withHeaders(['Authorization' => $this->token($user, $password, $ambiente)])->get($url);
            if ($res->status() === 401) {
                $res = $this->http()->withHeaders(['Authorization' => $this->token($user, $password, $ambiente, fresh: true)])->get($url);
            }
        } catch (ConnectionException) {
            throw new HaciendaException('unavailable', 'Hacienda no respondió.');
        }
        Log::info('MH consulta_lote', ['ambiente' => $ambiente, 'http' => $res->status()]);

        return $res;
    }

    /** Token cached per taxpayer AND ambiente; body.token already includes "Bearer ". */
    private function token(string $user, string $password, string $ambiente, bool $fresh = false): string
    {
        self::assertAmbienteAllowed($ambiente);

        if (! $fresh && ($cached = MhAccessToken::where('user', $user)->where('ambiente', $ambiente)->where('expires_at', '>', now())->first())) {
            return $cached->token;
        }

        try {
            $res = $this->http()->asForm()->post(config("hacienda.ambientes.$ambiente.auth_url"), ['user' => $user, 'pwd' => $password]);
        } catch (ConnectionException) {
            throw new HaciendaException('unavailable', 'Hacienda no respondió al autenticar.');
        }

        $token = $res->json('body.token');
        if (! $res->successful() || $res->json('status') !== 'OK' || ! is_string($token)) {
            Log::warning('MH auth failed', ['ambiente' => $ambiente, 'http' => $res->status()]);
            throw new HaciendaException('auth', 'Hacienda rechazó las credenciales de la empresa.');
        }

        MhAccessToken::where('user', $user)->where('ambiente', $ambiente)->delete();
        // ponytail: fixed 20h cache (doc §4 [choice]); the 401 retry above covers early expiry.
        MhAccessToken::create(['user' => $user, 'ambiente' => $ambiente, 'token' => $token, 'expires_at' => Carbon::now()->addHours(20)]);

        return $token;
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->connectTimeout(config('hacienda.timeouts.connect'))
            ->timeout(config('hacienda.timeouts.request'));
    }
}
