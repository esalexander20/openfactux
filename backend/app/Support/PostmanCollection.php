<?php

namespace App\Support;

/**
 * Postman collection (v2.1) of the current API, built from code so it stays in sync with the routes.
 * Written by `php artisan openfactux:postman`; checked by tests/Feature/PostmanCollectionTest.php.
 * Document bodies come from tests/Fixtures/frontend (the same bodies the UI builds and the tests validate).
 * Never contains secrets: Hacienda credentials and the firmador password live encrypted on the server.
 */
class PostmanCollection
{
    public const OUTPUT = 'docs/api/FacturApp-v2.postman_collection.json'; // relative to the repo root

    private const LOGIN_SCRIPT = [
        "const r = pm.response.json();",
        "if (r.token) { pm.collectionVariables.set('token', r.token); }",
    ];
    private const POS_SCRIPT = [
        "const r = pm.response.json();",
        "const p = Array.isArray(r) ? r.find(x => x.activo !== false) : null;",
        "if (p) { pm.collectionVariables.set('punto_venta_id', p.id || p._id); }",
    ];
    private const CONTINGENCIA_SCRIPT = [
        "const r = pm.response.json();",
        "if (r.id) { pm.collectionVariables.set('contingencia_id', r.id); }",
    ];
    private const TURNO_SCRIPT = [
        "const r = pm.response.json();",
        "if (r.id) { pm.collectionVariables.set('turno_id', r.id); }",
    ];
    private const COTIZACION_SCRIPT = [
        "const r = pm.response.json();",
        "if (r.id) { pm.collectionVariables.set('cotizacion_id', r.id); }",
    ];
    private const CCF_SCRIPT = [
        "const r = pm.response.json();",
        "if (r.codigo_generacion && r.estado === 'PROCESADO') {",
        "  pm.collectionVariables.set('codigo_ccf', r.codigo_generacion);",
        "  pm.collectionVariables.set('fecha_ccf', new Date(Date.now() - 6 * 3600e3).toISOString().slice(0, 10)); // El Salvador date",
        "}",
        "if (r.codigo_generacion) { pm.collectionVariables.set('codigo', r.codigo_generacion); }",
    ];
    private const CODIGO_SCRIPT = [
        "const r = pm.response.json();",
        "if (r.codigo_generacion) { pm.collectionVariables.set('codigo', r.codigo_generacion); }",
    ];

    private const TIPOS = [
        '01' => ['Factura (01)', '01-factura'],
        '03' => ['Crédito fiscal (03)', '03-ccf-retencion'],
        '05' => ['Nota de crédito (05)', '05-nota-credito'],
        '06' => ['Nota de débito (06)', '06-nota-debito'],
        '11' => ['Exportación (11)', '11-exportacion-servicios'],
        '14' => ['Sujeto excluido (14)', '14-sujeto-excluido-renta'],
    ];

