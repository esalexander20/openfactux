<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** Read-only bitácora of the admin's company. Entries are never edited or deleted through the API. */
class BitacoraController extends Controller
{
    public const GRUPOS = ['dte', 'contingencia', 'cliente', 'item', 'usuario', 'empresa', 'certificado', 'sucursal', 'punto_venta', 'turno', 'inventario', 'importar', 'exportar', 'cotizacion', 'sesion', 'otro'];

    public function index(Request $request)
    {
        $f = $request->validate([
            'grupo' => 'nullable|in:'.implode(',', self::GRUPOS),
            'user_id' => 'nullable|regex:/^[a-f0-9]{24}$/',
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d',
        ]);
        $cid = $request->user()->company_id;
        $tz = 'America/El_Salvador';

        $page = Bitacora::where('company_id', $cid)
            ->when($f['grupo'] ?? null, fn ($q, $g) => $g === 'otro' ? $q->where('accion', 'otro') : $q->where('accion', 'regexp', '/^'.preg_quote($g, '/').'\\./'))
            ->when($f['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v, $tz)->startOfDay()->utc()))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v, $tz)->endOfDay()->utc()))
            ->orderBy('created_at', 'desc')
            ->paginate(50); // ponytail: no index on (company_id, created_at); add one when a company has ~100k entries

        return $page->toArray() + [
            'usuarios' => User::where('company_id', $cid)->orderBy('name')->get(['name'])->map(fn ($u) => ['id' => (string) $u->getKey(), 'name' => $u->name])->values(),
        ];
    }
}
