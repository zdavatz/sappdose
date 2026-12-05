# WordPress-Plugin SAPPdose

Zeigt die Daten aus `sappdose.sqlite` auf sappdose.ch. Das Plugin liest die
Datei nur (PHP `pdo_sqlite`, FTS5), es gibt keinen Upload und keinen Import
auf der Webseite.

## Einbinden

Plugin-Ordner `sappdose/` nach `wp-content/plugins/` kopieren, aktivieren und
auf einer Seite den Shortcode `[sappdose]` einsetzen (Elementor: Widget
«Shortcode»). Die Seite zeigt dann:

- Klick ins leere Suchfeld: alle Wirkstoffe alphabetisch
- Suchfeld mit Vorschlägen während der Eingabe (Wirkstoff, ATC-Code,
  Indikation; Präfixsuche, Umlaute egal)
- Trefferliste (`?sappdose_q=…`) und Wirkstoffseite (`?wirkstoff=<slug>`, mit
  eigenem Suchfeld zum Weitersuchen) mit
  SAPP-Empfehlung, ATC-Codes, Dosierungstabelle (1.–3. Trimenon, Stillzeit,
  peripartal), Link zur Monographie und Stand der Empfehlung
- auf dem Handy die Tabelle als Karten

REST: `GET /wp-json/sappdose/v1/suche?q=parac` (für die Vorschläge).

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
