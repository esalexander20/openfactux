Estimado(a) {!! $q->cliente['nombre'] ?? 'cliente' !!}:

{!! $empresa !!} le envía la cotización {!! $q->numero !!} (versión {!! $q->version !!}): {!! $q->titulo !!}.

Total: ${!! number_format((float) ($q->totales['total'] ?? 0), 2) !!} (IVA incluido)
Válida hasta: {!! $q->valida_hasta !!}

Revísela y, si está de acuerdo, acéptela y fírmela aquí:
{!! $enlace !!}

El enlace es personal: no lo comparta. La cotización está sellada electrónicamente y no puede modificarse;
cualquier cambio será una nueva versión. Adjuntamos el PDF.

Para consultas, responda a este correo.
