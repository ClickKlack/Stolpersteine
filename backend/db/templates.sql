-- =============================================================================
-- templates.sql – Standard-Templates (Seed)
--
-- Idempotent: INSERT IGNORE überspringt bereits vorhandene Einträge.
-- =============================================================================

INSERT IGNORE INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_am, erstellt_von, geaendert_am, geaendert_von)
VALUES

-- ── Wikipedia: Seiten-Template ───────────────────────────────────────────────
('seite', 1, 'wikipedia',
'Die \'\'\'[[SEITE.STOLPERSTEINE_WIKIPEDIA]]\'\'\' enthält die [[Stolpersteine]] im [[Magdeburg]]er Stadtteil [[SEITE.STADTTEIL_WIKIPEDIA_LINK]], die an das Schicksal der Menschen erinnern, die im Nationalsozialismus ermordet, deportiert, vertrieben oder in den Suizid getrieben wurden.<ref>{{Internetquelle | url=https://www.magdeburg.de/Start/B%c3%bcrger-Stadt/Stadt/Ehrungen-Preise/Stolpersteine/index.php?La=1&NavID=37.701&object=tx,698.5844.1&kat=&kuo=1&sub=0 | titel=Verlegte Stolpersteine | hrsg=Stadt Magdeburg | abruf=2019-07-22}}</ref> Die Tabelle erfasst insgesamt [[SEITE.ANZAHL_STOLPERSTEINE]][[WENN_MEHRERE]] und ist teilweise sortierbar; die Grundsortierung erfolgt alphabetisch nach dem Familiennamen[[/WENN_MEHRERE]].

{{Stolpersteinliste Tabellenkopf}}
[[SEITE.ZEILEN]]
|}

[[SEITE.WEBLINKS]]== Einzelnachweise ==
<references />

{{Hinweis Seiten-Koordinaten}}

{{Navigationsleiste Stolpersteine Magdeburg}}

[[Kategorie:Liste (Stolpersteine in Magdeburg)|[[SEITE.STADTTEIL]]]]
[[Kategorie:Wikipedia:Liste|Stolpersteine Magdeburg [[SEITE.STADTTEIL]]]]',
1, NOW(), 'system', NOW(), 'system'),

-- ── Wikipedia: Zeilen-Template ───────────────────────────────────────────────
('zeile', 1, 'wikipedia',
'{{Stolpersteinliste Tabellenzeile |
Bild         = [[STEIN.WIKIMEDIA_COMMONS]] |
Inschrift    = [[STEIN.INSCHRIFT_BR]] |
NS           = [[STEIN.LAT]] |
EW           = [[STEIN.LON]] |
Region       = DE-ST |
Name         = [[PERSON.NACHNAME]] |
NameTitel    = [[PERSON.TITEL]] |
NameArtikel  = [[PERSON.WIKIPEDIA_NAME]] |
Vorname      = [[PERSON.VORNAME]] |
Ort          = [[ORT.ADRESSE_WIKIPEDIA]] |
Verlegedatum = [[STEIN.VERLEGEDATUM]] |
Anmerkungen  = [[PERSON.BIOGRAFIE_LANG]]
}}',
1, NOW(), 'system', NOW(), 'system'),

