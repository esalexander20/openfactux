<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use App\Models\Cliente;
use App\Models\Company;
use App\Models\Item;
use App\Models\MhDteReception;
use App\Models\Sucursal;
use App\Services\Inventario;
use App\Support\Xlsx;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Excel (.xlsx) export of clientes, productos and documentos, and import of clientes and productos
 * (with the initial stock when the inventory module is on). Import is two-step: review (nothing saved) then confirm,
 * and it is all-or-nothing: any invalid row blocks the whole file. Every row is validated with the forms' own rules.
 */
class ExcelController extends Controller
{
    private const MAX_FILAS = 2000;
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** key => header shown in the file (the importer also accepts the key itself, case and accents ignored). */
    private const CLIENTES = [
        'tipo' => 'Tipo (consumidor o contribuyente)', 'nombre' => 'Nombre', 'nombreComercial' => 'Nombre comercial',
        'nit' => 'NIT', 'nrc' => 'NRC', 'tipoDocumento' => 'Tipo de documento (13 DUI, 36 NIT, 03 pasaporte, 02 carnet de residente, 37 otro)',
        'numDocumento' => 'Número de documento', 'codActividad' => 'Código de actividad económica', 'descActividad' => 'Actividad económica',
        'departamento' => 'Departamento (código)', 'municipio' => 'Municipio (código)', 'distrito' => 'Distrito (código)',
        'complemento' => 'Dirección', 'telefono' => 'Teléfono', 'correo' => 'Correo',
    ];
    private const PRODUCTOS = [
        'codigo' => 'Código', 'descripcion' => 'Descripción', 'tipoItem' => 'Tipo (1 bien, 2 servicio, 3 ambos)',
        'uniMedida' => 'Unidad de medida (código, 59 = unidad)', 'precio' => 'Precio sin IVA', 'precio_con_iva' => 'Precio con IVA',
        'rapido' => 'Cobro rápido (sí o no)',
    ];
    private const INVENTARIO = ['controla_stock' => 'Controlar existencias (sí o no)', 'stock_minimo' => 'Existencia mínima'];
    /** Zero-padded numeric codes Excel turns into numbers (06142011951044 → 6142011951044). */
    private const CEROS = ['nrc' => 0, 'codActividad' => 5, 'departamento' => 2, 'municipio' => 2, 'distrito' => 2, 'uniMedida' => 0, 'tipoDocumento' => 2];