    /** Every request as [folder, name, method, path, body|null, description, script lines]. */
    public static function requests(): array
    {
        $r = [
            ['Sesión', 'Login (guarda el token)', 'POST', '/login', ['email' => '{{email}}', 'password' => '{{password}}'],
                'Público. Devuelve `token` (Bearer). Este request lo guarda en la variable `token`.', self::LOGIN_SCRIPT],
            ['Sesión', 'Mi usuario y empresa', 'GET', '/me', null, 'Cualquier rol. Rol, empresa, ambiente, tipos soportados y lo que falta para enviar (`faltantes_envio`).', []],
            ['Sesión', 'Logout', 'POST', '/logout', null, 'Revoca el token actual.', []],

            ['Configuración', 'Estado del servicio', 'GET', '/health', null, 'Público. Ambientes y versiones vigentes.', []],
            ['Configuración', 'Catálogos de Hacienda', 'GET', '/catalogos', null, 'Público. Catálogos oficiales (códigos y valores).', []],
            ['Configuración', 'Empresa (emisor)', 'GET', '/company', null, 'Cualquier rol. Nunca devuelve credenciales; solo `has_mh_user`, `has_mh_password`, `has_password_pri`.', []],
            ['Configuración', 'Sucursales', 'GET', '/sucursales', null, 'Cualquier rol.', []],
            ['Configuración', 'Certificado de firma (estado)', 'GET', '/company/certificado', null, 'Solo admin. Estado del certificado: pendiente, verificado o error (nunca devuelve el archivo).', []],
            ['Configuración', 'Subir certificado de firma (.crt)', 'POST', '/company/certificado',
                ['contenido' => '<?xml version="1.0" encoding="UTF-8"?><CertificadoMH>… contenido completo del archivo {NIT}.crt …</CertificadoMH>', 'password_pri' => '{{password_pri}}'],
                'Solo admin. Envíe el texto completo del .crt descargado de Hacienda. Se valida NIT, contraseña de la llave privada y vigencia, se instala en el firmador y se prueba con una firma local.', []],
            ['Configuración', 'Volver a verificar certificado', 'POST', '/company/certificado/verificar', null, 'Solo admin. Repite la firma de prueba.', []],
            ['Configuración', 'Puntos de venta (guarda punto_venta_id)', 'GET', '/puntos-venta', null, 'Cualquier rol. Guarda el primer punto de venta activo en `punto_venta_id`.', self::POS_SCRIPT],
        ];

        foreach (self::TIPOS as $tipo => [$nombre, $fixture]) {
            $body = ['punto_venta_id' => '{{punto_venta_id}}', 'dte' => self::documento($fixture)];
            $nota = in_array($tipo, ['05', '06'], true) ? ' Requiere `codigo_ccf` y `fecha_ccf` (emita antes un Crédito fiscal procesado).' : '';
            $r[] = ["Documentos/$nombre", 'Validar (no envía nada)', 'POST', "/dtes/$tipo/validate", $body,
                "Roles admin y emisor. Valida contra el esquema oficial, reglas y catálogos de Hacienda. No consume número de control.$nota", []];
            $r[] = ["Documentos/$nombre", 'Emitir (firma y envía a Hacienda)', 'POST', "/dtes/$tipo/emit", $body,
                "Roles admin y emisor. 201 PROCESADO, 202 PENDIENTE, 422 errores/configuración/RECHAZADO. `identificacion` y `emisor` los arma el servidor.$nota",
                $tipo === '03' ? self::CCF_SCRIPT : self::CODIGO_SCRIPT];
            $r[] = ["Documentos/$nombre", 'Emitir varios (solo modo local)', 'POST', "/dtes/$tipo/emit-lote", $body + ['cantidad' => 5],
                'Solo empresas en modo «Local (simulado)» (servidor con HACIENDA_LOCAL_ENABLED=true): 1 a 20 copias, cada una con su número y código. '
                ."Nada se envía a Hacienda; responde el simulador local. 409 si la empresa no está en modo local.$nota", []];
        }

        $motivo = [
            'tipoAnulacion' => 2, 'motivoAnulacion' => 'La operación fue cancelada por el cliente',
            'nombreResponsable' => 'NOMBRE DEL RESPONSABLE', 'tipDocResponsable' => '36', 'numDocResponsable' => '06149902901022',
            'nombreSolicita' => 'NOMBRE DEL CLIENTE', 'tipDocSolicita' => '36', 'numDocSolicita' => '06142011951044',
        ];

        return [
            ...$r,
            ['Consulta', 'Documentos (filtros)', 'GET', '/dtes?tipo_dte=03&estado=PROCESADO', null, 'Cualquier rol. Paginado (25). Filtros: tipo_dte, estado, punto_venta_id, desde, hasta.', []],
            ['Consulta', 'Detalle de un documento', 'GET', '/dtes/{{codigo}}', null, 'Cualquier rol. Incluye `documento`, `signed_dte` y `invalidacion` (plazo y si se permite).', []],
            ['Consulta', 'PDF (representación gráfica)', 'GET', '/dtes/{{codigo}}/pdf', null, 'Cualquier rol. application/pdf con QR de consulta pública.', []],
            ['Consulta', 'JSON para el cliente', 'GET', '/dtes/{{codigo}}/json', null, 'Cualquier rol. El DTE firmado + firmaElectronica + selloRecibido (lo que se entrega al receptor).', []],
            ['Consulta', 'Enviar PDF y JSON al cliente', 'POST', '/dtes/{{codigo}}/enviar', ['correo' => null],
                'Roles admin y emisor. Por correo al receptor (o a `correo`). Requiere MAIL_* configurado en el backend. Documentos de prueba llevan "[PRUEBA – SIN VALIDEZ FISCAL]".', []],
            ['Consulta', 'Resumen del mes', 'GET', '/dtes/resumen', null, 'Cualquier rol.', []],

            ['Cotizaciones', 'Crear cotización (guarda cotizacion_id)', 'POST', '/cotizaciones', [
                'cliente' => ['nombre' => 'Cliente S.A.', 'tipo' => 'contribuyente', 'nit' => '06142011951044', 'nrc' => '1500044', 'correo' => 'compras@cliente.sv'],
                'titulo' => 'Desarrollo de sistema', 'alcance' => 'Fase 1 y 2', 'condiciones' => '50% anticipo, 50% contra entrega', 'valida_hasta' => now()->addDays(15)->format('Y-m-d'),
                'items' => [['descripcion' => 'Desarrollo', 'cantidad' => 1, 'precioUni' => 1000, 'tipoItem' => 2, 'uniMedida' => 59]],
            ], 'Roles admin y emisor; módulo de cotizaciones activo. Precios sin IVA; cliente.tipo: consumidor | contribuyente | extranjero (IVA 0%).', self::COTIZACION_SCRIPT],
            ['Cotizaciones', 'Cotizaciones', 'GET', '/cotizaciones?estado=ACEPTADA', null, 'Cualquier rol. estado_visible incluye VENCIDA; facturado y pendiente.', []],
            ['Cotizaciones', 'Aprobar (admin)', 'POST', '/cotizaciones/{{cotizacion_id}}/aprobar', null, 'Solo admin. El emisor usa /solicitar para pedirla.', []],
            ['Cotizaciones', 'Sellar y enviar', 'POST', '/cotizaciones/{{cotizacion_id}}/enviar', null,
                'Congela el contenido, huella SHA-256 + sello JWS con el certificado de la empresa (firmador). Devuelve una sola vez el enlace privado del cliente y lo envía por correo si hay MAIL_*.', []],
            ['Cotizaciones', 'Registrar aprobación del cliente', 'POST', '/cotizaciones/{{cotizacion_id}}/registrar-aceptacion', ['nombre' => 'Ana Pérez', 'documento' => null, 'nota' => 'Aprobó por WhatsApp'], 'Roles admin y emisor. Para aprobaciones recibidas por otro medio.', []],
            ['Cotizaciones', 'PDF', 'GET', '/cotizaciones/{{cotizacion_id}}/pdf', null, 'Cualquier rol. Con sello y firma del cliente cuando existen.', []],

            ['Excel', 'Exportar clientes', 'GET', '/exportar/clientes', null, 'Cualquier rol. Archivo .xlsx (queda en la bitácora). ?plantilla=1: solo encabezados y ejemplos.', []],
            ['Excel', 'Exportar productos', 'GET', '/exportar/productos', null, 'Cualquier rol. Con el inventario activo incluye «Existencia M001…» por sucursal.', []],
            ['Excel', 'Exportar documentos', 'GET', '/exportar/documentos?tipo_dte=01&desde=2026-12-01', null, 'Cualquier rol. Filtros como en Documentos: tipo_dte, estado, desde, hasta.', []],
            ['Excel', 'Importar productos (revisar)', 'POST', '/importar/productos', ['archivo' => '<xlsx en base64>', 'confirmar' => false],
                'Roles admin y emisor. confirmar=false: solo revisa y lista errores por fila. confirmar=true: guarda, solo si ninguna fila tiene error. Máx. 2000 filas.', []],

            ['Inventario', 'Existencias (filtros)', 'GET', '/inventario?bajo=1', null, 'Cualquier rol. Productos con controla_stock; stock por sucursal. Filtros: q (descripción o código), sucursal_id, bajo=1 (en o bajo el mínimo).', []],
            ['Inventario', 'Buscar por código de barras', 'GET', '/items?codigo=7401234567890', null, 'Cualquier rol. Coincidencia exacta (lector de códigos).', []],
            ['Inventario', 'Kardex de un producto', 'GET', '/inventario/{{item_id}}/movimientos', null, 'Cualquier rol. Movimientos con saldo; ventas y anulaciones enlazan su documento.', []],
            ['Inventario', 'Entrada, salida o ajuste', 'POST', '/inventario/{{item_id}}/movimientos', ['sucursal_id' => '{{sucursal_id}}', 'tipo' => 'entrada', 'cantidad' => 10, 'motivo' => 'Compra a proveedor'],
                'Roles admin y emisor; módulo de inventario activo (409 si no). ajuste: cantidad = existencia contada. Las ventas (01/03/11) restan solas por cuerpoDocumento.codigo y la invalidación devuelve.', []],
            ['Inventario', 'Foto del producto', 'PUT', '/items/{{item_id}}/foto', ['imagen' => 'data:image/jpeg;base64,...'], 'Roles admin y emisor. JPG/PNG/WebP como data URL (máx. ~1 MB); el servidor la reduce a 800 px y la guarda como JPEG.', []],

            ['Caja', 'Abrir caja (guarda turno_id)', 'POST', '/turnos', ['punto_venta_id' => '{{punto_venta_id}}', 'monto_inicial' => 20],
                'Roles admin y emisor. Una caja abierta por punto de venta (409 si ya está abierta).', self::TURNO_SCRIPT],
            ['Caja', 'Turnos (abiertos y cortes)', 'GET', '/turnos?estado=ABIERTO', null, 'Cualquier rol. Filtros: estado (ABIERTO, CERRADO), punto_venta_id. Paginado (25).', []],
            ['Caja', 'Detalle y resumen del turno', 'GET', '/turnos/{{turno_id}}', null, 'Cualquier rol. Abierto: resumen en vivo; cerrado: el corte fijo.', []],
            ['Caja', 'Entrada o salida de efectivo', 'POST', '/turnos/{{turno_id}}/movimientos', ['tipo' => 'salida', 'monto' => 3, 'motivo' => 'Pago a proveedor de agua'], 'Roles admin y emisor. tipo: entrada | salida.', []],
            ['Caja', 'Cerrar caja (corte)', 'POST', '/turnos/{{turno_id}}/cerrar', ['efectivo_contado' => 31, 'observaciones' => null],
                'Roles admin y emisor. Fija el corte: ventas por forma de pago, efectivo esperado, contado y diferencia. No se puede reabrir.', []],

            ['Invalidación', 'Validar evento (no envía nada)', 'POST', '/dtes/{{codigo}}/invalidar/validate', $motivo,
                'Roles admin y emisor. tipoAnulacion (CAT-024): 1 error (requiere codigoGeneracionR), 2 rescindir, 3 otro (requiere motivoAnulacion). Respeta el plazo de invalidación.', []],
            ['Invalidación', 'Invalidar ante Hacienda', 'POST', '/dtes/{{codigo}}/invalidar', $motivo, 'Roles admin y emisor. Definitivo.', []],

            ['Contingencia', 'Activar contingencia (guarda contingencia_id)', 'POST', '/contingencias', ['punto_venta_id' => '{{punto_venta_id}}', 'tipo' => 3, 'motivo' => null],
                'Roles admin y emisor. tipo (CAT-005): 1 sistema del MH, 2 sistema del emisor, 3 internet del emisor, 4 energía eléctrica, 5 otro (requiere motivo). '
                .'Opcional inicio (fecha y hora de El Salvador). Mientras esté activa, Emitir firma y guarda los documentos (estado CONTINGENCIA) sin enviarlos.', self::CONTINGENCIA_SCRIPT],
            ['Contingencia', 'Contingencias', 'GET', '/contingencias', null, 'Cualquier rol. Con plazos: evento (fin + 24 h) y documentos (sello del evento + 72 h).', []],
            ['Contingencia', 'Detalle (documentos y lotes)', 'GET', '/contingencias/{{contingencia_id}}', null, 'Cualquier rol.', []],
            ['Contingencia', 'Terminar contingencia', 'POST', '/contingencias/{{contingencia_id}}/cerrar', ['fin' => null], 'Roles admin y emisor. Opcional fin; por defecto ahora. Desde aquí corre el plazo de 24 h del evento.', []],
            ['Contingencia', 'Validar evento (no envía nada)', 'POST', '/contingencias/{{contingencia_id}}/evento?validar=1',
                ['nombreResponsable' => 'Nombre del responsable', 'tipoDocResponsable' => '36', 'numeroDocResponsable' => '06140101001010'], 'Roles admin y emisor. Valida contra el esquema oficial v4.', []],
            ['Contingencia', 'Enviar evento a Hacienda', 'POST', '/contingencias/{{contingencia_id}}/evento',
                ['nombreResponsable' => 'Nombre del responsable', 'tipoDocResponsable' => '36', 'numeroDocResponsable' => '06140101001010'], 'Roles admin y emisor. Firma y envía a /fesv/contingencia.', []],
            ['Contingencia', 'Enviar documentos y consultar lotes', 'POST', '/contingencias/{{contingencia_id}}/transmitir', null,
                'Roles admin y emisor. Tras el sello del evento: envía lo pendiente en lotes de hasta 100 y lee la respuesta de cada lote. Se puede repetir.', []],

            ['Directorio', 'Clientes', 'GET', '/clientes?q=', null, 'Cualquier rol.', []],
            ['Directorio', 'Crear cliente', 'POST', '/clientes', ['tipo' => 'consumidor', 'nombre' => 'Cliente de prueba', 'tipoDocumento' => '13', 'numDocumento' => '012345678', 'correo' => 'cliente@example.com'], 'Roles admin y emisor.', []],
            ['Directorio', 'Productos y servicios', 'GET', '/items?q=', null, 'Cualquier rol.', []],
            ['Directorio', 'Crear producto o servicio', 'POST', '/items', ['descripcion' => 'Servicio de ejemplo', 'tipoItem' => 2, 'uniMedida' => 59, 'precio' => 25], 'Roles admin y emisor. Precio sin IVA.', []],

            ['Usuarios (admin)', 'Usuarios de la empresa', 'GET', '/usuarios', null, 'Solo admin.', []],
            ['Usuarios (admin)', 'Bitácora', 'GET', '/bitacora?grupo=dte', null, 'Solo admin. Quién hizo cada acción (escrituras, ingresos, intentos fallidos). Filtros: grupo, user_id, desde, hasta (Y-m-d). Solo lectura.', []],
            ['Usuarios (admin)', 'Invitar usuario', 'POST', '/usuarios', ['name' => 'Nombre Apellido', 'email' => 'persona@example.com', 'role' => 'emisor'], 'Solo admin. Devuelve un enlace de activación de un solo uso (72 h).', []],
        ];
    }

