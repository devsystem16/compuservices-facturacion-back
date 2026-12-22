<?php

namespace App\Services;

use Exception;

/** Error de negocio en facturación: su mensaje se puede mostrar al usuario. */
class FacturaException extends Exception
{
    public function __construct(string $message, int $code = 400)
    {
        parent::__construct($message, $code);
    }
}
