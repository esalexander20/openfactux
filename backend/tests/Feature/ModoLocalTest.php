<?php

use App\Models\Company;
use App\Models\MhDteReception;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests(); // any request to Hacienda would fail the test
    wipeTestDb();
    config(['hacienda.local.enabled' => true]);
    $doc = fixture('01-factura-v2.json');
    $this->doc = $doc;
    $this->t = tenant($doc['emisor']['nit'], 'admin', $doc['emisor']);
    $c = $this->t['company'];
    $c->envio_local = true;
    $c->unset(['mh_user', 'mh_password', 'password_pri', 'certificado']); // local mode needs none of them
    $c->save();
    Sanctum::actingAs($this->t['user']);
    $this->body = fn () => ['punto_venta_id' => (string) $this->t['pos']->getKey(), 'dte' => inputFrom($this->doc)];
});

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/facturapp-local-*/*.crt') ?: [] as $f) {
        unlink($f);
        @rmdir(dirname($f));
    }
});

function b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** Fake firmador signing RS512 with test()->firmaKey, plus an uploads folder holding a .crt with $publicaDe's public key. */
function firmadorReal(string $nit, OpenSSLAsymmetricKey $publicaDe): void
{
    $dir = sys_get_temp_dir().'/facturapp-local-'.uniqid();
    mkdir($dir);
    config(['hacienda.firmador_uploads' => $dir]);
    $b64 = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($publicaDe)['key']);
    file_put_contents("$dir/$nit.crt", "<?xml version=\"1.0\"?><CertificadoMH><nit>$nit</nit><publicKey><encodied>$b64</encodied></publicKey><privateKey><clave>x</clave></privateKey><activo>true</activo></CertificadoMH>");
    Http::fake(['*/firmardocumento/' => function ($req) {
        $input = b64u(json_encode(['alg' => 'RS512'])).'.'.b64u(json_encode($req['dteJson'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
        openssl_sign($input, $sig, test()->firmaKey, OPENSSL_ALGO_SHA512);

        return Http::response(['status' => 'OK', 'body' => $input.'.'.b64u($sig)]);
    }]);
}

function firmadorApagado(): void
{
    Http::fake(['*/firmardocumento/' => fn () => throw new Illuminate\Http\Client\ConnectionException('down')]);
}

it('only allows local mode when the server enables it, and blocks a local company when it is turned off', function () {
    $empresa = $this->t['company']->only(['nit', 'nrc', 'nombre', 'codActividad', 'descActividad', 'telefono', 'correo', 'direccion']);

    config(['hacienda.local.enabled' => false]);
    $this->putJson('/api/company', $empresa + ['ambiente' => '11'])->assertStatus(422)->assertJsonValidationErrors('ambiente');
    $this->getJson('/api/me')->assertJsonPath('local_disponible', false);
    $this->postJson('/api/dtes/01/emit', ($this->body)())->assertStatus(422)->assertJsonPath('tipo', 'configuracion')
        ->assertJsonPath('faltantes', ['Modo local habilitado en este servidor (HACIENDA_LOCAL_ENABLED)']);

    config(['hacienda.local.enabled' => true]);
    $this->putJson('/api/company', $empresa + ['ambiente' => '11'])->assertOk()->assertJsonPath('ambiente', '00')->assertJsonPath('envio_local', true);
    $this->getJson('/api/me')->assertJsonPath('local_disponible', true)->assertJsonPath('company.envio_local', true)->assertJsonPath('company.faltantes_envio', []);
    $this->putJson('/api/company', $empresa + ['ambiente' => '00'])->assertOk()->assertJsonPath('envio_local', false);
});

it('emits with a simulated signature when the firmador is down and never contacts Hacienda', function () {
    firmadorApagado();

    $r = $this->postJson('/api/dtes/01/emit', ($this->body)())->assertCreated()
        ->assertJsonPath('estado', 'PROCESADO')->assertJsonPath('simulado', true)->assertJsonPath('firma_simulada', true);
    expect($r->json('sello_recibido'))->toStartWith('SIMULADO')->toHaveLength(40)
        ->and($r->json('descripcion_msg'))->toContain('SIMULADO LOCAL')
        ->and(implode(' ', $r->json('observaciones')))->toContain('Firma simulada');
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'mh.gob.sv'));

    $this->getJson('/api/dtes')->assertJsonPath('data.0.simulado', true);
    $this->get('/api/dtes/'.$r->json('codigo_generacion').'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('simulates the signature without calling a running firmador when the company has no certificate installed', function () {
    // Container setup: the firmador is always up and the uploads folder exists, but local mode needs no certificate.
    $dir = sys_get_temp_dir().'/facturapp-local-'.uniqid();
    mkdir($dir);
    config(['hacienda.firmador_uploads' => $dir]);
    Http::fake(['*/firmardocumento/' => Http::response(['status' => 'ERROR', 'body' => ['codigo' => '809', 'mensaje' => ['/uploads/x.crt (No such file or directory)']]])]);

    chmod($dir, 0555); // as seen in the container: readable but not writable by the app user
    $r = $this->postJson('/api/dtes/01/emit', ($this->body)())->assertCreated()
        ->assertJsonPath('estado', 'PROCESADO')->assertJsonPath('firma_simulada', true);
    expect(implode(' ', $r->json('observaciones')))->toContain('no hay certificado de firma instalado');
    Http::assertNothingSent();
    chmod($dir, 0755);
    rmdir($dir);
});

it('verifies a real RS512 signature against the installed certificate, and rejects a foreign signature', function () {
    $nit = $this->doc['emisor']['nit'];
    $propia = openssl_pkey_new(['private_key_bits' => 2048]);
    $this->firmaKey = $propia;
    firmadorReal($nit, $propia);

    $r = $this->postJson('/api/dtes/01/emit', ($this->body)())->assertCreated()->assertJsonPath('firma_simulada', false);
    expect($r->json('observaciones'))->toContain("Firma verificada con el certificado del NIT $nit.");

    $this->firmaKey = openssl_pkey_new(['private_key_bits' => 2048]); // the firmador now signs with another key
    $r = $this->postJson('/api/dtes/01/emit', ($this->body)())->assertStatus(422)->assertJsonPath('estado', 'RECHAZADO');
    expect(implode(' ', $r->json('observaciones')))->toContain('no corresponde al certificado');
});

it('emits a batch only in local mode, each copy with its own número and código', function () {
    firmadorApagado();

    $res = collect($this->postJson('/api/dtes/01/emit-lote', ($this->body)() + ['cantidad' => 3])->assertCreated()->json('resultados'));
    expect($res)->toHaveCount(3)
        ->and($res->pluck('estado')->unique()->all())->toBe(['PROCESADO'])
        ->and($res->pluck('codigo_generacion')->unique())->toHaveCount(3)
        ->and($res->pluck('numero_control')->unique())->toHaveCount(3);
    $anio = (int) now('America/El_Salvador')->format('Y'); // local mode numbers on its own (11), never moving 00
    expect(\App\Models\PuntoVenta::find($this->t['pos']->getKey())->correlativos)
        ->toHaveKey("11-$anio-01", 3)->not->toHaveKey("00-$anio-01");
    $this->postJson('/api/dtes/01/emit-lote', ($this->body)() + ['cantidad' => 21])->assertStatus(422);

    $c = Company::find($this->t['company']->getKey());
    $c->envio_local = false;
    $c->save();
    $this->postJson('/api/dtes/01/emit-lote', ($this->body)() + ['cantidad' => 2])->assertStatus(409);
});

it('invalidates a simulated document locally, and refuses to send one to Hacienda once local mode is off', function () {
    firmadorApagado();
    $codigo = $this->postJson('/api/dtes/01/emit', ($this->body)())->assertCreated()->json('codigo_generacion');
    $otro = $this->postJson('/api/dtes/01/emit', ($this->body)())->assertCreated()->json('codigo_generacion');
    $motivo = ['tipoAnulacion' => 2, 'motivoAnulacion' => 'Prueba local',
        'nombreResponsable' => 'RESPONSABLE', 'tipDocResponsable' => '36', 'numDocResponsable' => '06142803901121',
        'nombreSolicita' => 'PERSONA DE EJEMPLO', 'tipDocSolicita' => '13', 'numDocSolicita' => '000000000'];

    $this->postJson("/api/dtes/$codigo/invalidar", $motivo)->assertOk();
    expect(MhDteReception::where('codigo_generacion', $codigo)->first()->invalidado)->toBeTrue();

    $c = Company::find($this->t['company']->getKey());
    $c->envio_local = false;
    $c->fill(['mh_user' => 'u', 'mh_password' => 'p', 'password_pri' => 'k']);
    $c->certificado = ['estado' => 'verificado'];
    $c->save();
    $this->postJson("/api/dtes/$otro/invalidar", $motivo)->assertStatus(422);
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'mh.gob.sv'));
});

