<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

/**
 * Einfache PHP-Templates. Variablen werden mit e() maskiert (siehe helpers.php).
 */
final class View
{
    public function __construct(private string $verzeichnis)
    {
        require_once __DIR__ . '/helpers.php';
    }

    /** Teil-Template rendern und als String zurückgeben */
    public function teil(string $template, array $daten = []): string
    {
        $datei = $this->verzeichnis . '/' . $template . '.php';
        if (!is_file($datei)) {
            throw new \RuntimeException('Template fehlt: ' . $template);
        }
        // Eigener Gültigkeitsbereich ohne lokale Variablen, damit Template-Daten
        // wie $name oder $datei nicht von Methodenparametern überdeckt werden.
        $render = static function (View $view): void {
            extract(func_get_arg(2));
            include func_get_arg(1);
        };
        ob_start();
        try {
            $render($this, $datei, $daten);
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    /**
     * Ganze Seite: Inhalt-Template im Layout.
     * Erwartete Meta-Angaben: titel, beschreibung, kanonisch; optional brotkrumen, og_bild, jsonld, karte, noindex
     */
    public function seite(string $template, array $daten): string
    {
        $daten['inhalt'] = $this->teil($template, $daten);
        return $this->teil('layout', $daten);
    }
}
