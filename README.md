# sappdose

Datenbank für [sappdose.ch](https://sappdose.ch) – Arzneimittelinformationen
für Schwangere und Stillende der Schweizerischen Akademie für Perinatale
Pharmakologie (SAPP).

`sappdose` liest die Wirkstoffübersicht der SAPP (XLSX) und schreibt sie in
eine SQLite-Datenbank. Jeder Import ist eine eigene Version; ältere Versionen
bleiben erhalten, Änderungen lassen sich vergleichen (Versionierung und Audit
Trail gemäss URS Kap. 6 und 10).

## Bauen

```bash
cargo build --release
cargo test --release
```

## Gebrauch

```bash
# prüfen: Spaltenzuordnung, gelb markierte Zellen, fehlende Spalten
sappdose import --pruefen SAPPdose_Wirkstoffübersicht_20261205.xlsx

# als neue Version importieren
sappdose --db sappdose.sqlite import SAPPdose_Wirkstoffübersicht_20261205.xlsx \
    --von "Vorname Name" --kommentar "Stand 24.11.2026"

sappdose --db sappdose.sqlite versionen       # alle Versionen
sappdose --db sappdose.sqlite diff            # letzte gegen vorletzte Version
sappdose --db sappdose.sqlite diff 3 5        # zwei bestimmte Versionen
sappdose --db sappdose.sqlite suche parac     # Präfixsuche wie auf der Webseite
sappdose --db sappdose.sqlite json -o sappdose.json   # Export als JSON
```

Dieselbe Datei zweimal zu importieren wird abgewiesen (SHA-256), ausser mit
`--erzwingen`.

## Betrieb

Die Datenbank entsteht bei ywesee, nicht auf der Webseite:

1. Die SAPP schickt eine neue XLSX-Datei an ywesee. Für den Inhalt ist die
   SAPP verantwortlich; ywesee übernimmt die Datei so, wie sie ist.
2. ywesee erstellt daraus mit `sappdose import` eine neue SQLite-Datei.
3. ywesee lädt `sappdose.sqlite` per SSH/SFTP direkt auf sappdose.ch
   (WordPress.com, Host `ssh.wp.com`); sie ersetzt die bisherige.
4. Das WordPress-Plugin liest die SQLite-Datei nur, über PHP `pdo_sqlite`.
   Auf sappdose.ch geprüft: PHP 8.3, SQLite 3.46.1 mit FTS5. Für die
   Datenbank gibt es auf der Webseite weder Upload noch Import.

## WordPress-Plugin

Im Ordner `wordpress/sappdose/`, Beschreibung in [wordpress/README.md](wordpress/README.md).
Shortcode `[sappdose]`: Suche mit Vorschlägen und Wirkstoffseite mit
Dosierungstabelle und Link zu den Präparaten in AmiKo. Öffentlich auf
https://sappdose.ch/wirkstoffdosierungen/. Vor der Suche und auf der
Startseite (`[sappdose_disclaimer]`) steht ein Disclaimer zum Ankreuzen.
Dazu die Kasse gegen Schweizer QR-Rechnung (Ablauf wie
[rustpay](https://github.com/zdavatz/rustpay), in PHP): Zugang zu allen
SAPP-Monographien für 1 Person und ein Jahr. Die Positionen «Institution»
und «SQLite-Datenbank» sind eingebaut, aber vorerst ausgeblendet. Unter den
Wirkstoff-Beiträgen steht ein Kasten mit Link zur Kaufseite. Kaufseite:
https://sappdose.ch/monographien/, noch im Testbetrieb mit einem Testkonto.

- Nach der Bestellung eine persönliche Bestellseite: Rechnung, Stand, nach
  der Zahlung die Dateien, auch ohne Mail
- Rechnung auf A4 mit Logo und Text der SAPP
- Erinnerungen vor Ablauf des Zugangs (nicht für ausgeblendete Produkte)
- Mails im Namen der SAPP: Absender info@sappinfo.ch, Antworten an die
  Geschäftsstelle
- Im WordPress-Admin gibt die SAPP Zahlungen frei, lädt neue Fassungen der
  Monographien hoch und stellt Rechnung und Erinnerungen ein

Tests: `php wordpress/tests/kasse-test.php`.

## md2pdf

Ein zweites Programm schreibt einfaches Markdown (Überschriften, Absätze,
Listen, Aufgaben, Tabellen, fett/kursiv, Links) als A4-PDF mit Liberation
Sans:

```bash
cargo run --release --bin md2pdf -- dokument.md dokument.pdf \
    [--schriften /usr/share/fonts/liberation-fonts]
```

Eine Zeile `<!-- seitenumbruch -->` im Markdown erzwingt eine neue Seite.
Tabellen haben geschlossene Rahmen, auch über einen Seitenumbruch.

## XLSX-Datei

Gelesen wird das erste Tabellenblatt, Zeile 1 enthält die Überschriften. Die
Spalten werden über ihre Überschrift zugeordnet, die Reihenfolge ist egal.
Erkannt werden die Überschriften der Dateien vom 24.11.2026 und 05.12.2026
sowie weitere angekündigte:

| Feld (SQLite)            | Überschriften                                              |
|--------------------------|------------------------------------------------------------|
| `wirkstoff`              | Wirkstoff                                                  |
| `atc_code`               | ATC Code, ATC-Code                                         |
| `empfehlung_monographie` | Empfehlung gemäss SAPP-Monographie                         |
| `kurzempfehlung`         | Empfehlung für SAPPdose, SAPP-Kurzempfehlung               |
| `indikation`             | Indikation, Indikation in Schwangerschaft/Stillzeit        |
| `applikationsart`        | Applikationsart                                            |
| `td_trim1` … `td_trim3`  | TD. 1. Trim. (max.), Tagesdosis 1. Trimenon, …             |
| `stillzeit`              | Stillzeit (SZ), Tagesdosis Stillzeit                       |
| `peripartal`             | Peripartal, Peripartale Dosierung                          |
| `bemerkung`              | Bemerkung, Bemerkungen                                     |
| `monographie_link`       | Monographielink                                            |
| `stabile_id`             | Stabile ID                                                 |
| `titel_monographie`      | Titel Monographie                                          |
| `letztes_update`         | letztes Update [Monat/Jahr]                                |

Spalten mit anderen Überschriften gehen nicht verloren, sie landen in der
Tabelle `zusatz`. Neue Spalten (z.B. eine Risikoklassifikation) können also
schon in der XLSX-Datei erscheinen, bevor sie auf der Webseite angezeigt
werden.

Gelb hinterlegte Zellen gelten als offene Punkte: die betroffenen Felder
stehen in `eintrag.offene_punkte`. Hyperlinks in Zellen stehen in `link`.

## Datenbank

- `import`: eine Zeile je Version (Datei, SHA-256, Zeitpunkt, wer, Kommentar)
- `eintrag`: die Zeilen der Tabelle, je Version; `stand` ist das Prüfdatum
  (`JJJJ-MM`) aus «letztes Update» («9.2025»), sonst aus dem Ende des
  Empfehlungstexts («… 12.2025»). Ältere Datenbanken bekommen neue Spalten
  beim Öffnen nachgetragen.
- `atc`: die einzelnen ATC-Codes eines Eintrags (eine Zelle enthält oft mehrere)
- `suche`: FTS5-Volltextindex (Wirkstoff, ATC, Indikation, Applikationsart,
  Kurzempfehlung), Umlaute und Akzente werden ignoriert
- Sicht `aktuell`: die Einträge der jüngsten Version

Die XLSX-Dateien der SAPP liegen in `daten/`. Die SQLite-Datenbank wird
daraus erzeugt und ist nicht im Repository:

```bash
sappdose --db daten/sappdose.sqlite import daten/SAPPdose_Wirkstoffübersicht_20261205.xlsx
```

## Lizenz

GPL-3.0-or-later.
