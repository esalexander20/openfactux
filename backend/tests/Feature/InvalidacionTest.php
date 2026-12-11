<?php

use App\Models\Company;
use App\Models\DteEvento;
use App\Models\MhDteReception;
use App\Services\Dte\PlazoInvalidacion;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests();
    wipeTestDb();
    $this->mh = ['recepcion' => ['estado' => 'PROCESADO', 'selloRecibido' => str_repeat('A', 40), 'fhProcesamiento' => now('America/El_Salvador')->format('d/m/Y H:i:s')],
        'anular' => ['estado' => 'PROCESADO', 'selloRecibido' => str_repeat('B', 40), 'descripcionMsg' => 'Invalidación Recibida y Procesada'], 'anular_status' => 200];
    $mh = &$this->mh;
    Http::fake([ // one fake; answers switched through $this->mh
        '*/firmardocumento/' => Http::response(['status' => 'OK', 'body' => 'eyJhbGciOiJSUzUxMiJ9.e30.sig']),
        '*/seguridad/auth' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer t']]),
        '*/recepciondte' => function () use (&$mh) { return Http::response($mh['recepcion']); },
        '*/anulardte' => function () use (&$mh) { return Http::response($mh['anular'], $mh['anular_status']); },
    ]);
    $doc = fixture('01-factura-v2.json');
    $this->t = tenant($doc['emisor']['nit'], 'admin', $doc['emisor'], '00', 'M001', 'P001');
    Sanctum::actingAs($this->t['user']);
});

/** Emit an official example through the real API (Hacienda faked) and return its código de generación. */
function emitido(string $tipo, string $fixture): string
{
    $t = test()->t;

    return test()->postJson("/api/dtes/$tipo/emit", ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom(fixture($fixture))])
        ->assertCreated()->json('codigo_generacion');
}

function motivo(array $extra = []): array
{
    return $extra + [
        'tipoAnulacion' => 2, 'motivoAnulacion' => 'Cliente canceló la compra',
        'nombreResponsable' => 'RESPONSABLE', 'tipDocResponsable' => '36', 'numDocResponsable' => '06142803901121',
        'nombreSolicita' => 'PERSONA DE EJEMPLO', 'tipDocSolicita' => '13', 'numDocSolicita' => '000000000',
    ];
}

it('computes deadlines: 3 months for 01/11/14, 10th business day of next month for 03/05/06', function () {
    $tz = 'America/El_Salvador';
    expect(PlazoInvalidacion::vence('01', Carbon::parse('2026-11-30 10:00', $tz))->format('Y-m-d H:i'))->toBe('2027-02-28 23:59')
        // April 2026: 2 and 3 are Semana Santa asuetos, weekends skipped
        ->and(PlazoInvalidacion::vence('03', Carbon::parse('2026-03-19 08:00', $tz))->format('Y-m-d'))->toBe('2026-04-16')
        // January 2027: the 1st is an asueto
        ->and(PlazoInvalidacion::vence('05', Carbon::parse('2026-12-10 08:00', $tz))->format('Y-m-d'))->toBe('2027-01-15')
        ->and(PlazoInvalidacion::vence('07', Carbon::parse('2026-12-10', $tz)))->toBeNull();
});

it('invalidates a factura in the TEST environment and marks it', function () {
    $this->t['company']->forceFill(['modo_inventario' => true])->save();
    $lima = \App\Models\Item::create(['descripcion' => 'Lima', 'tipoItem' => 1, 'uniMedida' => 59, 'precio' => 3, 'codigo' => 'LIM1', 'controla_stock' => true, 'activo' => true]);
    $lima->company_id = (string) $this->t['company']->getKey();
    $lima->save();
    $suc = (string) $this->t['suc']->getKey();
    \App\Services\Inventario::mover($lima, $suc, 10, 'entrada', 'Compra');
    $codigo = emitido('01', '01-factura-v2.json');
    expect(\App\Models\Item::find($lima->getKey())->stock[$suc])->toEqual(8); // LIM1 × 2 sold
    $this->getJson("/api/dtes/$codigo")->assertOk()->assertJsonPath('invalidacion.permitida', true)
        ->assertJsonPath('invalidacion.sugerencias.tipDocSolicita', '13');

    $this->postJson("/api/dtes/$codigo/invalidar/validate", motivo())->assertOk()->assertJsonPath('valid', true)
        ->assertJsonPath('evento.identificacion.version', 3)->assertJsonPath('evento.emisor.codEstableMH', 'M001')
        ->assertJsonPath('evento.documento.selloRecibido', str_repeat('A', 40))->assertJsonPath('evento.documento.codigoGeneracionR', null);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'anulardte'));

    $this->postJson("/api/dtes/$codigo/invalidar", motivo())->assertOk()->assertJsonPath('estado', 'PROCESADO');

    Http::assertSent(fn ($r) => str_contains($r->url(), 'apitest') && str_ends_with($r->url(), '/anulardte')
        && $r['idEnvio'] === 1 && $r['version'] === 3 && $r['tipoDte'] === '01' && $r['ambiente'] === '00');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '://api.dtes.mh.gob.sv'));
    expect(MhDteReception::where('codigo_generacion', $codigo)->first()->invalidado)->toBeTrue()
        ->and(DteEvento::first()->signed)->toStartWith('eyJ')
        ->and(\App\Models\Item::find($lima->getKey())->stock[$suc])->toEqual(10); // invalidated: goods back in stock
    $this->getJson("/api/dtes/$codigo")->assertJsonPath('invalidado', true)->assertJsonPath('invalidacion.permitida', false)
        ->assertJsonPath('invalidacion.evento.estado', 'PROCESADO');
    $this->postJson("/api/dtes/$codigo/invalidar", motivo())->assertStatus(422);
    $this->get("/api/dtes/$codigo/pdf")->assertOk();
});

