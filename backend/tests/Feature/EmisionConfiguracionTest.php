<?php

use App\Models\MhDteReception;
use App\Models\PuntoVenta;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['hacienda.allow_production' => false]);
    wipeTestDb();
});

function facturaLista(): array
{
    $doc = fixture('01-factura-v2.json');
    preg_match('/^DTE-\d{2}-([MBSP]\d{3})(P\d{3})-/', $doc['identificacion']['numeroControl'], $m);

    return [$doc, tenant($doc['emisor']['nit'], 'admin', $doc['emisor'], '00', $m[1], $m[2])];
}

it('lists exactly what is missing instead of trying to sign without credentials', function () {
    [$doc, $t] = facturaLista();
    $t['company']->unset(['mh_password', 'password_pri']); $t['company']->save(); // like a freelancer who skipped the Hacienda step
    Sanctum::actingAs($t['user']);
    $body = ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)];

    $this->postJson('/api/dtes/01/validate', $body)->assertOk()->assertJsonPath('valid', true)
        ->assertJsonPath('faltantes', ['Contraseña API de Hacienda', 'Contraseña de la llave privada (firmador)']);

    $this->postJson('/api/dtes/01/emit', $body)->assertStatus(422)
        ->assertJsonPath('tipo', 'configuracion')
        ->assertJsonPath('faltantes', ['Contraseña API de Hacienda', 'Contraseña de la llave privada (firmador)'])
        ->assertJsonPath('ambiente', '00');

    $this->getJson('/api/me')->assertJsonPath('company.faltantes_envio.0', 'Contraseña API de Hacienda');
    Http::assertNothingSent();
    expect(PuntoVenta::find($t['pos']->getKey())->correlativos[PuntoVenta::claveCorrelativo('00', (int) now('America/El_Salvador')->format('Y'), '01')] ?? null)->toBeNull();
});

it('explains a missing firmador certificate and gives the control number back', function (mixed $mensaje) {
    [$doc, $t] = facturaLista();
    Http::fake([
        // The answer reported from the real firmador: HTTP 200 with status ERROR
        '*/firmardocumento/' => Http::response(['status' => 'ERROR', 'body' => ['codigo' => '809', 'mensaje' => $mensaje]]),
    ]);
    Sanctum::actingAs($t['user']);

    $res = $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])
        ->assertStatus(422)->assertJsonPath('tipo', 'configuracion');

    expect($res->json('message'))->toContain('certificado de firma del NIT '.$doc['emisor']['nit'])->toContain('uploads');
    expect(PuntoVenta::find($t['pos']->getKey())->correlativos[PuntoVenta::claveCorrelativo('00', (int) now('America/El_Salvador')->format('Y'), '01')])->toBe(0) // reserved number released
        ->and(MhDteReception::count())->toBe(0);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'firmardocumento') && $r['nit'] === $doc['emisor']['nit'] && $r['passwordPri'] === 'secret-pri');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'recepciondte'));
})->with([
    'string' => '/uploads/06142803901121.crt (No such file or directory)',
    'array' => [['/uploads/06142803901121.crt (No such file or directory)']],
]);

it('sends the test ambiente to the test firmador when configured', function () {
    config(['hacienda.firmador.00' => 'http://firmador-pruebas.local:8213/firmardocumento/']);
    [$doc, $t] = facturaLista();
    Http::fake([
        'firmador-pruebas.local:8213/*' => Http::response(['status' => 'OK', 'body' => 'eyJ.e30.sig']),
        '*/seguridad/auth' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer t']]),
        '*/recepciondte' => Http::response(['estado' => 'PROCESADO', 'selloRecibido' => str_repeat('B', 40), 'fhProcesamiento' => '05/12/2026 10:00:00']),
    ]);
    Sanctum::actingAs($t['user']);

    $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])->assertCreated();
    Http::assertSent(fn ($r) => str_contains($r->url(), 'firmador-pruebas.local:8213'));
});

it('keeps the number when another emission already took the next one', function () {
    [, $t] = facturaLista();
    $pos = PuntoVenta::find($t['pos']->getKey());
    $mine = $pos->nextCorrelativo('01', '00', 2027);   // 1
    $pos->nextCorrelativo('01', '00', 2027); // 2, taken concurrently
    $pos->releaseCorrelativo('01', '00', 2027, $mine); // must NOT decrement: 2 is in use

    expect(PuntoVenta::find($t['pos']->getKey())->correlativos['00-2027-01'])->toBe(2);
});

it('numbers each ambiente and each year on its own, continuing the old shared 2026 counter only in 00', function () {
    [, $t] = facturaLista();
    $pos = PuntoVenta::find($t['pos']->getKey());
    $pos->correlativos = ['01' => 7, '03' => 2]; // counter from before per-ambiente numbering
    $pos->save();

    expect($pos->nextCorrelativo('01', '00', 2026))->toBe(8)   // never repeats a number Hacienda already has
        ->and($pos->nextCorrelativo('01', '00', 2026))->toBe(9)
        ->and($pos->nextCorrelativo('01', '11', 2026))->toBe(1)  // local mode: own numbering
        ->and($pos->nextCorrelativo('01', '01', 2026))->toBe(1)  // production starts at 1
        ->and($pos->nextCorrelativo('01', '00', 2027))->toBe(1)  // new year restarts
        ->and($pos->nextCorrelativo('03', '00', 2026))->toBe(3)
        ->and($pos->nextCorrelativo('05', '00', 2026))->toBe(1);
});
