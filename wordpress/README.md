# WordPress-Plugin SAPPdose

Zeigt die Daten aus `sappdose.sqlite` auf sappdose.ch. Das Plugin liest die
Datei nur (PHP `pdo_sqlite`, FTS5); für die Datenbank gibt es keinen Upload
und keinen Import auf der Webseite.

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
  SAPP-Empfehlung, ATC-Codes, Link «Präparate und Fachinformation (AmiKo)» je
  ATC-Code (`https://amiko.oddb.org/?atc_query=<ATC>`), Tabelle «Dosierung
  (max. Tagesdosis)» (1.–3. Trimenon, Stillzeit, peripartal, ohne
  Zebrastreifen des Themes), Kasten «SAPP-Monographie» mit Link zur
  Kaufseite und Stand der Empfehlung
- Empfehlung «keine» erscheint nicht (kein Kasten); leere Zellen
  bleiben leer, «-» in der XLSX erscheint als «–»
- unbekannter Wirkstoff: HTTP 404
- auf dem Handy die Tabelle als Karten

ATC-Codes kommen aus der Tabelle `atc` (nur gültige Codes).

REST: `GET /wp-json/sappdose/v1/suche?q=parac` (Vorschläge), ohne `q` alle
Wirkstoffe. Antworten 5 Minuten im Cache; die Such-URL enthält
`v=<Plugin-Version>-<Datenbank>`, damit nach einem Update sofort neue Daten
kommen. Bei Änderungen an JS/CSS/REST die Version in `sappdose.php` erhöhen.

Fehlermeldungen mit Pfaden sehen nur Admins.

## Links

`assets/links.js` läuft auf jeder Seite der Webseite: Links auf fremde Seiten
und PDFs (auch Rechnungen und Monographien der Kasse) öffnen in einem neuen
Tab, Links innerhalb der Webseite im selben. Gilt auch für Links aus
Elementor, dort ist nichts einzustellen.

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

- Frei sichtbare Empfehlung: «Empfehlung für SAPPdose» (so von der SAPP
  entschieden) oder «Empfehlung gemäss SAPP-Monographie»
- Gelb markierte Einträge: mit Hinweis «in Klärung» anzeigen oder verbergen
  (seit der XLSX vom 05.12.2026 gibt es keine mehr)
- Option `sappdose_monographie_links` (nur per wp-cli, Standard aus): die
  rohen Monographie-Links der XLSX anzeigen. Aus, solange die Monographien
  nur über die Kasse erhältlich sind.

## Disclaimer

- `[sappdose_disclaimer ziel="/wirkstoffdosierungen/"]` (Startseite): Text der
  SAPP mit Kästchen; erst nach dem Ankreuzen erscheint der Link «Zur
  Wirkstoffsuche».
- `[sappdose]` zeigt denselben Disclaimer vor der Suche und den
  Wirkstoffseiten, solange nicht zugestimmt ist. Kauf- und Bestellseiten
  sind nicht betroffen.
- Die Zustimmung steht ein Jahr im Cookie `sappdose_disclaimer` (vom Server
  über `POST /wp-json/sappdose/v1/zustimmung` gesetzt, weil Safari Cookies
  aus JavaScript nach 7 Tagen löscht). Danach erscheint der Kasten nicht
  mehr, auf der Startseite bleibt der Knopf «Zur Wirkstoffsuche». Bei neuem
  Text `DISCLAIMER` in `class-sappdose-plugin.php` erhöhen, dann wird wieder
  gefragt. Das ist ein Hinweis, kein Zugriffsschutz: ohne JavaScript und
  über REST sind die Daten sichtbar.

## Kasse (Zugang zu den Monographien gegen QR-Rechnung)