    public function exportar(Request $request, string $tipo)
    {
        abort_unless(in_array($tipo, ['clientes', 'productos', 'documentos'], true), 404);
        $c = Company::findOrFail($request->user()->company_id);
        $plantilla = $request->boolean('plantilla') && $tipo !== 'documentos';
        [$encabezados, $filas] = match ($tipo) {
            'clientes' => $this->hojaClientes($c, $plantilla),
            'productos' => $this->hojaProductos($c, $plantilla),
            'documentos' => $this->hojaDocumentos($request, $c),
        };
        if (! $plantilla) { // data leaving the system: the company sees who exported what
            Bitacora::registrar($request->user(), 'exportar.'.$tipo, 'Exportó '.$tipo.' a Excel', count($filas).' filas', null, $request);
        }
        $nombre = ($plantilla ? 'plantilla-' : '').$tipo.'-'.now('America/El_Salvador')->format('Y-m-d').'.xlsx';

        return response(Xlsx::escribir(ucfirst($tipo), $encabezados, $filas), 200, [
            'Content-Type' => self::XLSX, 'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Step 1 (confirmar=false): validate and report. Step 2 (confirmar=true): save, only if every row is valid. */
    public function importar(Request $request, string $tipo)
    {
        abort_unless(in_array($tipo, ['clientes', 'productos'], true), 404);
        $data = $request->validate(['archivo' => 'required|string|max:1000000', 'confirmar' => 'boolean']);
        $c = Company::findOrFail($request->user()->company_id);

        $bytes = base64_decode(preg_replace('/^data:[^,]*,/', '', $data['archivo']), true);
        $tmp = tempnam(sys_get_temp_dir(), 'imp');
        try {
            file_put_contents($tmp, (string) $bytes);
            $filas = $bytes === false ? throw new RuntimeException('El archivo no es un Excel (.xlsx) válido.') : Xlsx::filas($tmp);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } finally {
            @unlink($tmp);
        }
        if (count($filas) < 2) {
            return response()->json(['message' => 'El archivo no tiene filas debajo de los encabezados.'], 422);
        }
        if (count($filas) - 1 > self::MAX_FILAS) {
            return response()->json(['message' => 'Máximo '.self::MAX_FILAS.' filas por archivo; divídalo en partes.'], 422);
        }

        [$columnas, $desconocidas, $existencias] = $this->columnas(array_shift($filas), $tipo, $c);
        if (! in_array($tipo === 'clientes' ? 'nombre' : 'descripcion', $columnas, true)) {
            return response()->json(['message' => 'No se encontró la columna «'.($tipo === 'clientes' ? 'Nombre' : 'Descripción').'». Use la plantilla.'], 422);
        }
        $plan = $tipo === 'clientes' ? $this->planClientes($request, $filas, $columnas) : $this->planProductos($request, $c, $filas, $columnas, $existencias);

        $resumen = ['total' => count($filas), 'crear' => count(array_filter($plan['filas'], fn ($f) => ! $f['modelo']->exists)),
            'actualizar' => count(array_filter($plan['filas'], fn ($f) => $f['modelo']->exists)), 'errores' => array_slice($plan['errores'], 0, 100),
            'total_errores' => count($plan['errores']), 'columnas_ignoradas' => $desconocidas, 'existencias' => $plan['existencias'] ?? 0];
        if (! ($data['confirmar'] ?? false) || $plan['errores']) {
            return response()->json($resumen + ['guardado' => false], $plan['errores'] && ($data['confirmar'] ?? false) ? 422 : 200);
        }

        foreach ($plan['filas'] as $f) {
            $f['modelo']->save();
            foreach ($f['stock'] ?? [] as $sid => $cantidad) {
                $actual = (float) (((array) ($f['modelo']->fresh()->stock ?? []))[$sid] ?? 0);
                if (round($cantidad - $actual, 4) != 0) {
                    Inventario::mover($f['modelo'], $sid, round($cantidad - $actual, 4), 'ajuste', 'Importación desde Excel', null, (string) $request->user()->name);
                }
            }
        }
        $request->attributes->set('bitacora.detalle', "{$resumen['crear']} nuevos · {$resumen['actualizar']} actualizados".($resumen['existencias'] ? " · {$resumen['existencias']} existencias" : ''));

        return response()->json($resumen + ['guardado' => true]);
    }

    // ---------------------------------------------------------------- export sheets

    private function hojaClientes(Company $c, bool $plantilla): array
    {
        $filas = $plantilla
            ? [['contribuyente', 'DISTRIBUIDORA EL SOL, S.A. DE C.V.', 'El Sol', '06142011951044', '1500044', null, null, '46900', 'Venta al por mayor de otros productos', '06', '23', '14', 'Calle Arce #1020', '22334455', 'compras@elsol.sv'],
                ['consumidor', 'María José Rivera', null, null, null, '13', '012345678', null, null, null, null, null, null, '70001234', 'mj@correo.sv']]
            : Cliente::where('company_id', (string) $c->getKey())->where('activo', '!=', false)->orderBy('nombre')->get()
                ->map(fn (Cliente $x) => [$x->tipo, $x->nombre, $x->nombreComercial, $x->nit, $x->nrc, $x->tipoDocumento, $x->numDocumento,
                    $x->codActividad, $x->descActividad, $x->direccion['departamento'] ?? null, $x->direccion['municipio'] ?? null,
                    $x->direccion['distrito'] ?? null, $x->direccion['complemento'] ?? null, $x->telefono, $x->correo])->all();

        return [array_values(self::CLIENTES), $filas];
    }

    private function hojaProductos(Company $c, bool $plantilla): array
    {
        $sucursales = $c->modo_inventario ? $this->sucursales($c) : collect();
        $enc = array_values(self::PRODUCTOS + ($c->modo_inventario ? self::INVENTARIO : []));
        foreach ($sucursales as $s) {
            $enc[] = 'Existencia '.$s->codEstableMH;
        }
        $fila = fn (array $base, array $inv, array $stock) => array_merge($base, $c->modo_inventario ? $inv : [], $stock);
        if ($plantilla) {
            $stock = $sucursales->map(fn () => 25)->all();

            return [$enc, [$fila(['7401234567890', 'Café molido 1 lb', 1, 59, 4.424779, 5, 'sí'], ['sí', 5], $stock),
                $fila(['CORTE', 'Corte de cabello', 2, 59, null, 5, 'sí'], ['no', null], $sucursales->map(fn () => null)->all())]];
        }

        $filas = Item::where('company_id', (string) $c->getKey())->where('activo', '!=', false)->orderBy('descripcion')->get()
            ->map(fn (Item $i) => $fila([$i->codigo, $i->descripcion, $i->tipoItem, $i->uniMedida, $i->precio, round($i->precio * 1.13, 2), $i->rapido ? 'sí' : 'no'],
                [$i->controla_stock ? 'sí' : 'no', $i->stock_minimo],
                $sucursales->map(fn ($s) => $i->controla_stock ? (float) (((array) ($i->stock ?? []))[(string) $s->getKey()] ?? 0) : null)->all()))->all();

        return [$enc, $filas];
    }

    private function hojaDocumentos(Request $request, Company $c): array
    {
        $f = $request->validate([
            'tipo_dte' => 'nullable|in:01,03,05,06,07,11,14,15', 'estado' => 'nullable|in:PROCESADO,RECHAZADO,PENDIENTE,ERROR,ACEPTADO,CONTINGENCIA,ENVIADO_LOTE',
            'desde' => 'nullable|date', 'hasta' => 'nullable|date',
        ]);
        $tipos = collect(config('hacienda.dte'))->map(fn ($t) => $t['nombre']);
        $pagos = collect(\App\Services\Dte\Catalogos::all()['catalogos']['CAT-017']['items'] ?? [])->pluck('valor', 'codigo');
        $filas = MhDteReception::where('company_id', (string) $c->getKey())
            ->when($f['tipo_dte'] ?? null, fn ($q, $v) => $q->where('tipo_dte', $v))
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v, 'America/El_Salvador')->startOfDay()->utc()))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v, 'America/El_Salvador')->endOfDay()->utc()))
            ->orderBy('created_at')->limit(20000)
            ->get(['codigo_generacion', 'numero_control', 'tipo_dte', 'estado', 'invalidado', 'sello_recibido', 'dte_json', 'simulado'])
            ->map(function (MhDteReception $d) use ($tipos, $pagos) {
                $j = (array) ($d->dte_json ?? []);
                $id = (array) ($j['identificacion'] ?? []);
                $rec = (array) ($j['receptor'] ?? $j['sujetoExcluido'] ?? []);
                $r = (array) ($j['resumen'] ?? []);
                $iva = (float) ($r['totalIva'] ?? 0) ?: (float) collect($r['tributos'] ?? [])->where('codigo', '20')->sum('valor');
                $pago = $r['pagos'][0]['codigo'] ?? null;

                return [$id['fecEmi'] ?? null, $id['horEmi'] ?? null, $tipos[$d->tipo_dte] ?? $d->tipo_dte, $d->numero_control, $d->codigo_generacion,
                    $d->invalidado ? 'INVALIDADO' : $d->estado, $rec['nombre'] ?? null, $rec['nit'] ?? $rec['numDocumento'] ?? null, $rec['nrc'] ?? null,
                    (float) ($r['totalGravada'] ?? $r['totalCompra'] ?? 0), round($iva, 2), (float) ($r['ivaRete'] ?? 0) + (float) ($r['reteRenta'] ?? 0),
                    (float) ($r['totalPagar'] ?? $r['montoTotalOperacion'] ?? 0), $pago ? ($pagos[$pago] ?? $pago) : null, $d->sello_recibido,
                    $d->simulado ? 'sí' : null];
            })->all();

        return [['Fecha', 'Hora', 'Tipo', 'Número de control', 'Código de generación', 'Estado', 'Cliente', 'NIT o documento', 'NRC',
            'Gravado', 'IVA', 'Retenciones', 'Total', 'Forma de pago', 'Sello de recepción', 'Simulado'], $filas];
    }

    // ---------------------------------------------------------------- import

    /** Maps header cells to keys; "Existencia M001" columns map to that sucursal. */
    private function columnas(array $encabezado, string $tipo, Company $c): array
    {
        $norm = fn (string $s) => preg_replace('/[^a-z0-9]/', '', strtolower(\Illuminate\Support\Str::ascii(preg_replace('/\(.*$/', '', $s))));
        $defs = $tipo === 'clientes' ? self::CLIENTES : self::PRODUCTOS + self::INVENTARIO;
        $mapa = [];
        foreach ($defs as $k => $label) {
            $mapa[$norm($label)] = $k;
            $mapa[$norm($k)] = $k;
        }
        $sucursales = $tipo === 'productos' ? $this->sucursales($c)->keyBy(fn ($s) => strtolower($s->codEstableMH)) : collect();
        $columnas = $desconocidas = $existencias = [];
        foreach ($encabezado as $col => $texto) {
            $n = $norm((string) $texto);
            if (isset($mapa[$n])) {
                $columnas[$col] = $mapa[$n];
            } elseif ($tipo === 'productos' && preg_match('/^existencia\s*([a-z0-9]{4})?$/i', trim(\Illuminate\Support\Str::ascii((string) $texto)), $m)) {
                $s = isset($m[1]) ? $sucursales->get(strtolower($m[1])) : ($sucursales->count() === 1 ? $sucursales->first() : null);
                $s ? $existencias[$col] = (string) $s->getKey() : $desconocidas[] = (string) $texto;
            } elseif (trim((string) $texto) !== '') {
                $desconocidas[] = (string) $texto;
            }
        }

        return [$columnas, $desconocidas, $existencias];
    }

    /** One row as [key => trimmed value|null], with Excel's lost leading zeros put back. */
    private function valores(array $fila, array $columnas): array
    {
        $v = [];
        foreach ($columnas as $col => $k) {
            $x = trim((string) ($fila[$col] ?? ''));
            $x = preg_match('/^\d+\.0+$/', $x) ? (string) (int) $x : $x; // 59.0 → 59
            if ($x !== '' && isset(self::CEROS[$k]) && self::CEROS[$k] > 0 && ctype_digit($x)) {
                $x = str_pad($x, self::CEROS[$k], '0', STR_PAD_LEFT);
            }
            $v[$k] = $x === '' ? null : $x;
        }
        if (isset($v['nit']) && ctype_digit($v['nit']) && strlen($v['nit']) < 14) {
            $v['nit'] = str_pad($v['nit'], strlen($v['nit']) > 9 ? 14 : 9, '0', STR_PAD_LEFT);
        }

        return $v;
    }

    private function si(?string $x): bool
    {
        return in_array(mb_strtolower(trim((string) $x)), ['si', 'sí', 's', 'x', '1', 'true', 'verdadero', 'yes'], true);
    }

    private function numero(?string $x): ?float
    {
        if ($x === null) {
            return null;
        }
        $x = str_replace(['$', ' '], '', $x);
        $x = str_contains($x, ',') && ! str_contains($x, '.') ? str_replace(',', '.', $x) : str_replace(',', '', $x);

        return is_numeric($x) ? (float) $x : NAN;
    }

    /** Validates with the form rules (same Request shape, same user) and returns field => first message. */
    private function validar(Request $request, object $controller, array $datos): array
    {
        $r = Request::create('/', 'POST', $datos);
        $r->setUserResolver(fn () => $request->user());

        return collect(Validator::make($datos, $controller->rules($r))->errors()->messages())->map(fn ($m) => $m[0])->all();
    }

    private function planClientes(Request $request, array $filas, array $columnas): array
    {
        $cid = (string) $request->user()->company_id;
        $plan = ['filas' => [], 'errores' => []];
        $vistos = [];
        foreach ($filas as $i => $fila) {
            $n = $i + 2; // Excel row number (row 1 = headers)
            $v = $this->valores($fila, $columnas);
            $tipo = mb_strtolower((string) ($v['tipo'] ?? '')) ?: (! empty($v['nit']) && ! empty($v['nrc']) ? 'contribuyente' : 'consumidor');
            $dir = array_filter(['departamento' => $v['departamento'] ?? null, 'municipio' => $v['municipio'] ?? null, 'distrito' => $v['distrito'] ?? null, 'complemento' => $v['complemento'] ?? null]);
            $datos = array_filter(['tipo' => $tipo] + array_intersect_key($v, array_flip(['nombre', 'nombreComercial', 'nit', 'nrc', 'tipoDocumento', 'numDocumento', 'codActividad', 'descActividad', 'telefono', 'correo'])), fn ($x) => $x !== null)
                + ($dir ? ['direccion' => $dir] : []);
            if (! empty($datos['numDocumento']) && empty($datos['tipoDocumento'])) {
                $datos['tipoDocumento'] = '13'; // a bare document number is a DUI
            }
            if (($datos['tipoDocumento'] ?? null) === '13' && ctype_digit((string) ($datos['numDocumento'] ?? ''))) {
                $datos['numDocumento'] = str_pad($datos['numDocumento'], 9, '0', STR_PAD_LEFT); // DUI typed as a number lost its zero
            }
            foreach ($this->validar($request, app(ClienteController::class), $datos) as $campo => $msg) {
                $plan['errores'][] = ['fila' => $n, 'campo' => $campo, 'mensaje' => $msg];
            }
            $clave = $datos['nit'] ?? (isset($datos['numDocumento']) ? $datos['tipoDocumento'].':'.$datos['numDocumento'] : 'n:'.mb_strtolower($datos['nombre'] ?? ''));
            if (isset($vistos[$clave])) {
                $plan['errores'][] = ['fila' => $n, 'campo' => 'nit', 'mensaje' => "Repetido: es el mismo cliente de la fila {$vistos[$clave]}."];
            }
            $vistos[$clave] = $n;

            $q = Cliente::where('company_id', $cid)->where('activo', '!=', false);
            $existente = match (true) {
                ! empty($datos['nit']) => $q->where('nit', $datos['nit'])->first(),
                ! empty($datos['numDocumento']) => $q->where('tipoDocumento', $datos['tipoDocumento'])->where('numDocumento', $datos['numDocumento'])->first(),
                default => $q->where('nombre', 'regexp', '/^'.preg_quote((string) ($datos['nombre'] ?? ''), '/').'$/i')->first(),
            };
            $m = $existente ?? new Cliente(['activo' => true, 'usos' => 0]);
            $m->fill($datos);
            $m->company_id = $cid;
            $plan['filas'][] = ['modelo' => $m];
        }

        return $plan;
    }

    private function planProductos(Request $request, Company $c, array $filas, array $columnas, array $existencias): array
    {
        $cid = (string) $c->getKey();
        $plan = ['filas' => [], 'errores' => [], 'existencias' => 0];
        $vistos = $codigos = [];
        $mismo = fn ($d) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $d)));
        foreach ($filas as $i => $fila) {
            $n = $i + 2;
            $v = $this->valores($fila, $columnas);
            $err = function (string $campo, string $msg) use (&$plan, $n) {
                $plan['errores'][] = ['fila' => $n, 'campo' => $campo, 'mensaje' => $msg];
            };
            $precio = $this->numero($v['precio'] ?? null);
            $conIva = $this->numero($v['precio_con_iva'] ?? null);
            if ($precio === null && $conIva !== null && ! is_nan($conIva)) {
                $precio = round($conIva / 1.13, 6);
            }
            $datos = array_filter([
                'descripcion' => isset($v['descripcion']) ? trim(preg_replace('/\s+/u', ' ', $v['descripcion'])) : null,
                'codigo' => $v['codigo'] ?? null, 'tipoItem' => $v['tipoItem'] ?? '2', 'uniMedida' => $v['uniMedida'] ?? '59',
                'precio' => $precio === null ? null : (is_nan($precio) ? 'no es un número' : $precio),
            ], fn ($x) => $x !== null);
            if (array_key_exists('rapido', $v)) {
                $datos['rapido'] = $this->si($v['rapido']);
            }
            if ($c->modo_inventario && array_key_exists('controla_stock', $v)) {
                $datos['controla_stock'] = $this->si($v['controla_stock']);
            }
            if ($c->modo_inventario && ($v['stock_minimo'] ?? null) !== null) {
                $datos['stock_minimo'] = $this->numero($v['stock_minimo']);
            }
            $reglas = app(ItemController::class);
            $r = Request::create('/', 'POST', $datos);
            $r->setUserResolver(fn () => $request->user());
            $rules = $reglas->rules($r);
            $rules['codigo'] = ['nullable', 'string', 'max:25', 'regex:/^[A-Za-z0-9._\/-]+$/']; // uniqueness checked below against the file and the catalog
            $rules['precio'] = 'required|numeric|min:0|max:99999999';
            foreach (collect(Validator::make($datos, $rules)->errors()->messages())->map(fn ($m) => $m[0]) as $campo => $msg) {
                $err($campo, $msg);
            }

            $q = fn () => Item::where('company_id', $cid)->where('activo', '!=', false);
            $existente = ! empty($datos['codigo']) ? $q()->where('codigo', $datos['codigo'])->first() : null;
            $existente ??= isset($datos['descripcion']) ? $q()->where('descripcion', 'regexp', '/^'.preg_quote($datos['descripcion'], '/').'$/i')->first() : null;
            if (! empty($datos['codigo'])) {
                if (isset($codigos[$datos['codigo']])) {
                    $err('codigo', "Código repetido en la fila {$codigos[$datos['codigo']]}.");
                }
                $codigos[$datos['codigo']] = $n;
                $otro = $q()->where('codigo', $datos['codigo'])->first();
                if ($otro && $existente && (string) $otro->getKey() !== (string) $existente->getKey()) {
                    $err('codigo', 'Ese código ya lo tiene otro producto: «'.$otro->descripcion.'».');
                }
            }
            $clave = $mismo($datos['descripcion'] ?? '');
            if (isset($vistos[$clave]) && empty($datos['codigo'])) {
                $err('descripcion', "Repetido: es el mismo producto de la fila {$vistos[$clave]}.");
            }
            $vistos[$clave] = $n;

            $stock = [];
            foreach ($existencias as $col => $sid) {
                $x = trim((string) ($fila[$col] ?? ''));
                if ($x === '' || ! $c->modo_inventario) {
                    continue;
                }
                $cant = $this->numero($x);
                if (is_nan($cant) || $cant < 0) {
                    $err('existencia', 'La existencia debe ser un número de 0 en adelante.');
                } elseif (! ($datos['controla_stock'] ?? $existente?->controla_stock)) {
                    $err('existencia', 'Para cargar existencia, marque «Controlar existencias» con sí.');
                } else {
                    $stock[$sid] = $cant;
                    $plan['existencias']++;
                }
            }

            $m = $existente ?? new Item(['activo' => true]);
            $m->fill(array_filter($datos, fn ($x) => ! is_string($x) || $x !== 'no es un número'));
            $m->company_id = $cid;
            $plan['filas'][] = ['modelo' => $m, 'stock' => $stock];
        }

        return $plan;
    }

    private function sucursales(Company $c)
    {
        return Sucursal::where('company_id', (string) $c->getKey())->where('activo', true)->orderBy('codEstableMH')->get();
    }
}
