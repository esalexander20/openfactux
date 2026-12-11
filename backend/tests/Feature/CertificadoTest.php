<?php

use App\Models\Company;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Http::preventStrayRequests();
    wipeTestDb();
    $this->uploads = sys_get_temp_dir().'/facturapp-uploads-'.uniqid();
    mkdir($this->uploads);
    config(['hacienda.firmador_uploads' => $this->uploads]);
    $this->t = tenant('06149902901022');
    $c = $this->t['company'];
    $c->unset('certificado');
    $c->save();
    Sanctum::actingAs($this->t['user']);
    $this->firmador = ['status' => 'OK', 'body' => 'eyJhbGciOiJSUzUxMiJ9.e30.sig'];
    $f = &$this->firmador;
    Http::fake(['*/firmardocumento/' => function () use (&$f) { return Http::response($f); }]);
});

afterEach(function () {
    foreach (glob($this->uploads.'/{,.}*crt*', GLOB_BRACE) ?: [] as $file) {
        unlink($file);
    }
    @rmdir($this->uploads);
});

/** Synthetic CertificadoMH with the community-documented shape (test data only, no real keys). */
function certificadoXml(string $nit = '06149902901022', string $password = 'ClaveLlave2026', string $activo = 'true', ?int $notAfter = null): string
{
    $notAfter ??= now()->addYear()->timestamp;
    $hash = hash('sha512', $password);

    return <<<XML
    <?xml version="1.0" encoding="UTF-8"?>
    <CertificadoMH>
      <_id>65f1c0ffee0000000000abcd</_id>
      <nit>$nit</nit>
      <publicKey><keyType>PUBLIC</keyType><algorithm>RSA</algorithm><encodied>cHVibGljLWtleS1kZS1wcnVlYmE=</encodied><format>X.509</format><clave>{$hash}</clave></publicKey>
      <privateKey><keyType>PRIVATE</keyType><algorithm>RSA</algorithm><encodied>cHJpdmF0ZS1rZXktZGUtcHJ1ZWJh</encodied><format>PKCS#8</format><clave>{$hash}</clave></privateKey>
      <activo>$activo</activo>
      <certificado><basicEstructure><validity><notBefore>1700000000</notBefore><notAfter>$notAfter</notAfter></validity></basicEstructure></certificado>
    </CertificadoMH>
    XML;
}

it('validates, installs and verifies the certificate, which unlocks emission', function () {
    expect(Company::find($this->t['company']->getKey())->faltantesEnvio())->toContain('Certificado de firma verificado');
    $this->getJson('/api/company/certificado')->assertOk()->assertJsonPath('estado', 'pendiente')->assertJsonPath('carga_disponible', true);

    $this->postJson('/api/company/certificado', ['contenido' => certificadoXml(), 'password_pri' => 'ClaveLlave2026'])
        ->assertOk()->assertJsonPath('estado', 'verificado')->assertJsonPath('nit', '06149902901022')
        ->assertJsonMissingPath('contenido');

    expect(file_get_contents($this->uploads.'/06149902901022.crt'))->toContain('<CertificadoMH>');
    $c = Company::find($this->t['company']->getKey());
    expect($c->faltantesEnvio())->toBe([])
        ->and($c->password_pri)->toBe('ClaveLlave2026')
        ->and(json_encode($c->certificado))->not->toContain('privateKey');
    Http::assertSent(fn ($r) => str_contains($r->url(), 'firmardocumento') && $r['nit'] === '06149902901022' && $r['dteJson']['prueba'] === 'facturapp');
    $this->getJson('/api/company/certificado')->assertJsonPath('estado', 'verificado')->assertJsonMissingPath('contenido');
});

it('rejects certificates of another NIT, wrong password, inactive, expired, non-XML and XXE, writing nothing', function (callable $body, string $campo) {
    $this->postJson('/api/company/certificado', $body())->assertStatus(422)->assertJsonValidationErrors($campo);
    expect(glob($this->uploads.'/*'))->toBe([]);
})->with([
    'otro NIT' => [fn () => ['contenido' => certificadoXml('06140101901019'), 'password_pri' => 'ClaveLlave2026'], 'contenido'],
    'contraseña incorrecta' => [fn () => ['contenido' => certificadoXml(), 'password_pri' => 'otra'], 'password_pri'],
    'inactivo' => [fn () => ['contenido' => certificadoXml(activo: 'false'), 'password_pri' => 'ClaveLlave2026'], 'contenido'],
    'vencido' => [fn () => ['contenido' => certificadoXml(notAfter: now()->subDay()->timestamp), 'password_pri' => 'ClaveLlave2026'], 'contenido'],
    'no es XML' => [fn () => ['contenido' => '%PDF-1.4 no soy un certificado', 'password_pri' => 'x'], 'contenido'],
    'XXE' => [fn () => ['contenido' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><CertificadoMH><nit>&e;</nit><privateKey/></CertificadoMH>', 'password_pri' => 'x'], 'contenido'],
    'demasiado grande' => [fn () => ['contenido' => str_repeat('A', 70000), 'password_pri' => 'x'], 'contenido'],
]);

it('keeps the file but reports the firmador reason when the test signature fails, and can re-verify', function () {
    $this->firmador = ['status' => 'ERROR', 'body' => ['codigo' => '809', 'mensaje' => ['/uploads/06149902901022.crt (No such file or directory)']]];

    $this->postJson('/api/company/certificado', ['contenido' => certificadoXml(), 'password_pri' => 'ClaveLlave2026'])
        ->assertStatus(422)->assertJsonPath('estado', 'error');
    expect(Company::find($this->t['company']->getKey())->certificado['mensaje'])->toContain('certificado')
        ->and(file_exists($this->uploads.'/06149902901022.crt'))->toBeTrue();

    $this->firmador = ['status' => 'OK', 'body' => 'eyJ.e30.sig'];
    $this->postJson('/api/company/certificado/verificar')->assertOk()->assertJsonPath('estado', 'verificado');
});

it('is admin only and explains when the server has no firmador folder', function () {
    config(['hacienda.firmador_uploads' => null]);
    $this->postJson('/api/company/certificado', ['contenido' => certificadoXml(), 'password_pri' => 'ClaveLlave2026'])
        ->assertStatus(422)->assertJsonPath('tipo', 'configuracion');
    $this->getJson('/api/company/certificado')->assertJsonPath('carga_disponible', false);

    $emisor = new App\Models\User(['name' => 'E', 'email' => 'e@t.sv', 'password' => 'Password12345']);
    $emisor->forceFill(['company_id' => (string) $this->t['company']->getKey(), 'role' => 'emisor'])->save();
    Sanctum::actingAs($emisor);
    $this->postJson('/api/company/certificado', ['contenido' => certificadoXml()])->assertForbidden();
    $this->getJson('/api/company/certificado')->assertForbidden();
});
