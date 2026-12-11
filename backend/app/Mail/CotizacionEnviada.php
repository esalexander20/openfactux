<?php

namespace App\Mail;

use App\Models\Company;
use App\Models\Cotizacion;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sends the quote to the client: private link to review and sign, plus the PDF. */
class CotizacionEnviada extends Mailable
{
    public function __construct(public Cotizacion $q, public Company $company, public string $enlace, private string $pdf) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) $this->company->nombre),
            replyTo: filled($this->company->correo) ? [new Address((string) $this->company->correo, (string) $this->company->nombre)] : [],
            subject: "Cotización {$this->q->numero}: {$this->q->titulo} – {$this->company->nombre}",
        );
    }

    public function content(): Content
    {
        return new Content(text: 'mail.cotizacion', with: ['q' => $this->q, 'empresa' => $this->company->nombre, 'enlace' => $this->enlace]);
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, "{$this->q->numero}-v{$this->q->version}.pdf")->withMime('application/pdf')];
    }
}
