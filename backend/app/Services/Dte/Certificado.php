<?php

namespace App\Services\Dte;

use App\Models\Company;
use App\Services\MHService;
use Carbon\Carbon;

/**
 * Hacienda's signing certificate ({NIT}.crt, an XML "CertificadoMH" downloaded from Hacienda's portal).
 * We check it belongs to the company and matches the private-key password, install it in the firmador's
 * `uploads` folder and prove it works with a local test signature (the firmador never contacts Hacienda).
 * The file is never stored in the database, returned or logged; only metadata is kept.
 *
 * Format knowledge is community-derived ([unverified] against an official spec): privateKey/clave is the
 * hex SHA-512 of the private-key password; validity dates are epoch values in certificado/basicEstructure/validity.
 */
class Certificado
{
    public const MAX_BYTES = 65536;

    public function __construct(private MHService $mh) {}

    /**
     * @return array{nit:string, activo:bool, huella:string, clave:?string, vence:?string, publica:?string}
     * @throws \InvalidArgumentException with a message for the user
     */
    public function inspeccionar(string $xml): array
    {
        if ($xml === '' || strlen($xml) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('El archivo está vacío o es demasiado grande para ser un certificado de Hacienda.');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) { // no DTDs/entities at all (XXE)
            throw new \InvalidArgumentException('El archivo no es un certificado de Hacienda válido.');
        }

        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($doc === false || $doc->getName() !== 'CertificadoMH' || ! isset($doc->nit, $doc->privateKey)) {
            throw new \InvalidArgumentException('El archivo no es un certificado de Hacienda (se esperaba el archivo .crt descargado del portal de Hacienda).');
        }

        $pub = trim((string) $doc->publicKey->encodied) ?: trim((string) $doc->publicKey->embodied);
        $notAfter = trim((string) ($doc->xpath('certificado/basicEstructure/validity/notAfter')[0] ?? '')); // optional branch

        return [
            'nit' => preg_replace('/\D/', '', (string) $doc->nit),
            'activo' => strtolower(trim((string) $doc->activo)) !== 'false',
            'huella' => substr(hash('sha256', $pub !== '' ? $pub : $xml), 0, 16),
            'clave' => ($c = trim((string) $doc->privateKey->clave)) !== '' ? strtolower($c) : null,
            'publica' => $pub !== '' ? $pub : null, // base64 X.509 public key (used by the local simulator to verify signatures)
            'vence' => ctype_digit($notAfter) ? Carbon::createFromTimestamp(strlen($notAfter) > 11 ? intdiv((int) $notAfter, 1000) : (int) $notAfter)->toIso8601String() : null,
        ];
    }

    /** Does the private-key password match the certificate? null when the file carries no hash. */
    public static function claveCorrecta(array $info, string $passwordPri): ?bool
    {
        return $info['clave'] === null ? null : hash_equals($info['clave'], hash('sha512', $passwordPri));
    }

    /** Folder the firmador reads certificates from (its mounted "uploads"), or null when not configured. */
    public static function carpeta(): ?string
    {
        $dir = rtrim((string) config('hacienda.firmador_uploads'), '/');

        return $dir !== '' && is_dir($dir) && is_writable($dir) ? $dir : null;
    }

    /** Atomic write of {NIT}.crt into the firmador's folder. */
    public function instalar(string $nit, string $xml): void
    {
        $dir = self::carpeta() ?? throw new \RuntimeException('Carpeta del firmador no configurada.');
        $tmp = tempnam($dir, '.crt-');
        file_put_contents($tmp, $xml);
        chmod($tmp, 0640);
        rename($tmp, "$dir/$nit.crt");
    }

    /** Local test signature with the company's certificate and password. Returns null when OK, else the reason. */
    public function probarFirma(Company $c): ?string
    {
        try {
            $this->mh->sign((string) $c->nit, (string) $c->password_pri, ['prueba' => 'facturapp', 'nit' => (string) $c->nit], '00');

            return null;
        } catch (HaciendaException $e) {
            return $e->getMessage();
        }
    }
}
