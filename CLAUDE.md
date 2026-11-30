# CLAUDE.md

## Projekt

Datenbank für sappdose.ch (SAPP, Arzneimittel in Schwangerschaft und
Stillzeit). Die Wirkstoffübersicht der SAPP (XLSX) wird mit Rust in SQLite
importiert. Lizenz GPL-3.0-or-later. Kunde: SAPP; die Webseite ist WordPress
auf WordPress.com (mit Hosting-Funktionen: Plugins, SFTP). Bezahlung der
Monographien (Paywall) später über rustpay (github.com/zdavatz/rustpay).

## Aufbau

- `src/main.rs`: CLI `sappdose` (import, diff, suche, json, versionen)
- `src/xlsx.rs`: XLSX lesen. Werte über calamine; gelbe Zellen (offene Punkte)
  und Hyperlinks selbst aus styles.xml und dem Tabellenblatt (quick-xml 0.37,
  nicht 0.42: dort sind Namen `&str` statt Bytes)
- `src/db.rs`: Schema, Import als neue Version, ATC-Aufteilung, Prüfdatum
  («MM.JJJJ» am Textende → `stand`), FTS5-Suche
- `src/bin/md2pdf.rs`: Markdown → PDF (genpdf 0.2, pulldown-cmark)
- `daten/`: XLSX-Dateien der SAPP (im Repository); `*.sqlite` und `*.json`
  werden erzeugt und nicht eingecheckt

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
