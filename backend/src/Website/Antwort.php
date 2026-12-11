<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

/** Antwort eines Seiten-Controllers */
final class Antwort
{
    public function __construct(
        public int $status = 200,
        public string $inhalt = '',
        public array $kopf = ['Content-Type' => 'text/html; charset=utf-8'],
        public bool $cachebar = true,
    ) {
    }

    public static function html(string $inhalt, int $status = 200, bool $cachebar = true): self
    {
        return new self($status, $inhalt, ['Content-Type' => 'text/html; charset=utf-8'], $cachebar);
    }

    public static function weiter(string $ziel, int $status = 301): self
    {
        return new self($status, '', ['Location' => $ziel], false);
    }

    public static function json(mixed $daten, bool $cachebar = false, int $maxAlter = 0): self
    {
        $kopf = ['Content-Type' => 'application/json; charset=utf-8'];
        if ($maxAlter > 0) {
            $kopf['Cache-Control'] = 'public, max-age=' . $maxAlter;
        }
        return new self(200, (string) json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $kopf, $cachebar);
    }

    public static function text(string $inhalt, string $typ = 'text/plain'): self
    {
        return new self(200, $inhalt, ['Content-Type' => $typ . '; charset=utf-8'], true);
    }
}
