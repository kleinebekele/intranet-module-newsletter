/*
 * Öffentliche Newsletter-Ausgaben als Tabelle auf einer fremden Seite.
 *
 *   <div id="newsletter-archiv" data-anzahl="10"></div>
 *   <script src="https://INTRANET/newsletter-archiv/einbinden" defer></script>
 *
 * Schrift und Linkfarbe kommen von der Seite. Texte werden nur per textContent gesetzt.
 */
(function () {
    'use strict';

    var skript = document.currentScript;
    if (!skript) return;
    var basis = skript.src.replace(/\/einbinden.*$/, '');

    function el(name, text, klasse) {
        var e = document.createElement(name);
        if (text) e.textContent = text;
        if (klasse) e.className = klasse;
        return e;
    }

    function link(text, href) {
        var a = el('a', text);
        a.href = href;
        a.target = '_blank';
        a.rel = 'noopener';
        return a;
    }

    function stil() {
        var s = el('style');
        s.textContent =
            '.nla-tab{width:100%;border-collapse:collapse;border:0;margin:0}' +
            '.nla-tab td{padding:6px 4px;border:0;border-top:1px solid #e5e5e5;vertical-align:middle;text-align:left;background:none}' +
            '.nla-tab td.nla-links{text-align:right;white-space:nowrap}' +
            '.nla-zeit{margin-left:8px;color:#666;font-size:.9em}' +
            '@media(max-width:600px){.nla-zeit{display:block;margin-left:0}}';
        document.head.appendChild(s);
    }

    function zeichnen(ziel, ausgaben) {
        ziel.textContent = '';
        if (!ausgaben.length) {
            ziel.appendChild(el('p', 'Zurzeit ist keine Ausgabe veröffentlicht.'));
            return;
        }
        var tabelle = el('table', '', 'nla-tab');
        var koerper = el('tbody');
        ausgaben.forEach(function (a) {
            var url = basis + '/' + a.id;
            var zeile = el('tr');
            var name = el('td');
            name.appendChild(link(a.titel, url));
            if (a.datum) name.appendChild(el('span', a.datum, 'nla-zeit'));
            var links = el('td', '', 'nla-links');
            links.appendChild(link('Ansehen', url));
            zeile.appendChild(name);
            zeile.appendChild(links);
            koerper.appendChild(zeile);
        });
        tabelle.appendChild(koerper);
        ziel.appendChild(tabelle);
    }

    function start() {
        var ziel = document.getElementById('newsletter-archiv');
        if (!ziel) {
            ziel = el('div');
            skript.parentNode.insertBefore(ziel, skript.nextSibling);
        }
        stil();
        var anzahl = parseInt(ziel.getAttribute('data-anzahl') || '10', 10) || 10;
        fetch(basis + '/liste?anzahl=' + anzahl)
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
            .then(function (d) { zeichnen(ziel, d.ausgaben); })
            .catch(function () {
                ziel.textContent = 'Die Ausgaben sind gerade nicht erreichbar. Bitte später noch einmal versuchen.';
            });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