it('turns on Cobro rápido (admin only), lists its services in a stable order and emits its Factura', function () {
    $empresa = $this->getJson('/api/company')->json();
    $datos = collect($empresa)->only(['nit', 'nrc', 'nombre', 'codActividad', 'descActividad', 'telefono', 'correo', 'direccion'])->all();
    $this->putJson('/api/company', $datos + ['ambiente' => '11', 'modo_servicios' => true])->assertOk();
    $this->getJson('/api/me')->assertJsonPath('company.modo_servicios', true);
    $this->putJson('/api/company', $datos + ['ambiente' => '11'])->assertOk(); // omitted = unchanged
    $this->getJson('/api/me')->assertJsonPath('company.modo_servicios', true);

    foreach (['Lavado' => true, 'Corte' => true, 'Tinte' => false] as $desc => $rapido) {
        $this->postJson('/api/items', ['descripcion' => $desc, 'tipoItem' => 2, 'uniMedida' => 59, 'precio' => 5, 'rapido' => $rapido])->assertCreated();
    }
    expect($this->getJson('/api/items?rapido=1')->json('*.descripcion'))->toBe(['Corte', 'Lavado'])
        ->and($this->getJson('/api/items')->json())->toHaveCount(3);

    $otra = tenant('06140101001010');
    \App\Models\Item::create(['descripcion' => 'Ajeno', 'tipoItem' => 2, 'uniMedida' => 59, 'precio' => 1, 'rapido' => true, 'activo' => true, 'company_id' => (string) $otra['company']->getKey()]);
    expect($this->getJson('/api/items?rapido=1')->json())->toHaveCount(2);

    firmadorApagado();
    $case = json_decode(file_get_contents(__DIR__.'/../Fixtures/frontend/01-cobro-rapido.json'), true);
    $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $this->t['pos']->getKey(), 'dte' => $case['dte']])
        ->assertCreated()->assertJsonPath('estado', 'PROCESADO');

    $emisor = \App\Models\User::create(['name' => 'E', 'email' => 'e@example.com', 'password' => 'x', 'company_id' => $this->t['user']->company_id, 'role' => 'emisor']);
    Sanctum::actingAs($emisor);
    $this->putJson('/api/company', $datos + ['ambiente' => '11', 'modo_servicios' => false])->assertForbidden();
});
