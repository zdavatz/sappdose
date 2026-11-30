# CLAUDE.md

## Projekt

Datenbank für sappdose.ch (SAPP, Arzneimittel in Schwangerschaft und
Stillzeit). Die Wirkstoffübersicht der SAPP (XLSX) wird mit Rust in SQLite
importiert. Lizenz GPL-3.0-or-later. Kunde: SAPP; die Webseite ist WordPress
auf WordPress.com (mit Hosting-Funktionen: Plugins, SFTP). Bezahlung der
Monographien (Paywall) später über rustpay (github.com/zdavatz/rustpay).

## Betrieb (Stand 30.11.2026)

- Datenfluss: SAPP schickt XLSX an ywesee → aus jeder neuen XLSX eine neue
  `sappdose.sqlite` → ywesee lädt sie per SSH/SFTP auf sappdose.ch. Kein
  Bericht- oder Freigabeschritt, kein Upload-Formular und kein Import auf der
  Webseite. Für den Inhalt der XLSX ist die SAPP verantwortlich.
- Das WordPress-Plugin liest die SQLite-Datei nur. Braucht PHP `pdo_sqlite`
  mit FTS5; auf sappdose.ch noch **nicht geprüft**. Ersatz: JSON (`sappdose
  json`) zusätzlich hochladen.
- sappdose.ch: WordPress.com «Atomic» (Hosting-Funktionen), PHP 8.3. SSH ist
  im Plan enthalten, aber ausgeschaltet; es gibt noch keinen SFTP/SSH-Benutzer.
  Die SAPP muss ywesee den Zugang einrichten. Nichts an der Live-Seite ändern
  ohne Zustimmung.
- 30.11.2026: Vorschlag (PDF) an die SAPP gesendet, danach der öffentliche
  SSH-Schlüssel (`~/.ssh/id_ed25519.pub`, SHA256:EC62LTwtpY7ay8Ovacsbx56MEDYGKTv4qdaHqG7Crhs).
  Die SAPP hinterlegt ihn und schaltet SSH ein, oder sie schickt Benutzername
  und Passwort, damit ywesee es selbst einrichtet. Antwort steht aus.
- Bezahlung über rustpay mit QR-Rechnung im Namen der SAPP. Zahlungen gibt
  immer die SAPP frei. TWINT nur, wenn die SAPP sich selbst bei TWINT als
  Geschäftskunde anmeldet.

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
