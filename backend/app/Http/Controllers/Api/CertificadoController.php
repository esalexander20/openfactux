<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Dte\Certificado;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Upload, install and verify the company's Hacienda signing certificate (admin). */
class CertificadoController extends Controller
{
    public function __construct(private Certificado $cert) {}

    public function show(Request $request)
    {
        return $this->estado(Company::findOrFail($request->user()->company_id));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'contenido' => 'required|string|max:'.Certificado::MAX_BYTES,
            'password_pri' => 'nullable|string|max:255',
        ], ['contenido.max' => 'El archivo es demasiado grande para ser un certificado de Hacienda.']);
        $c = Company::findOrFail($request->user()->company_id);

        try {
            $info = $this->cert->inspeccionar($data['contenido']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['contenido' => [$e->getMessage()]]], 422);
        }
        $error = fn (string $campo, string $m) => response()->json(['message' => $m, 'errors' => [$campo => [$m]]], 422);

        if ($info['nit'] !== preg_replace('/\D/', '', (string) $c->nit)) {
            return $error('contenido', "El certificado es del NIT {$info['nit']} y su empresa tiene el NIT {$c->nit}. Suba el certificado de su NIT.");
        }
        if (! $info['activo']) {
            return $error('contenido', 'El certificado está marcado como inactivo. Descargue el certificado vigente del portal de Hacienda.');
        }
        if ($info['vence'] && now()->greaterThan($info['vence'])) {
            return $error('contenido', 'El certificado venció el '.substr($info['vence'], 0, 10).'. Descargue uno vigente del portal de Hacienda.');
        }
        $password = filled($data['password_pri'] ?? null) ? $data['password_pri'] : (string) $c->password_pri;
        if ($password === '') {
            return $error('password_pri', 'Indique la contraseña de la llave privada del certificado.');
        }
        if (Certificado::claveCorrecta($info, $password) === false) {
            return $error('password_pri', 'La contraseña de la llave privada no corresponde a este certificado.');
        }
        if (! Certificado::carpeta()) {
            return response()->json(['message' => 'El servidor no tiene configurada la carpeta del firmador (HACIENDA_FIRMADOR_UPLOADS). Contacte al administrador de openfactux.', 'tipo' => 'configuracion'], 422);
        }

        $this->cert->instalar($info['nit'], $data['contenido']);
        if (filled($data['password_pri'] ?? null)) {
            $c->password_pri = $data['password_pri'];
        }
        $c->certificado = ['nit' => $info['nit'], 'huella' => $info['huella'], 'vence' => $info['vence'],
            'subido_en' => now()->toIso8601String(), 'subido_por' => (string) $request->user()->getKey()];
        $this->verificar($c);
        Log::info('Certificado instalado', ['nit' => $info['nit'], 'estado' => $c->certificado['estado']]);

        return response()->json($this->estado($c), $c->certificado['estado'] === 'verificado' ? 200 : 422);
    }

    /** Re-run the test signature (e.g. after the firmador was fixed, or for a certificate installed by hand). */
    public function verificarAhora(Request $request)
    {
        $c = Company::findOrFail($request->user()->company_id);
        if (! filled($c->password_pri)) {
            return response()->json(['message' => 'Guarde primero la contraseña de la llave privada.', 'tipo' => 'configuracion'], 422);
        }
        $c->certificado = ($c->certificado ?? []) + ['nit' => (string) $c->nit];
        $this->verificar($c);

        return response()->json($this->estado($c), $c->certificado['estado'] === 'verificado' ? 200 : 422);
    }

    private function verificar(Company $c): void
    {
        $motivo = $this->cert->probarFirma($c);
        $c->certificado = [...$c->certificado, 'estado' => $motivo === null ? 'verificado' : 'error',
            'mensaje' => $motivo, 'verificado_en' => now()->toIso8601String()];
        $c->save();
    }

    private function estado(Company $c): array
    {
        $cert = (array) ($c->certificado ?? []);

        return [
            'estado' => $cert['estado'] ?? 'pendiente', 'mensaje' => $cert['mensaje'] ?? ($cert['estado'] ?? null ? null : $this->ayudaPendiente()),
            'nit' => $cert['nit'] ?? null, 'huella' => $cert['huella'] ?? null, 'vence' => $cert['vence'] ?? null,
            'subido_en' => $cert['subido_en'] ?? null, 'verificado_en' => $cert['verificado_en'] ?? null,
            'carga_disponible' => Certificado::carpeta() !== null,
        ];
    }

    private function ayudaPendiente(): string
    {
        return 'Suba el certificado de firma (.crt) que descargó del portal de Hacienda para poder firmar documentos.';
    }
}
