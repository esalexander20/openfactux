<?php

use App\Models\MhDteReception;
use App\Models\PuntoVenta;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['hacienda.allow_production' => false]);
    wipeTestDb();
});

/** Tenant whose emisor data and establishment codes match a full example document. */
function tenantFor(array $doc, string $role = 'admin'): array
{
    preg_match('/^DTE-\d{2}-([MBSP]\d{3})(P\d{3})-/', $doc['identificacion']['numeroControl'], $m);

    return tenant($doc['emisor']['nit'], $role, $doc['emisor'], '00', $m[1], $m[2]);
}

function validateDoc(array $t, string $tipo, array $doc)
{
    Sanctum::actingAs($t['user']);

    return test()->postJson("/api/dtes/$tipo/validate", ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)]);
}

dataset('official examples', [
    '01 factura v2' => ['01', '01-factura-v2.json'],
    '03 ccf v4' => ['03', '03-credito-fiscal-v4.json'],
    '05 nota crédito v4' => ['05', '05-nota-credito-v4.json'],
    '06 nota débito v4' => ['06', '06-nota-debito-v4.json'],
    '11 exportación v3' => ['11', '11-factura-exportacion-v3.json'],
    '14 sujeto excluido v2' => ['14', '14-sujeto-excluido-v2.json'],
]);

it('builds and validates every official v2.0 example cleanly', function (string $tipo, string $file) {
    $doc = fixture($file);
    $t = tenantFor($doc);
    if ($rel = $doc['documentoRelacionado'][0]['numeroDocumento'] ?? null) { // notes need a sealed CCF of the company
        MhDteReception::create(['company_id' => (string) $t['company']->getKey(), 'codigo_generacion' => $rel, 'estado' => 'PROCESADO']);
    }

    $res = validateDoc($t, $tipo, $doc)->assertOk();

    expect($res->json('errors'))->toBe([])
        ->and($res->json('valid'))->toBeTrue()
        ->and($res->json('dte.identificacion.version'))->toBe($doc['identificacion']['version'])
        ->and($res->json('dte.identificacion.codigoGeneracion'))->toMatch('/^[A-F0-9]{8}-[A-F0-9]{4}-[A-F0-9]{4}-[A-F0-9]{4}-[A-F0-9]{12}$/')
        ->and($res->json('dte.emisor'))->toBe($doc['emisor']); // server rebuilt the exact emisor block from its own data
})->with('official examples');

it('validates the real production-accepted CCFs from docs/examples-dteJson', function (string $path) {
    $file = base_path("../docs/examples-dteJson/$path");
    if (! is_file($file)) {
        $this->markTestSkipped("missing $path");
    }
    $doc = json_decode(file_get_contents($file), true);

    expect(validateDoc(tenantFor($doc), '03', $doc)->json('errors'))->toBe([]);
})->with(['one/63C6E4D8-75F6-412C-B556-D40328AFDD64.json', 'two/5DD1B1D0-2B8C-426A-9852-B7E26A31A045.json']);

it('reports schema errors with a JSON path', function () {
    $doc = fixture('03-credito-fiscal-v4.json');
    $t = tenantFor($doc);
    unset($doc['resumen']['totalLetras']);
    $doc['resumen']['reteRenta'] = 0; // removed in v2.0

    $errors = collect(validateDoc($t, '03', $doc)->assertOk()->assertJsonPath('valid', false)->json('errors'));

    expect($errors->pluck('path')->implode(' '))->toContain('/resumen');
    expect($errors->pluck('message')->implode(' '))->toContain('totalLetras')->toContain('reteRenta');
});

it('reports business-rule errors', function () {
    $doc = fixture('03-credito-fiscal-v4.json');
    $t = tenantFor($doc);
    $doc['resumen']['tributos'][0]['valor'] += 5;   // wrong IVA
    $doc['resumen']['totalPagar'] += 1;             // wrong total

    $paths = collect(validateDoc($t, '03', $doc)->json('errors'))->pluck('path');

    expect($paths)->toContain('/resumen/tributos')->toContain('/resumen/totalPagar');
});

it('rejects a nota de crédito whose related CCF is not sealed in this company', function () {
    $doc = fixture('05-nota-credito-v4.json');
    $paths = collect(validateDoc(tenantFor($doc), '05', $doc)->json('errors'))->pluck('path');

    expect($paths)->toContain('/documentoRelacionado/0/numeroDocumento');
});

