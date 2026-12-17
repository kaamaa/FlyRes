/*
 * Sortieren per Spaltenkopf für Tabellen mit class="fr-sortable" (nur Anzeige im Browser, nichts wird gespeichert).
 * Klick auf einen Kopf sortiert aufsteigend, nochmal absteigend. Erkennt deutsche Zahlen (1.234,56), Daten (31.12.2026)
 * und Text (deutsche Reihenfolge). Eigener Sortierwert per data-sort an der Zelle; Köpfe mit data-nosort und Zeilen mit
 * data-fixed (z. B. „neue Position") bleiben, wo sie sind.
 */
(function () {
    'use strict';

    /** Liefert den Sortierwert einer Zelle: Zahl, Datum (als Zahl) oder Text. */
    function value(cell) {
        if (!cell) { return ''; }
        var raw = cell.hasAttribute('data-sort') ? cell.getAttribute('data-sort') : cell.textContent;
        var t = raw.replace(/\s+/g, ' ').trim();
        var d = t.match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})/);
        if (d) { return Number(d[3] + d[2].padStart(2, '0') + d[1].padStart(2, '0')); }
        var n = t.replace(/[€%]|EUR/g, '').trim();
        if (/^-?[\d.]+(,\d+)?$/.test(n) && /\d/.test(n)) { return Number(n.replace(/\./g, '').replace(',', '.')); }
        return t.toLowerCase();
    }

    /** Vergleicht zwei Werte: Zahlen vor Text, leere immer ans Ende. */
    function compare(a, b) {
        if (a === '' || b === '') { return a === b ? 0 : (a === '' ? 1 : -1); }
        if (typeof a === 'number' && typeof b === 'number') { return a - b; }
        return String(a).localeCompare(String(b), 'de', { numeric: true });
    }

    /** Sortiert die Tabelle nach Spalte idx in Richtung dir (1 auf, -1 ab). */
    function sortTable(table, idx, dir) {
        var body = table.tBodies[0];
        if (!body) { return; }
        var rows = Array.prototype.slice.call(body.rows);
        var fixed = rows.filter(function (r) { return r.hasAttribute('data-fixed'); });
        var movable = rows.filter(function (r) { return !r.hasAttribute('data-fixed'); });
        movable.forEach(function (r, i) { r._frOrder = i; });
        movable.sort(function (x, y) {
            var a = value(x.cells[idx]), b = value(y.cells[idx]);
            if (a === '' || b === '') { return compare(a, b) || x._frOrder - y._frOrder; }
            return dir * compare(a, b) || x._frOrder - y._frOrder;
        });
        movable.concat(fixed).forEach(function (r) { body.appendChild(r); });
    }

    /** Macht die Köpfe einer Tabelle klickbar (mit Pfeil und aria-sort). */
    function init(table) {
        var head = table.tHead && table.tHead.rows[0];
        if (!head) { return; }
        Array.prototype.forEach.call(head.cells, function (th, idx) {
            if (th.hasAttribute('data-nosort') || th.querySelector('input,button,select') || th.textContent.trim() === '') { return; }
            th.classList.add('fr-sorth');
            th.tabIndex = 0;
            th.title = 'Nach „' + th.textContent.trim() + '" sortieren';
            var go = function () {
                var dir = th.getAttribute('aria-sort') === 'ascending' ? -1 : 1;
                Array.prototype.forEach.call(head.cells, function (o) { o.removeAttribute('aria-sort'); });
                th.setAttribute('aria-sort', dir === 1 ? 'ascending' : 'descending');
                sortTable(table, idx, dir);
            };
            th.addEventListener('click', go);
            th.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
        });
    }

    /** Alle sortierbaren Tabellen der Seite vorbereiten. */
    function start() {
        Array.prototype.forEach.call(document.querySelectorAll('table.fr-sortable'), init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
