<?php /** @var int $status */ ?>
<article class="textseite">
    <h1><?= $status === 404 ? 'Seite nicht gefunden' : 'Ein Fehler ist aufgetreten' ?></h1>
    <?php if ($status === 404): ?>
        <p>Diese Seite gibt es nicht (mehr), oder die Angaben werden gerade noch geprüft.</p>
    <?php else: ?>
        <p>Die Seite kann gerade nicht angezeigt werden. Bitte versuchen Sie es später noch einmal.</p>
    <?php endif; ?>
    <form class="grosse-suche" action="/suche" method="get" role="search">
        <label for="fehler-suche" class="visually-hidden">Suche</label>
        <input id="fehler-suche" type="search" name="q" placeholder="Name, Straße oder Stichwort">
        <button type="submit">Suchen</button>
    </form>
    <p><a href="/">Zur Startseite</a> · <a href="/personen">Alle Personen</a> · <a href="/karte">Karte</a></p>
</article>
