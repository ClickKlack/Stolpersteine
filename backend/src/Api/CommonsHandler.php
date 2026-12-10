<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\VerlegeortFotoRepository;
use Stolpersteine\Repository\VerlegeortRepository;
use Stolpersteine\Service\CommonsService;
use Stolpersteine\Service\FotoException;
use Stolpersteine\Service\FotoService;
use Stolpersteine\Service\SuchindexService;

/**
 * Commons-Abgleich für ein Bild (Stolperstein-Foto oder Verlegeort-Foto), nur lesend bei Commons:
 *  1. verknüpft:  die eingetragene Commons-Datei, mit SHA-1-Vergleich zur lokalen Datei
 *  2. exakt:      dieselbe Datei (SHA-1) liegt schon auf Commons
 *  3. kandidaten: Suche nach Person bzw. Adresse in der Stolperstein-Kategorie der Stadt
 * „Vorhandenes übernehmen“ setzt wikimedia_commons (+ Lizenz, wenn das Foto nicht eigenes ist).
 */
class CommonsHandler extends BaseHandler
{
    private const ZIELE          = ['stein', 'verlegeort-foto'];
    private const MAX_KANDIDATEN = 30;

    private CommonsService $commons;
    private FotoService $fotoService;

    public function __construct()
    {
        $this->commons     = new CommonsService();
        $this->fotoService = new FotoService();
    }

    // GET /commons-abgleich/{ziel}/{id}?q=…
    public function abgleich(array $params): void
    {
        Auth::required();
        $ziel = $this->zielLaden($params);
        $q    = trim((string) $this->queryParam('q', ''));

        $sha1    = $this->fotoService->sha1Lokal($ziel['foto_pfad']);
        $eigene  = $ziel['wikimedia_commons'] ? CommonsService::vergleichsname($ziel['wikimedia_commons']) : null;
        $begriffe = $q !== '' ? [$q] : $this->suchbegriffe($ziel);

        try {
            // 1. Verknüpfte Datei
            $verknuepft = null;
            $verknuepftFehlt = false;
            if ($ziel['wikimedia_commons']) {
                $info = $this->commons->dateien([$ziel['wikimedia_commons']]);
                $verknuepft = $info[0] ?? null;
                $verknuepftFehlt = $verknuepft === null;
            }

            // 2. Exakt (SHA-1)
            $exakt = $sha1 !== null ? $this->commons->sha1Suche($sha1) : null;

            // 3. Inhaltlich
            $gesehen = [];
            foreach (array_merge($verknuepft ? [$verknuepft] : [], $exakt ?? []) as $k) {
                $gesehen[CommonsService::vergleichsname($k['datei'])] = true;
            }
            $kandidaten = [];
            foreach ($begriffe as $begriff) {
                foreach ($this->commons->suche($begriff) as $k) {
                    $name = CommonsService::vergleichsname($k['datei']);
                    if (!isset($gesehen[$name])) {
                        $gesehen[$name] = true;
                        $kandidaten[] = $k;
                    }
                }
            }
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 502);
        }

        $kandidaten = array_slice($this->sortieren($kandidaten, $ziel), 0, self::MAX_KANDIDATEN);

        // Verwendung in der App + Identität markieren
        $alle = array_merge($verknuepft ? [$verknuepft] : [], $exakt ?? [], $kandidaten);
        $verwendet = $this->commons->verwendungen(array_column($alle, 'datei'));
        $markieren = function (array $k) use ($sha1, $eigene, $verwendet, $ziel): array {
            $name = CommonsService::vergleichsname($k['datei']);
            $k['identisch'] = $sha1 !== null && $k['sha1'] !== null ? $k['sha1'] === $sha1 : null;
            $k['aktuell']   = $name === $eigene;
            $k['verwendet'] = array_values(array_filter($verwendet[$name] ?? [],
                fn($v) => !($v['typ'] === $ziel['typ'] && $v['id'] === $ziel['id'])));
            return $k;
        };

