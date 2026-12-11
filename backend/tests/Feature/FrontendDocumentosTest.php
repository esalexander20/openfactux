<?php

use App\Models\MhDteReception;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/*
| Cross-stack loop: documents built by the frontend builders (frontend/lib/documentos.ts, exported by
| `npx tsx lib/documentos.fixtures.ts`) must pass Hacienda's official schemas + business rules + catalogs.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    wipeTestDb();
});

dataset('documentos del frontend', fn () => collect(glob(__DIR__.'/../Fixtures/frontend/*.json'))
    ->mapWithKeys(fn ($f) => [basename($f, '.json') => [$f]])->all());

it('validates every document the frontend builds', function (string $file) {
    $case = json_decode(file_get_contents($file), true);
    $t = tenant('06149902901022');
    // notas need the related CCF sealed in the same company
    MhDteReception::create(['company_id' => (string) $t['company']->getKey(), 'codigo_generacion' => $case['relacionado'], 'tipo_dte' => '03', 'estado' => 'PROCESADO']);
    Sanctum::actingAs($t['user']);

    $res = $this->postJson("/api/dtes/{$case['tipo']}/validate", ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => $case['dte']])->assertOk();

    expect($res->json('errors'))->toBe([])->and($res->json('valid'))->toBeTrue();
})->with('documentos del frontend');

it('has a frontend fixture for every type the UI emits', function () {
    $tipos = collect(glob(__DIR__.'/../Fixtures/frontend/*.json'))->map(fn ($f) => json_decode(file_get_contents($f), true)['tipo'])->unique()->sort()->values()->all();
    expect($tipos)->toBe(['01', '03', '05', '06', '11', '14']);
});
