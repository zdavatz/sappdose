# CLAUDE.md

## Projekt

Datenbank für sappdose.ch (SAPP, Arzneimittel in Schwangerschaft und
Stillzeit). Die Wirkstoffübersicht der SAPP (XLSX) wird mit Rust in SQLite
importiert. Lizenz GPL-3.0-or-later. Kunde: SAPP; die Webseite ist WordPress
auf WordPress.com (mit Hosting-Funktionen: Plugins, SFTP). Bezahlung der
Monographien (Paywall) wie rustpay (github.com/zdavatz/rustpay), aber in PHP
im Plugin.

## Betrieb (Stand 13.12.2026)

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
  Datenbank als `.neu` hochladen, dann `mv` (vorherige bleibt als `.alt`).
- Öffentlich seit 06.12.2026: `[sappdose]` auf «Arzneimittelwirkstoffe»
  (ID 173, `/wirkstoffdosierungen/`, Elementor: HTML-Widget 2325968 statt
  Ivory-Search; alter `_elementor_data` in `.sappdose/seite173_elementor_vorher.json`).
  Datenbank aus der XLSX vom 05.12.2026 (266 Einträge).
- Fachinformation: eingebaut ist Variante 1, Link je ATC-Code auf
  `https://amiko.oddb.org/?atc_query=<ATC>`. Später, sobald die SAPP die
  Spalte «Swissmedic-Nr.» ergänzt: Direktlink
  `https://amiko.oddb.org/de/fi/gtin/<GTIN>` (GTIN über
  `https://amiko.oddb.org/regnr?lang=de&regnr=<Nr>`). Bedingung der SAPP:
  AmiKo darf nur auf SAPPdose weiterleiten, Empfehlung und Dosierung nicht
  selbst anzeigen.
- Auftrag erteilt am 06.12.2026 (URS 02.11.2026, Vorschlag 30.11.2026).
  Antworten der SAPP: freie Spalte «Empfehlung für SAPPdose»; keine gelben
  Einträge mehr; nicht MWST-pflichtig; TWINT nicht gewünscht. IBAN und
  Adresse hat die SAPP per Mail geschickt (nicht ins Repository, gehören
  nur in `.sappdose/kasse.json`).
- Preise: Zugang zu allen Monographien, 1 Person CHF 50 pro Jahr,
  Institution (10 Personen) CHF 400 (offen: Anmeldung); SQLite-Datenbank CHF 1000 pro Jahr (Zustimmung der SAPP
  offen). Die SAPP entfernt die Dateien von sappinfo.ch, sobald alles auf
  sappdose.ch läuft.
- 30.11.2026: Vorschlag (PDF) an die SAPP gesendet, danach der öffentliche
  SSH-Schlüssel (`~/.ssh/id_ed25519.pub`, SHA256:EC62LTwtpY7ay8Ovacsbx56MEDYGKTv4qdaHqG7Crhs).
  Am 05.12.2026 hat die SAPP ihn an die Seite gehängt; der Zugang funktioniert.
- Kasse (06.12.2026): rustpay läuft nicht auf WordPress.com (kein eigener
  Server), darum derselbe Ablauf in PHP im Plugin. Seit 06.12.2026 auf
  sappdose.ch aktiv (Kaufseite siehe 0.7.1), mit TEST-Konfiguration
  `/srv/htdocs/.sappdose/kasse.json`: Beispiel-IBAN «TEST Muster AG»,
  keine Kopie an die SAPP. Ganzer Ablauf
  am 06.12.2026 live getestet (Bestellung 1 mit dem damaligen ASS-Produkt,
  Mails an zdavatz@ywesee.com kamen an, Download = Original-PDF). Den
  Admin-Knopf «bezahlt» hat die SAPP selbst benutzt (Bestellungen 3 und 4).
  Mails (seit 29.12.2026, Entscheid ywesee, Plugin 0.7.2): Absender
  `SAPP <info@sappinfo.ch>`, `antwort_an` Andrea.Burch@zueripharm.ch
  (vorher `SAPPdose <wordpress@sappdose.ch>` / info@sappinfo.ch, in
  `kasse.json.vor-0.7.2`). Nicht von zueripharm.ch senden: deren SPF
  (Abraxas, `~all`) erlaubt WordPress.com nicht, ihr Gateway hielte es für
  Fälschung. sappinfo.ch: SPF Hostpoint `?all`, kein DMARC, darum geht es;
  Testmail kam bei Gmail im Posteingang an. Früher: SPF, DKIM (wpcloud1) und DMARC
  von sappdose.ch bestehen bei Gmail; an
  zueripharm.ch kamen sie trotzdem nicht an, an usz.ch verspätet (vermutlich
  deren Mailfilter). Darum die persönliche Bestellseite.
