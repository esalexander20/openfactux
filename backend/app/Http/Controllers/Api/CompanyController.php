<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Dte\Catalogos;
use Illuminate\Http\Request;

class CompanyController extends Controller
{
    public function show(Request $request)
    {
        return Company::findOrFail($request->user()->company_id);
    }

    public function update(Request $request)
    {
        $company = Company::findOrFail($request->user()->company_id);

        $rules = self::rules();
        if (config('hacienda.local.enabled')) {
            $rules['ambiente'][1] .= ',11'; // "11" = local mode: our own code, not Hacienda's; the DTE still carries 00
        }
        // Optional modules (off by default, not part of onboarding): Cobro rápido and Caja
        $rules['modo_servicios'] = 'sometimes|boolean';
        $rules['modo_caja'] = 'sometimes|boolean';
        $rules['modo_inventario'] = 'sometimes|boolean';
        $rules['modo_cotizaciones'] = 'sometimes|boolean';
        $data = $request->validate($rules);
        $data['envio_local'] = $data['ambiente'] === '11';
        if ($data['envio_local']) {
            $data['ambiente'] = '00';
        }

        foreach (['mh_user', 'mh_password', 'password_pri'] as $secret) {
            if (blank($data[$secret] ?? null)) {
                unset($data[$secret]);
            }
        }

        $antes = $company->only(['nit', 'nrc', 'nombre', 'nombreComercial', 'codActividad', 'descActividad', 'telefono', 'correo', 'direccion', 'ambiente', 'envio_local', 'modo_servicios', 'modo_caja', 'modo_inventario', 'modo_cotizaciones']);
        $company->update($data);
        $request->attributes->set('bitacora.detalle', self::cambios($antes, $company, $data));

        return $company->fresh();
    }

    /** Bitácora detail: which fields changed (names only for data; ambiente values; secrets only as "credenciales"). */
    private static function cambios(array $antes, Company $c, array $data): string
    {
        $amb = fn ($local, $a) => $local ? '11' : ($a ?? '00');
        $cambios = [];
        if ($amb($antes['envio_local'] ?? false, $antes['ambiente'] ?? null) !== $amb($c->envio_local, $c->ambiente)) {
            $cambios[] = 'ambiente '.$amb($antes['envio_local'] ?? false, $antes['ambiente'] ?? null).' → '.$amb($c->envio_local, $c->ambiente);
        }
        foreach (['modo_servicios' => 'cobro rápido', 'modo_caja' => 'caja', 'modo_inventario' => 'inventario', 'modo_cotizaciones' => 'cotizaciones'] as $k => $nombre) {
            if ((bool) ($antes[$k] ?? false) !== (bool) $c->$k) {
                $cambios[] = $nombre.' '.($c->$k ? 'activado' : 'desactivado');
            }
        }
        foreach (['nit', 'nrc', 'nombre', 'nombreComercial', 'codActividad', 'descActividad', 'telefono', 'correo', 'direccion'] as $k) {
            if (json_encode($antes[$k] ?? null) !== json_encode($c->$k)) {
                $cambios[] = $k;
            }
        }
        if (array_intersect(['mh_user', 'mh_password', 'password_pri'], array_keys($data))) {
            $cambios[] = 'credenciales de Hacienda';
        }

        return $cambios ? implode(', ', $cambios) : 'sin cambios';
    }

    /** Company data rules (also used by the onboarding wizard). */
    public static function rules(bool $withSecrets = true): array
    {
        $rules = [
            'nit' => 'required|digits:14',
            'nrc' => 'required|regex:/^\d{1,8}$/',
            'nombre' => 'required|string|max:250',
            'nombreComercial' => 'nullable|string|max:150',
            'codActividad' => ['required', 'string', Catalogos::rule('CAT-019')],
            'descActividad' => 'required|string|max:150',
            'telefono' => 'required|string|min:8|max:30',
            'correo' => 'required|email|max:100',
            'ambiente' => ['required', config('hacienda.allow_production') ? 'in:00,01' : 'in:00'],
            'direccion' => ['required', 'array', Catalogos::direccionRule()],
            'direccion.departamento' => 'required|digits:2',
            'direccion.municipio' => 'required|digits:2',
            'direccion.distrito' => 'required|digits:2',
            'direccion.complemento' => 'required|string|min:1|max:200',
        ];

        return $withSecrets ? $rules + self::secretRules() : $rules;
    }

    /** Write-only Hacienda secrets: empty means "keep current". */
    public static function secretRules(): array
    {
        return [
            'mh_user' => 'nullable|string|max:100',
            'mh_password' => 'nullable|string|max:255',
            'password_pri' => 'nullable|string|max:255',
        ];
    }
}
