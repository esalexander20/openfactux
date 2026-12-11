<?php

use App\Services\Dte\CatalogoImporter;
use App\Services\Dte\Catalogos;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests();
    wipeTestDb();
});

it('imports the official workbook with departamento for every municipio and distrito', function () {
    $xlsx = base_path('../docs/catalogos/Catálogos - Facturación Electrónica.xlsx');
    if (! is_file($xlsx)) {
        $this->markTestSkipped('workbook not present');
    }
    $c = app(CatalogoImporter::class)->parse($xlsx)['catalogos'];
    $real = fn ($cat) => array_values(array_filter($c[$cat]['items'], fn ($i) => $i['codigo'] !== '00'));

    expect($real('CAT-012'))->toHaveCount(14)
        ->and($real('CAT-013'))->toHaveCount(44)
        ->and($real('CAT-008'))->toHaveCount(262)
        ->and(collect($real('CAT-013'))->every(fn ($i) => isset($i['departamento'])))->toBeTrue()
        ->and(collect($real('CAT-008'))->every(fn ($i) => isset($i['departamento'])))->toBeTrue();

    // The committed JSON is exactly what the workbook produces.
    expect(Catalogos::all()['catalogos'])->toBe($c);
});

it('knows the codes used by real accepted documents', function () {
    expect(Catalogos::has('CAT-019', '62010'))->toBeTrue()
        ->and(Catalogos::has('CAT-013', '23', '06'))->toBeTrue()   // San Salvador Centro
        ->and(Catalogos::has('CAT-008', '14', '06'))->toBeTrue()   // San Salvador
        ->and(Catalogos::has('CAT-014', 59))->toBeTrue()
        ->and(Catalogos::has('CAT-019', '99999'))->toBeFalse();
});

it('rejects a municipio or distrito that belongs to another departamento', function () {
    expect(Catalogos::direccionErrors(['departamento' => '06', 'municipio' => '23', 'distrito' => '14'], '/d'))->toBe([]);

    $errors = collect(Catalogos::direccionErrors(['departamento' => '09', 'municipio' => '23', 'distrito' => '33'], '/d'))->pluck('path');
    expect($errors)->toContain('/d/municipio')->toContain('/d/distrito');
});

it('reports unknown catalog codes when validating a DTE', function () {
    $doc = fixture('01-factura-v2.json');
    preg_match('/^DTE-\d{2}-([MBSP]\d{3})(P\d{3})-/', $doc['identificacion']['numeroControl'], $m);
    $t = tenant($doc['emisor']['nit'], 'admin', $doc['emisor'], '00', $m[1], $m[2]);
    $doc['receptor']['codActividad'] = '99999';
    $doc['cuerpoDocumento'][0]['uniMedida'] = 999;
    $doc['receptor']['direccion']['distrito'] = '99';
    Sanctum::actingAs($t['user']);

    $paths = collect($this->postJson('/api/dtes/01/validate', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])
        ->json('errors'))->pluck('path');

    expect($paths)->toContain('/receptor/codActividad')->toContain('/cuerpoDocumento/0/uniMedida')->toContain('/receptor/direccion/distrito');
});

it('rejects saving a company with an invalid address or activity', function () {
    $t = tenant('00000000000001');
    Sanctum::actingAs($t['user']);
    $c = $t['company']->only(['nit', 'nrc', 'nombre', 'descActividad', 'telefono', 'correo']) + ['ambiente' => '00'];

    $this->putJson('/api/company', $c + ['codActividad' => '99999', 'direccion' => ['departamento' => '09', 'municipio' => '23', 'distrito' => '14', 'complemento' => 'X']])
        ->assertStatus(422)->assertJsonValidationErrors(['codActividad', 'direccion']);
    $this->putJson('/api/company', $c + ['codActividad' => '62010', 'direccion' => ['departamento' => '06', 'municipio' => '23', 'distrito' => '14', 'complemento' => 'X']])
        ->assertOk();
});

it('serves catalogs publicly with caching headers and filtering', function () {
    $res = $this->getJson('/api/catalogos?cat=CAT-012,CAT-013')->assertOk()
        ->assertHeader('ETag')->assertJsonPath('catalogos.CAT-012.items.6.valor', 'San Salvador');
    expect($res->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=86400')
        ->and(array_keys($res->json('catalogos')))->toBe(['CAT-012', 'CAT-013']);

    $this->get('/api/catalogos?cat=CAT-012,CAT-013', ['If-None-Match' => $res->headers->get('ETag')])->assertStatus(304);
});
