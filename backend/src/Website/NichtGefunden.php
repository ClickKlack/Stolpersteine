<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

/** Seite oder Datensatz existiert nicht oder ist nicht öffentlich → 404 */
final class NichtGefunden extends \RuntimeException
{
}