it('requires a valid replacement document for tipo 1 (error en el documento)', function () {
    $ccf = emitido('03', '03-credito-fiscal-v4.json');
    $otro = emitido('01', '01-factura-v2.json');
    $base = motivo(['tipoAnulacion' => 1, 'tipDocSolicita' => '36', 'numDocSolicita' => '06140101901019']);

    $this->postJson("/api/dtes/$ccf/invalidar/validate", $base)->assertStatus(422)->assertJsonValidationErrors('codigoGeneracionR');
    $this->postJson("/api/dtes/$ccf/invalidar/validate", $base + ['codigoGeneracionR' => $otro]) // different type
        ->assertOk()->assertJsonPath('valid', false)->assertJsonPath('errors.0.path', '/documento/codigoGeneracionR');

    $reemplazo = emitido('03', '03-credito-fiscal-v4.json');
    $this->postJson("/api/dtes/$ccf/invalidar/validate", $base + ['codigoGeneracionR' => $reemplazo])
        ->assertOk()->assertJsonPath('valid', true)->assertJsonPath('evento.documento.tipoDocumento', '36')
        ->assertJsonPath('evento.documento.codigoGeneracionR', $reemplazo);
});

it('blocks expired documents and documents with a related nota', function () {
    $codigo = emitido('03', '03-credito-fiscal-v4.json');
    $rec = MhDteReception::where('codigo_generacion', $codigo)->first();
    $rec->fh_procesamiento = now()->subMonths(3);
    $rec->save();

    $this->getJson("/api/dtes/$codigo")->assertJsonPath('invalidacion.permitida', false)->assertJsonPath('invalidacion.vencido', true);
    $this->postJson("/api/dtes/$codigo/invalidar", motivo())->assertStatus(422)->assertJsonPath('invalidacion.vencido', true);

    $rec->fh_procesamiento = now();
    $rec->save();
    MhDteReception::create(['company_id' => $rec->company_id, 'tipo_dte' => '05', 'estado' => 'PROCESADO', 'numero_control' => 'DTE-05-M001P001-000000000000001',
        'codigo_generacion' => 'NOTA', 'dte_json' => ['documentoRelacionado' => [['numeroDocumento' => $codigo]]]]);
    $this->postJson("/api/dtes/$codigo/invalidar/validate", motivo())->assertStatus(422)
        ->assertJsonPath('message', 'Tiene la nota DTE-05-M001P001-000000000000001 relacionada: invalide primero la nota.');
});

it('keeps the document valid when Hacienda rejects the invalidation', function () {
    $codigo = emitido('01', '01-factura-v2.json');
    $this->mh['anular'] = ['estado' => 'RECHAZADO', 'codigoMsg' => '028', 'descripcionMsg' => 'DOCUMENTO TIENE DOCUMENTOS RELACIONADOS'];
    $this->mh['anular_status'] = 400;

    $this->postJson("/api/dtes/$codigo/invalidar", motivo())->assertStatus(422)->assertJsonPath('estado', 'RECHAZADO')->assertJsonPath('codigo_msg', '028');
    expect(MhDteReception::where('codigo_generacion', $codigo)->first()->invalidado)->toBeNull()
        ->and(DteEvento::first()->estado)->toBe('RECHAZADO');
});