Wie [rustpay](https://github.com/zdavatz/rustpay), aber in PHP im Plugin, weil
auf WordPress.com kein eigener Server läuft (`includes/kasse/`). Verkauft
wird ein Produkt «Zugang zu allen SAPP-Monographien» (alle PDFs, ein Jahr).

1. Auf der Seite «Seite mit der Suche» (`sappdose_seite`) steht auf der
   Wirkstoffseite ein Kauf-Knopf, wenn ein Produkt in `kasse.json` den
   Wirkstoff unter `wirkstoffe` nennt. Auf anderen Seiten mit `[sappdose]`
   und unter den Beiträgen zu Wirkstoffen (`the_content`, Zuordnung Titel ↔
   Wirkstoff oder Dateiname über die ersten 6 Buchstaben) steht stattdessen
   ein Kasten «SAPP-Monographie …» mit Link zur Kaufseite. Kaufseite
   `?kaufen=<produkt>`: enthaltene Monographien in Spalten, Name, Mailadresse
   und «Rechnung anfordern» in einer Zeile.
2. Bestellung mit eigener SCOR-Referenz (`RF..K00000001`), QR-Rechnung als
   PDF per Mail (`wp_mail`, Absender `absender`, Antworten an `antwort_an`,
   Kopie an `kopie`), Rechnung auch unter
   `/wp-json/sappdose/v1/rechnung/<64 Hex>`. Dazu die persönliche
   Bestellseite `?sappdose_bestellt=<Rechnungs-Schlüssel>` (Link nach dem
   Bestellen und in beiden Mails): vor der Zahlung Rechnung und «Zahlung
   ausstehend», danach dieselbe Seite mit den Dateien. So kommt der Käufer
   auch an die Monographien, wenn eine Mail hängen bleibt.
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
- Produkt: `preis` («50.00», für die Rechnung), `zeitraum` («für ein
  Jahr», nur Anzeige: «CHF 50.– für ein Jahr»), `gueltig_tage`; je Datei
  `name` (Download), `pfad`, `titel` und `stand` (Anzeige, «Paracetamol
  29.12.2025»), optional `auch` (Verweis: Codein mit `"auch": ["Morphin"]`
  zeigt unter Morphin «Morphin wird in der SAPP-Monographie Codein
  behandelt»).
- Monographien aktualisieren: im Admin «SAPPdose Kasse» je Monographie ein
  Upload (nur PDF, höchstens 50 MB) und der Stand («7.2026»). Die bisherige
  Datei kommt nach `alt/<Name>-<Zeitpunkt>`, der Stand in die Option
  `sappdose_datei_stand` (geht dem `stand` aus `kasse.json` vor).
- Positionen (`positionen`, Kästchen beim Kauf, frei kombinierbar, mindestens
  eine): z.B. «1 Person» CHF 50.–, «Institution (Webzugang)» CHF 400.–,
  «Daten als SQLite-Datenbank» CHF 1000.–, je für ein Jahr. `monographien`:
  true heisst, die PDFs des Produkts gehören dazu; eigene Dateien unter
  `dateien` (die SQLite-Position liefert die aktuelle `sappdose.sqlite`).
  Die Bestellung speichert einen Code wie `monographien+person+sqlite`;
  Titel, Betrag und Dateien setzt `Sappdose_Kasse::produkt()` daraus
  zusammen. `"verborgen": true` nimmt eine Position aus dem Angebot,
  bestehende Bestellungen gelten weiter. Bleibt nur eine übrig, steht sie
  ohne Kästchen da.
- Rechnungskopf: Logo (PNG/JPG, als JPEG in `.sappdose/rechnung-logo.jpg`)
  und Text im Admin «SAPPdose Kasse» unter «Rechnung und Erinnerungen», mit
  Muster-PDF. Mit Logo oder Text eine A4-Seite mit dem Zahlteil unten, sonst
  nur der Zahlteil. Zu langer Text wird abgewiesen.
- Erinnerungen vor Ablauf (am Anfang aus): täglich ab 8 Uhr per WP-Cron
  (`sappdose_erinnern`), voreingestellt 30 und 7 Tage vorher; Tage, Betreff
  und Text im Admin. Jede Stufe einmal (Spalte `erinnert`), höchstens 40
  Mails je Durchgang, keine an Personen, die schon erneuert haben, keine
  für ausgeblendete Produkte (`verborgen`), keine Kopie an `kopie`.
  `{absender}` ist der Name aus `absender` (etwa «SAPP»). Code: `class-sappdose-kasse-einstellungen.php`.
- Laufzeit: beginnt mit der Freigabe. Bestellt dieselbe Mailadresse dasselbe
  nochmals, schliesst das neue Jahr an das laufende an; der Zugang gilt
  sofort. «Link erneut senden» schickt nur die Mail und verlängert nicht;
  nach Ablauf braucht es eine neue Bestellung.
- Kaufseite: eigene Seite mit `[sappdose_kasse]` (Einstellung «Seite mit der
  Suche» zeigt darauf); gibt es nur ein Angebot, steht dort gleich das
  Formular. `"verborgen": true` beim Produkt nimmt es aus dem Verkauf.
- Testbetrieb: beginnt der Name des Gläubigers mit «TEST», steht auf
  Kaufseite, Bestellseite und in der Rechnungsmail «Bitte noch nicht
  bezahlen». Mit dem echten Konto verschwindet der Hinweis von selbst.
- Gegen Missbrauch: Feld-Falle für Roboter, höchstens 5 Bestellungen je
  Mailadresse und Stunde. Freigabe nur für Admins, mit Nonce.

Tests ohne WordPress (SQLite im Speicher, Mails gesammelt):

```bash
php wordpress/tests/kasse-test.php
```

`zbarimg` liest den QR-Code ohne Kreuz, mit Kreuz nicht (das Kreuz deckt das
mittlere Ausrichtungsmuster ab; so verlangt es SIX, rustpay zeichnet es
gleich). Vor dem Aufschalten mit einer Banking-App prüfen.

