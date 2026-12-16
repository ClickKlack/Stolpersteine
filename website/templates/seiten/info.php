<?php
/** @var string $seite @var ?string $html @var ?array $statistik */
use Stolpersteine\Website\Konfig;
?>
<article class="textseite">
    <h1><?= e($titel) ?></h1>
    <?php if ($html !== null): ?>
        <?= $html /* von der Verwaltung gepflegtes HTML (Konfiguration, nur Admins) */ ?>
    <?php elseif ($seite === 'ueber'): ?>
        <p>Stolpersteine sind ein Kunstprojekt von Gunter Demnig. Kleine Messingtafeln im Gehweg erinnern an Menschen,
           die in der Zeit des Nationalsozialismus verfolgt, vertrieben, deportiert oder ermordet wurden – vor dem Haus, in dem sie zuletzt frei gewohnt haben.</p>
        <?php if ($statistik): ?>
            <p>Diese Webseite dokumentiert <?= mz($statistik['steine'], 'Stolperstein', 'Stolpersteine') ?><?= $statistik['schwellen'] > 0 ? ' und ' . mz($statistik['schwellen'], 'Stolperschwelle', 'Stolperschwellen') : '' ?> an <?= mz($statistik['verlegeorte'], 'Ort', 'Orten') ?>
               in <?= e(Konfig::stadt()) ?>. Zu jedem Stein gibt es eine eigene Seite mit Inschrift, Lebensdaten und – wo vorhanden – einem Link zur ausführlichen Biografie.</p>
        <?php endif; ?>
        <p>Hinweise auf Fehler und Ergänzungen nehme ich gern entgegen: <a href="/hinweis">Hinweis senden</a>.</p>
    <?php else: ?>
        <p class="gedaempft">Dieser Text wird gerade vorbereitet.</p>
    <?php endif; ?>
    <?php if ($seite === 'datenschutz'): ?>
        <h2>Kurz zusammengefasst</h2>
        <ul>
            <li>Diese Webseite setzt keine Cookies und verwendet keine Analyse- oder Werbedienste.</li>
            <li>Schriften, Skripte und Bilder werden von diesem Server geladen. Fotos von Wikimedia Commons werden hier zwischengespeichert.</li>
            <li>Kartenausschnitte werden von den Servern der OpenStreetMap Foundation geladen; dabei wird Ihre IP-Adresse an diese übermittelt.</li>
            <li>„In meiner Nähe“ fragt Ihren Standort nur nach Ihrer Zustimmung ab; er wird nicht gespeichert.</li>
            <li>Mit dem Hinweisformular übermittelte Angaben werden nur zur Bearbeitung des Hinweises gespeichert.</li>
        </ul>
    <?php endif; ?>
</article>
