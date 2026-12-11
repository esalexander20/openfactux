<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use App\Services\Dte\Catalogos;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SucursalController extends Controller
{
    public function index(Request $request)
    {
        $sucursales = Sucursal::where('company_id', $request->user()->company_id)->orderBy('codEstableMH')->get();
        $puntos = PuntoVenta::where('company_id', $request->user()->company_id)->get()->groupBy('sucursal_id');

        return $sucursales->map(fn ($s) => $s->toArray() + ['puntos_venta' => $puntos->get((string) $s->getKey(), collect())->values()]);
    }

    public function show(Request $request, string $id)
    {
        return $this->find($request, $id);
    }

    public function store(Request $request)
    {
        $sucursal = new Sucursal($this->validated($request));
        $sucursal->company_id = $request->user()->company_id;
        $sucursal->save();

        return response()->json($sucursal, 201);
    }

    public function update(Request $request, string $id)
    {
        $sucursal = $this->find($request, $id);
        $sucursal->update($this->validated($request, $sucursal));

        return $sucursal;
    }

    public function destroy(Request $request, string $id)
    {
        // Soft-disable: DTEs already reference this establishment.
        $this->find($request, $id)->update(['activo' => false]);

        return response()->noContent();
    }

    private function find(Request $request, string $id): Sucursal
    {
        return Sucursal::where('_id', $id)->where('company_id', $request->user()->company_id)->firstOrFail();
    }

    private function validated(Request $request, ?Sucursal $current = null): array
    {
        $data = $request->validate(self::rules());

        $dup = Sucursal::where('company_id', $request->user()->company_id)->where('codEstableMH', $data['codEstableMH'])
            ->when($current, fn ($q) => $q->where('_id', '!=', $current->getKey()))->exists();
        if ($dup) {
            throw ValidationException::withMessages(['codEstableMH' => 'El código MH ya existe en otra sucursal.']);
        }

        return $data;
    }

    public static function rules(): array
    {
        return [
            'nombre' => 'required|string|max:150',
            'tipoEstablecimiento' => ['required', 'string', Catalogos::rule('CAT-009')],
            'codEstableMH' => 'required|regex:/^[A-Z0-9]{4}$/',
            'codEstable' => 'nullable|string|size:4', // Hacienda's emisor.codEstable is exactly 4 chars
            'telefono' => 'nullable|string|min:8|max:30',
            'correo' => 'nullable|email|max:100',
            'activo' => 'boolean',
            'direccion' => ['required', 'array', Catalogos::direccionRule()],
            'direccion.departamento' => 'required|digits:2',
            'direccion.municipio' => 'required|digits:2',
            'direccion.distrito' => 'required|digits:2',
            'direccion.complemento' => 'required|string|max:200',
        ];
    }
}
