<?php

use App\Models\Company;
use App\Models\Contingencia;
use App\Models\MhDteReception;
use App\Services\Dte\DtePipeline;
use App\Services\Dte\HaciendaLocal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests(); // any request not faked below fails the test (e.g. Hacienda while offline)
    wipeTestDb();
    $this->doc = fixture('01-factura-v2.json');
    $this->t = tenant($this->doc['emisor']['nit'], 'admin', $this->doc['emisor']);
    Sanctum::actingAs($this->t['user']);
    $this->pv = (string) $this->t['pos']->getKey();
    $this->emitir = fn () => $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => $this->pv, 'dte' => inputFrom($this->doc)]);
    $this->responsable = ['nombreResponsable' => 'RESPONSABLE PRUEBA', 'tipoDocResponsable' => '36', 'numeroDocResponsable' => '06142803901121'];
});

function contB64(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** Firmador that returns a JWS carrying the real payload (so the stored and sent documents can be inspected). */
function firmadorFake(): array
{
    return ['*/firmardocumento/' => fn ($req) => Http::response(['status' => 'OK',
        'body' => contB64('{"alg":"RS512"}').'.'.contB64(json_encode($req['dteJson'])).'.firma'])];
}

function payload(string $jws): array
{
    return json_decode(base64_decode(strtr(explode('.', $jws)[1], '-_', '+/')), true);
}

it('activates one contingency per punto de venta and validates it', function () {
    $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 5])->assertStatus(422)->assertJsonValidationErrors('motivo');
    $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 3, 'inicio' => now()->addHour()->toIso8601String()])
        ->assertStatus(422)->assertJsonValidationErrors('inicio');

    $other = tenant('06140101001010', 'admin');
    $this->postJson('/api/contingencias', ['punto_venta_id' => (string) $other['pos']->getKey(), 'tipo' => 3])->assertForbidden(); // not my POS

    $id = $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 3])->assertCreated()
        ->assertJsonPath('estado', 'ACTIVA')->assertJsonPath('tipo_texto', 'Falla en el suministro de servicio de Internet del Emisor')->json('id');
    $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 3])->assertStatus(409);
    $this->getJson('/api/me')->assertJsonPath('contingencias.0.id', $id)->assertJsonPath('contingencias.0.estado', 'ACTIVA');

    Sanctum::actingAs($other['user']);
    $this->getJson("/api/contingencias/$id")->assertNotFound(); // other company
    $this->postJson("/api/contingencias/$id/cerrar")->assertNotFound();
});

it('issues documents offline during a contingency, signed and kept, without contacting Hacienda', function () {
    Http::fake(firmadorFake()); // only the (local) firmador answers: Hacienda is unreachable
    $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 3])->assertCreated();

    $r = ($this->emitir)()->assertCreated()->assertJsonPath('estado', 'CONTINGENCIA')->assertJsonPath('sello_recibido', null);
    $doc = MhDteReception::where('codigo_generacion', $r->json('codigo_generacion'))->first();
    $id = $doc->dte_json['identificacion'];
    expect([$id['tipoModelo'], $id['tipoOperacion'], $id['tipoContingencia'], $id['motivoContin']])->toBe([2, 2, 3, null])
        ->and(payload($doc->signed_dte)['identificacion']['tipoOperacion'])->toBe(2) // what was signed is what will be sent
        ->and(app(DtePipeline::class)->errors('01', $doc->dte_json, $this->t['company']))->toBe([]) // official schema + rules
        ->and($doc->contingencia_id)->not->toBeNull();
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'mh.gob.sv'));
});

