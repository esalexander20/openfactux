@php
  $e = $doc['emisor'] ?? [];
  $rc = $doc['receptor'] ?? [];
  $res = $doc['resumen'] ?? [];
  $items = $doc['cuerpoDocumento'] ?? [];
  $money = fn ($n) => '$'.number_format((float) $n, 2);
  $dir = fn ($d) => is_array($d) ? trim(rtrim(trim($d['complemento'] ?? ''), ',;. ').', '.$catalogo('CAT-008', $d['distrito'] ?? '', $d['departamento'] ?? null).', '.$catalogo('CAT-012', $d['departamento'] ?? ''), ', ') : ($d ?? '');
  $sello = $r->sello_recibido ?? $r->sello_recepcion;
  $prueba = ($id['ambiente'] ?? '00') !== '01';
  $iva = collect($res['tributos'] ?? [])->firstWhere('codigo', '20')['valor'] ?? ($res['totalIva'] ?? 0);
@endphp
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>{{ $nombreTipo }} {{ $r->numero_control }}</title>
<style>
  @page { margin: 28px 30px; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #1f2937; }
  h1 { font-size: 15px; margin: 0 0 2px; color: #111827; }
  .muted { color: #6b7280; } .small { font-size: 8px; }
  table { width: 100%; border-collapse: collapse; }
  .box { border: 1px solid #d1d5db; border-radius: 6px; padding: 8px; vertical-align: top; }
  .label { font-size: 7.5px; text-transform: uppercase; letter-spacing: .4px; color: #6b7280; }
  .items th { background: #f3f4f6; font-size: 8px; text-transform: uppercase; color: #4b5563; padding: 5px; border-bottom: 1px solid #d1d5db; text-align: left; }
  .items td { padding: 5px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
  .r { text-align: right; } .mono { font-family: 'DejaVu Sans Mono', monospace; }
  .totals td { padding: 3px 5px; } .grand td { font-size: 12px; font-weight: bold; border-top: 1.5px solid #111827; padding-top: 6px; }
  .banner { background: #fef3c7; color: #92400e; border: 1px solid #f59e0b; padding: 5px 8px; border-radius: 4px; font-weight: bold; text-align: center; margin-bottom: 8px; }
  .bad { background: #fee2e2; color: #991b1b; border-color: #ef4444; }
</style></head><body>

@if ($r->invalidado)
  <div class="banner bad">DOCUMENTO INVALIDADO ANTE HACIENDA{{ $r->invalidado_en ? ' EL '.\Carbon\Carbon::parse($r->invalidado_en)->setTimezone('America/El_Salvador')->format('d/m/Y') : '' }} — SIN VALIDEZ FISCAL</div>
@endif
@if ($r->simulado)
  <div class="banner bad">DOCUMENTO SIMULADO EN MODO LOCAL — NO FUE ENVIADO A HACIENDA — SIN VALIDEZ TRIBUTARIA</div>
@endif
@if (! $sello && in_array($r->estado, ['CONTINGENCIA', 'ENVIADO_LOTE'], true))
  {{-- Normativa v2.0 §13.2: issued offline and delivered; Hacienda's seal arrives after the contingency event --}}
  <div class="banner">EMITIDO EN CONTINGENCIA — se transmitirá a Hacienda al restablecerse el servicio; el sello de recepción se asigna entonces.</div>
@elseif (! $sello)
  <div class="banner bad">DOCUMENTO SIN SELLO DE RECEPCIÓN — estado {{ $r->estado }}. No tiene validez fiscal.</div>
@elseif ($prueba)
  <div class="banner">AMBIENTE DE PRUEBAS (00) — DOCUMENTO SIN VALIDEZ FISCAL</div>
@endif

<table><tr>
  <td style="width:62%; vertical-align:top">
    <h1>{{ $e['nombre'] ?? '' }}</h1>
    @if (!empty($e['nombreComercial']))<div>{{ $e['nombreComercial'] }}</div>@endif
    <div class="muted">NIT {{ $e['nit'] ?? '' }} · NRC {{ $e['nrc'] ?? '' }}</div>
    <div class="muted">{{ $e['descActividad'] ?? '' }}</div>
    <div class="muted">{{ $dir($e['direccion'] ?? null) }}</div>
    <div class="muted">{{ $e['telefono'] ?? '' }} · {{ $e['correo'] ?? '' }}</div>
  </td>
  <td class="box" style="width:38%">
    <div style="font-size:11px; font-weight:bold; margin-bottom:4px">{{ mb_strtoupper($nombreTipo) }}</div>
    <div class="label">Código de generación</div><div class="mono small">{{ $r->codigo_generacion }}</div>
    <div class="label" style="margin-top:3px">Número de control</div><div class="mono small">{{ $r->numero_control }}</div>
    <div class="label" style="margin-top:3px">Sello de recepción</div><div class="mono small">{{ $sello ?? '—' }}</div>
    <div class="label" style="margin-top:3px">Emisión</div><div>{{ $id['fecEmi'] ?? '' }} {{ $id['horEmi'] ?? '' }} · versión {{ $id['version'] ?? $r->version }} · ambiente {{ $id['ambiente'] ?? '' }}</div>
    <div class="label" style="margin-top:3px">Modelo de facturación</div><div>{{ ($id['tipoModelo'] ?? 1) == 2 ? 'Diferido (contingencia)' : 'Previo' }}{{ ($id['tipoOperacion'] ?? 1) == 2 ? ' · transmisión por contingencia' : ' · transmisión normal' }}</div>
  </td>
</tr></table>

<table style="margin-top:10px"><tr>
  <td class="box" style="width:75%">
    <div class="label">{{ $r->tipo_dte === '14' ? 'Sujeto excluido (proveedor)' : 'Receptor' }}</div>
    <div style="font-weight:bold; font-size:10.5px">{{ $rc['nombre'] ?? 'Consumidor final' }}</div>
    <div class="muted">
      @if (!empty($rc['nit'])) NIT {{ $rc['nit'] }} · NRC {{ $rc['nrc'] ?? '' }}
      @elseif (!empty($rc['numDocumento'])) {{ $catalogo('CAT-022', $rc['tipoDocumento'] ?? '') }} {{ $rc['numDocumento'] }} @endif
      @if (!empty($rc['nombrePais'])) · {{ $rc['nombrePais'] }} @endif
    </div>
    @if (!empty($rc['descActividad']))<div class="muted">{{ $rc['descActividad'] }}</div>@endif
    <div class="muted">{{ $dir($rc['direccion'] ?? ($rc['complemento'] ?? null)) }}</div>
    @if (!empty($rc['correo']))<div class="muted">{{ $rc['correo'] }}</div>@endif
  </td>
  <td style="width:25%; text-align:center; vertical-align:middle">
    @if ($r->simulado)
      <div class="small muted">Sin código QR: documento simulado, Hacienda no lo tiene registrado.</div>
    @else
      <img src="{{ $qr }}" style="width:96px; height:96px" alt="QR">
      <div class="small muted">Verifique en factura.gob.sv</div>
    @endif
  </td>
</tr></table>

@if (!empty($doc['documentoRelacionado']))
  <div style="margin-top:8px" class="muted">Documento relacionado:
    @foreach ($doc['documentoRelacionado'] as $d) {{ $catalogo('CAT-002', $d['tipoDocumento'] ?? '') }} <span class="mono">{{ $d['numeroDocumento'] ?? '' }}</span> ({{ $d['fechaEmision'] ?? '' }}) @endforeach
  </div>
@endif

<table class="items" style="margin-top:10px">
  <thead><tr><th style="width:4%">#</th><th>Descripción</th><th class="r" style="width:8%">Cant.</th><th style="width:11%">Unidad</th><th class="r" style="width:12%">Precio</th><th class="r" style="width:10%">Desc.</th><th class="r" style="width:13%">{{ $r->tipo_dte === '14' ? 'Compra' : 'Gravado' }}</th></tr></thead>
  <tbody>
  @foreach ($items as $it)
    <tr>
      <td>{{ $it['numItem'] ?? $loop->iteration }}</td>
      <td>{{ $it['descripcion'] ?? '' }}</td>
      <td class="r">{{ rtrim(rtrim(number_format((float) ($it['cantidad'] ?? 0), 4, '.', ''), '0'), '.') }}</td>
      <td>{{ preg_replace('/\s+\d+(,\s*\d+)*$/', '', (string) $catalogo('CAT-014', $it['uniMedida'] ?? '')) }}</td>
      <td class="r">{{ $money($it['precioUni'] ?? 0) }}</td>
      <td class="r">{{ $money($it['montoDescu'] ?? 0) }}</td>
      <td class="r">{{ $money($it['ventaGravada'] ?? $it['compra'] ?? 0) }}</td>
    </tr>
  @endforeach
  </tbody>
</table>

<table style="margin-top:10px"><tr>
  <td style="width:55%; vertical-align:top; padding-right:12px">
    <div class="label">Total en letras</div><div>{{ $res['totalLetras'] ?? '' }}</div>
    @if (!empty($res['condicionOperacion']))<div class="label" style="margin-top:6px">Condición</div><div>{{ $catalogo('CAT-016', $res['condicionOperacion']) }}</div>@endif
    @if (!empty($res['pagos'][0]))<div class="label" style="margin-top:6px">Forma de pago</div><div>{{ $catalogo('CAT-017', $res['pagos'][0]['codigo'] ?? '') }} @if(!empty($res['pagos'][0]['referencia'])) · Ref. {{ $res['pagos'][0]['referencia'] }} @endif</div>@endif
    @if (!empty($res['observaciones']))<div class="label" style="margin-top:6px">Observaciones</div><div>{{ $res['observaciones'] }}</div>@endif
  </td>
  <td style="width:45%">
    <table class="totals">
      @if ($r->tipo_dte === '14')
        <tr><td>Total compra</td><td class="r">{{ $money($res['totalCompra'] ?? 0) }}</td></tr>
        <tr><td>Retención de renta</td><td class="r">−{{ $money($res['reteRenta'] ?? 0) }}</td></tr>
      @else
        <tr><td>Total gravado</td><td class="r">{{ $money($res['totalGravada'] ?? 0) }}</td></tr>
        @if ($r->tipo_dte === '11')
          <tr><td>IVA exportación (0%)</td><td class="r">{{ $money(0) }}</td></tr>
        @else
          <tr><td>IVA 13%{{ $r->tipo_dte === '01' ? ' (incluido)' : '' }}</td><td class="r">{{ $money($iva) }}</td></tr>
        @endif
        @if ((float) ($res['ivaRete'] ?? 0) > 0)<tr><td>IVA retenido 1%</td><td class="r">−{{ $money($res['ivaRete']) }}</td></tr>@endif
      @endif
      <tr class="grand"><td>Total a pagar</td><td class="r">{{ $money($res['totalPagar'] ?? 0) }}</td></tr>
    </table>
  </td>
</tr></table>

<p class="small muted" style="margin-top:14px">Representación gráfica de un Documento Tributario Electrónico (Normativa DTE v2.0).@if ($r->simulado) Simulado en modo local: no existe en Hacienda.@else Consulta pública: {{ $url }}@endif</p>
</body></html>
