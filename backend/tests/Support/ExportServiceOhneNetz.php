<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

use Stolpersteine\Service\ExportService;

/**
 * ExportService ohne Netzzugriffe: Commons, Wikipedia, Overpass und OSM-API liefern
 * feste Testantworten. Jeder Aufruf wird protokolliert.
 */
final class ExportServiceOhneNetz extends ExportService
{
    /** @var list<string> */
    public array $aufrufe = [];

    /** Kategorien, die „auf Commons existieren“ */
    public array $commonsKategorien = ['Stolpersteine in Magdeburg-Altstadt'];

    /** Live-Wikitext je Seitenname */
    public array $wikipediaLive = [];

    /** Overpass-Antwort (Liste von Knoten im Format von fetchOverpass) */
    public array $overpass = [];

    /** OSM-API-Knoten je ID (Format von fetchOsmNodes) */
    public array $osmKnoten = [];

    protected function ermittleCommonsKategorie(array $stadtteil): ?string
    {
        $kategorie = 'Stolpersteine in ' . ($stadtteil['stadt'] ?? '') . '-' . $stadtteil['name'];
        $this->aufrufe[] = 'commons:' . $kategorie;
        return in_array($kategorie, $this->commonsKategorien, true) ? $kategorie : null;
    }

    protected function fetchWikipediaLive(string $seitenname): ?string
    {
        $this->aufrufe[] = 'wikipedia:' . $seitenname;
        return $this->wikipediaLive[$seitenname] ?? null;
    }

    protected function fetchWikipediaLiveMehrere(array $titel): array
    {
        $this->aufrufe[] = 'wikipedia-mehrere:' . implode('|', $titel);
        $aus = [];
        foreach ($titel as $t) {
            if (isset($this->wikipediaLive[$t])) {
                $aus[$t] = $this->wikipediaLive[$t];
            }
        }
        return $aus;
    }

    protected function fetchOverpass(string $query): array
    {
        $this->aufrufe[] = 'overpass';
        return $this->overpass;
    }

    protected function fetchOsmNodes(array $ids): array
    {
        $this->aufrufe[] = 'osm:' . implode(',', $ids);
        return array_intersect_key($this->osmKnoten, array_flip($ids));
    }
}
