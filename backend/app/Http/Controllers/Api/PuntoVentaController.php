<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PuntoVentaController extends Controller
{
    public function index(Request $request)
    {
        return PuntoVenta::where('company_id', $request->user()->company_id)
            ->when($request->query('sucursal_id'), fn ($q, $s) => $q->where('sucursal_id', (string) $s))
            ->get();
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $pos = new PuntoVenta($data);
        $pos->company_id = $request->user()->company_id;
        $pos->save();

        return response()->json($pos, 201);
    }

    public function update(Request $request, string $id)
    {
        $pos = $this->find($request, $id);
        $pos->update($this->validated($request, $pos));

        return $pos;
    }

    public function destroy(Request $request, string $id)
    {
        $this->find($request, $id)->update(['activo' => false]);

        return response()->noContent();
    }

    private function find(Request $request, string $id): PuntoVenta
    {
        return PuntoVenta::where('_id', $id)->where('company_id', $request->user()->company_id)->firstOrFail();
    }

    private function validated(Request $request, ?PuntoVenta $current = null): array
    {
        $data = $request->validate([
            'nombre' => 'required|string|max:150',
            'sucursal_id' => 'required|string|size:24',
            'codPuntoVentaMH' => 'required|regex:/^[A-Z0-9]{4}$/',
            'codPuntoVenta' => 'nullable|string|max:15',
            'activo' => 'boolean',
        ]);

        $cid = $request->user()->company_id;
        if (! Sucursal::where('_id', $data['sucursal_id'])->where('company_id', $cid)->exists()) {
            throw ValidationException::withMessages(['sucursal_id' => 'Sucursal no válida.']);
        }

        $dup = PuntoVenta::where('company_id', $cid)->where('sucursal_id', $data['sucursal_id'])->where('codPuntoVentaMH', $data['codPuntoVentaMH'])
            ->when($current, fn ($q) => $q->where('_id', '!=', $current->getKey()))->exists();
        if ($dup) {
            throw ValidationException::withMessages(['codPuntoVentaMH' => 'El código MH ya existe en esta sucursal.']);
        }

        return $data;
    }
}
