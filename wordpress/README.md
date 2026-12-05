# WordPress-Plugin SAPPdose

Zeigt die Daten aus `sappdose.sqlite` auf sappdose.ch. Das Plugin liest die
Datei nur (PHP `pdo_sqlite`, FTS5), es gibt keinen Upload und keinen Import
auf der Webseite.

## Einbinden

Plugin-Ordner `sappdose/` nach `wp-content/plugins/` kopieren, aktivieren und
auf einer Seite den Shortcode `[sappdose]` einsetzen (Elementor: Widget
«Shortcode»). Die Seite zeigt dann:

- Klick ins leere Suchfeld: alle Wirkstoffe alphabetisch, mit ATC-Code
- Suchfeld mit Vorschlägen während der Eingabe (Wirkstoff, ATC-Code,
  Indikation; Präfixsuche, Umlaute egal): Name und ATC-Code, darunter
  Indikation und Applikationsart
- Trefferliste (`?sappdose_q=…`) und Wirkstoffseite (`?wirkstoff=<slug>`, mit
  eigenem Suchfeld zum Weitersuchen) mit
  SAPP-Empfehlung, ATC-Codes, Dosierungstabelle (1.–3. Trimenon, Stillzeit,
  peripartal), Link zur Monographie und Stand der Empfehlung
- Empfehlung «keine» erscheint nicht (kein Kasten); «-» wie leere Zelle («–»)
- unbekannter Wirkstoff: HTTP 404
- auf dem Handy die Tabelle als Karten

ATC-Codes kommen aus der Tabelle `atc` (nur gültige Codes).

REST: `GET /wp-json/sappdose/v1/suche?q=parac` (Vorschläge), ohne `q` alle
Wirkstoffe. Antworten 5 Minuten im Cache; die Such-URL enthält
`v=<Plugin-Version>-<Datenbank>`, damit nach einem Update sofort neue Daten
kommen. Bei Änderungen an JS/CSS/REST die Version in `sappdose.php` erhöhen.

Fehlermeldungen mit Pfaden sehen nur Admins.

## Datenbank

Gesucht wird in dieser Reihenfolge, die erste lesbare Datei gilt:

1. Konstante `SAPPDOSE_DB` in `wp-config.php`
2. Einstellungen → SAPPdose → «Pfad zur Datenbank»
3. `.sappdose/sappdose.sqlite` neben `wp-content` (auf sappdose.ch
   `/srv/htdocs/.sappdose/`); Verzeichnisse mit Punkt liefert der Webserver
   nicht aus (403)
4. `~/sappdose/sappdose.sqlite` (nur lokal: auf WordPress.com sieht das
   Web-PHP das Home-Verzeichnis nicht)

Nie unter `wp-content/` ablegen, dort ist die Datei öffentlich herunterladbar.

Neue Daten: neue `sappdose.sqlite` erzeugen und die alte per SFTP ersetzen
(erst unter anderem Namen hochladen, dann umbenennen, damit nie eine halbe
Datei gelesen wird).

## Einstellungen

- Frei sichtbare Empfehlung: «Empfehlung für SAPPdose» oder «Empfehlung gemäss
  SAPP-Monographie» (Entscheid der SAPP steht aus)
- Gelb markierte Einträge: mit Hinweis «in Klärung» anzeigen oder verbergen
  (Entscheid der SAPP steht aus)

## Kasse (Monographien gegen QR-Rechnung)

Wie [rustpay](https://github.com/zdavatz/rustpay), aber in PHP im Plugin, weil
auf WordPress.com kein eigener Server läuft (`includes/kasse/`):

1. Auf der Wirkstoffseite steht «Kaufen», wenn ein Produkt in `kasse.json`
   den Wirkstoff unter `wirkstoffe` nennt. Kaufseite `?kaufen=<produkt>`:
   Name und Mailadresse.
2. Bestellung mit eigener SCOR-Referenz (`RF..K00000001`), QR-Rechnung als
   PDF per Mail (`wp_mail`, Kopie an `kopie`), Rechnung auch unter
   `/wp-json/sappdose/v1/rechnung/<64 Hex>`.
3. Die SAPP prüft den Zahlungseingang im E-Banking und klickt im
   WordPress-Admin unter «SAPPdose Kasse» auf «bezahlt – Link senden».
4. Der Käufer erhält den Download-Link (`?sappdose_download=<64 Hex>` auf der
   Seite mit der Suche), `gueltig_tage` lang gültig. Die Dateien liefert
   `/wp-json/sappdose/v1/datei/<64 Hex>/<nr>` aus `.sappdose/` aus.

- QR-Rechnung nach SIX IG 2.3 (SPC 0200, Fehlerkorrektur M, 46 mm, Schweizer-
  kreuz), Zahlteil mit Empfangsschein 210 × 105 mm. QR-Code und PDF ohne
  fremde Bibliothek (`class-sappdose-qr.php`, `class-sappdose-pdf.php`,
  Helvetica mit Breiten aus Arial, `schriftbreiten.php`).
- Bestellungen in der WordPress-Datenbank (Tabelle `wp_sappdose_bestellung`),
  nicht in SQLite: auf WordPress.com teilen sich mehrere Webserver das
  Dateisystem.
- Konfiguration: `.sappdose/kasse.json` (Vorlage `kasse.json.beispiel`,
  relative Dateipfade ab diesem Ordner), Konstante `SAPPDOSE_KASSE` für einen
  anderen Ort. Schalter «Kasse aktiv» und «Seite mit der Suche» in den
  Einstellungen. Ausgeschaltet: keine neuen Bestellungen, verkaufte Links
  gelten weiter.
- Gegen Missbrauch: Feld-Falle für Roboter, höchstens 5 Bestellungen je
  Mailadresse und Stunde. Freigabe nur für Admins, mit Nonce.

Tests ohne WordPress (SQLite im Speicher, Mails gesammelt):

```bash
php wordpress/tests/kasse-test.php
```

`zbarimg` liest den QR-Code ohne Kreuz, mit Kreuz nicht (das Kreuz deckt das
mittlere Ausrichtungsmuster ab; so verlangt es SIX, rustpay zeichnet es
gleich). Vor dem Aufschalten mit einer Banking-App prüfen.

