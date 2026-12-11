<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\CompanyScopedResource;
use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Services\Dte\Catalogos;
use Illuminate\Http\Request;

class ClienteController extends Controller
{
    use CompanyScopedResource;

    const MODEL = Cliente::class;
    const SEARCH = ['nombre', 'nombreComercial', 'nit', 'numDocumento'];
    const ORDER = 'ultimo_uso';

    public function rules(Request $request): array
    {
        $contribuyente = $request->input('tipo') === 'contribuyente';

        return [
            'tipo' => 'required|in:consumidor,contribuyente',
            'nombre' => 'required|string|max:250',
            'nombreComercial' => 'nullable|string|max:150',
            'tipoDocumento' => ['nullable', 'string', Catalogos::rule('CAT-022')],
            'numDocumento' => 'nullable|string|max:20',
            'nit' => [$contribuyente ? 'required' : 'nullable', 'regex:/^(\d{9}|\d{14})$/'],
            'nrc' => [$contribuyente ? 'required' : 'nullable', 'regex:/^\d{1,8}$/'],
            'codActividad' => [$contribuyente ? 'required' : 'nullable', 'string', Catalogos::rule('CAT-019')],
            'descActividad' => [$contribuyente ? 'required' : 'nullable', 'string', 'max:150'],
            'direccion' => [$contribuyente ? 'required' : 'nullable', 'array', Catalogos::direccionRule()],
            'direccion.departamento' => 'required_with:direccion|digits:2',
            'direccion.municipio' => 'required_with:direccion|digits:2',
            'direccion.distrito' => 'required_with:direccion|digits:2',
            'direccion.complemento' => 'required_with:direccion|string|max:200',
            'telefono' => 'nullable|string|min:8|max:30',
            'correo' => 'nullable|email|max:100',
            'gran_contribuyente' => 'boolean',
        ];
    }

    /** Called after a DTE is PROCESADO: remember the receptor for next time (one record per client). */
    public static function recordarReceptor(string $companyId, string $tipoDte, array $receptor): void
    {
        $contribuyente = ! empty($receptor['nit']);
        $match = match (true) {
            $contribuyente => ['nit' => $receptor['nit']],
            ! empty($receptor['numDocumento']) => ['tipoDocumento' => $receptor['tipoDocumento'] ?? null, 'numDocumento' => $receptor['numDocumento']],
            default => ['nombre' => $receptor['nombre'] ?? null, 'nit' => null, 'numDocumento' => null],
        };
        if (empty(array_filter($match))) {
            return; // anonymous consumidor final: nothing to remember
        }

        $cliente = Cliente::where('company_id', $companyId)->where($match)->first() ?? new Cliente();
        $cliente->fill(array_intersect_key($receptor, array_flip((new Cliente())->getFillable())) + [
            'tipo' => $contribuyente ? 'contribuyente' : 'consumidor', 'activo' => true,
        ]);
        $cliente->company_id = $companyId;
        $cliente->ultimo_uso = now();
        $cliente->usos = (int) $cliente->usos + 1;
        $cliente->save();
    }
}
