<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemFoto;
use App\Models\MovimientoInventario;
use App\Models\Sucursal;
use App\Services\Inventario;
use Illuminate\Http\Request;
use MongoDB\BSON\Binary;

/** Optional inventory module: stock per sucursal, manual movements (kardex) and product photos. */
class InventarioController extends Controller
{
    private const CAMPOS = ['codigo', 'descripcion', 'precio', 'uniMedida', 'tipoItem', 'stock', 'stock_minimo', 'tiene_foto', 'controla_stock'];

    /** Items that control stock; `?bajo=1` only those at or under their minimum (in any sucursal or in `sucursal_id`). */
    public function index(Request $request)
    {
        $f = $request->validate(['q' => 'nullable|string|max:50', 'sucursal_id' => 'nullable|regex:/^[a-f0-9]{24}$/', 'bajo' => 'nullable|boolean']);
        $items = Item::where('company_id', $request->user()->company_id)->where('activo', '!=', false)->where('controla_stock', true)
            ->when($f['q'] ?? null, function ($q, $t) {
                $re = '/'.preg_quote($t, '/').'/i'; // user text is escaped, never a raw regex
                $q->where(fn ($w) => $w->orWhere('descripcion', 'regexp', $re)->orWhere('codigo', 'regexp', $re));
            })
            ->orderBy('descripcion')->get(self::CAMPOS);
        if ($request->boolean('bajo')) {
            $items = $items->filter(function (Item $i) use ($f) {
                $stock = (array) ($i->stock ?? []);
                $valores = isset($f['sucursal_id']) ? [(float) ($stock[$f['sucursal_id']] ?? 0)] : ($stock ? array_map('floatval', $stock) : [0]);

                return min($valores) <= (float) ($i->stock_minimo ?? 0);
            })->values();
        }

        return $items->take(500); // ponytail: in-memory filter, fine for a small business catalog; paginate if a company passes ~5k products
    }

    public function movimientos(Request $request, string $id)
    {
        $item = $this->item($request, $id);

        return ['item' => $item->only(['id', ...self::CAMPOS])] + MovimientoInventario::where('company_id', $request->user()->company_id)
            ->where('item_id', (string) $item->getKey())->orderBy('created_at', 'desc')->paginate(50)->toArray();
    }

    /** Manual movement: entrada (purchase), salida (loss, own use) or ajuste (physical count: cantidad = what is there). */
    public function movimiento(Request $request, string $id)
    {
        $data = $request->validate([
            'sucursal_id' => 'required|regex:/^[a-f0-9]{24}$/',
            'tipo' => 'required|in:entrada,salida,ajuste',
            'cantidad' => ['required', 'numeric', 'max:99999999', $request->input('tipo') === 'ajuste' ? 'min:0' : 'gt:0'],
            'motivo' => 'required|string|max:200',
        ]);
        $cid = (string) $request->user()->company_id;
        if (! Company::find($cid)?->modo_inventario) {
            return response()->json(['message' => 'El inventario está desactivado: actívelo en Empresa → Módulos opcionales.'], 409);
        }
        $item = $this->item($request, $id);
        if (! $item->controla_stock) {
            return response()->json(['message' => 'Este producto no controla existencias.'], 422);
        }
        abort_unless(Sucursal::where('_id', $data['sucursal_id'])->where('company_id', $cid)->where('activo', true)->exists(), 403, 'Sucursal no válida');

        $cantidad = (float) $data['cantidad'];
        $delta = match ($data['tipo']) {
            'entrada' => $cantidad,
            'salida' => -$cantidad,
            // ponytail: read-then-inc; a sale in the same instant could slip in between (recount if it matters)
            'ajuste' => $cantidad - (float) (((array) ($item->stock ?? []))[$data['sucursal_id']] ?? 0),
        };
        $saldo = Inventario::mover($item, $data['sucursal_id'], round($delta, 4), $data['tipo'], trim($data['motivo']), null, (string) $request->user()->name);
        $request->attributes->set('bitacora.detalle', sprintf('%s %s → existencia %s · %s', $data['tipo'], rtrim(rtrim(number_format($delta, 4, '.', ''), '0'), '.'), $saldo, trim($data['motivo'])));

        return response()->json(['id' => (string) $item->getKey(), 'descripcion' => $item->descripcion, 'saldo' => $saldo], 201);
    }

    /** Photo: the browser sends a resized image as a data URL; the server re-encodes it (drops metadata and anything odd). */
    public function guardarFoto(Request $request, string $id)
    {
        $data = $request->validate(['imagen' => ['required', 'string', 'max:1400000', 'regex:/^data:image\/(jpeg|png|webp);base64,/']]);
        $item = $this->item($request, $id);
        $bytes = base64_decode(substr($data['imagen'], strpos($data['imagen'], ',') + 1), true);
        $img = $bytes !== false && ($info = @getimagesizefromstring($bytes)) && $info[0] <= 8000 && $info[1] <= 8000 ? @imagecreatefromstring($bytes) : false;
        if (! $img) {
            return response()->json(['message' => 'La imagen no es válida.', 'errors' => ['imagen' => ['Use una foto JPG, PNG o WebP.']]], 422);
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        $escala = min(1, 800 / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $escala)), max(1, (int) round($h * $escala)));
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // transparent PNG → white
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        ob_start();
        imagejpeg($out, null, 82);
        $jpeg = (string) ob_get_clean();

        ItemFoto::updateOrCreate(['company_id' => (string) $item->company_id, 'item_id' => (string) $item->getKey()],
            ['mime' => 'image/jpeg', 'data' => new Binary($jpeg, Binary::TYPE_GENERIC)]);
        $item->tiene_foto = true;
        $item->save();

        return ['id' => (string) $item->getKey(), 'descripcion' => $item->descripcion, 'tiene_foto' => true];
    }

    public function borrarFoto(Request $request, string $id)
    {
        $item = $this->item($request, $id);
        ItemFoto::where('company_id', (string) $item->company_id)->where('item_id', (string) $item->getKey())->delete();
        $item->tiene_foto = false;
        $item->save();

        return ['id' => (string) $item->getKey(), 'descripcion' => $item->descripcion, 'tiene_foto' => false];
    }

    public function foto(Request $request, string $id)
    {
        $item = $this->item($request, $id);
        $foto = ItemFoto::where('company_id', (string) $item->company_id)->where('item_id', (string) $item->getKey())->firstOrFail();
        $bytes = $foto->data instanceof Binary ? $foto->data->getData() : (string) $foto->data;

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function item(Request $request, string $id): Item
    {
        abort_unless(preg_match('/^[a-f0-9]{24}$/', $id), 404);

        return Item::where('_id', $id)->where('company_id', $request->user()->company_id)->where('activo', '!=', false)->firstOrFail();
    }
}
