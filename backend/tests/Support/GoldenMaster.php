<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

/**
 * Golden-Master-Vergleich: Ausgabe gegen eine eingecheckte Referenzdatei unter tests/golden/.
 *
 * Neu schreiben (nach bewusster Änderung, Diff danach prüfen!):
 *   GOLDEN_UPDATE=1 vendor/bin/phpunit --filter …
 * Fehlt eine Referenzdatei, wird sie angelegt und der Test als unvollständig markiert.
 */
trait GoldenMaster
{
    protected function assertGolden(string $datei, string $ist): void
    {
        $pfad = dirname(__DIR__) . '/golden/' . $datei;
        if (getenv('GOLDEN_UPDATE') || !is_file($pfad)) {
            if (!is_dir(dirname($pfad))) {
                mkdir(dirname($pfad), 0775, true);
            }
            $neu = !is_file($pfad);
            file_put_contents($pfad, $ist);
            if ($neu) {
                $this->markTestIncomplete("Golden-Master-Datei neu angelegt: tests/golden/{$datei} – bitte prüfen und einchecken.");
            }
            $this->addToAssertionCount(1);
            return;
        }
        $this->assertSame(
            file_get_contents($pfad),
            $ist,
            "Ausgabe weicht von tests/golden/{$datei} ab. Gewollt? Dann mit GOLDEN_UPDATE=1 neu schreiben und den Diff prüfen."
        );
    }

    protected static function json(mixed $daten): string
    {
        return json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
