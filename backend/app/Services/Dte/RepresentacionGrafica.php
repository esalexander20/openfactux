<?php

namespace App\Services\Dte;

use App\Models\MhDteReception;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QROptions;
use Dompdf\Dompdf;
use Dompdf\Options;

/** Printable PDF ("representación gráfica") of a stored DTE, with the QR to Hacienda's public lookup. */
class RepresentacionGrafica
{
    public function pdf(MhDteReception $r): string
    {
        $doc = (array) $r->dte_json;
        $id = $doc['identificacion'] ?? [];
        $url = sprintf('https://admin.factura.gob.sv/consultaPublica?ambiente=%s&codGen=%s&fechaEmi=%s',
            $id['ambiente'] ?? $r->ambiente ?? '00', $r->codigo_generacion, $id['fecEmi'] ?? '');

        $qr = (new QRCode(new QROptions(['outputType' => QROutputInterface::GDIMAGE_PNG, 'scale' => 4, 'outputBase64' => true, 'eccLevel' => EccLevel::M])))->render($url);

        $html = view('dte.representacion', [
            'r' => $r, 'doc' => $doc, 'id' => $id, 'qr' => $qr, 'url' => $url,
            'nombreTipo' => config('hacienda.dte.'.$r->tipo_dte.'.nombre', 'Documento Tributario Electrónico'),
            // Distrito/municipio codes repeat per departamento: pass $dep to pick the right one.
            'catalogo' => fn (string $cat, $code, ?string $dep = null) => collect(Catalogos::all()['catalogos'][$cat]['items'] ?? [])
                ->first(fn ($i) => $i['codigo'] === (string) $code && ($dep === null || ($i['departamento'] ?? null) === $dep))['valor'] ?? $code,
        ])->render();

        $options = new Options();
        $options->setIsRemoteEnabled(false);   // never fetch remote resources while rendering
        $options->setIsPhpEnabled(false);
        $options->setDefaultFont('DejaVu Sans'); // full Spanish character support
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter');
        $dompdf->render();

        return $dompdf->output();
    }
}
