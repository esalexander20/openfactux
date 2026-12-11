<?php

use Illuminate\Support\Facades\Artisan;

it('registers each renamed command and its legacy alias', function () {
    $commands = Artisan::all();

    foreach (['create-admin', 'demo', 'import-catalogos', 'invite', 'postman'] as $command) {
        expect($commands)->toHaveKeys(["openfactux:$command", "facturapp:$command"])
            ->and($commands["facturapp:$command"])->toBe($commands["openfactux:$command"]);
    }
});

it('exposes the updated project contact details', function () {
    $this->getJson('/api/health')->assertOk()->assertJsonPath('title', 'openfactux')
        ->assertJsonPath('url', 'https://openfactux.com')
        ->assertJsonPath('email', 'info@openfactux.com')
        ->assertJsonPath('license', 'Apache-2.0 with Commons Clause')
        ->assertJsonMissingPath('phone');
});
