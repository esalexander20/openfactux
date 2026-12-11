<?php

use App\Models\MhDteReception;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests();
    wipeTestDb();
});

it('lets an admin invite team members with roles via a one-time link', function () {
    $t = tenant('00000000000001');
    Sanctum::actingAs($t['user']);

    $res = $this->postJson('/api/usuarios', ['name' => 'Ana Cajera', 'email' => 'Ana@Empresa.sv', 'role' => 'emisor'])
        ->assertCreated()->assertJsonPath('role', 'emisor')->assertJsonPath('pendiente_activacion', true);
    preg_match('/token=([a-f0-9]{64})$/', $res->json('enlace_activacion'), $m);
    expect($m)->toHaveCount(2)
        ->and(User::where('email', 'ana@empresa.sv')->first()->company_id)->toBe((string) $t['company']->getKey());

    $this->postJson('/api/activar', ['token' => $m[1], 'password' => 'ClaveSegura2026'])->assertOk();
    $this->getJson('/api/usuarios')->assertOk()->assertJsonCount(2)->assertJsonMissingPath('0.password');
    $this->postJson('/api/usuarios', ['name' => 'X', 'email' => 'y@z.sv', 'role' => 'superadmin'])->assertStatus(422);
});

it('enforces roles: lectura reads only, emisor cannot manage users or company', function () {
    $t = tenant('00000000000001');
    $lectura = new User(['name' => 'L', 'email' => 'l@t.sv', 'password' => 'Password12345']);
    $lectura->forceFill(['company_id' => (string) $t['company']->getKey(), 'role' => 'lectura'])->save();
    $emisor = new User(['name' => 'E', 'email' => 'e@t.sv', 'password' => 'Password12345']);
    $emisor->forceFill(['company_id' => (string) $t['company']->getKey(), 'role' => 'emisor'])->save();

    Sanctum::actingAs($lectura);
    $this->getJson('/api/dtes')->assertOk();
    $this->getJson('/api/clientes')->assertOk();
    $this->postJson('/api/clientes', ['tipo' => 'consumidor', 'nombre' => 'X'])->assertForbidden();
    $this->postJson('/api/items', ['descripcion' => 'X', 'tipoItem' => 2, 'uniMedida' => 59, 'precio' => 1])->assertForbidden();
    $this->postJson('/api/dtes/01/validate', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => ['x' => 1]])->assertForbidden();
    $this->getJson('/api/usuarios')->assertForbidden();

    Sanctum::actingAs($emisor);
    $this->postJson('/api/clientes', ['tipo' => 'consumidor', 'nombre' => 'X'])->assertCreated();
    $this->getJson('/api/usuarios')->assertForbidden();
    $this->putJson('/api/company', [])->assertForbidden();
});

it('protects the last admin and logs out deactivated users', function () {
    $t = tenant('00000000000001');
    $admin = $t['user'];
    Sanctum::actingAs($admin);

    $this->putJson('/api/usuarios/'.$admin->getKey(), ['role' => 'emisor'])->assertStatus(422);
    $this->putJson('/api/usuarios/'.$admin->getKey(), ['activo' => false])->assertStatus(422);

    $otro = new User(['name' => 'O', 'email' => 'o@t.sv', 'password' => 'Password12345']);
    $otro->forceFill(['company_id' => (string) $t['company']->getKey(), 'role' => 'emisor'])->save();
    $otro->createToken('frontend');
    $this->putJson('/api/usuarios/'.$otro->getKey(), ['activo' => false])->assertOk()->assertJsonPath('activo', false);
    expect($otro->tokens()->count())->toBe(0);
    $this->postJson('/api/login', ['email' => 'o@t.sv', 'password' => 'Password12345'])->assertUnauthorized();

    $b = tenant('00000000000002');
    $this->putJson('/api/usuarios/'.$b['user']->getKey(), ['role' => 'lectura'])->assertNotFound(); // other company
});

