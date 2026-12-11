@if ($prueba)
*** DOCUMENTO DE PRUEBA – SIN VALIDEZ FISCAL ***

@endif
Estimado(a) {!! $receptor ?? 'cliente' !!}:

{!! $empresa !!} le envía su {!! $tipo !!}.

Número de control: {!! $id['numeroControl'] ?? '' !!}
Código de generación: {!! $id['codigoGeneracion'] ?? '' !!}
Fecha de emisión: {!! $id['fecEmi'] ?? '' !!} {!! $id['horEmi'] ?? '' !!}
@if (is_numeric($total))
Total: ${!! number_format((float) $total, 2) !!}
@endif
Sello de recepción: {!! $sello ?? 'pendiente (emitido en contingencia; Hacienda lo asigna al transmitirlo)' !!}

Adjuntos:
- Representación gráfica (PDF)
- Documento tributario electrónico (JSON) con firma electrónica y sello de recepción
@if ($consulta)

Puede verificarlo en el Ministerio de Hacienda:
{!! $consulta !!}
@endif

Para consultas, responda a este correo.
