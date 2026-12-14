# Fremdschlüssel (A3)

**Stand:** 2026-12-13 · lokal umgesetzt und geprüft, Produktiv-Umstellung siehe unten.
Vorbereitung für das Abrechnungssystem: Finanzdaten brauchen referenzielle Integrität.

## Was

- **26 Fremdschlüssel**, alle `RESTRICT`: Ein Datensatz, auf den noch verwiesen wird, lässt sich nicht
  physisch löschen. FlyRes löscht ohnehin logisch über `is_deleted`. Physisch gelöscht werden nur
  App-Tokens und Flugzeugtyp-Anforderungen, auf die nichts verweist.

  | Tabelle | Verweise |
  |---|---|
  | Buchung | Mandant, Flugzeug, Flugplatz, Flugzweck, Inhaber, Fluglehrer, angelegt/geändert/storniert von |
  | Konto, Flugzeug, Flugzeugtyp, Lizenz, Notiz, Schulungszeit | jeweils Mandant |
  | Flugzeug | Flugzeugtyp |
  | Lizenz | Konto, Lizenztyp |
  | Rolle | Konto, Funktion |
  | Typ-Anforderung | Flugzeugtyp, Lizenztyp |
  | Schulungszeit | Fluglehrer, Typ |
  | Notiz | Ersteller |
  | App-Token | Konto |

  Bewusst ohne Fremdschlüssel bleiben `createdByUserID`/`changedByUserID` an Buchungen. Das sind
  Übergangsfelder, sie fallen mit B1 weg.
- **Datentypen angeglichen:** Alle IDs sind `INT`. Vorher waren Flugzeugtyp, Lizenztyp, Lizenz-ID
  sowie die Spalten in Rollen und Typ-Anforderungen `INT UNSIGNED`.
