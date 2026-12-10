<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

/**
 * Commons lehnt Schreibzugriffe ab, weil die IP des Servers gesperrt ist
 * (z. B. globale Sperre ganzer Webhoster-Bereiche als „Open proxy/Webhost“).
 * Lesen funktioniert weiter; Uploads und Bearbeitungen müssen dann im Browser erfolgen.
 */
class CommonsSperreException extends FotoException
{
    /** @param array{ip: ?string, bereich: ?string, bis: ?string, global: bool, grund: ?string} $sperre */
    public function __construct(string $meldung, public readonly array $sperre)
    {
        parent::__construct($meldung, 403);
    }
}