it('validate never consumes a correlativo', function () {
    $doc = fixture('01-factura-v2.json');
    $t = tenantFor($doc);
    validateDoc($t, '01', $doc)->assertOk();
    validateDoc($t, '01', $doc)->assertOk();

    expect(PuntoVenta::find($t['pos']->getKey())->correlativos[PuntoVenta::claveCorrelativo('00', (int) now('America/El_Salvador')->format('Y'), '01')] ?? null)->toBeNull();
});

function fakeHacienda(mixed $reception): void
{
    Http::fake([
        '*/firmardocumento/' => Http::response(['status' => 'OK', 'body' => 'eyJhbGciOiJSUzUxMiJ9.e30.sig']),
        '*/seguridad/auth' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer test-token']]),
        '*/recepciondte' => $reception,
    ]);
}

it('emits to the TEST environment and stores PROCESADO with selloRecibido', function () {
    $doc = fixture('01-factura-v2.json');
    $t = tenantFor($doc, 'emisor');
    fakeHacienda(fn () => Http::response([ // shape of the real MH answer in docs/examples-dteJson
        'version' => 2, 'ambiente' => '00', 'versionApp' => 2, 'estado' => 'PROCESADO', 'codigoGeneracion' => 'X',
        'selloRecibido' => '20267C0C3A78941B426E84DC48B926D6EE11RE9V', 'fhProcesamiento' => '04/12/2026 15:30:24',
        'clasificaMsg' => '10', 'codigoMsg' => '001', 'descripcionMsg' => 'RECIBIDO', 'observaciones' => [],
    ]));
    Sanctum::actingAs($t['user']);

    $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])
        ->assertCreated()
        ->assertJsonPath('estado', 'PROCESADO')
        ->assertJsonPath('sello_recibido', '20267C0C3A78941B426E84DC48B926D6EE11RE9V')
        ->assertJsonPath('numero_control', 'DTE-01-M001P001-000000000000001');

    $rec = MhDteReception::first();
    expect($rec->fh_procesamiento->setTimezone("America/El_Salvador")->format('Y-m-d H:i'))->toBe('2026-12-04 15:30')
        ->and(PuntoVenta::find($t['pos']->getKey())->correlativos[PuntoVenta::claveCorrelativo('00', (int) now('America/El_Salvador')->format('Y'), '01')])->toBe(1);

    Http::assertSent(fn ($r) => str_contains($r->url(), 'recepciondte')
        && str_contains($r->url(), 'apitest') && $r['ambiente'] === '00' && $r['version'] === 2 && $r['tipoDte'] === '01' && $r['idEnvio'] === 1);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '://api.dtes.mh.gob.sv'));
    Http::assertSent(fn ($r) => str_contains($r->url(), 'firmardocumento') && $r['dteJson']['identificacion']['ambiente'] === '00');
});

it('stores a RECHAZADO answer (HTTP 400) with its message', function () {
    $doc = fixture('01-factura-v2.json');
    $t = tenantFor($doc);
    fakeHacienda(Http::response(['estado' => 'RECHAZADO', 'codigoMsg' => '096', 'descripcionMsg' => 'DOCUMENTO NO CUMPLE ESQUEMA JSON', 'observaciones' => ['x']], 400));
    Sanctum::actingAs($t['user']);

    $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])
        ->assertStatus(422)->assertJsonPath('estado', 'RECHAZADO')->assertJsonPath('codigo_msg', '096');
    expect(MhDteReception::first()->sello_recibido)->toBeNull();
});

it('keeps the signed document as PENDIENTE when Hacienda does not answer', function () {
    $doc = fixture('01-factura-v2.json');
    $t = tenantFor($doc);
    fakeHacienda(fn () => throw new ConnectionException('timeout'));
    Sanctum::actingAs($t['user']);

    $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])
        ->assertStatus(202)->assertJsonPath('estado', 'PENDIENTE');
    expect(MhDteReception::first()->signed_dte)->toStartWith('eyJ');
});

it('documents every registered DTE type in openapi.yaml', function () {
    $doc = \Symfony\Component\Yaml\Yaml::parseFile(public_path('openapi.yaml')); // also proves the YAML is valid
    $desc = $doc['components']['parameters']['Tipo']['description'];

    expect($doc['components']['schemas']['TipoDte']['enum'])->toBe(array_map('strval', array_keys(config('hacienda.dte')))); // PHP casts "11" keys to int
    foreach (config('hacienda.dte') as $tipo => $t) {
        expect($desc)->toContain("\"$tipo\" {$t['nombre']} — version {$t['version']} ({$t['schema']})");
    }
});