        Logger::get()->info('Commons-Abgleich', [
            'ziel' => $ziel['typ'] . '/' . $ziel['id'], 'suche' => $begriffe,
            'exakt' => $exakt === null ? null : count($exakt), 'kandidaten' => count($kandidaten),
        ]);

        Response::success([
            'ziel' => [
                'typ'               => $ziel['typ'],
                'id'                => $ziel['id'],
                'titel'             => $ziel['titel'],
                'foto_pfad'         => $ziel['foto_pfad'],
                'wikimedia_commons' => $ziel['wikimedia_commons'],
                'foto_eigenes'      => (bool) $ziel['foto_eigenes'],
                'sha1'              => $sha1,
            ],
            'verknuepft'        => $verknuepft ? $markieren($verknuepft) : null,
            'verknuepft_fehlt'  => $verknuepftFehlt,
            'exakt'             => $exakt === null ? null : array_map($markieren, $exakt),
            'kandidaten'        => array_map($markieren, $kandidaten),
            'suchbegriffe'      => $begriffe,
            'kategorie'         => $this->commons->kategorie(),
        ]);
    }

    // POST /commons-abgleich/{ziel}/{id}   { datei }
    public function uebernehmen(array $params): void
    {
        $user  = Auth::required();
        $ziel  = $this->zielLaden($params);
        $datei = $this->fotoService->parseCommonsDateiname((string) ($this->jsonBody()['datei'] ?? ''));
        if ($datei === '') {
            Response::error('Kein Dateiname angegeben.', 422);
        }

        try {
            $info = $this->fotoService->fetchCommonsInfo($datei);
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 502);
        }

        $daten = ['wikimedia_commons' => str_replace(' ', '_', $datei)];
        if (!$ziel['foto_eigenes']) {
            // Lizenz des Commons-Bildes; bei eigenen Fotos bleibt es beim eigenen Hinweis
            $daten += [
                'foto_lizenz_autor' => $info['autor'] ?: null,
                'foto_lizenz_name'  => $info['lizenz_name'],
                'foto_lizenz_url'   => $info['lizenz_url'],
            ];
        }

        if ($ziel['typ'] === 'stein') {
            $repo = new StolpersteinRepository();
            $repo->updateFoto($ziel['id'], $daten, $user['benutzername']);
            $neu = $repo->findById($ziel['id']);
            AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $ziel['id'], $ziel['roh'], $neu);
            (new SuchindexService())->update($ziel['id']);
        } else {
            $repo = new VerlegeortFotoRepository();
            $repo->update($ziel['id'], $daten, $user['benutzername']);
            $neu = $repo->findById($ziel['id']);
            AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $ziel['id'], $ziel['roh'], $neu);
        }

        Logger::get()->info('Commons-Datei übernommen', [
            'ziel' => $ziel['typ'] . '/' . $ziel['id'], 'datei' => $daten['wikimedia_commons'],
            'vorher' => $ziel['wikimedia_commons'], 'von' => $user['benutzername'],
        ]);
        Response::success(array_intersect_key($neu, array_flip([
            'id', 'wikimedia_commons', 'foto_pfad', 'foto_eigenes', 'foto_lizenz_autor', 'foto_lizenz_name', 'foto_lizenz_url',
        ])));
    }

    // --- Hilfsmethoden ---

    /** Ziel laden und vereinheitlichen */
    private function zielLaden(array $params): array
    {
        $typ = (string) ($params['ziel'] ?? '');
        $id  = $this->intParam($params, 'id');
        if (!in_array($typ, self::ZIELE, true)) {
            Response::error('Unbekanntes Ziel: ' . $typ, 404);
        }

        if ($typ === 'stein') {
            $s = (new StolpersteinRepository())->findById($id);
            if ($s === null) {
                Response::error('Stolperstein nicht gefunden.', 404);
            }
            $name = trim(($s['vorname'] ?? '') . ' ' . ($s['nachname'] ?? ''));
            return [
                'typ' => 'stein', 'id' => $id, 'roh' => $s,
                'titel'             => $name . ' – ' . trim(($s['strasse_aktuell'] ?? '') . ' ' . ($s['hausnummer_aktuell'] ?? '')),
                'foto_pfad'         => $s['foto_pfad'] ?: null,
                'wikimedia_commons' => $s['wikimedia_commons'] ?: null,
                'foto_eigenes'      => !empty($s['foto_eigenes']),
                'vorname'           => $s['vorname'] ?? '',
                'nachname'          => $s['nachname'] ?? '',
                'strasse'           => $s['strasse_aktuell'] ?? '',
                'hausnummer'        => $s['hausnummer_aktuell'] ?? '',
            ];
        }

        $f = (new VerlegeortFotoRepository())->findById($id);
        if ($f === null) {
            Response::error('Foto nicht gefunden.', 404);
        }
        $ort = (new VerlegeortRepository())->findById((int) $f['verlegeort_id']) ?? [];
        return [
            'typ' => 'verlegeort-foto', 'id' => $id, 'roh' => $f,
            'titel'             => trim(($ort['strasse_aktuell'] ?? '') . ' ' . ($ort['hausnummer_aktuell'] ?? '')) . ' (Foto)',
            'foto_pfad'         => $f['foto_pfad'] ?: null,
            'wikimedia_commons' => $f['wikimedia_commons'] ?: null,
            'foto_eigenes'      => !empty($f['foto_eigenes']),
            'vorname'           => '',
            'nachname'          => '',
            'strasse'           => $ort['strasse_aktuell'] ?? '',
            'hausnummer'        => $ort['hausnummer_aktuell'] ?? '',
        ];
    }

    /** Suchbegriffe: zuerst in der Stadt-Kategorie (samt Unterkategorien), dann frei */
    private function suchbegriffe(array $ziel): array
    {
        $kat   = $this->commons->kategorie();
        $stadt = $this->commons->stadt();
        $b = [];
        if ($ziel['nachname'] !== '') {
            $b[] = $ziel['nachname'] . ' deepcat:"' . $kat . '"';
            $b[] = trim($ziel['vorname'] . ' ' . $ziel['nachname']) . ' Stolperstein ' . $stadt;
        }
        if ($ziel['strasse'] !== '') {
            $b[] = '"' . $ziel['strasse'] . '" deepcat:"' . $kat . '"';
            if ($ziel['typ'] !== 'stein') {
                $b[] = trim($ziel['strasse'] . ' ' . $ziel['hausnummer']) . ' Stolpersteine ' . $stadt;
            }
        }
        return $b;
    }

    /** Passende Namen/Adressen nach vorn; sonst Reihenfolge der Suche */
    private function sortieren(array $kandidaten, array $ziel): array
    {
        $norm = fn(string $s) => preg_replace('/[^a-z0-9]/', '', strtr(mb_strtolower($s), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '_' => '', ' ' => '']));
        $woerter = [
            [$norm($ziel['nachname']), 3],
            [$norm(explode(' ', trim($ziel['vorname']))[0] ?? ''), 2],
            [$norm(str_replace(['straße', 'Straße', 'str.'], 'str', $ziel['strasse'])), 1],
        ];
        foreach ($kandidaten as $i => &$k) {
            $titel = $norm(str_replace(['straße', 'Straße', 'str.'], 'str', $k['titel']));
            $punkte = 0;
            foreach ($woerter as [$wort, $gewicht]) {
                if ($wort !== '' && str_contains($titel, $wort)) {
                    $punkte += $gewicht;
                }
            }
            $k['_punkte'] = $punkte;
            $k['_index']  = $i;
        }
        unset($k);
        usort($kandidaten, fn($a, $b) => [$b['_punkte'], $a['_index']] <=> [$a['_punkte'], $b['_index']]);
        return array_map(fn($k) => array_diff_key($k, ['_punkte' => 1, '_index' => 1]), $kandidaten);
    }
}
