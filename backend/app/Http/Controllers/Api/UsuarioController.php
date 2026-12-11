<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Company team management (admins only). Users are invited with a one-time activation link:
 * admins never choose or see another person's password.
 */
class UsuarioController extends Controller
{
    public const ROLES = ['admin', 'emisor', 'lectura'];

    public function index(Request $request)
    {
        return User::where('company_id', $request->user()->company_id)->orderBy('name')->get()
            ->map(fn (User $u) => $this->present($u));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'role' => ['required', Rule::in(self::ROLES)],
        ]);

        $token = ActivationController::issueToken();
        $user = new User(['name' => $data['name'], 'email' => strtolower($data['email']), 'password' => \Illuminate\Support\Str::random(64)]);
        $user->forceFill([
            'company_id' => $request->user()->company_id, 'role' => $data['role'], 'activo' => true,
            'setup_token_hash' => hash('sha256', $token), 'setup_token_expires_at' => now()->addHours(72),
        ])->save();

        // The link is returned once, to be shared by the admin (no email delivery yet).
        return response()->json($this->present($user) + ['enlace_activacion' => self::enlace($token)], 201);
    }

    public function update(Request $request, string $id)
    {
        $user = $this->find($request, $id);
        $data = $request->validate(['role' => ['sometimes', Rule::in(self::ROLES)], 'activo' => 'sometimes|boolean']);

        $pierdeAdmin = ($data['role'] ?? $user->role) !== 'admin' || ($data['activo'] ?? $user->activo ?? true) === false;
        if ($pierdeAdmin && $user->role === 'admin') {
            if ((string) $user->getKey() === (string) $request->user()->getKey()) {
                throw ValidationException::withMessages(['role' => 'No puede quitarse a sí mismo el rol de administrador ni desactivarse.']);
            }
            $otrosAdmins = User::where('company_id', $user->company_id)->where('role', 'admin')->where('activo', '!=', false)
                ->where('_id', '!=', $user->getKey())->count();
            if ($otrosAdmins === 0) {
                throw ValidationException::withMessages(['role' => 'La empresa debe conservar al menos un administrador activo.']);
            }
        }

        $user->forceFill($data)->save();
        if (($data['activo'] ?? true) === false) {
            $user->tokens()->delete(); // a deactivated user is logged out everywhere immediately
        }

        return $this->present($user);
    }

    /** New activation link (e.g. the first one expired). Invalidates the previous link. */
    public function reenviar(Request $request, string $id)
    {
        $user = $this->find($request, $id);
        $token = ActivationController::issueToken();
        $user->forceFill(['setup_token_hash' => hash('sha256', $token), 'setup_token_expires_at' => now()->addHours(72)])->save();

        return ['enlace_activacion' => self::enlace($token)];
    }

    public static function enlace(string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/activar?token='.$token;
    }

    private function find(Request $request, string $id): User
    {
        return User::where('_id', $id)->where('company_id', $request->user()->company_id)->firstOrFail();
    }

    private function present(User $u): array
    {
        return [
            'id' => (string) $u->getKey(), 'name' => $u->name, 'email' => $u->email, 'role' => $u->role ?? 'emisor',
            'activo' => $u->activo ?? true, 'pendiente_activacion' => filled($u->setup_token_hash),
        ];
    }
}