-- ── Wikipedia: Übersichtsseite der Stadt mit Personenregister ───────────────
('uebersicht', 1, 'wikipedia',
'[[Datei:Stolpersteine Magdeburg Blumenfeld.jpg|mini|hochkant=1.4|Stolpersteine Familie Blumenfeld]]
Die \'\'\'Liste der Stolpersteine in Magdeburg\'\'\' enthält die Namen von Opfern des [[Nationalsozialismus]], an die ein [[Stolpersteine|Stolperstein]] in der Stadt [[Magdeburg]] erinnert. Die Liste ist in die Stadtteile aufgeteilt und alphabetisch nach Familienname geordnet. Die Adresse gibt die Lage der Stolpersteine an.

1928 gab es 3200 Juden in Magdeburg. Während der [[Zeit des Nationalsozialismus|NS-Zeit]] wurden 1521 von ihnen ermordet, darunter 287 Kinder.
Auch unter den [[Roma]] und [[Sinti]], den [[Nationalsozialistische Rassenhygiene|Behinderten]], den [[Homosexualität in der Zeit des Nationalsozialismus|Homosexuellen]], den [[Zeugen Jehovas in der Zeit des Nationalsozialismus|Zeugen Jehovas]], den [[NS-Zwangsarbeit|Zwangsarbeitern]], den [[Kriegsgefangene des Zweiten Weltkrieges|Kriegsgefangenen]], den [[KZ-Häftling]]en und den [[Widerstand gegen den Nationalsozialismus|Widerstandskämpfern]] gab es hunderte Opfer.

Der erste Stolperstein wurde in Magdeburg am 18.&nbsp;März 2007 zum Gedenken an den Magdeburger Bürgermeister [[Herbert Goldschmidt]] gesetzt. Bis zum September 2017 war die Anzahl der in Magdeburg verlegten Stolpersteine auf 497 angestiegen, im Jahr 2021 überschritt sie die 600.<ref>\'\'Neue Stolpersteine werden verlegt.\'\' In [[Glaube und Heimat (Zeitung)|Glaube und Heimat]] vom 31. Oktober 2021, S. 7.</ref> Anfang April 2025 wurde der 800. Stolperstein verlegt.<ref>[https://www.magdeburg.de/B%C3%BCrger-Stadt/Aktuelles-Presse/Pressemeldungen/Gedenken-an-NS-Opfer-Verlegung-des-800-Stolpersteins-in-Magdeburg.php?object=tx,698.6.1&ModID=7&FID=698.43277.1&NavID=698.1153&La=1&kat=698.518&max=10 \'\'Gedenken an NS-Opfer: Verlegung des 800. Stolpersteins in Magdeburg\'\']. In: magdeburg.de. 31. März 2025, abgerufen am 15. April 2025.</ref> Über das Leben und Schicksal der Opfer wurden Dokumentationen angelegt, die in einem Gedenkbuch im [[Eike von Repgow|Eike-von-Repgow-Saal]] des Magdeburger Rathauses aufbewahrt werden. Sie sind online als PDF-Dateien zugänglich.<ref>{{Internetquelle | url=https://www.magdeburg.de/Start/B%c3%bcrger-Stadt/Stadt/Ehrungen-Preise/Stolpersteine/index.php?La=1&NavID=37.701&object=tx,698.5844.1&kat=&kuo=1&sub=0 | titel=Verlegte Stolpersteine | hrsg=Stadt Magdeburg | abruf=2019-07-22}}</ref> Die folgende Liste wurde dieser Dokumentation entnommen. Dabei wird unter Anmerkungen auf die jeweilige Biografie verlinkt.<ref name="Kulturbüro">https://www.magdeburg.de/stolpersteine</ref> In der Dokumentation werden auch vereinzelt Schicksale von Personen beschrieben, für die kein Stolperstein gelegt wurde, so z.&nbsp;B. von Klara Klemm<ref>{{Internetquelle | url=http://www.magdeburg.de/PDF/Klemm_Klara.PDF?ObjSvrID=37&ObjID=16402&ObjLa=1&Ext=PDF&WTR=1&_ts= | titel=Wir erinnern an Klara Klemm | hrsg=Stadt Magdeburg | format=PDF | abruf=2019-07-22}}</ref> und Franz Otto Seligsohn<ref>{{Internetquelle|url=https://www.magdeburg.de/PDF/Seligsohn_Dr_Franz_Otto.PDF?ObjSvrID=37&ObjID=10828&ObjLa=1&Ext=PDF&WTR=1&_ts=|titel=Wir erinnern an Dr. Franz Otto Seligsohn|hrsg=magdeburg.de|abruf=2024-06-23}}</ref>.

Am 26. September 2025 wurden 30 weitere Steine verlegt, sodass deren Gesamtanzahl auf 830 stieg. Es war die 45. Verlegung in der Stadt.<ref>{{Internetquelle|url=https://www.magdeburg.de/index.php?ModID=7&FID=698.49040.1&object=tx%7C698.49040.1|titel=45. Verlegung am 26. September: 30 weitere Stolpersteine|hrsg=magdeburg.de|abruf=2025-11-14}}</ref><ref>Thorsten Kessler: \'\'Die Nachkommen mahnen.\'\' In [[Glaube und Heimat (Zeitung)|Glaube und Heimat]] vom 12. Oktober 2025, S. 11.</ref>

Für die Gestaltung der Steine zeichnet der Magdeburger Diplom-Designer Ernst Albrecht Fiedler verantwortlich.<ref>{{Internetquelle|url=https://www.magdeburg.de/PDF/Namensverzeichnis_Stolpersteine_2024.PDF?ObjSvrID=698&ObjID=20355&ObjLa=1&Ext=PDF&WTR=1&_ts=1713359253|titel=Stolpersteine für die Stadt Magdeburg|hrsg=magdeburg.de|abruf=2024-06-23}}</ref>

{| class="wikitable sortable"
|-
! Stadtteil
! verlegte Steine
! Erinnerungen ohne Stein
[[UEBERSICHT.STADTTEIL_ZEILEN]]
|-
! Summe
! [[UEBERSICHT.ANZAHL_STEINE]]
! [[UEBERSICHT.ANZAHL_OHNE_STEIN]]
|}

== Personen von A bis Z ==
Das Verzeichnis enthält die [[UEBERSICHT.ANZAHL_PERSONEN]] Personen aus den Stadtteillisten. Ein Klick auf den Namen führt zum Eintrag in der jeweiligen Liste.

[[UEBERSICHT.REGISTER_NAVIGATION]]

[[UEBERSICHT.REGISTER]]

== Weblinks ==
{{commonscat|Stolpersteine in Magdeburg}}
* [https://www.magdeburger-chronist.de/md-chronik/stolperst.html In Magdeburg verlegte Stolpersteine]
* [https://www.magdeburg.de/stolpersteine Stolpersteine in Magdeburg]
* [http://www.sachsen-anhalt-wiki.de/index.php/Stolpersteine_in_Magdeburg Sachsen-Anhalt-Wiki Stolpersteine]
* [https://www.stolpersteine.eu stolpersteine.eu]
* [http://db.yadvashem.org/names/search.html?language=en yadvashem.org]
* [http://www.bundesarchiv.de/gedenkbuch/directory.html.de Gedenkbuch – Opfer der Verfolgung der Juden unter der nationalsozialistischen Gewaltherrschaft in Deutschland 1933-1945]
* [https://www.ok-magdeburg.de/sendungen/stolpersteine-in-magdeburg/ Stolpersteine in Magdeburg] im Offenen Kanal Magdeburg

== Einzelnachweise ==
<references />

{{Navigationsleiste Stolpersteine in Sachsen-Anhalt}}
{{Navigationsleiste Stolpersteine Magdeburg}}

{{Hinweis Seiten-Koordinaten}}

[[Kategorie:Liste (Stolpersteine in Magdeburg)| ]]',
1, NOW(), 'system', NOW(), 'system'),

('uebersicht_zeile', 1, 'wikipedia',
'|-
| [[STADTTEIL.LINK]]
| [[STADTTEIL.ANZAHL_STEINE]]
| [[STADTTEIL.ANZAHL_OHNE_STEIN]]',
1, NOW(), 'system', NOW(), 'system'),

('register_abschnitt', 1, 'wikipedia',
'=== [[REGISTER.BUCHSTABE]] ===
<div style="column-width:20em;">
[[REGISTER.EINTRAEGE]]
</div>',
1, NOW(), 'system', NOW(), 'system'),

('register_eintrag', 1, 'wikipedia',
'* [[REGISTER.LINK]] ([[STADTTEIL.NAME]])',
1, NOW(), 'system', NOW(), 'system'),

-- ── OSM: Abfrage-Template ────────────────────────────────────────────────────
('abfrage', 1, 'osm',
'[out:json][timeout:60];
area[name="[[STADT.NAME]]"][admin_level]->.a;
node(area.a)["memorial"="stolperstein"];
out meta;',
1, NOW(), 'system', NOW(), 'system'),

-- ── OSM: Tag-Mapping-Template ────────────────────────────────────────────────
('tags', 1, 'osm',
'{
  "historic": "memorial",
  "memorial": "stolperstein",
  "name": "[[PERSON.NAME_OSM]]",
  "sorting_name": "[[PERSON.SORTIERNAME]]",
  "inscription": "[[STEIN.INSCHRIFT_OSM]]",
  "person:date_of_birth": "[[PERSON.GEBURTSDATUM_ISO]]",
  "person:date_of_death": "[[PERSON.STERBEDATUM_ISO]]",
  "start_date": "[[STEIN.VERLEGEDATUM_ISO]]",
  "wikidata": "[[STEIN.WIKIDATA_ID]]",
  "subject:wikidata": "[[PERSON.WIKIDATA_ID]]",
  "image": "[[STEIN.WIKIMEDIA_COMMONS_URL]]",
  "wikimedia_commons": "File:[[STEIN.WIKIMEDIA_COMMONS]]",
  "memorial:addr": "[[ORT.ADRESSE_KURZ]]",
  "object:street": "[[ORT.STRASSE]]",
  "object:housenumber": "[[ORT.HAUSNUMMER]]",
  "object:postcode": "[[ORT.PLZ]]",
  "object:suburb": "[[ORT.STADTTEIL]]",
  "object:city": "[[ORT.STADT]]",
  "object:country": "DE",
  "network": "Stolpersteine [[ORT.STADT]]",
  "website": "[[DOK.URL]]"
}',
1, NOW(), 'system', NOW(), 'system');
