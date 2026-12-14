<?php

use App\Models\Cliente;
use App\Models\Company;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['hacienda.allow_production' => false]);
    wipeTestDb();
});

function invite(string $email = 'nuevo@cliente.sv'): string
{
    Artisan::call('openfactux:invite', ['email' => $email, '--nombre' => 'Nueva SA']);
    preg_match('/token=([a-f0-9]{64})/', Artisan::output(), $m);

    return $m[1];
}

$empresa = [
    'step' => 'empresa', 'nit' => '06140000000001', 'nrc' => '123456', 'nombre' => 'MI NEGOCIO', 'codActividad' => '62010',
    'descActividad' => 'Programación informática', 'telefono' => '22223333', 'correo' => 'yo@negocio.sv', 'ambiente' => '00',
    'direccion' => ['departamento' => '06', 'municipio' => '23', 'distrito' => '14', 'complemento' => 'Calle 1'],
];

it('activates an invitation once, stores only a hash and rejects reuse', function () {
    $token = invite();
    $user = User::where('email', 'nuevo@cliente.sv')->first();
    expect($user->setup_token_hash)->toBe(hash('sha256', $token))->not->toBe($token);

    $this->postJson('/api/activar', ['token' => $token, 'password' => 'short'])->assertStatus(422);
    $this->postJson('/api/activar', ['token' => $token, 'password' => 'ClaveSegura2026'])->assertOk()->assertJsonStructure(['token']);
    $this->postJson('/api/activar', ['token' => $token, 'password' => 'ClaveSegura2026'])->assertStatus(422);
    $this->postJson('/api/login', ['email' => 'nuevo@cliente.sv', 'password' => 'ClaveSegura2026'])->assertOk();
});

it('logs in whatever the case or spaces of the invited email', function () {
    $token = invite(' Nuevo@Cliente.SV ');
    expect(User::first()->email)->toBe('nuevo@cliente.sv');
    $this->postJson('/api/activar', ['token' => $token, 'password' => 'ClaveSegura2026'])->assertOk();
    $this->postJson('/api/login', ['email' => 'NUEVO@cliente.sv', 'password' => 'ClaveSegura2026'])->assertOk();
    $this->postJson('/api/login', ['email' => 'nuevo@cliente.sv', 'password' => 'ClaveSegura2026'])->assertOk();
    expect(Artisan::call('openfactux:invite', ['email' => 'NUEVO@cliente.sv']))->toBe(1); // already taken
});

it('rejects an expired invitation', function () {
    $token = invite();
    User::where('email', 'nuevo@cliente.sv')->first()->forceFill(['setup_token_expires_at' => now()->subMinute()])->save();

    $this->postJson('/api/activar', ['token' => $token, 'password' => 'ClaveSegura2026'])->assertStatus(422);
});

it('onboards a freelancer and creates the single sucursal + punto de venta automatically', function () use ($empresa) {
    invite();
    $user = User::where('email', 'nuevo@cliente.sv')->first();
    Sanctum::actingAs($user);

    $this->getJson('/api/me')->assertJsonPath('company.onboarding', 'pending');
    $this->putJson('/api/onboarding', ['step' => 'establecimiento'])->assertStatus(422); // order enforced
    $this->putJson('/api/onboarding', ['step' => 'clasificacion', 'clasificacion' => 'freelance'])->assertOk();
    $this->putJson('/api/onboarding', $empresa)->assertOk();
    $this->putJson('/api/onboarding', ['step' => 'hacienda'])->assertOk(); // skipped
    $this->putJson('/api/onboarding', ['step' => 'establecimiento'])->assertOk();
    $this->putJson('/api/onboarding', ['step' => 'establecimiento'])->assertOk(); // idempotent

    expect(Sucursal::where('company_id', $user->company_id)->count())->toBe(1)
        ->and(PuntoVenta::where('company_id', $user->company_id)->first()->codPuntoVentaMH)->toBe('P001');
    $this->getJson('/api/me')->assertJsonPath('company.onboarding', 'completed')->assertJsonPath('company.clasificacion', 'freelance');
});

