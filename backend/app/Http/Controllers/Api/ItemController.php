<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\CompanyScopedResource;
use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Services\Dte\Catalogos;
use Illuminate\Http\Request;

class ItemController extends Controller
{
    use CompanyScopedResource { index as listar; }

    const MODEL = Item::class;
    const SEARCH = ['descripcion', 'codigo'];
    const ORDER = 'updated_at';

    public function rules(Request $request): array
    {
        return [
            'descripcion' => 'required|string|max:1000',
            'tipoItem' => ['required', 'integer', Catalogos::rule('CAT-011')],
            'uniMedida' => ['required', 'integer', Catalogos::rule('CAT-014')],
            'precio' => 'required|numeric|min:0|max:99999999',
            'rapido' => 'sometimes|boolean', // shown as a button in Cobro rápido
            // Product/bar code: goes in cuerpoDocumento.codigo (Hacienda: max 25) and links sales to the inventory
            'codigo' => ['nullable', 'string', 'max:25', 'regex:/^[A-Za-z0-9._\/-]+$/', function ($attr, $value, $fail) use ($request) {
                $otro = Item::where('company_id', $request->user()->company_id)->where('activo', '!=', false)->where('codigo', $value)
                    ->when($request->route('item'), fn ($q, $id) => $q->where('_id', '!=', $id))->first();
                $mismo = fn ($d) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $d)));
                if ($otro && $mismo($otro->descripcion) !== $mismo($request->input('descripcion'))) { // same description = the item store() updates
                    $fail('Ya existe otro producto con ese código.');
                }
            }],
            'controla_stock' => 'sometimes|boolean',
            'stock_minimo' => 'nullable|numeric|min:0|max:99999999',
        ];
    }

    /** `?rapido=1`: the Cobro rápido buttons, in a stable (alphabetical) order so they never move under the finger. */
    public function index(Request $request)
    {
        if ($codigo = $request->query('codigo')) { // bar code scanner: exact match only
            return Item::where('company_id', $request->user()->company_id)->where('activo', '!=', false)->where('codigo', (string) $codigo)->limit(1)->get();
        }
        if (! $request->boolean('rapido')) {
            return $this->listar($request);
        }

        return Item::where('company_id', $request->user()->company_id)->where('activo', '!=', false)
            ->where('rapido', true)->orderBy('descripcion')->limit(60)->get();
    }

    /** Saving a description that already exists (same text, ignoring case/spaces) updates it instead of duplicating it. */
    public function store(Request $request)
    {
        $data = $request->validate($this->rules($request));
        $data['descripcion'] = trim(preg_replace('/\s+/u', ' ', $data['descripcion']));
        $existente = Item::where('company_id', $request->user()->company_id)->where('activo', '!=', false)
            ->where('descripcion', 'regexp', '/^'.preg_quote($data['descripcion'], '/').'$/i')->first();
        if ($existente) {
            $existente->update($data);

            return response()->json($existente->toArray() + ['existia' => true]);
        }
        $item = new Item($data + ['activo' => true]);
        $item->company_id = $request->user()->company_id;
        $item->save();

        return response()->json($item, 201);
    }
}