- Monographien (07.12.2026): 48 Monographien liegen geschützt in
  `/srv/htdocs/.sappdose/pdf/`: 42 von sappinfo.ch (jeweils neueste Fassung
  «<Name>-SAPP-finalN-<Datum>.pdf»), dazu von der SWITCHdrive-Freigabe der
  SAPP («SAPPMonographien», 45 PDFs, 39 identisch) Clarithromycin, Fentanyl,
  Ibuprofen, Metoprolol, Omeprazol und die neuere Mefenaminsäure
  («<Name>-SAPP.pdf», Stand aus «letztes Update» der XLSX). Erythromycin:
  Stand 7.2026 (laut SAPP). Morphin: keine eigene Monographie, verweist auf Codein. Zuordnung über «Monographielink» der XLSX
  (39), Baldrian und Metformin über den Namen; Hämorrhoiden/Obstipation und
  Schwangerschaftsübelkeit sind Themen-Monographien ohne Wirkstoff (nicht auf
  SWITCHdrive, ebenso Valproinsäure). Der öffentliche Mediathek-Anhang (ID 1047) ist gelöscht. Die
  Monographie-Links der XLSX blendet das Plugin aus (Option
  `sappdose_monographie_links` = '1' schaltet sie ein).
- Test-Kasse: ein Produkt `monographien` «Zugang zu allen SAPP-Monographien»
  (48 PDFs, 47 Wirkstoffe, Testkonto, 365 Tage) mit drei kombinierbaren
  Positionen: 1 Person CHF 50.–, Institution (Webzugang) CHF 400.–,
  SQLite-Datenbank CHF 1000.– (je pro Jahr); angeboten wird seit 12.12.2026 nur «1 Person»,
  die anderen sind `verborgen`. «Institution» liefert vorerst
  denselben Download-Link wie «1 Person»; Webzugang mit Anmeldung fehlt noch;
  das alte Produkt
  `acetylsalicylsaeure` bleibt ohne Wirkstoffe für die Bestellungen 1 und 2.
  Vorherige Konfiguration in `kasse.json.alt`.
- Beiträge (z.B. `/2024/11/03/aciclovir/`, 46 Stück, Elementor): Das Plugin
  hängt über `the_content` einen Kasten «SAPP-Monographie …» mit Link zur
  Kaufseite an (`Sappdose_Kasse::beitrag_kasten`, Zuordnung Titel ↔
  Wirkstoff/Dateiname über die ersten 6 Buchstaben); alle 46 Beiträge haben ihn
  (Morphin über den Verweis auf Codein).
  Die Kaufseite ist `sappdose_seite`.
  Jetpack «Teilen» (sharedaddy) und «Likes» sind seit 07.12.2026 aus.
- Plugin 0.4.0 (08.12.2026), auf Wunsch der SAPP: persönliche
  Bestellseite (`?sappdose_bestellt=…`), weil Mails an zueripharm.ch/usz.ch
  stark verspätet ankommen (Test der SAPP mit usz.ch kam am 07.12.2026 doch
  an, Bestellung 3, von ihr selbst freigegeben); Upload neuer Fassungen der
  Monographien im Admin (alte nach `.sappdose/pdf/alt/`, Stand in Option
  `sappdose_datei_stand`); Morphin verweist auf Codein (`auch` in
  `kasse.json`), jetzt 46 von 46 Beiträgen mit Kasten. Valproinsäure bleibt
  (von der SAPP bestätigt). Upload im Admin von der SAPP am 12.12.2026
  erfolgreich getestet (Aciclovir).
- Plugin 0.5.0 (12.12.2026, live): Disclaimer der SAPP auf der Startseite
  (ID 11, Elementor-Widget edb8235, jetzt Shortcode `[sappdose_disclaimer]`
  statt Knopf; vorher: `.sappdose/seite11_elementor_vorher.json`) und vor der
  Suche; leere Felder bleiben leer; Positionen «Institution» und «SQLite»
  mit `verborgen` ausgeblendet (vorher: `kasse.json.vor-0.5.0`). Auch die
  SAPP bearbeitet die Startseite: immer vom aktuellen Stand ausgehen.
