<?php

namespace App\Models;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MongoDB\Laravel\Eloquent\Model;

/**
 * Audit log (bitácora): who did what, when and from where, per company. Append-only: there is no
 * endpoint to change or delete entries. Never store request bodies (secrets, passwords, tokens).
 */
class Bitacora extends Model
{
    protected $connection = 'mongodb';
    protected $table = 'bitacora'; // laravel-mongodb 5 ignores $collection
    const UPDATED_AT = null;

    protected $fillable = ['company_id', 'user_id', 'usuario', 'rol', 'accion', 'descripcion', 'detalle', 'objeto', 'ip'];

    /** An action by someone outside the company's users (a client signing a quote through its link). */
    public static function registrarExterno(string $companyId, string $quien, string $accion, string $descripcion, ?string $detalle, ?array $objeto, Request $request): void
    {
        try {
            static::create(['company_id' => $companyId, 'user_id' => null, 'usuario' => mb_substr($quien, 0, 120), 'rol' => 'cliente',
                'accion' => $accion, 'descripcion' => $descripcion, 'detalle' => $detalle, 'objeto' => $objeto, 'ip' => $request->ip()]);
        } catch (\Throwable $e) {
            Log::warning('bitacora write failed', ['accion' => $accion, 'error' => class_basename($e)]);
        }
    }

    /** Records one entry; a failure here never breaks the user's action. */
    public static function registrar(?User $user, string $accion, string $descripcion, ?string $detalle = null, ?array $objeto = null, ?Request $request = null): void
    {
        if (! $user || blank($user->company_id)) {
            return;
        }
        try {
            static::create([
                'company_id' => (string) $user->company_id, 'user_id' => (string) $user->getKey(), 'usuario' => (string) $user->name,
                'rol' => $user->role, 'accion' => $accion, 'descripcion' => $descripcion,
                'detalle' => $detalle !== null ? mb_substr($detalle, 0, 300) : null, 'objeto' => $objeto, 'ip' => $request?->ip(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('bitacora write failed', ['accion' => $accion, 'error' => class_basename($e)]);
        }
    }
}