    public static function build(): array
    {
        $folders = [];
        foreach (self::requests() as [$folder, $name, $method, $path, $body, $desc, $script]) {
            $item = [
                'name' => $name,
                'request' => array_filter([
                    'method' => $method,
                    'header' => [['key' => 'Accept', 'value' => 'application/json']],
                    'url' => ['raw' => '{{base_url}}'.$path],
                    'description' => $desc,
                    'body' => $body === null ? null : [
                        'mode' => 'raw',
                        'raw' => json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
                        'options' => ['raw' => ['language' => 'json']],
                    ],
                    'auth' => in_array($path, ['/login', '/health', '/catalogos'], true) ? ['type' => 'noauth'] : null,
                ]),
            ];
            if ($script) {
                $item['event'] = [['listen' => 'test', 'script' => ['type' => 'text/javascript', 'exec' => $script]]];
            }
            self::put($folders, explode('/', $folder), $item);
        }

        return [
            'info' => [
                'name' => 'openfactux v2 (Normativa DTE 2.0)',
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
                'description' => "API de openfactux. Primero ejecute «Sesión / Login» y «Configuración / Puntos de venta».\n"
                    ."Las credenciales de Hacienda y la contraseña del firmador NO se envían: viven cifradas en el servidor.\n"
                    ."Guía: docs/api-integracion.md · Especificación OpenAPI: /openapi.yaml del backend.\n"
                    .'Generada con `php artisan openfactux:postman`; no la edite a mano.',
            ],
            'auth' => ['type' => 'bearer', 'bearer' => [['key' => 'token', 'value' => '{{token}}', 'type' => 'string']]],
            'variable' => array_map(fn ($k) => ['key' => $k, 'value' => match ($k) {
                'base_url' => 'http://127.0.0.1:8000/api', 'email' => 'gerente@demo.sv', default => '',
            }], ['base_url', 'email', 'password', 'password_pri', 'token', 'punto_venta_id', 'codigo', 'codigo_ccf', 'fecha_ccf', 'contingencia_id', 'turno_id', 'item_id', 'sucursal_id', 'cotizacion_id']),
            'item' => self::lista($folders),
        ];
    }

    /** A fixture's dte, with the related CCF replaced by collection variables. */
    public static function documento(string $fixture): array
    {
        $case = json_decode(file_get_contents(base_path("tests/Fixtures/frontend/$fixture.json")), true);
        $json = json_encode($case['dte'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (! empty($case['relacionado'])) {
            $json = str_replace($case['relacionado'], '{{codigo_ccf}}', $json);
            $json = preg_replace('/"fechaEmision":"\d{4}-\d{2}-\d{2}"/', '"fechaEmision":"{{fecha_ccf}}"', $json);
        }

        return json_decode($json, true);
    }

    private static function put(array &$tree, array $path, array $item): void
    {
        $key = array_shift($path);
        $tree[$key] ??= ['_items' => []];
        if ($path) {
            self::put($tree[$key], $path, $item);
        } else {
            $tree[$key]['_items'][] = $item;
        }
    }

    private static function lista(array $tree): array
    {
        $out = [];
        foreach ($tree as $name => $node) {
            if ($name !== '_items') {
                $out[] = ['name' => $name, 'item' => [...self::lista($node), ...$node['_items']]];
            }
        }

        return $out;
    }
}