/** Firmador fake that signs the real dteJson (payload = the document), like the real one. */
function firmadorQueFirma(): void
{
    Http::fake([
        '*/firmardocumento/' => fn ($r) => Http::response(['status' => 'OK', 'body' => 'eyJhbGciOiJSUzUxMiJ9.'
            .rtrim(strtr(base64_encode(json_encode($r['dteJson'])), '+/', '-_'), '=').'.firma']),
        '*/seguridad/auth' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer t']]),
        '*/recepciondte' => Http::response(['estado' => 'PROCESADO', 'selloRecibido' => str_repeat('S', 40), 'fhProcesamiento' => '07/12/2026 10:00:00']),
    ]);
}

it('gives the client JSON (signed DTE + firmaElectronica + selloRecibido) and emails it with the PDF', function () {
    \Illuminate\Support\Facades\Mail::fake();
    config(['mail.default' => 'smtp']);
    $doc = fixture('01-factura-v2.json');
    $t = tenantFor($doc, 'emisor');
    firmadorQueFirma();
    Sanctum::actingAs($t['user']);
    $codigo = $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])
        ->assertCreated()->json('codigo_generacion');

    $res = $this->get("/api/dtes/$codigo/json")->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="'.$codigo.'.json"');
    $json = $res->json();
    expect(array_slice(array_keys($json), -2))->toBe(['firmaElectronica', 'selloRecibido'])
        ->and($json['selloRecibido'])->toBe(str_repeat('S', 40))
        ->and($json['identificacion']['codigoGeneracion'])->toBe($codigo)
        ->and($json['firmaElectronica'])->toBe(MhDteReception::first()->signed_dte);
    $this->getJson("/api/dtes/$codigo")->assertJsonPath('entregable', true);

    $this->postJson("/api/dtes/$codigo/enviar")->assertOk()->assertJsonPath('envio.correo', 'persona@example.com');
    \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\DocumentoDte::class, function ($m) use ($codigo) {
        expect(collect($m->attachments())->map(fn ($a) => $a->as)->all())->toBe(["$codigo.pdf", "$codigo.json"]);
        expect($m->envelope()->subject)->toStartWith('[PRUEBA – SIN VALIDEZ FISCAL] Factura')
            ->and($m->hasTo('persona@example.com'))->toBeTrue();
        $m->assertSeeInText($codigo);

        return true;
    });
    $this->postJson("/api/dtes/$codigo/enviar", ['correo' => 'otro@example.com'])->assertOk();
    expect(MhDteReception::first()->envios)->toHaveCount(2);
    $this->postJson("/api/dtes/$codigo/enviar", ['correo' => 'no-es-correo'])->assertStatus(422);

    config(['mail.default' => 'log']); // not configured: say so, send nothing
    $this->postJson("/api/dtes/$codigo/enviar")->assertStatus(422)->assertJsonPath('tipo', 'configuracion');

    $otro = tenant('06140101001010', 'admin');
    Sanctum::actingAs($otro['user']);
    $this->get("/api/dtes/$codigo/json")->assertNotFound();
});

it('never delivers a rejected document, and lectura cannot email', function () {
    \Illuminate\Support\Facades\Mail::fake();
    config(['mail.default' => 'smtp']);
    $doc = fixture('01-factura-v2.json');
    $t = tenantFor($doc);
    fakeHacienda(Http::response(['estado' => 'RECHAZADO', 'codigoMsg' => '004', 'descripcionMsg' => 'RECHAZADO', 'observaciones' => []]));
    Sanctum::actingAs($t['user']);
    $codigo = $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])->json('codigo_generacion');

    $this->get("/api/dtes/$codigo/json")->assertNotFound();
    $this->postJson("/api/dtes/$codigo/enviar")->assertStatus(422);
    \Illuminate\Support\Facades\Mail::assertNothingSent();

    $lectura = \App\Models\User::create(['name' => 'L', 'email' => 'l@example.com', 'password' => 'x', 'company_id' => $t['user']->company_id, 'role' => 'lectura']);
    Sanctum::actingAs($lectura);
    $this->postJson("/api/dtes/$codigo/enviar")->assertForbidden();
});