it('starts a new company in local mode only when the server allows it, and onboarding keeps it', function () use ($empresa) {
    config(['hacienda.local.enabled' => false]);
    invite('apagado@cliente.sv');
    expect((bool) Company::first()->envio_local)->toBeFalse();

    config(['hacienda.local.enabled' => true]);
    invite();
    $user = User::where('email', 'nuevo@cliente.sv')->first();
    Sanctum::actingAs($user);
    $this->putJson('/api/onboarding', ['step' => 'clasificacion', 'clasificacion' => 'freelance'])->assertOk();
    $this->putJson('/api/onboarding', $empresa)->assertOk(); // the wizard sends ambiente 00

    $c = Company::find($user->company_id);
    expect($c->esLocal())->toBeTrue()->and($c->faltantesEnvio())->not->toContain('Usuario API de Hacienda');
    $this->getJson('/api/me')->assertJsonPath('company.envio_local', true);
});

it('onboards a small company with its own first establishment', function () use ($empresa) {
    invite();
    $user = User::where('email', 'nuevo@cliente.sv')->first();
    Sanctum::actingAs($user);
    $this->putJson('/api/onboarding', ['step' => 'clasificacion', 'clasificacion' => 'pequena'])->assertOk();
    $this->putJson('/api/onboarding', $empresa)->assertOk();

    $this->putJson('/api/onboarding', ['step' => 'establecimiento', 'sucursal' => ['nombre' => 'X']])->assertStatus(422);
    $this->putJson('/api/onboarding', ['step' => 'establecimiento',
        'sucursal' => ['nombre' => 'Tienda Centro', 'tipoEstablecimiento' => '01', 'codEstableMH' => 'S001', 'direccion' => $empresa['direccion']],
        'punto_venta' => ['nombre' => 'Caja 1', 'codPuntoVentaMH' => 'P001'],
    ])->assertOk();

    expect(Sucursal::where('company_id', $user->company_id)->first()->codEstableMH)->toBe('S001');
});

it('blocks emission until onboarding is completed', function () {
    $t = tenant('00000000000001');
    $t['company']->update(['onboarding' => 'pending']);
    Sanctum::actingAs($t['user']);

    $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => ['x' => 1]])->assertStatus(409);
    Http::assertNothingSent();
});

it('scopes clients and items to the company and searches safely', function () {
    $a = tenant('00000000000001', 'emisor');
    $b = tenant('00000000000002');
    Sanctum::actingAs($a['user']);

    $id = $this->postJson('/api/clientes', ['tipo' => 'consumidor', 'nombre' => 'Juan (Pérez) .*'])->assertCreated()->json('id');
    $this->postJson('/api/clientes', ['tipo' => 'contribuyente', 'nombre' => 'Banco'])->assertStatus(422)
        ->assertJsonValidationErrors(['nit', 'nrc', 'codActividad', 'direccion']);
    $this->getJson('/api/clientes?q=(Pérez) .*')->assertOk()->assertJsonCount(1); // regex chars are literal
    $this->getJson('/api/clientes?q=zzz')->assertJsonCount(0);

    $this->postJson('/api/items', ['descripcion' => 'Consultoría', 'tipoItem' => 2, 'uniMedida' => 59, 'precio' => 2500])->assertCreated();
    // Saving the same description again (case/spaces aside) updates it instead of creating a duplicate
    $this->postJson('/api/items', ['descripcion' => '  consultoría ', 'tipoItem' => 2, 'uniMedida' => 59, 'precio' => 2600])->assertOk()
        ->assertJsonPath('existia', true)->assertJsonPath('precio', 2600);
    $this->getJson('/api/items?q=consult')->assertJsonCount(1);
    $this->postJson('/api/items', ['descripcion' => 'X', 'tipoItem' => 9, 'uniMedida' => 999, 'precio' => -1])->assertStatus(422)
        ->assertJsonValidationErrors(['tipoItem', 'uniMedida', 'precio']);

    Sanctum::actingAs($b['user']);
    $this->getJson('/api/clientes')->assertJsonCount(0);
    $this->getJson('/api/items')->assertJsonCount(0);
    $this->postJson('/api/items', ['descripcion' => 'Consultoría', 'tipoItem' => 2, 'uniMedida' => 59, 'precio' => 1])->assertCreated(); // other company: its own item
    $this->putJson("/api/clientes/$id", ['tipo' => 'consumidor', 'nombre' => 'hack'])->assertNotFound();
    $this->getJson("/api/clientes/$id")->assertNotFound();
    $this->deleteJson("/api/clientes/$id")->assertNotFound();
});