it('sends the event after the failure, then the documents in lotes, and each document gets its own seal', function () {
    $this->lote = null;
    Http::fake(firmadorFake() + [
        '*/seguridad/auth' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer t']]),
        '*/contingencia' => Http::response(['estado' => 'RECIBIDO', 'fechaHora' => '07/12/2026 10:00:00', 'mensaje' => 'Evento recibido',
            'selloRecibido' => '2026CONTINGENCIA0000000000000000000000001', 'observaciones' => []]),
        '*/recepcionlote/' => function ($req) {
            test()->lote = $req->data();

            return Http::response(['estado' => 'RECIBIDO', 'codigoLote' => 'LOTE-1']);
        },
        '*/recepcion/consultadtelote/LOTE-1' => fn () => Http::response([
            'procesados' => [['codigoGeneracion' => test()->codigos[0], 'estado' => 'PROCESADO', 'selloRecibido' => '2026AAAA0000000000000000000000000000000A',
                'fhProcesamiento' => '07/12/2026 10:05:00', 'codigoMsg' => '001', 'descripcionMsg' => 'RECIBIDO', 'observaciones' => []]],
            'rechazados' => [['codigoGeneracion' => test()->codigos[1], 'estado' => 'RECHAZADO', 'codigoMsg' => '004',
                'descripcionMsg' => 'RECHAZADO', 'observaciones' => ['[receptor.correo] dato inválido']]],
        ]),
        '*/recepciondte' => Http::response(['estado' => 'PROCESADO', 'selloRecibido' => '2026BBBB0000000000000000000000000000000B',
            'fhProcesamiento' => '07/12/2026 11:00:00', 'codigoMsg' => '001', 'descripcionMsg' => 'RECIBIDO', 'observaciones' => []]),
    ]);
    $id = $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 1])->json('id');
    $this->codigos = [($this->emitir)()->json('codigo_generacion'), ($this->emitir)()->json('codigo_generacion')];

    $this->postJson("/api/contingencias/$id/evento", $this->responsable)->assertStatus(409); // still active
    $this->postJson("/api/contingencias/$id/transmitir")->assertStatus(409); // no event yet
    $k = $this->postJson("/api/contingencias/$id/cerrar")->assertOk()->assertJsonPath('estado', 'CERRADA')->assertJsonPath('documentos_total', 2);
    expect(Carbon\Carbon::parse($k->json('fin'))->diffInHours(Carbon\Carbon::parse($k->json('plazos.evento_vence'))))->toEqual(24.0);

    $ev = $this->postJson("/api/contingencias/$id/evento?validar=1", $this->responsable)->assertOk()->assertJsonPath('valid', true)->json('evento');
    expect(array_column($ev['detalleDTE'], 'codigoGeneracion'))->toBe($this->codigos)
        ->and($ev['motivo']['tipoContingencia'])->toBe(1)->and($ev['emisor']['codPuntoVentaMH'])->toBe('P001');

    $this->postJson("/api/contingencias/$id/evento", $this->responsable)->assertOk()
        ->assertJsonPath('estado', 'EVENTO_ACEPTADO')->assertJsonPath('evento.sello', '2026CONTINGENCIA0000000000000000000000001')
        ->assertJsonMissingPath('evento.json'); // the signed event stays on the server
    Http::assertSent(fn ($req) => str_ends_with($req->url(), '/contingencia') && $req['version'] === 4 && $req['ambiente'] === '00'
        && payload($req['documento'])['detalleDTE'][1]['codigoGeneracion'] === $this->codigos[1]);

    $this->postJson("/api/contingencias/$id/transmitir")->assertOk()->assertJsonPath('estado', 'COMPLETADA')
        ->assertJsonPath('resultado.enviados', 2)->assertJsonPath('resultado.respondidos', 2);
    expect($this->lote['nitEmisor'])->toBe($this->doc['emisor']['nit'])->and($this->lote['version'])->toBe(1)
        ->and($this->lote['idEnvio'])->toMatch('/^[A-F0-9-]{36}$/')->and($this->lote['documentos'])->toHaveCount(2);
    $ok = MhDteReception::where('codigo_generacion', $this->codigos[0])->first();
    $mal = MhDteReception::where('codigo_generacion', $this->codigos[1])->first();
    expect([$ok->estado, $ok->sello_recibido])->toBe(['PROCESADO', '2026AAAA0000000000000000000000000000000A'])
        ->and([$mal->estado, $mal->observaciones])->toBe(['RECHAZADO', ['[receptor.correo] dato inválido']]);

    // the punto de venta is back to normal: the next document goes straight to Hacienda with tipoModelo 1
    $n = ($this->emitir)()->assertCreated()->assertJsonPath('estado', 'PROCESADO')->json('codigo_generacion');
    expect(MhDteReception::where('codigo_generacion', $n)->first()->dte_json['identificacion']['tipoModelo'])->toBe(1);
});

it('keeps the contingency closed when Hacienda is down or rejects the event, so it can be sent again', function () {
    $this->intento = 0;
    Http::fake(firmadorFake() + [
        '*/seguridad/auth' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer t']]),
        '*/contingencia' => function () {
            return match (test()->intento++) {
                0 => throw new ConnectionException('sin internet'),
                1 => Http::response(['estado' => 'RECHAZADO', 'mensaje' => 'Evento rechazado', 'observaciones' => ['fFin fuera de plazo']]),
                default => Http::response(['estado' => 'RECIBIDO', 'selloRecibido' => '2026CONTINGENCIA0000000000000000000000002']),
            };
        },
    ]);
    $id = $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 2])->json('id');
    ($this->emitir)()->assertCreated();
    $this->postJson("/api/contingencias/$id/cerrar")->assertOk();

    $this->postJson("/api/contingencias/$id/evento", $this->responsable)->assertStatus(502)->assertJsonPath('tipo', 'unavailable');
    expect(Contingencia::find($id)->estado)->toBe('CERRADA');
    $this->postJson("/api/contingencias/$id/evento", $this->responsable)->assertStatus(422)
        ->assertJsonPath('estado', 'CERRADA')->assertJsonPath('evento.estado', 'RECHAZADO')->assertJsonPath('evento.observaciones', ['fFin fuera de plazo']);
    $this->postJson("/api/contingencias/$id/evento", $this->responsable)->assertOk()->assertJsonPath('estado', 'EVENTO_ACEPTADO');
});

