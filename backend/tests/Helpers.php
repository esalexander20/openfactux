<?php

use App\Models\Company;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function wipeTestDb(): void
{
    expect(config('database.connections.mongodb.database'))->toBe('facturapp_test'); // never wipe real data
    foreach (['users', 'companies', 'sucursals', 'punto_ventas', 'mh_dte_receptions', 'mh_access_tokens', 'personal_access_tokens', 'cache', 'clientes', 'items', 'dte_eventos', 'contingencias', 'bitacora', 'turnos', 'movimientos_inventario', 'item_fotos', 'cotizaciones'] as $c) {
        DB::connection('mongodb')->getCollection($c)->deleteMany([]);
    }
}

/** Company + sucursal + POS + user. $emisor overrides company/sucursal data (e.g. from a real document). */
function tenant(string $nit, string $role = 'admin', array $emisor = [], string $ambiente = '00', string $estab = 'M001', string $pv = 'P001'): array
{
    $dir = $emisor['direccion'] ?? ['departamento' => '06', 'municipio' => '23', 'distrito' => '14', 'complemento' => 'X'];
    $company = Company::create([
        'nit' => $nit, 'nrc' => $emisor['nrc'] ?? '123456', 'nombre' => $emisor['nombre'] ?? "EMPRESA $nit",
        'nombreComercial' => $emisor['nombreComercial'] ?? null,
        'codActividad' => $emisor['codActividad'] ?? '62010', 'descActividad' => $emisor['descActividad'] ?? 'Programación',
        'telefono' => $emisor['telefono'] ?? '22223333', 'correo' => $emisor['correo'] ?? 'a@b.sv', 'ambiente' => $ambiente,
        'direccion' => $dir, 'mh_user' => $nit, 'mh_password' => 'secret-mh', 'password_pri' => 'secret-pri',
    ]);
    $company->certificado = ['estado' => 'verificado', 'nit' => $nit]; // emission tests assume a working firmador certificate
    $company->save();
    $suc = new Sucursal(['nombre' => 'Central', 'tipoEstablecimiento' => $emisor['tipoEstablecimiento'] ?? '02',
        'codEstableMH' => $estab, 'codEstable' => $emisor['codEstable'] ?? null, 'activo' => true, 'direccion' => $dir]);
    $suc->company_id = (string) $company->getKey();
    $suc->save();
    $pos = new PuntoVenta(['nombre' => 'Caja 1', 'sucursal_id' => (string) $suc->getKey(), 'codPuntoVentaMH' => $pv,
        'codPuntoVenta' => $emisor['codPuntoVenta'] ?? null, 'activo' => true]);
    $pos->company_id = (string) $company->getKey();
    $pos->save();
    $user = new User(['name' => 'U', 'email' => "$nit-$role@test.sv", 'password' => 'Password12345']);
    $user->forceFill(['company_id' => (string) $company->getKey(), 'role' => $role])->save();

    return compact('company', 'suc', 'pos', 'user');
}

/** Turns a complete DTE (official example or real document) into the client input our API accepts. */
function inputFrom(array $doc): array
{
    unset($doc['identificacion'], $doc['firmaElectronica'], $doc['selloRecibido']);

    return $doc;
}

function fixture(string $name): array
{
    return json_decode(file_get_contents(__DIR__.'/Fixtures/hacienda/'.$name), true);
}
