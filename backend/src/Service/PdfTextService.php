<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Smalot\PdfParser\Config as PdfConfig;
use Smalot\PdfParser\Parser;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;

/**
 * Extrahiert den Text gespiegelter PDF-Dokumente für die Volltextsuche.
 *
 * Der Text wird in dokument_texte gespeichert und öffentlich nie vollständig ausgeliefert,
 * nur als kurzer Ausschnitt um eine Fundstelle (siehe OeffentlichRepository).
 */
class PdfTextService
{
    private \PDO $pdo;
    private DokumentService $dokumente;

    public function __construct()
    {
        $this->pdo       = Database::connection();
        $this->dokumente = new DokumentService();
    }

    /**
     * Extrahiert den Text eines Dokuments aus seinem Spiegel und speichert ihn.
     *
     * @return array{dokument_id: int, methode: string, zeichen: int, seiten: ?int, meldung: ?string}
     */
    public function extrahieren(int $dokumentId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, spiegel_pfad FROM dokumente WHERE id = ?');
        $stmt->execute([$dokumentId]);
        $dok = $stmt->fetch();
        if (!$dok) {
            throw new \RuntimeException('Dokument nicht gefunden.', 404);
        }
        if (empty($dok['spiegel_pfad'])) {
            throw new \RuntimeException('Für dieses Dokument gibt es keine lokale Spiegelung.', 422);
        }

        $pfad = $this->dokumente->getSpiegelDir() . '/' . basename((string) $dok['spiegel_pfad']);
        if (!is_file($pfad) || !is_readable($pfad)) {
            Logger::get()->warning('Spiegeldatei für Textextraktion nicht lesbar', ['dok_id' => $dokumentId, 'pfad' => $pfad]);
            return $this->speichern($dokumentId, null, null, 'fehler', 'Spiegeldatei nicht lesbar', null);
        }

        $hash = hash_file('sha256', $pfad) ?: null;
        if (strtolower(pathinfo($pfad, PATHINFO_EXTENSION)) !== 'pdf') {
            return $this->speichern($dokumentId, null, null, 'leer', 'Kein PDF', $hash);
        }

        // 1. pdftotext (Poppler) liest auch PDFs mit defekten eingebetteten Schriften zuverlässig;
        //    auf Shared Hosting oft nicht vorhanden → 2. pdfparser (reines PHP)
        $methode = 'pdftotext';
        $text    = self::pdftotext($pfad);
        $seiten  = null;
        if ($text === null || mb_strlen($text) < 20) {
            $methode = 'pdfparser';
            try {
                $config = new PdfConfig();
                $config->setRetainImageContent(false);
                $config->setDecodeMemoryLimit(32 * 1024 * 1024);
                $pdf    = (new Parser([], $config))->parseFile($pfad);
                $text   = self::normalisieren($pdf->getText());
                $seiten = count($pdf->getPages());
            } catch (\Throwable $e) {
                Logger::get()->error('PDF-Textextraktion fehlgeschlagen', ['dok_id' => $dokumentId, 'fehler' => $e->getMessage()]);
                return $this->speichern($dokumentId, null, null, 'fehler', mb_substr($e->getMessage(), 0, 255), $hash);
            }
        } else {
            $seiten = substr_count($text, "\f") + 1;
            $text   = self::normalisieren($text);
        }

        if (mb_strlen($text) < 20) {
            Logger::get()->info('PDF enthält keinen Text (vermutlich Scan)', ['dok_id' => $dokumentId]);
            return $this->speichern($dokumentId, null, $seiten, 'leer', 'Kein Text gefunden (Scan?)', $hash);
        }

        Logger::get()->info('PDF-Text extrahiert', ['dok_id' => $dokumentId, 'methode' => $methode, 'zeichen' => mb_strlen($text), 'seiten' => $seiten]);
        return $this->speichern($dokumentId, $text, $seiten, $methode, null, $hash);
    }

    /** Text per pdftotext, null wenn das Programm fehlt oder exec gesperrt ist */
    private static function pdftotext(string $pfad): ?string
    {
        if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
            return null;
        }
        $programm = null;
        foreach (['/usr/bin/pdftotext', '/usr/local/bin/pdftotext', '/opt/homebrew/bin/pdftotext'] as $kandidat) {
            if (@is_executable($kandidat)) {
                $programm = $kandidat;
                break;
            }
        }
        if ($programm === null) {
            return null;
        }
        $ausgabe = [];
        $status  = 0;
        exec(escapeshellarg($programm) . ' -q -enc UTF-8 ' . escapeshellarg($pfad) . ' - 2>/dev/null', $ausgabe, $status);
        if ($status !== 0) {
            Logger::get()->warning('pdftotext fehlgeschlagen', ['pfad' => basename($pfad), 'status' => $status]);
            return null;
        }
        return implode("\n", $ausgabe);
    }

    /** Leerraum vereinheitlichen, Silbentrennung am Zeilenende auflösen */
    public static function normalisieren(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\f", "\u{00A0}", "\u{00AD}"], ["\n", "\n", "\n", ' ', ''], $text);
        $text = preg_replace('/(\p{Ll})-\n(\p{Ll})/u', '$1$2', $text) ?? $text;
        $text = preg_replace('/[ \t\f\v]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s*\n\s*/u', "\n", $text) ?? $text;
        return trim($text);
    }

    private function speichern(int $id, ?string $text, ?int $seiten, string $methode, ?string $meldung, ?string $hash): array
    {
        $zeichen = $text !== null ? mb_strlen($text) : 0;
        $this->pdo->prepare(
            'INSERT INTO dokument_texte (dokument_id, text, seiten, zeichen, methode, meldung, quell_hash, extrahiert_am)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE text = VALUES(text), seiten = VALUES(seiten), zeichen = VALUES(zeichen),
                 methode = VALUES(methode), meldung = VALUES(meldung), quell_hash = VALUES(quell_hash), extrahiert_am = NOW()'
        )->execute([$id, $text, $seiten, $zeichen, $methode, $meldung, $hash]);

        return ['dokument_id' => $id, 'methode' => $methode, 'zeichen' => $zeichen, 'seiten' => $seiten, 'meldung' => $meldung];
    }
}
