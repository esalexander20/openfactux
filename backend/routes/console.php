<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('openfactux:create-admin {email} {--name=Administrador}', function (string $email) {
    $nombre = $this->ask('Nombre de la empresa');
    $nit = $this->ask('NIT de la empresa (14 dígitos)');
    $password = $this->secret('Contraseña del administrador (mín. 12 caracteres)');

    $v = validator(compact('email', 'nit', 'password', 'nombre'), [
        'email' => 'required|email|unique:users,email',
        'nit' => 'required|digits:14',
        'nombre' => 'required|string|max:250',
        'password' => ['required', \Illuminate\Validation\Rules\Password::min(12)->letters()->numbers()],
    ]);
    if ($v->fails()) {
        foreach ($v->errors()->all() as $e) { $this->error($e); }
        return 1;
    }

    $company = \App\Models\Company::create(['nombre' => $nombre, 'nit' => $nit, 'ambiente' => '00']);
    $user = new \App\Models\User(['name' => $this->option('name'), 'email' => $email, 'password' => $password]);
    $user->forceFill(['company_id' => (string) $company->getKey(), 'role' => 'admin'])->save();

    $this->info("Empresa y administrador creados. Complete los datos y credenciales de Hacienda en /empresa.");
})->purpose('Create a company with its first admin user')->setAliases(['facturapp:create-admin']);

Artisan::command('openfactux:import-catalogos {xlsx}', function (string $xlsx) {
    $data = app(\App\Services\Dte\CatalogoImporter::class)->parse($xlsx);
    $out = resource_path('hacienda/catalogos.json');
    file_put_contents($out, json_encode(
        ['version' => $data['version'], 'fuente' => basename($xlsx), 'catalogos' => $data['catalogos']],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    )."\n");

    foreach ($data['catalogos'] as $cat => $c) {
        $this->line(sprintf('%s  %-45s %4d', $cat, mb_substr($c['nombre'], 0, 45), count($c['items'])));
    }
    $this->info('Catálogos v'.$data['version'].' escritos en '.$out);
})->purpose("Import Hacienda's catalog workbook into resources/hacienda/catalogos.json")->setAliases(['facturapp:import-catalogos']);

Artisan::command('openfactux:invite {email} {--nombre=}', function (string $email) {
    $email = \App\Models\User::normalizarEmail($email);
    $v = validator(['email' => $email], ['email' => 'required|email|max:255|unique:users,email']);
    if ($v->fails()) {
        $this->error($v->errors()->first());

        return 1;
    }

    $company = \App\Models\Company::create(['nombre' => $this->option('nombre') ?: 'Nueva empresa', 'ambiente' => '00', 'onboarding' => 'pending']);
    $token = \App\Http\Controllers\Api\ActivationController::issueToken();
    $user = new \App\Models\User(['name' => $this->option('nombre') ?: $email, 'email' => $email, 'password' => \Illuminate\Support\Str::random(64)]);
    $user->forceFill([
        'company_id' => (string) $company->getKey(), 'role' => 'admin',
        'setup_token_hash' => hash('sha256', $token), 'setup_token_expires_at' => now()->addHours(72),
    ])->save();

    $this->info('Invitación creada. Envíe este enlace (válido 72 horas, un solo uso):');
    $this->line(rtrim((string) env('FRONTEND_URL', 'http://localhost:3000'), '/').'/activar?token='.$token);
})->purpose('Invite a new company: prints a one-time activation link')->setAliases(['facturapp:invite']);

// Forgotten password (also the only admin locked out): new one-time link; the current password keeps working until it is used.
Artisan::command('openfactux:restablecer {email}', function (string $email) {
    $user = \App\Models\User::where('email', \App\Models\User::normalizarEmail($email))->first()
        ?? \App\Models\User::where('email', $email)->first();
    if (! $user) {
        $this->error('No existe un usuario con ese correo.');

        return 1;
    }
    $token = \App\Http\Controllers\Api\ActivationController::issueToken();
    $user->forceFill(['setup_token_hash' => hash('sha256', $token), 'setup_token_expires_at' => now()->addHours(72)])->save();
    $this->info('Abra este enlace para elegir una contraseña nueva (válido 72 horas, un solo uso):');
    $this->line(\App\Http\Controllers\Api\UsuarioController::enlace($token));
})->purpose('Reset access: prints a one-time link to choose a new password');

