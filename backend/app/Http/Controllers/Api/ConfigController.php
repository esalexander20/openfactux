<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class ConfigController extends Controller
{
    //

    public function index()
    {
        $config = [
            'title' => 'openfactux',
            'version' => '1.0.0',
            'description' => 'openfactux API',
            'author' => 'Garappge Development SA',
            'copyright' => 'Copyright 2026 Garappge Development SA',
            'license' => 'Apache-2.0 with Commons Clause',
            'license_url' => 'https://commonsclause.com/',
            'url' => 'https://openfactux.com',
            'email' => 'info@openfactux.com',
        ];
        return response()->json($config);
    }
}
