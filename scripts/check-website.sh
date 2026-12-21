#!/usr/bin/env bash
# =============================================================
#  check-website.sh – Stolpersteine Magdeburg
#  Rauchtest der öffentlichen Website per curl.
#
#  Verwendung:
#    bash scripts/check-website.sh                      # http://localhost:8002
#    bash scripts/check-website.sh https://example.org  # andere Basis-URL
#
#  Prüft:
#    - Status 200 für alle Seitentypen (Start, Listen, je 5 Orte und Steine,
#      Suche mit und ohne Dokumente, Datenrouten, Sitemap)
#    - 301 bei falschem Slug, 404 für unbekannte Pfade
#    - 404 für einen nicht freigegebenen Stein (falls die lokale DB erreichbar ist)
#    - keine Antwort verweist auf gespiegelte PDFs ("spiegel")
#    - jedes Inhaltsbild kommt von /bild/… und hat einen Bildnachweis oder ist Teil einer Kachel
# =============================================================

set -uo pipefail

BASIS="${1:-http://localhost:8002}"
BASIS="${BASIS%/}"
FEHLER=0
GEPRUEFT=0
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

gruen() { printf '\033[32m%s\033[0m\n' "$*"; }
rot()   { printf '\033[31m%s\033[0m\n' "$*"; }

# status <erwartet> <pfad>  – lädt die Seite nach $TMP/seite und prüft den Status
status() {
    local erwartet="$1" pfad="$2" ist
    ist=$(curl -s -o "$TMP/seite" -w '%{http_code}' "$BASIS$pfad")
    GEPRUEFT=$((GEPRUEFT + 1))
    if [[ "$ist" != "$erwartet" ]]; then
        rot "✗ $pfad → $ist (erwartet $erwartet)"
        FEHLER=$((FEHLER + 1))
        return 1
    fi
    # Nur technische Verweise – „Spiegel“ kommt auch als Familienname vor
    if grep -qiE 'spiegel_pfad|spiegel-download|/spiegel/|storage/spiegel' "$TMP/seite"; then
        rot "✗ $pfad enthält einen Verweis auf gespiegelte Dateien"
        FEHLER=$((FEHLER + 1))
        return 1
    fi
    if grep -qiE 'Fatal error|Warning:|Deprecated:|Notice:' "$TMP/seite"; then
        rot "✗ $pfad enthält eine PHP-Meldung"
        FEHLER=$((FEHLER + 1))
        return 1
    fi
    echo "✓ $pfad → $ist"
}

# bilder <pfad> – jedes <img> muss von /bild/, /qr/ oder /assets/ kommen,
# und es muss mindestens so viele Bildnachweise wie verschiedene Bilder geben
bilder() {
    local fremd
    fremd=$(grep -o '<img[^>]*src="[^"]*"' "$TMP/seite" | grep -vE 'src="/(bild|qr|assets)/' || true)
    if [[ -n "$fremd" ]]; then
        rot "✗ $1: Bild ohne eigene Bildroute: $(echo "$fremd" | head -1)"
        FEHLER=$((FEHLER + 1))
    fi
    local bilder nachweise
    bilder=$(grep -oE 'src="/bild/[a-z]+/[0-9]+' "$TMP/seite" | sort -u | wc -l | tr -d ' ')
    nachweise=$(grep -oE 'class="nachweis(-klapp)?"' "$TMP/seite" | wc -l | tr -d ' ')
    if [[ "$nachweise" -lt "$bilder" ]]; then
        rot "✗ $1: $bilder verschiedene Bilder, aber nur $nachweise Bildnachweise"
        FEHLER=$((FEHLER + 1))
    fi
}

echo "▶ Prüfe $BASIS"
echo ""

for pfad in / /stadtteile /personen /orte /steine "/steine?seite=2" /karte /ueber /quellen /impressum /datenschutz /hinweis \
            "/suche" "/suche?q=Magdeburg" "/suche?q=Theresienstadt&dok=1" "/suche?q=Theresienstadt&gesendet=1" \
            "/suche?nachname=a&erweitert=1" /daten/karte.json "/daten/vorschlaege?q=Mag" /sitemap.xml /robots.txt; do
    status 200 "$pfad" && bilder "$pfad"
done

# Stichproben aus der Sitemap: je 5 Orte und Steine, dazu ein Stadtteil
curl -s "$BASIS/sitemap.xml" > "$TMP/sitemap"
pfade() { grep -o "<loc>[^<]*$1[^<]*</loc>" "$TMP/sitemap" | sed -E 's#</?loc>##g; s#^https?://[^/]+##'; }
for pfad in $(pfade '/ort/' | sort -R 2>/dev/null | head -5) $(pfade '/stein/' | sort -R 2>/dev/null | head -5) $(pfade '/stadtteil/' | head -1); do
    status 200 "$pfad" && bilder "$pfad"
done

# Falscher Slug → 301 auf die kanonische Adresse
stein=$(pfade '/stein/' | head -1)
if [[ -n "$stein" ]]; then
    id=$(echo "$stein" | sed -E 's#/stein/([0-9]+).*#\1#')
    status 301 "/stein/$id-falscher-slug"
    status 301 "/stein/$id"
fi

status 404 /gibt-es-nicht
status 404 /stein/999999999
status 404 /ort/999999999

# Nicht freigegebener Stein → 404 (nur gegen die lokale Website: die ID stammt aus der lokalen Datenbank,
# deren Freigabestand nicht zur Produktion passt)
if [[ "$BASIS" == *localhost* || "$BASIS" == *127.0.0.1* ]] && command -v mariadb >/dev/null 2>&1; then
    nicht_frei=$(mariadb Stolpersteine -N -e "SELECT id FROM stolpersteine WHERE status <> 'freigegeben' LIMIT 1" 2>/dev/null || true)
    if [[ -n "$nicht_frei" ]]; then
        status 404 "/stein/$nicht_frei"
        status 404 "/bild/stein/$nicht_frei/320"
    fi
fi

echo ""
if [[ $FEHLER -eq 0 ]]; then
    gruen "Alle $GEPRUEFT Prüfungen bestanden."
else
    rot "$FEHLER Fehler bei $GEPRUEFT Prüfungen."
    exit 1
fi
