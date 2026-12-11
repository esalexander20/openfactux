<?php

use App\Models\MhDteReception;
use App\Services\Dte\HaciendaException;
use App\Services\MHService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests(); // no test can ever reach Hacienda or the firmador
    config(['hacienda.allow_production' => false]);
    wipeTestDb();
});

it('rejects unauthenticated access', function () {
    $this->postJson('/api/dtes/01/emit', [])->assertUnauthorized();
    $this->getJson('/api/dtes')->assertUnauthorized();
});

it('forbids using a punto de venta from another company', function () {
    $a = tenant('00000000000001');
    $b = tenant('00000000000002');
    Sanctum::actingAs($a['user']);

    $this->postJson('/api/dtes/01/validate', ['punto_venta_id' => (string) $b['pos']->getKey(), 'dte' => ['x' => 1]])->assertForbidden();
});

it('rejects DTE types without a v2 schema (07, 15)', function () {
    $a = tenant('00000000000001');
    Sanctum::actingAs($a['user']);

    $this->postJson('/api/dtes/07/validate', ['punto_venta_id' => (string) $a['pos']->getKey(), 'dte' => ['x' => 1]])->assertStatus(422);
    $this->postJson('/api/dtes/15/emit', ['punto_venta_id' => (string) $a['pos']->getKey(), 'dte' => ['x' => 1]])->assertStatus(422);
});

it('never returns hacienda secrets and stores them encrypted', function () {
    $a = tenant('00000000000001');
    Sanctum::actingAs($a['user']);

    $json = $this->getJson('/api/company')->assertOk()->assertJsonPath('has_mh_password', true)->getContent();
    expect($json)->not->toContain('secret-mh')->not->toContain('secret-pri');
    expect(DB::connection('mongodb')->getCollection('companies')->findOne()['mh_password'])->not->toBe('secret-mh');
});

it('scopes DTE listing to the user company and restricts writes to admins', function () {
    $a = tenant('00000000000001', 'emisor');
    $b = tenant('00000000000002');
    MhDteReception::create(['company_id' => (string) $b['company']->getKey(), 'codigo_generacion' => 'B-DTE', 'estado' => 'PROCESADO']);
    Sanctum::actingAs($a['user']);

    $this->getJson('/api/dtes')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/dtes/B-DTE')->assertNotFound();
    $this->postJson('/api/sucursales', [])->assertForbidden();
});

it('only allows CORS for the configured frontend origin', function () {
    $acao = fn ($origin) => $this->call('OPTIONS', '/api/me', [], [], [], ['HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET'])
        ->headers->get('Access-Control-Allow-Origin');
    expect($acao('http://localhost:3000'))->toBe('http://localhost:3000')
        ->and($acao('https://evil.test'))->not->toBe('https://evil.test');
});

describe('production guard (ambiente 01)', function () {
    it('blocks emission for a company configured in production', function () {
        $a = tenant('00000000000001', ambiente: '01');
        Sanctum::actingAs($a['user']);

        $this->postJson('/api/dtes/03/validate', ['punto_venta_id' => (string) $a['pos']->getKey(), 'dte' => ['x' => 1]])->assertForbidden();
        $this->postJson('/api/dtes/03/emit', ['punto_venta_id' => (string) $a['pos']->getKey(), 'dte' => ['x' => 1]])->assertForbidden();
        Http::assertNothingSent();
    });

    it('cannot switch a company to production', function () {
        $a = tenant('00000000000001');
        Sanctum::actingAs($a['user']);
        $c = $a['company']->only(['nit', 'nrc', 'nombre', 'codActividad', 'descActividad', 'telefono', 'correo', 'direccion']);

        $this->putJson('/api/company', $c + ['ambiente' => '01'])->assertStatus(422)->assertJsonValidationErrors('ambiente');
        $this->putJson('/api/company', $c + ['ambiente' => '00'])->assertOk();
    });

    it('MHService refuses to send to production before any HTTP request', function () {
        expect(fn () => app(MHService::class)->send(['ambiente' => '01', 'tipoDte' => '03'], 'u', 'p'))
            ->toThrow(HaciendaException::class, 'producción');
        Http::assertNothingSent();
    });

    it('exposes the production flag to the UI', function () {
        $a = tenant('00000000000001');
        Sanctum::actingAs($a['user']);

        $this->getJson('/api/me')->assertJsonPath('production_enabled', false)->assertJsonPath('tipos_soportados.03.version', 4);
    });
});

it('requires the sucursal internal code to be exactly 4 chars, as Hacienda schemas do', function () {
    $rule = ['codEstable' => App\Http\Controllers\Api\SucursalController::rules()['codEstable']];
    expect(validator(['codEstable' => '1'], $rule)->fails())->toBeTrue()
        ->and(validator(['codEstable' => '0001'], $rule)->passes())->toBeTrue()
        ->and(validator(['codEstable' => null], $rule)->passes())->toBeTrue();
});
