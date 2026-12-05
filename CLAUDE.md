# CLAUDE.md

## Projekt

Datenbank für sappdose.ch (SAPP, Arzneimittel in Schwangerschaft und
Stillzeit). Die Wirkstoffübersicht der SAPP (XLSX) wird mit Rust in SQLite
importiert. Lizenz GPL-3.0-or-later. Kunde: SAPP; die Webseite ist WordPress
auf WordPress.com (mit Hosting-Funktionen: Plugins, SFTP). Bezahlung der
Monographien (Paywall) später über rustpay (github.com/zdavatz/rustpay).

## Betrieb (Stand 05.12.2026)

- Datenfluss: SAPP schickt XLSX an ywesee → aus jeder neuen XLSX eine neue
  `sappdose.sqlite` → ywesee lädt sie per SSH/SFTP auf sappdose.ch. Kein
  Bericht- oder Freigabeschritt, kein Upload-Formular und kein Import auf der
  Webseite. Für den Inhalt der XLSX ist die SAPP verantwortlich.
- Das WordPress-Plugin liest die SQLite-Datei nur, über PHP `pdo_sqlite`.
  Geprüft am 05.12.2026 per SSH: PHP 8.3.37 mit `pdo_sqlite` und `sqlite3`,
  SQLite 3.46.1, FTS5 funktioniert. Das JSON (`sappdose json`) braucht es
  dafür nicht.
- sappdose.ch: WordPress.com «Atomic» (Hosting-Funktionen), PHP 8.3. SSH ist
  an (`ssh sappdose.wordpress.com@ssh.wp.com`, mit `~/.ssh/id_ed25519`, seit
  05.12.2026). Nichts an der Live-Seite ändern ohne Zustimmung.
- Live seit 05.12.2026: Plugin in `/srv/htdocs/wp-content/plugins/sappdose`
  (aktiv), Datenbank `/srv/htdocs/.sappdose/sappdose.sqlite`. Verzeichnisse
  mit Punkt liefert nginx nicht aus (403); `wp-content/…` wäre öffentlich
  herunterladbar, `~` sieht das Web-PHP nicht. Testseite «SAPPdose Test»
  (ID 1048, `/sappdose-test/`) ist passwortgeschützt, nicht im Menü.
  Hochladen: `rsync -a --delete wordpress/sappdose/
  sappdose.wordpress.com@ssh.wp.com:/srv/htdocs/wp-content/plugins/sappdose/`;
  Datenbank als `.neu` hochladen, dann `mv`.
- Fachinformation verlinken: Die XLSX hat keine Swissmedic-Nummern, nur
  ATC. Am 05.12.2026 der SAPP vorgeschlagen: (1) über ATC zur Präparateliste
  (`https://amiko.oddb.org/?atc_query=<ATC>` oder ch.oddb.org), (2) Spalte
  «Swissmedic-Nr.» in der XLSX → Direktlink
  `https://amiko.oddb.org/de/fi/gtin/<GTIN>`; GTIN über
  `https://amiko.oddb.org/regnr?lang=de&regnr=<Nr>` (packinfos). Antwort
  steht aus, noch nichts eingebaut.
- Offene Fragen an die SAPP (Mail 05.12.2026): Auftrag, frei sichtbare
  Empfehlungsspalte («Empfehlung für SAPPdose» ist bei 183 von 255 Zeilen
  «keine»), gelbe Einträge, TWINT-Konto, IBAN für die QR-Rechnung.
- 30.11.2026: Vorschlag (PDF) an die SAPP gesendet, danach der öffentliche
  SSH-Schlüssel (`~/.ssh/id_ed25519.pub`, SHA256:EC62LTwtpY7ay8Ovacsbx56MEDYGKTv4qdaHqG7Crhs).
  Am 05.12.2026 hat die SAPP ihn an die Seite gehängt; der Zugang funktioniert.
- Kasse (06.12.2026): rustpay läuft nicht auf WordPress.com (kein eigener
  Server), darum derselbe Ablauf in PHP im Plugin. Erst lokal gebaut und
  getestet, noch nicht auf sappdose.ch; live erst mit echter IBAN der SAPP und
  Zustimmung.
- Bezahlung mit QR-Rechnung im Namen der SAPP (Ablauf wie rustpay). Zahlungen gibt
  immer die SAPP frei. TWINT nur, wenn die SAPP sich selbst bei TWINT als
  Geschäftskunde anmeldet.

## Aufbau

- `src/main.rs`: CLI `sappdose` (import, diff, suche, json, versionen)
- `src/xlsx.rs`: XLSX lesen. Werte über calamine; gelbe Zellen (offene Punkte)
  und Hyperlinks selbst aus styles.xml und dem Tabellenblatt (quick-xml 0.37,
  nicht 0.42: dort sind Namen `&str` statt Bytes)
- `src/db.rs`: Schema, Import als neue Version, ATC-Aufteilung, Prüfdatum
  («MM.JJJJ» am Textende → `stand`), FTS5-Suche
- `wordpress/sappdose/`: WordPress-Plugin (PHP), liest `sappdose.sqlite` nur
  (PDO, read-only), Shortcode `[sappdose]`, REST `sappdose/v1/suche`. Lokal
  testen: PHP gibt es nur in `~/roots/debian` (`debian php …`, Pfade unter
  /tmp mit `DEBIAN_MAP` einblenden)
- `wordpress/sappdose/includes/kasse/`: Kasse (rustpay in PHP): QR-Code,
  PDF, QR-Rechnung, Bestellungen (`$wpdb`), Seiten, REST, Admin «SAPPdose
  Kasse». Tests: `debian php wordpress/tests/kasse-test.php`. Konfiguration
  `.sappdose/kasse.json` (Vorlage `wordpress/kasse.json.beispiel`)
- `src/bin/md2pdf.rs`: Markdown → PDF (genpdf 0.2, pulldown-cmark)
- `daten/`: XLSX-Dateien der SAPP (im Repository); `*.sqlite` und `*.json`
  werden erzeugt und nicht eingecheckt
- `md2pdf`: `<!-- seitenumbruch -->` erzwingt eine neue Seite; Tabellen mit
  eigenem `CellDecorator` (`Rahmen`), weil genpdfs FrameCellDecorator am
  Seitenumbruch Linienstummel zeichnet

## Regeln

- Spalten werden über die Überschrift zugeordnet (`Feld::aus_ueberschrift`),
  nie über die Position. Neue Überschriften dort und im Test `ueberschriften`
  ergänzen.
- Jeder Import ist eine neue Version; nichts wird überschrieben (Audit Trail).
- `VORSCHLAG.md`/`.pdf` (Offerte an die SAPP, mit Namen) bleiben lokal und
  ausserhalb von git.
- Bezeichner und Meldungen auf Deutsch, wie in rustpay.

## Bauen und prüfen

```bash
cargo build --release && cargo test --release
./target/release/sappdose --db daten/sappdose.sqlite import daten/SAPPdose_Wirkstoffübersicht_20261124.xlsx
```