it('renders the PDF of a stored document only for its company', function () {
    $t = tenant('00000000000001');
    $doc = fixture('03-credito-fiscal-v4.json');
    MhDteReception::create(['company_id' => (string) $t['company']->getKey(), 'codigo_generacion' => $doc['identificacion']['codigoGeneracion'],
        'numero_control' => $doc['identificacion']['numeroControl'], 'tipo_dte' => '03', 'estado' => 'PROCESADO',
        'sello_recibido' => str_repeat('S', 40), 'dte_json' => $doc]);
    Sanctum::actingAs($t['user']);

    $res = $this->get('/api/dtes/'.$doc['identificacion']['codigoGeneracion'].'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr($res->getContent(), 0, 5))->toBe('%PDF-');

    Sanctum::actingAs(tenant('00000000000002')['user']);
    $this->get('/api/dtes/'.$doc['identificacion']['codigoGeneracion'].'/pdf')->assertNotFound();
});

it('records who did what in the bitácora, never secrets, and shows it only to admins of the company', function () {
    $doc = fixture('01-factura-v2.json');
    $t = tenantFor($doc);
    Http::fake([
        '*/firmardocumento/' => Http::response(['status' => 'OK', 'body' => 'eyJhbGciOiJSUzUxMiJ9.e30.sig']),
        '*/seguridad/auth' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer t']]),
        '*/recepciondte' => Http::response(['estado' => 'PROCESADO', 'selloRecibido' => str_repeat('A', 40), 'fhProcesamiento' => '07/12/2026 10:00:00']),
    ]);

    $this->postJson('/api/login', ['email' => $t['user']->email, 'password' => 'mala'])->assertStatus(401);
    $token = $this->postJson('/api/login', ['email' => $t['user']->email, 'password' => 'Password12345'])->assertOk()->json('token');
    $this->withToken($token);

    $body = ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)];
    $this->postJson('/api/dtes/01/validate', $body)->assertOk(); // validation only: not an action
    $numero = $this->postJson('/api/dtes/01/emit', $body)->assertCreated()->json('numero_control');
    $this->postJson('/api/items', ['descripcion' => 'X', 'tipoItem' => 9, 'uniMedida' => 999, 'precio' => -1])->assertStatus(422); // failed: not recorded

    $empresa = collect($this->getJson('/api/company')->json())->only(['nit', 'nrc', 'nombre', 'codActividad', 'descActividad', 'telefono', 'correo', 'direccion'])->all();
    $this->putJson('/api/company', array_merge($empresa, ['ambiente' => '00', 'telefono' => '77778888', 'mh_password' => 'NuevoSecreto-99']))->assertOk();
    $this->postJson('/api/usuarios', ['name' => 'Ana', 'email' => 'ana@t.sv', 'role' => 'emisor'])->assertCreated();

    $log = $this->getJson('/api/bitacora')->assertOk();
    expect($log->json('data.*.accion'))->toBe(['usuario.invitar', 'empresa.modificar', 'dte.emitir', 'sesion.ingresar', 'sesion.fallida'])
        ->and($log->json('data.2.objeto'))->toMatchArray(['tipo' => 'dte', 'ref' => $numero])
        ->and($log->json('data.2.detalle'))->toBe('PROCESADO')
        ->and($log->json('data.1.detalle'))->toBe('telefono, credenciales de Hacienda')
        ->and($log->json('data.3.ip'))->not->toBeNull()
        ->and($log->json('usuarios'))->toHaveCount(2);
    $todo = json_encode(\App\Models\Bitacora::all()->toArray());
    expect($todo)->not->toContain('NuevoSecreto-99')->not->toContain('Password12345')->not->toContain('token=');

    expect($this->getJson('/api/bitacora?grupo=dte')->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/bitacora?grupo=sesion&user_id='.$t['user']->getKey())->json('data'))->toHaveCount(2);
    $this->getJson('/api/bitacora?grupo=nada')->assertStatus(422);
    $this->postJson('/api/logout')->assertNoContent();
    expect(\App\Models\Bitacora::where('accion', 'sesion.salir')->count())->toBe(1);

    $this->app['auth']->forgetGuards();
    $emisor = new User(['name' => 'E', 'email' => 'e2@t.sv', 'password' => 'Password12345']);
    $emisor->forceFill(['company_id' => (string) $t['company']->getKey(), 'role' => 'emisor'])->save();
    Sanctum::actingAs($emisor);
    $this->getJson('/api/bitacora')->assertForbidden();
    Sanctum::actingAs(tenant('06140101001010')['user']);
    expect($this->getJson('/api/bitacora')->json('data'))->toBe([]);
});