it('runs a cash register shift: sales by payment method, cash movements and a fixed corte', function () {
    $doc = fixture('01-factura-v2.json'); // $14.00 paid in cash (01)
    $t = tenantFor($doc);
    fakeHacienda(fn () => Http::response(['estado' => 'PROCESADO', 'selloRecibido' => str_repeat('C', 40), 'fhProcesamiento' => '08/12/2026 09:00:00']));
    Sanctum::actingAs($t['user']);
    $pv = (string) $t['pos']->getKey();
    $emitir = function (string $pago = '01') use ($doc, $pv) {
        $input = inputFrom($doc);
        $input['resumen']['pagos'][0]['codigo'] = $pago;

        return $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => $pv, 'dte' => $input])->assertCreated()->json('codigo_generacion');
    };

    $emitir(); // before the caja is opened: not part of the shift
    $this->travel(1)->seconds();
    $this->postJson('/api/turnos', ['punto_venta_id' => $pv, 'monto_inicial' => 20])->assertStatus(409); // optional module, off by default
    $t['company']->forceFill(['modo_caja' => true])->save();
    $this->getJson('/api/me')->assertJsonPath('company.modo_caja', true);
    $id = $this->postJson('/api/turnos', ['punto_venta_id' => $pv, 'monto_inicial' => 20])->assertCreated()->json('id');
    $this->postJson('/api/turnos', ['punto_venta_id' => $pv, 'monto_inicial' => 5])->assertStatus(409)->assertJsonPath('turno_id', $id);
    $this->postJson('/api/turnos', ['punto_venta_id' => (string) tenant('06140101001010')['pos']->getKey(), 'monto_inicial' => 5])->assertForbidden();

    $emitir('01');
    $emitir('02');
    $anulado = $emitir('01');
    MhDteReception::where('codigo_generacion', $anulado)->update(['invalidado' => true]);
    $this->postJson("/api/turnos/$id/movimientos", ['tipo' => 'entrada', 'monto' => 5, 'motivo' => 'Fondo de cambio'])->assertCreated();
    $this->postJson("/api/turnos/$id/movimientos", ['tipo' => 'salida', 'monto' => 3, 'motivo' => 'Pago a proveedor de agua'])->assertCreated();
    $this->postJson("/api/turnos/$id/movimientos", ['tipo' => 'salida', 'monto' => 0, 'motivo' => 'x'])->assertStatus(422);

    $r = $this->getJson("/api/turnos/$id")->assertOk()->json('resumen');
    expect($r['ventas_por_pago'])->toBe(['01' => 14, '02' => 14])
        ->and($r['total_ventas'])->toEqual(28)->and($r['documentos'])->toBe(2)->and($r['invalidados'])->toBe(1)
        ->and($r['efectivo_esperado'])->toEqual(36); // 20 inicial + 14 efectivo + 5 entrada − 3 salida

    $cerrado = $this->postJson("/api/turnos/$id/cerrar", ['efectivo_contado' => 35, 'observaciones' => 'Faltó un dólar'])->assertOk();
    expect($cerrado->json('estado'))->toBe('CERRADO')->and($cerrado->json('resumen.diferencia'))->toEqual(-1);
    $this->postJson("/api/turnos/$id/cerrar", ['efectivo_contado' => 36])->assertStatus(409);
    $this->postJson("/api/turnos/$id/movimientos", ['tipo' => 'entrada', 'monto' => 1, 'motivo' => 'x'])->assertStatus(409);

    $this->travel(1)->seconds();
    $emitir(); // after the corte: the closed shift keeps its fixed totals
    expect($this->getJson("/api/turnos/$id")->json('resumen.total_ventas'))->toEqual(28)
        ->and($this->getJson('/api/turnos?estado=CERRADO')->json('data.0.corte.diferencia'))->toEqual(-1)
        ->and(\App\Models\Bitacora::where('accion', 'regexp', '/^turno\./')->pluck('accion')->all())
        ->toBe(['turno.abrir', 'turno.movimiento', 'turno.movimiento', 'turno.cerrar']);

    $lectura = new \App\Models\User(['name' => 'L', 'email' => 'lc@t.sv', 'password' => 'Password12345']);
    $lectura->forceFill(['company_id' => (string) $t['company']->getKey(), 'role' => 'lectura'])->save();
    Sanctum::actingAs($lectura);
    $this->getJson("/api/turnos/$id")->assertOk();
    $this->postJson('/api/turnos', ['punto_venta_id' => $pv, 'monto_inicial' => 1])->assertForbidden();
});

