<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Dte\Catalogos;
use Illuminate\Http\Request;

/** Public Hacienda reference data (no tenant data), cacheable by browsers and the BFF. */
class CatalogoController extends Controller
{
    public function index(Request $request)
    {
        $data = Catalogos::all();
        if ($cats = $request->query('cat')) {
            $wanted = array_filter(explode(',', (string) $cats), fn ($c) => preg_match('/^CAT-\d{3}$/', $c));
            $data['catalogos'] = array_intersect_key($data['catalogos'], array_flip($wanted));
        }

        $body = json_encode($data, JSON_UNESCAPED_UNICODE);
        $etag = '"'.sha1($body).'"';
        if ($request->header('If-None-Match') === $etag) {
            return response('', 304)->header('ETag', $etag);
        }

        return response($body, 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'public, max-age=86400',
            'ETag' => $etag,
        ]);
    }
}