it('refuses demo documents, missing credentials, read-only users, other companies and production', function () {
    $codigo = emitido('01', '01-factura-v2.json');
    $rec = MhDteReception::where('codigo_generacion', $codigo)->first();

    $rec->demo = true;
    $rec->save();
    $this->postJson("/api/dtes/$codigo/invalidar", motivo())->assertStatus(422)->assertJsonPath('tipo', 'demo');
    $rec->demo = false;
    $rec->save();

    $c = Company::find($this->t['company']->getKey());
    $c->mh_password = null;
    $c->save();
    $this->postJson("/api/dtes/$codigo/invalidar", motivo())->assertStatus(422)->assertJsonPath('tipo', 'configuracion');
    $c->mh_password = 'secret-mh';
    $c->save();

    $lectura = new App\Models\User(['name' => 'L', 'email' => 'l@t.sv', 'password' => 'Password12345']);
    $lectura->forceFill(['company_id' => (string) $c->getKey(), 'role' => 'lectura'])->save();
    Sanctum::actingAs($lectura);
    $this->postJson("/api/dtes/$codigo/invalidar/validate", motivo())->assertForbidden();

    Sanctum::actingAs(tenant('00000000000002')['user']);
    $this->postJson("/api/dtes/$codigo/invalidar/validate", motivo())->assertNotFound();

    Sanctum::actingAs($this->t['user']);
    $rec->ambiente = '01';
    $rec->save();
    $this->postJson("/api/dtes/$codigo/invalidar", motivo())->assertForbidden();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'anulardte'));
});

it('completes a quote with a CCF and a Factura de exportación (no IVA), after its validity date, and reopens it when one is invalidated', function () {
    firmadorQueFirma();
    $this->t['company']->forceFill(['modo_cotizaciones' => true])->save();
    $hasta = now('America/El_Salvador')->addDays(5)->format('Y-m-d');
    $id = $this->postJson('/api/cotizaciones', [
        'cliente' => ['nombre' => 'Cliente Uno S.A.', 'tipo' => 'contribuyente', 'nit' => '06140101901019', 'nrc' => '1500044'],
        'titulo' => 'Consultoría de exportación', 'valida_hasta' => $hasta,
        'items' => [['descripcion' => 'Consultoría', 'cantidad' => 1, 'precioUni' => 600, 'tipoItem' => 2, 'uniMedida' => 59]],
    ])->assertCreated()->assertJsonPath('totales.subtotal', 600)->assertJsonPath('totales.total', 678)->json('id');
    $token = basename($this->postJson("/api/cotizaciones/$id/enviar")->assertOk()->json('enlace'));
    $hash = $this->getJson("/api/cotizacion-publica/$token")->json('hash');
    $this->postJson("/api/cotizacion-publica/$token/aceptar", ['nombre' => 'Ana Pérez', 'documento' => '01234567-8', 'acepto' => true, 'hash' => $hash])->assertOk();
    Sanctum::actingAs($this->t['user']);

    $this->travel(30)->days(); // past valida_hasta: an accepted quote can still be invoiced (owner's decision)
    $emitir = fn (string $tipo, string $f) => $this->postJson("/api/dtes/$tipo/emit", ['punto_venta_id' => (string) $this->t['pos']->getKey(),
        'dte' => inputFrom(fixture($f)), 'cotizacion_id' => $id])->assertCreated()->json('codigo_generacion');
    $ccf = $emitir('03', '03-credito-fiscal-v4.json'); // $113 = $100 + IVA
    $this->getJson("/api/cotizaciones/$id")->assertJsonPath('estado', 'ACEPTADA')->assertJsonPath('facturado', 100)->assertJsonPath('pendiente', 500);
    $emitir('11', '11-factura-exportacion-v3.json'); // $500, exempt from IVA: completes the $600 without IVA
    $this->getJson("/api/cotizaciones/$id")->assertJsonPath('estado', 'FACTURADA')->assertJsonPath('facturado', 600)->assertJsonPath('pendiente', 0)
        ->assertJsonPath('facturas.1.tipo_dte', '11')->assertJsonPath('facturas.1.monto', 500);

    // Invalidating the CCF through Hacienda (faked) reopens the quote for the $100 left.
    $this->postJson("/api/dtes/$ccf/invalidar", motivo(['tipDocSolicita' => '36', 'numDocSolicita' => '06140101901019']))->assertOk()->assertJsonPath('estado', 'PROCESADO');
    $this->getJson("/api/cotizaciones/$id")->assertJsonPath('estado', 'ACEPTADA')->assertJsonPath('facturado', 500)->assertJsonPath('pendiente', 100);
    $this->travelBack();
});