it('keeps stock per sucursal: manual movements, sales by código, reversal once, low stock and photos', function () {
    $doc = fixture('01-factura-v2.json'); // line LIM1 × 2 (a good) and SERV1 (a service)
    $t = tenantFor($doc);
    fakeHacienda(fn () => Http::response(['estado' => 'PROCESADO', 'selloRecibido' => str_repeat('I', 40), 'fhProcesamiento' => '08/12/2026 09:00:00']));
    Sanctum::actingAs($t['user']);
    $suc = (string) $t['suc']->getKey();
    $emitir = fn () => $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])->assertCreated()->json('codigo_generacion');

    $lima = $this->postJson('/api/items', ['descripcion' => 'Lima triangular', 'tipoItem' => 1, 'uniMedida' => 59, 'precio' => 3, 'codigo' => 'LIM1', 'controla_stock' => true, 'stock_minimo' => 2])->assertCreated()->json('id');
    $this->postJson('/api/items', ['descripcion' => 'Otra cosa', 'tipoItem' => 1, 'uniMedida' => 59, 'precio' => 1, 'codigo' => 'LIM1'])->assertStatus(422)->assertJsonValidationErrors('codigo');
    $this->postJson('/api/items', ['descripcion' => 'lima  TRIANGULAR', 'tipoItem' => 1, 'uniMedida' => 59, 'precio' => 3, 'codigo' => 'LIM1', 'controla_stock' => true])->assertOk(); // same item again
    $this->postJson('/api/items', ['descripcion' => 'Con espacio', 'tipoItem' => 1, 'uniMedida' => 59, 'precio' => 1, 'codigo' => 'A B'])->assertStatus(422);
    expect($this->getJson('/api/items?codigo=LIM1')->json('0.id'))->toBe($lima); // bar code scanner lookup

    $mov = fn (array $b) => $this->postJson("/api/inventario/$lima/movimientos", $b + ['sucursal_id' => $suc, 'motivo' => 'Compra a proveedor']);
    $mov(['tipo' => 'entrada', 'cantidad' => 10])->assertStatus(409); // optional module, off
    $emitir(); // module off: the sale does not touch stock
    $t['company']->forceFill(['modo_inventario' => true])->save();
    $mov(['tipo' => 'entrada', 'cantidad' => 10])->assertCreated()->assertJsonPath('saldo', 10);
    $mov(['tipo' => 'salida', 'cantidad' => 0])->assertStatus(422);
    $mov(['tipo' => 'entrada', 'cantidad' => 1, 'sucursal_id' => (string) tenant('06140101001010')['suc']->getKey()])->assertForbidden();

    $codigo = $emitir();
    $r = MhDteReception::where('codigo_generacion', $codigo)->first();
    \App\Services\Inventario::aplicarVenta($r); // repeated call: no double discount
    $stock = fn () => \App\Models\Item::find($lima)->stock[$suc];
    expect($stock())->toEqual(8)
        ->and($this->getJson("/api/inventario/$lima/movimientos")->json('data.0'))->toMatchArray(['tipo' => 'venta', 'cantidad' => -2, 'saldo' => 8])
        ->and($this->getJson("/api/inventario/$lima/movimientos")->json('data.0.ref.numero_control'))->toBe($r->numero_control);

    \App\Services\Inventario::revertirVenta($r, 'Documento invalidado');
    \App\Services\Inventario::revertirVenta($r, 'Documento invalidado');
    expect($stock())->toEqual(10);

    $mov(['tipo' => 'ajuste', 'cantidad' => 3, 'motivo' => 'Conteo físico'])->assertCreated()->assertJsonPath('saldo', 3);
    expect($this->getJson('/api/inventario?bajo=1')->json())->toBe([]);
    $mov(['tipo' => 'ajuste', 'cantidad' => 1, 'motivo' => 'Conteo físico']);
    expect($this->getJson('/api/inventario?bajo=1')->json('0.id'))->toBe($lima)
        ->and($this->getJson('/api/inventario?q=lim1')->json())->toHaveCount(1);

    $png = imagecreatetruecolor(1600, 800);
    ob_start(); imagepng($png); $bytes = ob_get_clean();
    $this->putJson("/api/items/$lima/foto", ['imagen' => 'data:image/png;base64,'.base64_encode($bytes)])->assertOk()->assertJsonPath('tiene_foto', true);
    $this->putJson("/api/items/$lima/foto", ['imagen' => 'data:image/png;base64,'.base64_encode('no es una imagen')])->assertStatus(422);
    $foto = $this->get("/api/items/$lima/foto")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect(getimagesizefromstring($foto->getContent())[0])->toBe(800); // re-encoded and resized on the server
    expect(\App\Models\Bitacora::where('accion', 'inventario.movimiento')->count())->toBe(3);

    $lectura = new \App\Models\User(['name' => 'L', 'email' => 'li@t.sv', 'password' => 'Password12345']);
    $lectura->forceFill(['company_id' => (string) $t['company']->getKey(), 'role' => 'lectura'])->save();
    Sanctum::actingAs($lectura);
    $this->getJson('/api/inventario')->assertOk();
    $mov(['tipo' => 'entrada', 'cantidad' => 1])->assertForbidden();
    Sanctum::actingAs(tenant('06140202002020')['user']);
    $this->get("/api/items/$lima/foto")->assertNotFound();
    $this->getJson("/api/inventario/$lima/movimientos")->assertNotFound();
});

