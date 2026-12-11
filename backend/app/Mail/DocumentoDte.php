<?php

namespace App\Mail;

use App\Models\Company;
use App\Models\MhDteReception;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Delivers a DTE to its receptor: representación gráfica (PDF) + the JSON with firmaElectronica and selloRecibido. */
class DocumentoDte extends Mailable
{
    public function __construct(public MhDteReception $dte, public Company $company, private array $json, private string $pdf) {}

    /** Ambiente 00 and local documents have no fiscal validity: say so up front. */
    public function prueba(): bool
    {
        return $this->dte->simulado || $this->dte->demo || ($this->json['identificacion']['ambiente'] ?? '00') !== '01';
    }

    public function envelope(): Envelope
    {
        $tipo = config('hacienda.dte.'.$this->dte->tipo_dte.'.nombre', 'Documento Tributario Electrónico');

        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) $this->company->nombre),
            replyTo: filled($this->company->correo) ? [new Address((string) $this->company->correo, (string) $this->company->nombre)] : [],
            subject: ($this->prueba() ? '[PRUEBA – SIN VALIDEZ FISCAL] ' : '')."$tipo {$this->dte->numero_control} – {$this->company->nombre}",
        );
    }

    public function content(): Content
    {
        $id = $this->json['identificacion'] ?? [];
        $receptor = $this->json['receptor'] ?? $this->json['sujetoExcluido'] ?? [];
        $sello = $this->json['selloRecibido'] ?? null;

        return new Content(text: 'mail.documento-dte', with: [
            'tipo' => config('hacienda.dte.'.$this->dte->tipo_dte.'.nombre', 'Documento Tributario Electrónico'),
            'receptor' => $receptor['nombre'] ?? null,
            'empresa' => $this->company->nombre,
            'id' => $id,
            'sello' => $sello,
            'total' => $this->json['resumen']['totalPagar'] ?? $this->json['resumen']['totalCompra'] ?? null,
            'prueba' => $this->prueba(),
            'consulta' => $sello && ! $this->prueba()
                ? sprintf('https://admin.factura.gob.sv/consultaPublica?ambiente=%s&codGen=%s&fechaEmi=%s', $id['ambiente'], $id['codigoGeneracion'], $id['fecEmi'])
                : null,
        ]);
    }

    public function attachments(): array
    {
        $nombre = $this->dte->codigo_generacion;

        return [
            Attachment::fromData(fn () => $this->pdf, "$nombre.pdf")->withMime('application/pdf'),
            Attachment::fromData(fn () => json_encode($this->json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), "$nombre.json")
                ->withMime('application/json'),
        ];
    }
}