/*
| Demo data for MANUAL testing (documented in docs/desarrollo-y-pruebas.md). Idempotent: re-running resets the
| demo users' passwords and reuses existing records. Never runs in production.
*/
Artisan::command('openfactux:demo {--password=DemoFactura2026}', function () {
    if (app()->environment('production')) {
        $this->error('openfactux:demo no se ejecuta en producción.');

        return 1;
    }

    $pass = (string) $this->option('password');
    $dir = fn (string $d, string $m, string $dist, string $c) => ['departamento' => $d, 'municipio' => $m, 'distrito' => $dist, 'complemento' => $c];

    $empresa = function (array $data, string $clasificacion) {
        $c = \App\Models\Company::firstOrNew(['nit' => $data['nit']]);
        $c->fill($data + ['ambiente' => '00', 'mh_user' => $data['nit'], 'mh_password' => 'demo-api-pruebas', 'password_pri' => 'demo-llave-privada']);
        $c->clasificacion = $clasificacion;
        $c->onboarding = 'completed';
        $c->save();

        return $c;
    };
    $usuario = function (string $email, string $name, string $role, $company) use ($pass) {
        $u = \App\Models\User::firstOrNew(['email' => $email]);
        $u->fill(['name' => $name, 'email' => $email, 'password' => $pass]);
        $u->forceFill(['company_id' => (string) $company->getKey(), 'role' => $role, 'activo' => true, 'setup_token_hash' => null])->save();
    };
    $establecimiento = function ($company, string $cod, string $nombre, string $tipo, array $direccion, array $cajas) {
        $s = \App\Models\Sucursal::firstOrNew(['company_id' => (string) $company->getKey(), 'codEstableMH' => $cod]);
        $s->fill(['nombre' => $nombre, 'tipoEstablecimiento' => $tipo, 'direccion' => $direccion, 'activo' => true]);
        $s->company_id = (string) $company->getKey();
        $s->save();
        $pos = [];
        foreach ($cajas as $codPv => $nombrePv) {
            $p = \App\Models\PuntoVenta::firstOrNew(['company_id' => (string) $company->getKey(), 'sucursal_id' => (string) $s->getKey(), 'codPuntoVentaMH' => $codPv]);
            $p->fill(['nombre' => $nombrePv, 'activo' => true]);
            $p->company_id = (string) $company->getKey();
            $p->save();
            $pos[] = $p;
        }

        return [$s, $pos];
    };
    $cliente = function ($company, array $data) {
        $key = ! empty($data['nit']) ? ['nit' => $data['nit']] : ['nombre' => $data['nombre']];
        $c = \App\Models\Cliente::firstOrNew(['company_id' => (string) $company->getKey()] + $key);
        $c->fill($data + ['activo' => true]);
        $c->company_id = (string) $company->getKey();
        $c->usos ??= 0;
        $c->save();
    };
    $item = function ($company, string $desc, int $tipo, int $unidad, float $precio) {
        $i = \App\Models\Item::firstOrNew(['company_id' => (string) $company->getKey(), 'descripcion' => $desc]);
        $i->fill(['tipoItem' => $tipo, 'uniMedida' => $unidad, 'precio' => $precio, 'activo' => true]);
        $i->company_id = (string) $company->getKey();
        $i->save();
    };
    // A sealed DEMO CCF so notas de crédito/débito and "Emitir de nuevo" can be tried without Hacienda.
    $ccfDemo = function ($company, $sucursal, $pos) {
        if (\App\Models\MhDteReception::where('company_id', (string) $company->getKey())->where('demo', true)->exists()) {
            return;
        }
        $input = json_decode(file_get_contents(base_path('tests/Fixtures/hacienda/03-credito-fiscal-v4.json')), true);
        unset($input['identificacion']);
        $input['resumen']['observaciones'] = 'DOCUMENTO DE DEMOSTRACIÓN — no fue enviado a Hacienda';
        $n = $pos->nextCorrelativo('03', '00', (int) now('America/El_Salvador')->format('Y'));
        $dte = app(\App\Services\Dte\DtePipeline::class)->build('03', $input, $company, $sucursal, $pos, $n);
        $r = new \App\Models\MhDteReception([
            'company_id' => (string) $company->getKey(), 'sucursal_id' => (string) $sucursal->getKey(), 'punto_venta_id' => (string) $pos->getKey(),
            'codigo_generacion' => $dte['identificacion']['codigoGeneracion'], 'numero_control' => $dte['identificacion']['numeroControl'],
            'tipo_dte' => '03', 'version' => $dte['identificacion']['version'], 'ambiente' => '00', 'estado' => 'PROCESADO',
            'sello_recibido' => 'DEMO'.strtoupper(bin2hex(random_bytes(18))), 'fh_procesamiento' => now(), 'dte_json' => $dte,
            'descripcion_msg' => 'DEMO (no enviado a Hacienda)',
        ]);
        $r->demo = true;
        $r->save();
        \App\Http\Controllers\Api\ClienteController::recordarReceptor((string) $company->getKey(), '03', $dte['receptor']);
    };

    // 1) Freelance
    $f = $empresa([
        'nit' => '06149901901011', 'nrc' => '3001001', 'nombre' => 'CARLOS ANDRÉS MÉNDEZ LÓPEZ', 'nombreComercial' => 'Méndez Diseño UX',
        'codActividad' => '74100', 'descActividad' => 'Actividades de diseño especializado', 'telefono' => '70001111',
        'correo' => 'carlos@mendezux.demo.sv', 'direccion' => $dir('05', '25', '22', 'Col. Las Delicias, Pasaje 2 #14'),
    ], 'freelance');
    [$fs, [$fp]] = $establecimiento($f, 'M001', 'Principal', '02', $f->direccion, ['P001' => 'Principal']);
    $usuario('carlos@demo.sv', 'Carlos Méndez', 'admin', $f);
    $cliente($f, ['tipo' => 'contribuyente', 'nombre' => 'AGENCIA CREATIVA PIXEL, S.A. DE C.V.', 'nombreComercial' => 'Pixel', 'nit' => '06141501961013', 'nrc' => '2450011',
        'codActividad' => '73100', 'descActividad' => 'Publicidad', 'direccion' => $dir('06', '23', '14', 'Paseo General Escalón #3700'), 'correo' => 'pagos@pixel.demo.sv', 'gran_contribuyente' => false]);
    $cliente($f, ['tipo' => 'consumidor', 'nombre' => 'María José Rivera', 'tipoDocumento' => '13', 'numDocumento' => '012345678', 'correo' => 'mariajose@demo.sv']);
    $item($f, 'Diseño de interfaz (UI) — por pantalla', 2, 59, 120);
    $item($f, 'Investigación de usuarios (UX) — paquete mensual', 2, 59, 900);
    $item($f, 'Hora de consultoría', 2, 59, 45);
    $ccfDemo($f, $fs, $fp);

    // 2) Pequeña empresa with roles
    $p = $empresa([
        'nit' => '06149902901022', 'nrc' => '3002002', 'nombre' => 'CAFÉ LA ESQUINA, S.A. DE C.V.', 'nombreComercial' => 'Café La Esquina',
        'codActividad' => '56101', 'descActividad' => 'Restaurantes', 'telefono' => '22002200',
        'correo' => 'admin@cafelaesquina.demo.sv', 'direccion' => $dir('06', '23', '14', 'Calle Arce #1020, Centro'),
    ], 'pequena');
    [$ps, [$pp]] = $establecimiento($p, 'M001', 'Casa matriz', '02', $p->direccion, ['P001' => 'Caja 1', 'P002' => 'Caja 2']);
    $establecimiento($p, 'S001', 'Sucursal Santa Tecla', '01', $dir('05', '25', '22', 'Paseo El Carmen #5'), ['P001' => 'Caja Santa Tecla']);
    $usuario('gerente@demo.sv', 'Lucía Gerente', 'admin', $p);
    $usuario('cajera@demo.sv', 'Ana Cajera', 'emisor', $p);
    $usuario('contador@demo.sv', 'Roberto Contador', 'lectura', $p);
    $cliente($p, ['tipo' => 'contribuyente', 'nombre' => 'DISTRIBUIDORA EL SOL, S.A. DE C.V.', 'nit' => '06142011951044', 'nrc' => '1500044',
        'codActividad' => '46900', 'descActividad' => 'Venta al por mayor de otros productos', 'direccion' => $dir('06', '23', '14', 'Bulevar Venezuela #800'),
        'correo' => 'compras@elsol.demo.sv', 'gran_contribuyente' => true]);
    $item($p, 'Café americano', 1, 59, 1.77);
    $item($p, 'Desayuno típico', 1, 59, 4.42);
    $item($p, 'Servicio de catering (por persona)', 2, 59, 8.85);
    $ccfDemo($p, $ps, $pp);

    $this->info("Datos demo listos. Contraseña de todos los usuarios demo: $pass");
    $this->table(['Usuario', 'Rol', 'Empresa'], [
        ['carlos@demo.sv', 'admin', 'Méndez Diseño UX (freelance)'],
        ['gerente@demo.sv', 'admin', 'Café La Esquina (pequeña empresa)'],
        ['cajera@demo.sv', 'emisor', 'Café La Esquina'],
        ['contador@demo.sv', 'lectura', 'Café La Esquina'],
    ]);
})->purpose('Create demo companies, users (all roles), clients, items and a sealed demo CCF for manual testing')->setAliases(['facturapp:demo']);

/*
| Writes docs/api/FacturApp-v2.postman_collection.json from App\Support\PostmanCollection (no secrets).
*/
Artisan::command('openfactux:postman', function () {
    $path = dirname(base_path()).'/'.\App\Support\PostmanCollection::OUTPUT;
    @mkdir(dirname($path), 0755, true);
    file_put_contents($path, json_encode(\App\Support\PostmanCollection::build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    $this->info('Colección escrita en '.\App\Support\PostmanCollection::OUTPUT.' ('.count(\App\Support\PostmanCollection::requests()).' requests).');
})->purpose('Generate the Postman collection of the current API')->setAliases(['facturapp:postman']);
