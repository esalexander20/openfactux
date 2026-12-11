<?php

/*
| Ministerio de Hacienda (DTE El Salvador) — Normativa DTE v2.0.
| See docs/hacienda-integration/HACIENDA_INTEGRATION.md
*/

return [

    // Hard switch. While false, nothing can be authenticated against or sent to ambiente 01
    // (production), whatever a company is configured with. Enabling it is a business decision.
    'allow_production' => (bool) env('HACIENDA_ALLOW_PRODUCTION', false),

    // Local mode (simulator): when enabled, a company can choose "Local (simulado)". Its documents are signed by the
    // firmador (or a labelled simulated signature when the firmador is down) and answered by App\Services\Dte\HaciendaLocal.
    // Nothing is sent to Hacienda; seals start with SIMULADO-. The DTE ambiente field stays 00.
    'local' => ['enabled' => (bool) env('HACIENDA_LOCAL_ENABLED', false)],

    'ambientes' => [
        '00' => [ // pruebas
            'auth_url' => env('BASE_URL_AUTH_DEV', 'https://apitest.dtes.mh.gob.sv').'/seguridad/auth',
            'reception_url' => rtrim(env('BASE_URL_RECEPTION_DEV', 'https://apitest.dtes.mh.gob.sv/fesv'), '/').'/recepciondte',
            'anular_url' => rtrim(env('BASE_URL_RECEPTION_DEV', 'https://apitest.dtes.mh.gob.sv/fesv'), '/').'/anulardte',
            'contingencia_url' => rtrim(env('BASE_URL_RECEPTION_DEV', 'https://apitest.dtes.mh.gob.sv/fesv'), '/').'/contingencia',
            'lote_url' => rtrim(env('BASE_URL_RECEPTION_DEV', 'https://apitest.dtes.mh.gob.sv/fesv'), '/').'/recepcionlote/',
            'consulta_lote_url' => rtrim(env('BASE_URL_RECEPTION_DEV', 'https://apitest.dtes.mh.gob.sv/fesv'), '/').'/recepcion/consultadtelote/', // + codigoLote
        ],
        '01' => [ // producción
            'auth_url' => env('BASE_URL_AUTH_PROD', 'https://api.dtes.mh.gob.sv').'/seguridad/auth',
            'reception_url' => rtrim(env('BASE_URL_RECEPTION_PROD', 'https://api.dtes.mh.gob.sv/fesv'), '/').'/recepciondte',
            'anular_url' => rtrim(env('BASE_URL_RECEPTION_PROD', 'https://api.dtes.mh.gob.sv/fesv'), '/').'/anulardte',
            'contingencia_url' => rtrim(env('BASE_URL_RECEPTION_PROD', 'https://api.dtes.mh.gob.sv/fesv'), '/').'/contingencia',
            'lote_url' => rtrim(env('BASE_URL_RECEPTION_PROD', 'https://api.dtes.mh.gob.sv/fesv'), '/').'/recepcionlote/',
            'consulta_lote_url' => rtrim(env('BASE_URL_RECEPTION_PROD', 'https://api.dtes.mh.gob.sv/fesv'), '/').'/recepcion/consultadtelote/', // + codigoLote
        ],
    ],

    // Contingencia (Normativa v2.0 §13.2, Manual Funcional §VIII, Manual Técnico §3.4 as cited by integrators; see
    // docs/emision-dte.md). Documents are signed offline with tipoModelo/tipoOperacion 2; the event goes within 24 h of the
    // end of the failure; the documents within 72 h of the event's seal, in lotes of up to 100.
    // [unverified] the lote envelope (version 1) and the consultadtelote answer were never exercised against Hacienda:
    // HACIENDA_CONTINGENCIA_ENVIO=individual sends each document to recepciondte instead (the call we know works).
    'contingencia' => [
        'envio' => env('HACIENDA_CONTINGENCIA_ENVIO', 'lote'), // lote | individual
        'lote_version' => 1,
        'lote_max' => 100,
        'max_documentos' => 1000,
        'plazo_evento_horas' => 24,
        'plazo_documentos_horas' => 72,
        'informe_tecnico_dias' => 3, // longer contingencies need an Informe Técnico filed with the DGII before the event
        'tipos' => ['01', '03', '05', '06', '11', '14'], // the types this app emits that support contingency
    ],

    // One firmador may serve both ambientes; set HACIENDA_FIRMADOR_URL_00 to use a separate test firmador (e.g. :8213).
    'firmador' => [
        '00' => rtrim((string) env('HACIENDA_FIRMADOR_URL_00', env('BASE_URL_FIRM', 'http://127.0.0.1:8113')), '/').'/firmardocumento/',
        '01' => rtrim((string) env('HACIENDA_FIRMADOR_URL_01', env('BASE_URL_FIRM', 'http://127.0.0.1:8113')), '/').'/firmardocumento/',
    ],

    // Absolute path of the firmador's mounted "uploads" folder (where it reads {NIT}.crt). Laravel writes the
    // certificates customers upload there. Empty = certificate upload disabled on this server.
    'firmador_uploads' => env('HACIENDA_FIRMADOR_UPLOADS'),

    'timeouts' => ['connect' => 5, 'request' => 30],

    // Version registry. When Hacienda publishes a new version: copy its schema into
    // resources/hacienda/schemas/ and change version + schema here (or via env). No code changes.
    // Types missing here (07 retención, 15 donación) are rejected until their v2 schema is added.
    'normativa' => '2.0',
    'schemas_path' => resource_path('hacienda/schemas'),
    'dte' => [
        '01' => ['nombre' => 'Factura', 'version' => (int) env('HACIENDA_VERSION_01', 2), 'schema' => env('HACIENDA_SCHEMA_01', 'fe-f-v2.json')],
        '03' => ['nombre' => 'Comprobante de Crédito Fiscal', 'version' => (int) env('HACIENDA_VERSION_03', 4), 'schema' => env('HACIENDA_SCHEMA_03', 'fe-ccf-v4.json')],
        '05' => ['nombre' => 'Nota de Crédito', 'version' => (int) env('HACIENDA_VERSION_05', 4), 'schema' => env('HACIENDA_SCHEMA_05', 'fe-nc-v4.json')],
        '06' => ['nombre' => 'Nota de Débito', 'version' => (int) env('HACIENDA_VERSION_06', 4), 'schema' => env('HACIENDA_SCHEMA_06', 'fe-nd-v4.json')],
        '11' => ['nombre' => 'Factura de Exportación', 'version' => (int) env('HACIENDA_VERSION_11', 3), 'schema' => env('HACIENDA_SCHEMA_11', 'fe-fex-v3.json')],
        '14' => ['nombre' => 'Factura de Sujeto Excluido', 'version' => (int) env('HACIENDA_VERSION_14', 2), 'schema' => env('HACIENDA_SCHEMA_14', 'fe-fse-v2.json')],
    ],

    /*
    | Invalidation deadlines, counted from the document's sello (fh_procesamiento, El Salvador time).
    | [PENDIENTE CONFIRMAR con la normativa oficial] Defaults follow the most-cited reading of Normativa DTE v2.0:
    |   01/11/14: 3 calendar months.  03/05/06: until the 10th business day (Mon–Fri minus asuetos) of the next month.
    | Change here if Hacienda's official text says otherwise; Hacienda's own rejection is always shown to the user.
    | Types without a rule cannot be invalidated from the app.
    */
    'invalidacion' => [
        'plazos' => [
            '01' => ['meses' => 3], '11' => ['meses' => 3], '14' => ['meses' => 3],
            '03' => ['dia_habil_mes_siguiente' => 10], '05' => ['dia_habil_mes_siguiente' => 10], '06' => ['dia_habil_mes_siguiente' => 10],
        ],
        // National holidays (Y-m-d) skipped when counting business days. Keep the current and next year listed.
        'asuetos' => [
            '2026-01-01', '2026-04-02', '2026-04-03', '2026-04-04', '2026-05-01', '2026-05-10', '2026-06-17',
            '2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-09-15', '2026-11-02', '2026-12-25',
            '2027-01-01', '2027-03-25', '2027-03-26', '2027-03-27', '2027-05-01', '2027-05-10', '2027-06-17',
            '2027-08-03', '2027-08-04', '2027-08-05', '2027-08-06', '2027-09-15', '2027-11-02', '2027-12-25',
        ],
    ],

    'eventos' => [
        'invalidacion' => ['version' => 3, 'schema' => 'invalidacion-schema-v3.json'],
        'contingencia' => ['version' => 4, 'schema' => 'contingencia-schema-v4.json'],
    ],
];
