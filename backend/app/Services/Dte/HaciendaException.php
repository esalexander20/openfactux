<?php

namespace App\Services\Dte;

use RuntimeException;

class HaciendaException extends RuntimeException
{
    /** @param 'production_blocked'|'auth'|'firmador'|'unavailable'|'demo' $kind */
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}