- Plugin 0.6.0 (12.12.2026, live): Rechnungskopf (A4 mit Logo und Text) und
  Erinnerungen vor Ablauf, beides im Admin «SAPPdose Kasse» einstellbar
  (Option `sappdose_kasse_einstellungen`). Logo und Text trägt die SAPP selbst
  ein, die Erinnerungen schaltet sie selbst ein (Mail vom 13.12.2026). Erneuerung
  schliesst an die laufende Laufzeit an, «Link erneut senden» verlängert
  nicht mehr. `DISABLE_WP_CRON` ist auf WordPress.com gesetzt, Cron ruft der
  Hoster auf; ein echter Versand ist noch nicht geprüft, ebenso das
  Speichern des Admin-Formulars im Browser.
- Plugin 0.7.1 (13.12.2026, live): Kaufseite öffentlich auf
  `/monographien/` (ID 1076, `[sappdose_kasse]`, `sappdose_seite` = 1076),
  Entscheid ywesee, vorerst mit TEST-IBAN und automatischem Hinweis
  «Testbetrieb». Noch zu tun: IBAN und Adresse der SAPP in `kasse.json`
  (trägt ywesee selbst ein), QR-Rechnung mit Banking-App prüfen, `kopie`
  an die SAPP. Vorher: `kasse.json.vor-0.7.0`.
- Header (Elementor-Vorlage 132) scrollt seit 13.12.2026 mit (Sticky aus);
  vorher: `.sappdose/header132_elementor_vorher.json`.
- Links (seit 0.6.3, live, Entscheid ywesee): fremde Seiten und PDFs in einem
  neuen Tab, Links innerhalb von sappdose.ch im selben (`assets/links.js`,
  auf jeder Seite). Neue Links brauchen nichts weiter.
- Plugin 0.7.2 (29.12.2026, live): keine Erinnerung für ausgeblendete
  Produkte (Link ginge ins Leere); `{absender}` = Name aus `absender`
  («SAPP»), nicht mehr der Gläubiger der QR-Rechnung.
- Plugin 0.6.2 (live): Zustimmung zum Disclaimer im Cookie
  `sappdose_disclaimer` (ein Jahr), danach kommt der Kasten nicht mehr.
- Startseite (13.12.2026, Entscheid ywesee): Hinweis «Entwurf! Darf nicht
  für den klinischen Alltag …» aus Überschrift und Seitentitel entfernt,
  nicht wieder einbauen. Vorher: `.sappdose/seite11_elementor_vor_satz.json`.
- Entscheide der SAPP (12.12.2026): SQLite und Institution vorerst
  ausgeblendet, Institution = 10 Personen; Aufschalten der Kasse, sobald die
  Startseite stimmt; finale Datenbank im Januar 2027.
- Offen (13.12.2026): Import der rund 250 Mitglieder aus einer Liste (Zugang
  sofort oder nach Zahlung? Startdatum? Preis?), OK zur Startseite. Mitgliederliste nie ins
  Repository.
- Footer (Elementor-Vorlage 139, Widget 072b369): «ywesee» verlinkt
  ywesee.com (neuer Tab); alter Stand in `.sappdose/footer139_elementor_vorher.json`.
- Kasse: Kauf-Knopf und Formular nur auf der Seite `sappdose_seite`
  (heute 1076, `/monographien/`).
- Bezahlung mit QR-Rechnung im Namen der SAPP (Ablauf wie rustpay). Zahlungen gibt
  immer die SAPP frei. TWINT nur, wenn die SAPP sich selbst bei TWINT als
  Geschäftskunde anmeldet.

## Aufbau

- `src/main.rs`: CLI `sappdose` (import, diff, suche, json, versionen)
- `src/xlsx.rs`: XLSX lesen. Werte über calamine; gelbe Zellen (offene Punkte)
  und Hyperlinks selbst aus styles.xml und dem Tabellenblatt (quick-xml 0.37,
  nicht 0.42: dort sind Namen `&str` statt Bytes)
- `src/db.rs`: Schema (neue Spalten werden in älteren Datenbanken
  nachgetragen), Import als neue Version, ATC-Aufteilung, Prüfdatum
  (`stand` aus «letztes Update», sonst «MM.JJJJ» am Textende), FTS5-Suche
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
./target/release/sappdose --db daten/sappdose.sqlite import daten/SAPPdose_Wirkstoffübersicht_20261205.xlsx
```
