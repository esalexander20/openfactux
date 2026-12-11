<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * First-run wizard: clasificación → empresa → hacienda (optional) → establecimiento.
 * Freelancers get their single sucursal + punto de venta created automatically.
 */
class OnboardingController extends Controller
{
    public function update(Request $request)
    {
        $company = Company::findOrFail($request->user()->company_id);
        $step = $request->validate(['step' => 'required|in:clasificacion,empresa,hacienda,establecimiento'])['step'];

        switch ($step) {
            case 'clasificacion':
                $company->update($request->validate(['clasificacion' => 'required|in:freelance,pequena']));
                break;

            case 'empresa':
                $company->update($request->validate(CompanyController::rules(withSecrets: false)));
                break;

            case 'hacienda':
                $data = array_filter($request->validate(CompanyController::secretRules()), 'filled');
                $company->update($data);
                break;

            case 'establecimiento':
                if (! $company->clasificacion || ! $company->nit || ! $company->direccion) {
                    throw ValidationException::withMessages(['step' => 'Complete la clasificación y los datos de la empresa primero.']);
                }
                $this->crearEstablecimiento($request, $company);
                $company->update(['onboarding' => 'completed']);
                break;
        }

        return $company->fresh();
    }

    private function crearEstablecimiento(Request $request, Company $company): void
    {
        $cid = (string) $company->getKey();
        if (Sucursal::where('company_id', $cid)->exists()) {
            return; // idempotent: never duplicate establishments if the step is repeated
        }

        if ($company->clasificacion === 'freelance') {
            $sucursal = ['nombre' => 'Principal', 'tipoEstablecimiento' => '02', 'codEstableMH' => 'M001', 'codEstable' => null,
                'telefono' => $company->telefono, 'correo' => $company->correo, 'direccion' => $company->direccion, 'activo' => true];
            $pos = ['nombre' => 'Principal', 'codPuntoVentaMH' => 'P001', 'codPuntoVenta' => null];
        } else {
            $sucursal = validator((array) $request->input('sucursal'), SucursalController::rules())->validate() + ['activo' => true];
            $pos = validator((array) $request->input('punto_venta'), [
                'nombre' => 'required|string|max:150',
                'codPuntoVentaMH' => 'required|regex:/^[A-Z0-9]{4}$/',
                'codPuntoVenta' => 'nullable|string|max:15',
            ])->validate();
        }

        $s = new Sucursal($sucursal);
        $s->company_id = $cid;
        $s->save();
        $p = new PuntoVenta($pos + ['sucursal_id' => (string) $s->getKey(), 'activo' => true]);
        $p->company_id = $cid;
        $p->save();
    }
}