it('completes a contingency with no documents at once, and only emisor/admin roles manage contingencias', function () {
    $id = $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 4])->json('id');
    $this->postJson("/api/contingencias/$id/cerrar")->assertOk()->assertJsonPath('estado', 'COMPLETADA'); // nothing to report

    $lector = new App\Models\User(['name' => 'L', 'email' => 'lector@test.sv', 'password' => 'Password12345']);
    $lector->forceFill(['company_id' => (string) $this->t['company']->getKey(), 'role' => 'lectura'])->save();
    Sanctum::actingAs($lector);
    $this->getJson('/api/contingencias')->assertOk()->assertJsonCount(1);
    $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 4])->assertForbidden();
});

it('runs the whole contingency in local mode with the simulator, never reaching Hacienda', function () {
    config(['hacienda.local.enabled' => true]);
    $c = Company::find($this->t['company']->getKey());
    $c->envio_local = true;
    $c->save();
    Http::fake(['*/firmardocumento/' => fn () => throw new ConnectionException('firmador apagado')]); // simulated signatures

    $id = $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 5, 'motivo' => 'Corte de prueba'])
        ->assertCreated()->assertJsonPath('simulado', true)->json('id');
    $a = ($this->emitir)()->assertCreated()->assertJsonPath('estado', 'CONTINGENCIA')->json('codigo_generacion');
    $b = ($this->emitir)()->assertCreated()->json('codigo_generacion');
    expect(MhDteReception::where('codigo_generacion', $a)->first()->dte_json['identificacion']['motivoContin'])->toBe('Corte de prueba');

    // the simulator refuses a contingency document that is not in an accepted event
    $sim = app(HaciendaLocal::class);
    $lote = $sim->enviarLote(['ambiente' => '00', 'idEnvio' => 'X', 'version' => 1, 'nitEmisor' => $this->doc['emisor']['nit'],
        'documentos' => [MhDteReception::where('codigo_generacion', $a)->first()->signed_dte]], 'u', 'p')->json('codigoLote');
    expect(implode(' ', $sim->consultarLote($lote, '00', 'u', 'p')->json('rechazados.0.observaciones')))->toContain('no está en ningún evento');

    $this->postJson("/api/contingencias/$id/cerrar")->assertOk();
    $this->postJson("/api/contingencias/$id/evento", $this->responsable)->assertOk()->assertJsonPath('estado', 'EVENTO_ACEPTADO');
    expect(Contingencia::find($id)->evento['sello'])->toStartWith('SIMULADO');

    $this->postJson("/api/contingencias/$id/transmitir")->assertOk()->assertJsonPath('estado', 'COMPLETADA')->assertJsonPath('resultado.respondidos', 2);
    expect(App\Models\Cliente::where('company_id', (string) $c->getKey())->count())->toBe(1); // receptor remembered once sealed
    foreach ([$a, $b] as $codigo) {
        $d = MhDteReception::where('codigo_generacion', $codigo)->first();
        expect($d->estado)->toBe('PROCESADO')->and($d->sello_recibido)->toStartWith('SIMULADO')->toHaveLength(40);
    }
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'mh.gob.sv'));

    // a local contingency can never be finished against Hacienda
    $c->envio_local = false;
    $c->save();
    $id2 = Contingencia::create(['company_id' => (string) $c->getKey(), 'punto_venta_id' => $this->pv, 'estado' => 'EVENTO_ACEPTADO',
        'simulado' => true, 'tipo' => 3, 'inicio' => now()->subHour(), 'fin' => now(), 'ambiente' => '00', 'lotes' => []])->getKey();
    $this->postJson("/api/contingencias/$id2/transmitir")->assertStatus(409);
});

it('can send the documents one by one to recepciondte instead of lotes (HACIENDA_CONTINGENCIA_ENVIO=individual)', function () {
    config(['hacienda.contingencia.envio' => 'individual']);
    Http::fake(firmadorFake() + [
        '*/seguridad/auth' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer t']]),
        '*/contingencia' => Http::response(['estado' => 'RECIBIDO', 'selloRecibido' => '2026CONTINGENCIA0000000000000000000000003']),
        '*/recepciondte' => Http::response(['estado' => 'PROCESADO', 'selloRecibido' => '2026CCCC0000000000000000000000000000000C',
            'fhProcesamiento' => '07/12/2026 12:00:00', 'codigoMsg' => '001', 'descripcionMsg' => 'RECIBIDO', 'observaciones' => []]),
    ]);
    $id = $this->postJson('/api/contingencias', ['punto_venta_id' => $this->pv, 'tipo' => 1])->json('id');
    $codigo = ($this->emitir)()->assertJsonPath('estado', 'CONTINGENCIA')->json('codigo_generacion');
    $this->postJson("/api/contingencias/$id/cerrar");
    $this->postJson("/api/contingencias/$id/evento", $this->responsable)->assertOk();

    $this->postJson("/api/contingencias/$id/transmitir")->assertOk()->assertJsonPath('estado', 'COMPLETADA')->assertJsonPath('resultado.enviados', 1);
    Http::assertSent(fn ($req) => str_ends_with($req->url(), '/recepciondte') && payload($req['documento'])['identificacion']['tipoModelo'] === 2);
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'recepcionlote'));
    expect(MhDteReception::where('codigo_generacion', $codigo)->first()->sello_recibido)->toBe('2026CCCC0000000000000000000000000000000C');
});