it('remembers the receptor only when Hacienda accepts the document', function () {
    $doc = fixture('03-credito-fiscal-v4.json');
    preg_match('/^DTE-\d{2}-([MBSP]\d{3})(P\d{3})-/', $doc['identificacion']['numeroControl'], $m);
    $t = tenant($doc['emisor']['nit'], 'emisor', $doc['emisor'], '00', $m[1], $m[2]);
    Sanctum::actingAs($t['user']);
    $emit = fn () => $this->postJson('/api/dtes/03/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)]);
    $mh = ['body' => ['estado' => 'RECHAZADO', 'codigoMsg' => '096'], 'status' => 400];
    Http::fake([ // one fake; its answer is switched through $mh (later Http::fake calls would not override)
        '*/firmardocumento/' => Http::response(['status' => 'OK', 'body' => 'eyJ.e30.sig']),
        '*/seguridad/auth' => Http::response(['status' => 'OK', 'body' => ['token' => 'Bearer t']]),
        '*/recepciondte' => function () use (&$mh) { return Http::response($mh['body'], $mh['status']); },
    ]);

    $emit()->assertStatus(422);
    expect(Cliente::count())->toBe(0);

    $mh = ['body' => ['estado' => 'PROCESADO', 'selloRecibido' => str_repeat('A', 40), 'fhProcesamiento' => '05/12/2026 10:00:00'], 'status' => 200];
    $emit()->assertCreated();
    $emit()->assertCreated();

    $cliente = Cliente::first();
    expect(Cliente::count())->toBe(1)
        ->and($cliente->nit)->toBe($doc['receptor']['nit'])
        ->and($cliente->usos)->toBe(2)
        ->and($cliente->tipo)->toBe('contribuyente');
});

it('summarizes this month for the dashboard, scoped to the company', function () {
    $a = tenant('00000000000001');
    $b = tenant('00000000000002');
    $cid = (string) $a['company']->getKey();
    foreach ([[2800, 'PROCESADO'], [2016, 'PROCESADO'], [99, 'RECHAZADO']] as [$total, $estado]) {
        App\Models\MhDteReception::create(['company_id' => $cid, 'sucursal_id' => (string) $a['suc']->getKey(), 'estado' => $estado,
            'codigo_generacion' => uniqid(), 'dte_json' => ['resumen' => ['totalPagar' => $total]]]);
    }
    App\Models\MhDteReception::create(['company_id' => (string) $b['company']->getKey(), 'estado' => 'PROCESADO', 'codigo_generacion' => 'B', 'dte_json' => ['resumen' => ['totalPagar' => 1000000]]]);
    Sanctum::actingAs($a['user']);

    $this->getJson('/api/dtes/resumen')->assertOk()
        ->assertJsonPath('mes.documentos', 2)->assertJsonPath('mes.facturado', 4816)
        ->assertJsonPath('mes.rechazados', 1)->assertJsonPath('por_sucursal.0.documentos', 2);
});

it('imports clientes and productos from Excel (review, then all-or-nothing) and exports them and the documents', function () {
    $doc = fixture('01-factura-v2.json');
    $t = tenantFor($doc);
    Sanctum::actingAs($t['user']);
    $xlsx = fn (array $enc, array $filas) => base64_encode(\App\Support\Xlsx::escribir('Hoja', $enc, $filas));
    $leer = function ($res) {
        $tmp = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($tmp, $res->getContent());
        $f = \App\Support\Xlsx::filas($tmp);
        unlink($tmp);

        return $f;
    };

    $plantilla = $leer($this->get('/api/exportar/clientes?plantilla=1')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
    expect($plantilla[0]['B'])->toBe('Nombre')->and($plantilla)->toHaveCount(3);

    // Clientes: NIT and DUI typed as numbers lost their leading zeros; row 4 is a contribuyente without NRC.
    $enc = ['Tipo (consumidor o contribuyente)', 'Nombre', 'NIT', 'NRC', 'Tipo de documento', 'Número de documento', 'Código de actividad económica', 'Actividad económica', 'Departamento (código)', 'Municipio (código)', 'Distrito (código)', 'Dirección', 'Correo', 'Columna extra'];
    $filas = [
        ['contribuyente', 'DISTRIBUIDORA EL SOL', 6142011951044, 1500044, null, null, 46900, 'Venta al por mayor', 6, 23, 14, 'Calle Arce', 'compras@elsol.sv', 'x'],
        ['consumidor', 'María Rivera', null, null, null, 12345678, null, null, null, null, null, null, null, null],
        ['contribuyente', 'SIN NRC', '06140000000001', null, null, null, '62010', 'Programación', '06', '23', '14', 'X', null, null],
    ];
    $r = $this->postJson('/api/importar/clientes', ['archivo' => $xlsx($enc, $filas)])->assertOk();
    expect($r->json('guardado'))->toBeFalse()->and($r->json('crear'))->toBe(3)->and($r->json('errores.0'))->toMatchArray(['fila' => 4, 'campo' => 'nrc'])
        ->and($r->json('columnas_ignoradas'))->toBe(['Columna extra']);
    $this->postJson('/api/importar/clientes', ['archivo' => $xlsx($enc, $filas), 'confirmar' => true])->assertStatus(422);
    expect(\App\Models\Cliente::count())->toBe(0); // all or nothing

    $filas[2][3] = 1500045;
    $this->postJson('/api/importar/clientes', ['archivo' => $xlsx($enc, $filas), 'confirmar' => true])->assertOk()->assertJsonPath('guardado', true)->assertJsonPath('crear', 3);
    expect(\App\Models\Cliente::where('nit', '06142011951044')->first()->direccion['departamento'])->toBe('06')
        ->and(\App\Models\Cliente::where('nombre', 'María Rivera')->first()->only(['tipoDocumento', 'numDocumento']))->toBe(['tipoDocumento' => '13', 'numDocumento' => '012345678']);
    $this->postJson('/api/importar/clientes', ['archivo' => $xlsx($enc, $filas), 'confirmar' => true])->assertJsonPath('crear', 0)->assertJsonPath('actualizar', 3);
    expect(\App\Models\Cliente::count())->toBe(3);

    // Productos with initial stock (inventory module on): price with IVA, "sí"/"no", a code reused in the file.
    $t['company']->forceFill(['modo_inventario' => true])->save();
    $enc = ['Código', 'Descripción', 'Tipo', 'Precio con IVA', 'Controlar existencias', 'Existencia mínima', 'Existencia M001'];
    $filas = [['LIM1', 'Lima triangular', 1, '5,65', 'sí', 2, 25], ['', 'Instalación', 2, 11.30, 'no', null, 3], ['LIM1', 'Otra', 1, 1, 'no', null, null]];
    $r = $this->postJson('/api/importar/productos', ['archivo' => $xlsx($enc, $filas)])->assertOk();
    expect(collect($r->json('errores'))->pluck('fila')->all())->toBe([3, 4]); // existencia without control; repeated code
    unset($filas[2]);
    $filas[1][6] = null;
    $this->postJson('/api/importar/productos', ['archivo' => $xlsx($enc, $filas), 'confirmar' => true])->assertOk()->assertJsonPath('existencias', 1);
    $lima = \App\Models\Item::where('codigo', 'LIM1')->first();
    expect($lima->precio)->toEqual(5)->and($lima->stock[(string) $t['suc']->getKey()])->toEqual(25)
        ->and(\App\Models\MovimientoInventario::first()->only(['tipo', 'cantidad', 'motivo']))->toBe(['tipo' => 'ajuste', 'cantidad' => 25.0, 'motivo' => 'Importación desde Excel']);
    $filas[0][6] = 30;
    $this->postJson('/api/importar/productos', ['archivo' => $xlsx($enc, $filas), 'confirmar' => true])->assertJsonPath('actualizar', 2);
    expect($lima->fresh()->stock[(string) $t['suc']->getKey()])->toEqual(30)->and(\App\Models\Item::count())->toBe(2);

    $productos = $leer($this->get('/api/exportar/productos')->assertOk());
    expect(end($productos[0]))->toBe('Existencia M001')->and(collect($productos)->firstWhere('A', 'LIM1')['J'] ?? null)->toBe('30');

    // A formula-looking text is exported as text, never as a formula.
    \App\Models\Item::create(['descripcion' => '=HYPERLINK("http://x")', 'tipoItem' => 2, 'uniMedida' => 59, 'precio' => 1, 'activo' => true])->forceFill(['company_id' => (string) $t['company']->getKey()])->save();
    $zip = $this->get('/api/exportar/productos')->getContent();
    $tmp = tempnam(sys_get_temp_dir(), 'z'); file_put_contents($tmp, $zip);
    $z = new ZipArchive(); $z->open($tmp); $sheet = $z->getFromName('xl/worksheets/sheet1.xml'); $z->close(); unlink($tmp);
    expect($sheet)->not->toContain('<f>')->toContain('=HYPERLINK');

    // Documentos
    fakeHacienda(fn () => Http::response(['estado' => 'PROCESADO', 'selloRecibido' => str_repeat('X', 40), 'fhProcesamiento' => '08/12/2026 09:00:00']));
    $numero = $this->postJson('/api/dtes/01/emit', ['punto_venta_id' => (string) $t['pos']->getKey(), 'dte' => inputFrom($doc)])->assertCreated()->json('numero_control');
    $docs = $leer($this->get('/api/exportar/documentos?tipo_dte=01')->assertOk());
    expect($docs[1]['D'])->toBe($numero)->and($docs[1]['M'])->toBe('14')->and($docs[1]['F'])->toBe('PROCESADO');
    expect(\App\Models\Bitacora::where('accion', 'regexp', '/^exportar\./')->count())->toBe(3) // templates are not recorded
        ->and(\App\Models\Bitacora::where('accion', 'importar.excel')->count())->toBe(4); // confirmed imports only

    $this->postJson('/api/importar/clientes', ['archivo' => base64_encode('hola')])->assertStatus(422);
    $lectura = new \App\Models\User(['name' => 'L', 'email' => 'lx@t.sv', 'password' => 'Password12345']);
    $lectura->forceFill(['company_id' => (string) $t['company']->getKey(), 'role' => 'lectura'])->save();
    Sanctum::actingAs($lectura);
    $this->get('/api/exportar/clientes')->assertOk();
    $this->postJson('/api/importar/clientes', ['archivo' => $xlsx($enc, $filas)])->assertForbidden();
    Sanctum::actingAs(tenant('06140202002020')['user']);
    expect($leer($this->get('/api/exportar/clientes')))->toHaveCount(1); // headers only: other company's clients never leak
});