it('runs a cotización: internal approval, sealed and frozen, signed by the client through its link, invoiced in parts', function () {
    \Illuminate\Support\Facades\Mail::fake();
    config(['mail.default' => 'smtp']);
    $doc = fixture('01-factura-v2.json'); // each Factura of this example is $14.00
    $t = tenantFor($doc);
    $emisor = new \App\Models\User(['name' => 'Emi', 'email' => 'emi@t.sv', 'password' => 'Password12345']);
    $emisor->forceFill(['company_id' => (string) $t['company']->getKey(), 'role' => 'emisor'])->save();
    firmadorQueFirma();
    $hasta = now('America/El_Salvador')->addDays(15)->format('Y-m-d');
    $cot = fn (array $extra = []) => array_replace_recursive([
        'cliente' => ['nombre' => 'Cliente Uno S.A.', 'tipo' => 'contribuyente', 'nit' => '06142011951044', 'nrc' => '1500044', 'correo' => 'compras@uno.sv'],
        'titulo' => 'Desarrollo de sistema de facturación', 'alcance' => "Fase 1: análisis\nFase 2: desarrollo",
        'items' => [['descripcion' => 'Desarrollo', 'cantidad' => 1, 'precioUni' => 24.778761, 'tipoItem' => 2, 'uniMedida' => 59]], // total $28.00
        'condiciones' => '50% anticipo, 50% contra entrega', 'valida_hasta' => $hasta,
    ], $extra);

    Sanctum::actingAs($t['user']);
    $this->postJson('/api/cotizaciones', $cot())->assertStatus(409); // optional module, off
    $t['company']->forceFill(['modo_cotizaciones' => true])->save();
    config(['app.frontend_url' => 'https://factura.ejemplo.sv']); // client links use the configured address (cached config, never env())

    // Emisor creates and asks; only an admin approves.
    Sanctum::actingAs($emisor);
    $this->postJson('/api/cotizaciones', $cot(['items' => [['montoDescu' => 30]]]))->assertStatus(422)->assertJsonValidationErrors('items.0.montoDescu'); // discount > line
    $q = $this->postJson('/api/cotizaciones', $cot())->assertCreated()->assertJsonPath('estado', 'BORRADOR')->assertJsonPath('totales.total', 28);
    $id = $q->json('id');
    expect($q->json('numero'))->toBe('COT-'.now('America/El_Salvador')->format('Y').'-0001');
    $this->postJson("/api/cotizaciones/$id/enviar")->assertStatus(409);
    $this->postJson("/api/cotizaciones/$id/solicitar")->assertOk()->assertJsonPath('estado', 'POR_APROBAR');
    $this->postJson("/api/cotizaciones/$id/aprobar")->assertForbidden();
    Sanctum::actingAs($t['user']);
    $this->postJson("/api/cotizaciones/$id/aprobar")->assertOk()->assertJsonPath('estado', 'APROBADA');
    Sanctum::actingAs($emisor);
    $this->putJson("/api/cotizaciones/$id", $cot(['titulo' => 'Cambio']))->assertStatus(409);

    // Sent: sealed by the company's certificate (firmador) over the exact content; frozen.
    $env = $this->postJson("/api/cotizaciones/$id/enviar")->assertOk()->assertJsonPath('estado', 'ENVIADA')->assertJsonPath('correo_enviado', true);
    $q = \App\Models\Cotizacion::find($id);
    $payload = json_decode(base64_decode(strtr(explode('.', $q->sello['jws'])[1], '-_', '+/')), true);
    expect($q->sello['hash_sha256'])->toBe(\App\Models\Cotizacion::hash($q->contenido))
        ->and($payload['hash'])->toBe($q->sello['hash_sha256'])->and($payload['tipo'])->toBe('COTIZACION')
        ->and($env->json('token_hash'))->toBeNull();
    \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\CotizacionEnviada::class, fn ($m) => $m->hasTo('compras@uno.sv') && count($m->attachments()) === 1);
    $this->putJson("/api/cotizaciones/$id", $cot())->assertStatus(409);
    $token = basename($env->json('enlace'));
    expect($env->json('enlace'))->toStartWith('https://factura.ejemplo.sv/c/');
    $this->postJson("/api/cotizaciones/$id/enviar")->assertStatus(409); // a second click does not seal again

    // The client's link: no login, nothing internal, signs once with the hash they saw.
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/cotizacion-publica/'.str_repeat('a', 64))->assertNotFound();
    $pub = $this->getJson("/api/cotizacion-publica/$token")->assertOk()->assertJsonPath('estado', 'ENVIADA');
    expect(json_encode($pub->json()))->not->toContain('company_id')->not->toContain('creado_por')->not->toContain('token')->not->toContain('user_id');
    $this->get("/api/cotizacion-publica/$token/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->postJson("/api/cotizacion-publica/$token/aceptar", ['nombre' => 'Ana Pérez', 'documento' => '01234567-8', 'acepto' => true, 'hash' => str_repeat('0', 64)])->assertStatus(409);
    $this->postJson("/api/cotizacion-publica/$token/aceptar", ['nombre' => 'Ana Pérez', 'documento' => '01234567-8', 'acepto' => true, 'hash' => $pub->json('hash')])
        ->assertOk()->assertJsonPath('estado', 'ACEPTADA')->assertJsonPath('aceptacion.nombre', 'Ana Pérez');
    $this->postJson("/api/cotizacion-publica/$token/aceptar", ['nombre' => 'Otro', 'documento' => '99999999-9', 'acepto' => true, 'hash' => $pub->json('hash')])->assertStatus(409);
    expect(\App\Models\Cotizacion::find($id)->aceptacion['hash_aceptado'])->toBe($q->sello['hash_sha256'])
        ->and(\App\Models\Bitacora::where('accion', 'cotizacion.aceptar')->where('rol', 'cliente')->first()->usuario)->toBe('Ana Pérez');

    // Invoiced in two Facturas of $14 (50% + 50%); progress counts without IVA: $12.39 of the $24.78 subtotal each.
    Sanctum::actingAs($emisor);
    $facturar = fn () => $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc), 'cotizacion_id' => $id]);
    $c1 = $facturar()->assertCreated()->json('codigo_generacion');
    $this->getJson("/api/cotizaciones/$id")->assertJsonPath('estado', 'ACEPTADA')->assertJsonPath('facturado', 12.39)->assertJsonPath('pendiente', 12.39)
        ->assertJsonPath('facturas.0.monto', 14)->assertJsonPath('facturas.0.base', 12.39);
    expect(MhDteReception::where('codigo_generacion', $c1)->first()->cotizacion_id)->toBe($id)
        ->and(\App\Models\Cotizacion::find($id)->noFacturable('01', 20))->toContain('supera lo pendiente')
        ->and(\App\Models\Cotizacion::find($id)->noFacturable('05', 1))->toContain('Crédito Fiscal');
    $facturar()->assertCreated();
    $this->getJson("/api/cotizaciones/$id")->assertJsonPath('estado', 'FACTURADA')->assertJsonPath('pendiente', 0);
    $facturar()->assertStatus(422); // nothing left to invoice
    \App\Models\Cotizacion::find($id)->quitarFactura($c1); // an invoice invalidated: the quote reopens
    $this->getJson("/api/cotizaciones/$id")->assertJsonPath('estado', 'ACEPTADA')->assertJsonPath('facturado', 12.39);

    // Admin sends a draft directly (approves it), then records an approval received by WhatsApp.
    Sanctum::actingAs($t['user']);
    $id2 = $this->postJson('/api/cotizaciones', $cot(['cliente' => ['correo' => null]]))->json('id');
    $this->postJson("/api/cotizaciones/$id2/enviar")->assertOk()->assertJsonPath('correo_enviado', false);
    $this->postJson("/api/cotizaciones/$id2/registrar-aceptacion", ['nombre' => 'Ana Pérez', 'nota' => 'Aprobó por WhatsApp el lunes'])
        ->assertOk()->assertJsonPath('estado', 'ACEPTADA')->assertJsonPath('aceptacion.via', 'registrada');

    // Races: the company acts on a copy read before the client answered → refused, the signature is never overwritten.
    $id5 = $this->postJson('/api/cotizaciones', $cot())->json('id');
    $tok5 = basename($this->postJson("/api/cotizaciones/$id5/enviar")->json('enlace'));
    $leida = \App\Models\Cotizacion::find($id5); // the company's page loaded here (ENVIADA)
    $this->postJson("/api/cotizacion-publica/$tok5/aceptar", ['nombre' => 'Ana Pérez', 'documento' => '01234567-8', 'acepto' => true,
        'hash' => $leida->sello['hash_sha256']])->assertOk();
    expect($leida->cambiarSi(['estado' => 'ANULADA']))->toBeFalse()
        ->and(\App\Models\Cotizacion::find($id5)->estado)->toBe('ACEPTADA')->and(\App\Models\Cotizacion::find($id5)->aceptacion['nombre'])->toBe('Ana Pérez');
    $this->postJson("/api/cotizaciones/$id5/registrar-aceptacion", ['nombre' => 'X', 'nota' => 'Aprobó por correo'])->assertStatus(409);
    // Annulled while an invoice was being emitted: the invoice stays valid but is not linked to the dead quote.
    $antes = \App\Models\Cotizacion::find($id5);
    $this->postJson("/api/cotizaciones/$id5/anular", ['motivo' => 'El cliente desistió'])->assertOk();
    $suelta = $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])->json('codigo_generacion');
    expect($antes->registrarFactura(MhDteReception::where('codigo_generacion', $suelta)->first()))->toBeFalse()
        ->and(\App\Models\Cotizacion::find($id5)->facturas)->toBe([]);

    // Rejected by the client, then a new version replaces it (old link dies).
    $id3 = $this->postJson('/api/cotizaciones', $cot())->json('id');
    $tok3 = basename($this->postJson("/api/cotizaciones/$id3/enviar")->json('enlace'));
    $this->postJson("/api/cotizacion-publica/$tok3/rechazar", ['motivo' => 'Muy caro'])->assertOk()->assertJsonPath('estado', 'RECHAZADA');
    $v2 = $this->postJson("/api/cotizaciones/$id3/nueva-version")->assertCreated()->assertJsonPath('version', 2)->assertJsonPath('estado', 'BORRADOR');
    expect(\App\Models\Cotizacion::find($id3)->estado)->toBe('REEMPLAZADA')->and($v2->json('numero'))->toBe(\App\Models\Cotizacion::find($id3)->numero);
    $this->getJson("/api/cotizacion-publica/$tok3")->assertNotFound();

    // Expired: can no longer be accepted.
    $id4 = $this->postJson('/api/cotizaciones', $cot())->json('id');
    $tok4 = basename($this->postJson("/api/cotizaciones/$id4/enviar")->json('enlace'));
    $this->travel(20)->days();
    $this->getJson("/api/cotizacion-publica/$tok4")->assertJsonPath('estado', 'VENCIDA');
    $this->postJson("/api/cotizacion-publica/$tok4/aceptar", ['nombre' => 'Ana', 'documento' => '01234567-8', 'acepto' => true, 'hash' => \App\Models\Cotizacion::find($id4)->sello['hash_sha256']])->assertStatus(409);
    $this->travelBack();

    $this->get("/api/cotizaciones/$id/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $lectura = new \App\Models\User(['name' => 'L', 'email' => 'lq@t.sv', 'password' => 'Password12345']);
    $lectura->forceFill(['company_id' => (string) $t['company']->getKey(), 'role' => 'lectura'])->save();
    Sanctum::actingAs($lectura);
    $this->getJson("/api/cotizaciones/$id")->assertOk();
    $this->postJson('/api/cotizaciones', $cot())->assertForbidden();
    $otra = tenant('06140303003030');
    $otra['company']->forceFill(['modo_cotizaciones' => true])->save();
    Sanctum::actingAs($otra['user']);
    $this->getJson("/api/cotizaciones/$id")->assertNotFound();
    $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $otra['pos']->getKey(), 'dte' => inputFrom($doc), 'cotizacion_id' => $id])
        ->assertNotFound()->assertJsonPath('message', 'Cotización no encontrada.'); // another company's quote is never invoiced

    // Module switched off: every action answers 409 and the client links stop working (404).
    $t['company']->forceFill(['modo_cotizaciones' => false])->save();
    Sanctum::actingAs($t['user']);
    $this->getJson('/api/cotizaciones')->assertStatus(409);
    $this->getJson("/api/cotizaciones/$id")->assertStatus(409);
    $this->postJson("/api/cotizaciones/$id2/nueva-version")->assertStatus(409);
    $this->postJson("/api/cotizaciones/$id2/anular", ['motivo' => 'x'])->assertStatus(409);
    $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc), 'cotizacion_id' => $id])->assertStatus(409);
    $this->app['auth']->forgetGuards();
    $this->getJson("/api/cotizacion-publica/$token")->assertNotFound();
});
