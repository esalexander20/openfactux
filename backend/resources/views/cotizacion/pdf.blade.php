@php
    $money = fn ($n) => '$'.number_format((float) $n, 2);
    $e = $doc['emisor'] ?? [];
    $cli = $doc['cliente'] ?? [];
    $t = $doc['totales'] ?? [];
    $sello = $q->sello ?? null;
    $acep = $q->aceptacion ?? null;
@endphp
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>Cotización {{ $doc['numero'] }}</title>
<style>
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #111; }
    h1 { font-size: 16px; margin: 0; } .muted { color: #555; } .mono { font-family: 'DejaVu Sans Mono', monospace; font-size: 8px; word-break: break-all; }
    table { width: 100%; border-collapse: collapse; } td, th { padding: 4px; vertical-align: top; }
    .items th { background: #f1f1f4; text-align: left; border-bottom: 1px solid #ccc; } .items td { border-bottom: 1px solid #eee; }
    .r { text-align: right; } .box { border: 1px solid #ccc; border-radius: 6px; padding: 8px; margin-top: 10px; }
    .banner { background: #fff4e5; border: 1px solid #f0b56a; padding: 6px; margin-bottom: 8px; font-weight: bold; text-align: center; }
    .ok { background: #ecfdf3; border-color: #6cc790; }
</style></head><body>
@if (! $sello)
    <div class="banner">BORRADOR – todavía no ha sido enviada ni sellada</div>
@elseif (in_array($estado, ['ANULADA', 'REEMPLAZADA', 'VENCIDA', 'RECHAZADA'], true))
    <div class="banner">{{ $estado }} – esta cotización ya no es válida</div>
@endif
@if ($sello['firma_simulada'] ?? false)
    <div class="banner">SELLO SIMULADO (modo local) – sin validez</div>
@endif

<table><tr>
    <td style="width:60%">
        <h1>{{ ($e['nombreComercial'] ?? null) ?: ($e['nombre'] ?? '') }}</h1>
        <div class="muted">{{ $e['nombre'] ?? '' }} · NIT {{ $e['nit'] ?? '' }} · NRC {{ $e['nrc'] ?? '' }}</div>
        <div class="muted">{{ $e['correo'] ?? '' }} · {{ $e['telefono'] ?? '' }}</div>
    </td>
    <td class="r">
        <h1>COTIZACIÓN</h1>
        <div><b>{{ $doc['numero'] }}</b> · versión {{ $doc['version'] }}</div>
        <div class="muted">Válida hasta {{ $doc['valida_hasta'] }}</div>
        @if ($q->enviada_en)<div class="muted">Emitida {{ \Carbon\Carbon::parse($q->enviada_en)->setTimezone('America/El_Salvador')->format('d/m/Y H:i') }}</div>@endif
    </td>
</tr></table>

<div class="box">
    <b>Cliente:</b> {{ $cli['nombre'] ?? '' }}
    @if (! empty($cli['nit'])) · NIT {{ $cli['nit'] }} @elseif (! empty($cli['numDocumento'])) · Documento {{ $cli['numDocumento'] }} @endif
    @if (! empty($cli['nrc'])) · NRC {{ $cli['nrc'] }} @endif
    @if (! empty($cli['correo'])) · {{ $cli['correo'] }} @endif
</div>

<h2 style="font-size:13px; margin:12px 0 4px">{{ $doc['titulo'] }}</h2>
@if (! empty($doc['alcance']))<div style="white-space: pre-wrap">{{ $doc['alcance'] }}</div>@endif

<table class="items" style="margin-top:10px">
    <thead><tr><th>#</th><th>Descripción</th><th class="r">Cantidad</th><th class="r">Precio unitario</th><th class="r">Descuento</th><th class="r">Subtotal</th></tr></thead>
    <tbody>
    @foreach ($doc['items'] ?? [] as $i => $it)
        <tr><td>{{ $i + 1 }}</td><td>{{ $it['descripcion'] }}</td><td class="r">{{ rtrim(rtrim(number_format((float) $it['cantidad'], 4, '.', ''), '0'), '.') }}</td>
            <td class="r">{{ $money($it['precioUni']) }}</td><td class="r">{{ $money($it['montoDescu'] ?? 0) }}</td>
            <td class="r">{{ $money((float) $it['cantidad'] * (float) $it['precioUni'] - (float) ($it['montoDescu'] ?? 0)) }}</td></tr>
    @endforeach
    </tbody>
</table>
<table style="margin-top:6px"><tr><td style="width:60%"></td><td>
    <table>
        <tr><td>Subtotal (sin IVA)</td><td class="r">{{ $money($t['subtotal'] ?? 0) }}</td></tr>
        <tr><td>IVA 13%</td><td class="r">{{ $money($t['iva'] ?? 0) }}</td></tr>
        <tr><td><b>Total</b></td><td class="r"><b>{{ $money($t['total'] ?? 0) }}</b></td></tr>
    </table>
</td></tr></table>

@if (! empty($doc['condiciones']))
    <div class="box"><b>Condiciones:</b><div style="white-space: pre-wrap">{{ $doc['condiciones'] }}</div></div>
@endif

@if ($acep)
    <div class="box ok">
        <b>ACEPTADA Y FIRMADA</b> por {{ $acep['nombre'] }}@if (! empty($acep['documento'])) (documento {{ $acep['documento'] }})@endif
        el {{ \Carbon\Carbon::parse($acep['fecha'])->setTimezone('America/El_Salvador')->format('d/m/Y H:i') }}
        {{ ($acep['via'] ?? '') === 'enlace' ? '· firma electrónica por enlace desde IP '.($acep['ip'] ?? '') : '· aprobación registrada por la empresa: '.($acep['nota'] ?? '') }}
        <div class="mono">Documento aceptado (SHA-256): {{ $acep['hash_aceptado'] ?? '' }}</div>
    </div>
@endif
@if ($sello)
    <div class="box">
        <b>Sello electrónico de {{ $e['nombre'] ?? '' }}</b> (certificado de firma del NIT {{ $e['nit'] ?? '' }}).
        Este documento no puede modificarse; un cambio genera una nueva versión.
        <div class="mono">Huella del contenido (SHA-256): {{ $sello['hash_sha256'] }}</div>
    </div>
@endif
</body></html>
