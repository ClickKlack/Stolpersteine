<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Website;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Website\Formularschutz;

final class FormularschutzTest extends TestCase
{
    private function marke(int $zeit): string
    {
        $geheimnis = (new \ReflectionMethod(Formularschutz::class, 'geheimnis'))->invoke(null);
        return $zeit . '.' . substr(hash_hmac('sha256', (string) $zeit, $geheimnis), 0, 32);
    }

    public function testFrischeZeitmarkeIstZuSchnell(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.[0-9a-f]{32}$/', Formularschutz::zeitmarke());
        $this->assertFalse(Formularschutz::pruefen(Formularschutz::zeitmarke()), 'unter 3 Sekunden = Bot');
    }

    public function testGueltigeZeitmarke(): void
    {
        $this->assertTrue(Formularschutz::pruefen($this->marke(time() - 10)));
    }

    public function testAbgelaufeneOderGefaelschteZeitmarke(): void
    {
        $this->assertFalse(Formularschutz::pruefen($this->marke(time() - 7201)));
        $this->assertFalse(Formularschutz::pruefen((time() - 10) . '.' . str_repeat('0', 32)));
        $this->assertFalse(Formularschutz::pruefen('kaputt'));
    }

    public function testRatenbegrenzung(): void
    {
        $bereich = 'test' . bin2hex(random_bytes(4));
        $this->assertTrue(Formularschutz::rate($bereich, 2));
        $this->assertTrue(Formularschutz::rate($bereich, 2));
        $this->assertFalse(Formularschutz::rate($bereich, 2));
    }
}