- **Waisen aufgelöst** (nichts gelöscht, nichts erfunden):
  - **Flugzeugtyp 3 „Dynamic WT9" und 7 „Skylane":** unter ihren ursprünglichen Nummern neu
    angelegt, mit Martin abgestimmt. Die UL-Anforderungen entsprechen der C42, dazu kommt jeweils der
    eigene ASW-Checkflug (Lizenztyp 24 bzw. 34 „Skyline"). Betrifft die inaktiven Flugzeuge
    D-MTNR und D-MBEH.
  - **Flugzeugtyp 5 und 9 sowie Flugzeug 14:** gelöschte Platzhalter. An Flugzeug 14 hängen
    82 Buchungen von 2012.
- **Code:**
  - Flugplatz `0` wird als „kein Flugplatz" (NULL) gespeichert (API). Sonst würde der Fremdschlüssel
    die Buchung ablehnen.
  - Die Mandantenübersicht zählt Nutzer und Flugzeuge **ohne** gelöschte. Vorher stand bei ASW
    „890 Nutzer · 18 Flugzeuge", tatsächlich sind es 316 bzw. 11.

## Skripte

1. `sql/2026-12-fremdschluessel-1-daten.sql`: Waisen auflösen, Flugplatz 0 → NULL
2. `sql/2026-12-fremdschluessel-2-schema.sql`: Typen angleichen und Fremdschlüssel anlegen
3. `sql/2026-12-fremdschluessel-3-pruefung.sql`: Waisen je Verweis und Anzahl Fremdschlüssel
   (nur lesend)

Alle Skripte sind wiederholbar. Reihenfolge: 3 → 1 → 2 → 3. Schritt 2 schlägt fehl, solange Waisen
existieren.

## Geprüft (lokal)

- Vorher: 82 + 4 Waisen. Nachher: 0. 26 Fremdschlüssel angelegt. Zweiter Lauf: alles
  übersprungen. `changedDate` aller Buchungen unverändert.
- Ungültige Verweise werden abgelehnt, ebenso das physische Löschen eines verwiesenen Flugzeugs
  oder Kontos.
- **Vergleich alt/neu** (`tools/vergleich`, alt = `5821fac` = Prod):
  - Schreibabläufe, Mail-Empfänger und Datensätze identisch.
  - Unterschiede gibt es nur bei: neue Flugzeugtypen (Flugzeuge, Formular, Lizenztypen-Nutzung),
    Mandantenübersicht (korrigierte Zahlen) und der Lizenz-Kopfzeile (`04ffd66`).

## Produktiv-Umstellung

1. Backup und Restore-Test
2. Prüf-Skript, dann Skript 1, dann Skript 2, dann Prüf-Skript
3. Upload: `src/Controller/Api/BookingController.php`, `src/Controller/ModernPreviewController.php`
   (dazu aus `04ffd66`: `templates/modern/licences.html.twig`, `public/images/css/modern.css`), danach
   `var/cache/prod` leeren

Die Datenbank-Schritte sind abwärtskompatibel: Der alte Code funktioniert mit den Fremdschlüsseln.
Einzige Ausnahme ist eine Buchung mit Flugplatz `0` über die PWA, solange der neue
`BookingController` noch nicht hochgeladen ist. Das ist unwahrscheinlich, weil die PWA 104 vorbelegt.
Den Upload deshalb trotzdem zügig nach Schritt 2 machen.

✅ **Auf Produktion umgestellt am 2026-12-13:**
- Backup 18:49: `flyres-prod-vor-fremdschluessel-2026-12-13_18-49.sql`, per Restore-Test geprüft.
- Waisen vorher 82 + 4, nachher 0. 26 Fremdschlüssel angelegt. Die `changedDate`-Prüfsumme der
  Buchungen ist unverändert.
- Upload (4 Dateien, inklusive Lizenz-Kopfzeile `04ffd66`) und `var/cache/prod` durch Martin. Das neue
  CSS ist live.

## Nachtrag: Doctrine-Doppelbeschreibung bereinigt (2026-12-13, `6192311`)

- `FRes_aircraftType2Licences` und `FRes_user2Functions` sind nur noch als Verknüpfung am Flugzeugtyp
  bzw. am Konto gemappt. Die eigenen Entities sind entfernt. Damit läuft
  `doctrine:schema:update --dump-sql` wieder.
- **Nur zum Ansehen verwenden.** Es zeigt 92 historische Abweichungen, darunter fälschlich als OneToOne
  gemappte Beziehungen, für die es UNIQUE-Indizes vorschlagen würde (siehe Warnung in `CLAUDE.md`).
  Mögliche spätere Aufräumrunde: OneToOne → ManyToOne korrigieren und Indizes im Mapping deklarieren.
- ✅ Am 2026-12-13 auf Produktion hochgeladen (reiner Code, keine DB-Änderung).

## Nachtrag: Mapping = Datenbank, Tests mit Datenbank (2026-12-14)

- `doctrine:schema:update --dump-sql` gegen die lokale Prod-Kopie meldet jetzt **nichts mehr**
  (vorher 92 Zeilen), und `doctrine:schema:validate` meldet Mapping und Datenbank beide OK.
- Falsche OneToOne-Beziehungen sind zu **ManyToOne** korrigiert: `FresUserlicences::$user`/`$licence`,
  `FresFIAvailability::$flightinstructor`/`$typ`, `FresNote::$user`. Zur Laufzeit ändert sich nichts.
  Doctrine schlägt aber keine UNIQUE-Indizes mehr vor (vorher: nur eine Lizenz je Pilot).
- Alle Indizes stehen als `#[ORM\Index]`/`#[ORM\UniqueConstraint]` an den Entities. Spaltendetails
  (Länge, NULL, Default, Kommentar, MEDIUMTEXT, CHAR, UNSIGNED) entsprechen der Datenbank.
- Fremdschlüssel auf einfachen ID-Spalten (clientid, aircraftID …): `src/Doctrine/SchemaForeignKeys.php`.
  Der Listener wirkt nur in Doctrines Schema-Werkzeugen und gleicht auch automatisch erzeugte
  Index-Namen an (Hash über den klein geschriebenen Tabellennamen).
- `getbookingmails`, `getlicencemails`, `FIAllwaysAvailable`: TINYINT(1) in der DB, im Code aber
  0/1-Zahlen. Dafür gibt es den eigenen Typ `tinyint_int` (`src/Doctrine/TinyIntType.php`). PHP liefert
  weiter int, nicht bool.
- `FRes_function.function` ist ein reserviertes Wort und wird jetzt gequotet. Vorher scheiterte jedes
  INSERT/UPDATE über Doctrine. Auf Produktion fiel das nicht auf, weil Rollen nie über Doctrine angelegt
  werden.
- In der DB erlaubt, aber fachlich fragwürdig (nur dokumentiert, nicht geändert):
  `FRes_accounts.clientid` ist NULL-fähig, `FRes_function.role` ebenfalls.
- Deploy: reiner Code, **keine DB-Änderung**. Hochzuladen sind `src/Entity/*`, `src/Doctrine/*`,
  `src/Entities/Airfields.php`, `config/packages/doctrine.yaml` und `config/bundles.php`, danach
  `var/cache/prod` leeren. Die Test-Pakete (`dama/doctrine-test-bundle`, `browser-kit`, `css-selector`)
  sind nur `require-dev` und werden auf Produktion nicht gebraucht. `bundles.php` lädt DAMA nur im
  Test-Modus.
