<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use App\Models\Company;
use App\Models\Contingencia;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'required|string|max:255',
        ]);

        // Stored lowercase; the exact match keeps accounts saved before emails were normalized working.
        $user = User::where('email', User::normalizarEmail($credentials['email']))->first()
            ?? User::where('email', $credentials['email'])->first();
        // Always run a hash check so response time doesn't reveal whether the email exists.
        $valid = Hash::check($credentials['password'], $user?->password ?? '$2y$12$WycdKhVvRnHiaO.Updjgdu0GB464fDR8aU8SR2GvBBmsHFmXcTjgO');
        if (! $user || ! $valid || blank($user->company_id) || $user->activo === false) {
            if ($user && ! $valid) { // someone tried an existing account: the company should see it
                Bitacora::registrar($user, 'sesion.fallida', 'Intento de ingreso con contraseña incorrecta', null, null, $request);
            }

            return response()->json(['message' => 'Credenciales inválidas'], 401);
        }
        Bitacora::registrar($user, 'sesion.ingresar', 'Inició sesión', null, null, $request);
        $token = $user->createToken('frontend', ['*'], now()->addMinutes(config('sanctum.expiration')))->plainTextToken;

        return response()->json(['token' => $token]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'id' => (string) $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'company' => ($c = Company::find($user->company_id)) ? $c->only(['nombre', 'nit', 'ambiente', 'clasificacion']) + ['envio_local' => (bool) $c->envio_local, 'modo_servicios' => (bool) $c->modo_servicios, 'modo_caja' => (bool) $c->modo_caja, 'modo_inventario' => (bool) $c->modo_inventario, 'modo_cotizaciones' => (bool) $c->modo_cotizaciones] + ['onboarding' => $c->onboardingCompleted() ? 'completed' : 'pending', 'faltantes_envio' => $c->faltantesEnvio()] : null,
            'production_enabled' => (bool) config('hacienda.allow_production'),
            'local_disponible' => (bool) config('hacienda.local.enabled'),
            'normativa' => config('hacienda.normativa'),
            'tipos_soportados' => collect(config('hacienda.dte'))->map(fn ($t) => ['nombre' => $t['nombre'], 'version' => $t['version']]),
            // Open contingencias (offline issuing, event or documents still to send): the app shows a banner and the deadlines.
            'contingencias' => Contingencia::where('company_id', $user->company_id)->where('estado', '!=', Contingencia::COMPLETADA)
                ->get(['estado', 'punto_venta_id', 'tipo', 'inicio', 'fin'])
                ->map(fn (Contingencia $k) => ['id' => (string) $k->getKey(), 'estado' => $k->estado, 'punto_venta_id' => $k->punto_venta_id,
                    'tipo' => $k->tipo, 'inicio' => $k->inicio?->toIso8601String(), 'fin' => $k->fin?->toIso8601String()])->values(),
        ]);
    }
}
