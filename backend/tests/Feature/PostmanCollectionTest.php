<?php

use App\Models\MhDteReception;
use App\Support\PostmanCollection;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/* The generated Postman collection must only call routes that exist, and its bodies must be accepted. */

beforeEach(function () {
    Http::preventStrayRequests();
    wipeTestDb();
});

it('only contains requests for existing routes', function () {
    foreach (PostmanCollection::requests() as [, $name, $method, $path]) {
        $url = '/api'.preg_replace('/\{\{[^}]+\}\}/', 'X', strtok($path, '?'));
        $route = rescue(fn () => Route::getRoutes()->match(Request::create($url, $method)), null, false);
        expect($route)->not->toBeNull("«{$name}» → $method $path no existe");
    }
    // no secrets: Hacienda credentials are never sent; the firmador password only as a variable (certificate upload)
    foreach (PostmanCollection::requests() as [, $name, , , $body]) {
        $flat = \Illuminate\Support\Arr::dot((array) $body);
        foreach (['passwordPri', 'mh_password', 'mh_user', 'password_pri'] as $secreto) {
            foreach ($flat as $k => $v) {
                if (str_ends_with($k, $secreto)) {
                    expect($v)->toBe('{{password_pri}}', "«{$name}» incluye $k");
                }
            }
        }
    }
});

it('has document bodies that pass Hacienda validation and directory bodies that are accepted', function () {
    $t = tenant('06149902901022');
    Sanctum::actingAs($t['user']);
    $ccf = 'AAAAAAAA-BBBB-4CCC-9DDD-EEEEEEEEEEEE';
    MhDteReception::create(['company_id' => (string) $t['company']->getKey(), 'codigo_generacion' => $ccf, 'tipo_dte' => '03', 'estado' => 'PROCESADO']);
    $vars = ['{{punto_venta_id}}' => (string) $t['pos']->getKey(), '{{codigo_ccf}}' => $ccf, '{{fecha_ccf}}' => now('America/El_Salvador')->format('Y-m-d')];

    foreach (PostmanCollection::requests() as [, $name, $method, $path, $body]) {
        $isValidate = str_ends_with($path, '/validate') && str_starts_with($path, '/dtes/') && ! str_contains($path, 'invalidar');
        if (! $isValidate && ! in_array($path, ['/clientes', '/items'], true) || $method !== 'POST') {
            continue;
        }
        $body = json_decode(strtr(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $vars), true);
        $res = $this->postJson('/api'.$path, $body);
        expect($res->status())->toBeIn([200, 201], "«{$name}» $path → ".$res->getContent());
        if ($isValidate) {
            expect($res->json('valid'))->toBeTrue("«{$name}» ".json_encode($res->json('errors')));
        }
    }
});
