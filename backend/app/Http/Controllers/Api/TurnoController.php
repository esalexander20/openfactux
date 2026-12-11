<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PuntoVenta;
use App\Models\Turno;
use Illuminate\Http\Request;

/** Cash register shifts per punto de venta: open, cash in/out, close with the counted cash (corte). */
class TurnoController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate(['punto_venta_id' => 'nullable|regex:/^[a-f0-9]{24}$/', 'estado' => 'nullable|in:ABIERTO,CERRADO']);

        return Turno::where('company_id', $request->user()->company_id)
            ->when($f['punto_venta_id'] ?? null, fn ($q, $v) => $q->where('punto_venta_id', $v))
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->orderBy('abierto_en', 'desc')
            ->paginate(25, ['punto_venta_id', 'sucursal_id', 'estado', 'abierto_por', 'abierto_en', 'monto_inicial', 'cerrado_por', 'cerrado_en', 'efectivo_contado', 'corte.total_ventas', 'corte.efectivo_esperado', 'corte.diferencia']);
    }

    /** An open shift is computed live; a closed one shows its fixed corte. */
    public function show(Request $request, string $id)
    {
        $t = $this->find($request, $id);

        return $t->toArray() + ['resumen' => $t->estado === Turno::ABIERTO ? $t->calcular() : $t->corte];
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'punto_venta_id' => 'required|regex:/^[a-f0-9]{24}$/',
            'monto_inicial' => 'required|numeric|min:0|max:1000000',
        ]);
        $cid = (string) $request->user()->company_id;
        if (! \App\Models\Company::find($cid)?->modo_caja) { // optional module; an already open caja can still be closed
            return response()->json(['message' => 'La caja está desactivada: actívela en Empresa → Módulos opcionales.'], 409);
        }
        $pos = PuntoVenta::where('_id', $data['punto_venta_id'])->where('company_id', $cid)->where('activo', true)->first();
        if (! $pos) {
            return response()->json(['message' => 'Punto de venta no válido'], 403);
        }
        // ponytail: check-then-insert; two simultaneous openings of the same caja could both pass (add a unique index if it matters)
        if ($abierto = Turno::abierto($cid, (string) $pos->getKey())) {
            return response()->json(['message' => 'Esta caja ya está abierta.', 'turno_id' => (string) $abierto->getKey()], 409);
        }

        $t = Turno::create([
            'company_id' => $cid, 'sucursal_id' => $pos->sucursal_id, 'punto_venta_id' => (string) $pos->getKey(),
            'estado' => Turno::ABIERTO, 'abierto_por' => $this->quien($request), 'abierto_en' => now(),
            'monto_inicial' => round((float) $data['monto_inicial'], 2), 'movimientos' => [],
        ]);
        $request->attributes->set('bitacora.detalle', 'efectivo inicial $'.number_format($t->monto_inicial, 2));

        return response()->json($t, 201);
    }

    /** Cash put in or taken out of the drawer (change fund, paying a supplier…), with its reason. */
    public function movimiento(Request $request, string $id)
    {
        $data = $request->validate([
            'tipo' => 'required|in:entrada,salida',
            'monto' => 'required|numeric|gt:0|max:1000000',
            'motivo' => 'required|string|max:200',
        ]);
        $t = $this->find($request, $id);
        if ($t->estado !== Turno::ABIERTO) {
            return response()->json(['message' => 'La caja ya está cerrada.'], 409);
        }
        $mov = ['tipo' => $data['tipo'], 'monto' => round((float) $data['monto'], 2), 'motivo' => trim($data['motivo']),
            'usuario' => $this->quien($request)['nombre'], 'fecha' => now()->toIso8601String()];
        $t->push('movimientos', [$mov]);
        $request->attributes->set('bitacora.detalle', "{$mov['tipo']} \$".number_format($mov['monto'], 2).": {$mov['motivo']}");

        return response()->json($t->fresh(), 201);
    }

    /** Corte: fixes the totals and records counted cash and the difference against what was expected. */
    public function cerrar(Request $request, string $id)
    {
        $data = $request->validate([
            'efectivo_contado' => 'required|numeric|min:0|max:10000000',
            'observaciones' => 'nullable|string|max:500',
        ]);
        $t = $this->find($request, $id);
        if ($t->estado !== Turno::ABIERTO) {
            return response()->json(['message' => 'La caja ya está cerrada.'], 409);
        }
        $t->cerrado_en = now();
        $corte = $t->calcular();
        $contado = round((float) $data['efectivo_contado'], 2);
        $corte['efectivo_contado'] = $contado;
        $corte['diferencia'] = round($contado - $corte['efectivo_esperado'], 2);
        $t->fill(['estado' => Turno::CERRADO, 'cerrado_por' => $this->quien($request), 'efectivo_contado' => $contado,
            'observaciones' => $data['observaciones'] ?? null, 'corte' => $corte])->save();
        $d = $corte['diferencia'];
        $request->attributes->set('bitacora.detalle', sprintf('esperado $%s · contado $%s · diferencia %s$%s',
            number_format($corte['efectivo_esperado'], 2), number_format($contado, 2), $d < 0 ? '-' : ($d > 0 ? '+' : ''), number_format(abs($d), 2)));

        return response()->json($t->toArray() + ['resumen' => $corte]);
    }

    private function quien(Request $request): array
    {
        return ['user_id' => (string) $request->user()->getKey(), 'nombre' => (string) $request->user()->name];
    }

    private function find(Request $request, string $id): Turno
    {
        abort_unless(preg_match('/^[a-f0-9]{24}$/', $id), 404);

        return Turno::where('_id', $id)->where('company_id', $request->user()->company_id)->firstOrFail();
    }
}
