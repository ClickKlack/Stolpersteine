<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

/**
 * Fehler bei Foto-Operationen. Der Exception-Code ist der HTTP-Status für die API-Antwort.
 */
class FotoException extends \RuntimeException
{
}
