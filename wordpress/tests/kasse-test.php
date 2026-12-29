<?php
/**
 * Tests der Kasse ohne WordPress: php wordpress/tests/kasse-test.php
 * Datenbank SQLite im Speicher statt MySQL, Mails werden nur gesammelt.
 * Wie rustpay (tests in main.rs, bestand.rs, rechnung.rs).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

define( 'ABSPATH', '/' );
define( 'WP_CONTENT_DIR', '/nicht/da/wp-content' );

// ----------------------------------------------------- WordPress-Ersatz
$GLOBALS['optionen'] = array( 'sappdose_kasse_aktiv' => '1' );
function get_option( $k, $d = false ) { return $GLOBALS['optionen'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['optionen'][ $k ] = $v; }
$GLOBALS['seite_id'] = 0;
function get_queried_object_id() { return $GLOBALS['seite_id']; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return esc_html( $s ); }
function rest_url( $p ) { return 'https://test.ch/wp-json/' . $p; }
function home_url( $p = '/' ) { return 'https://test.ch' . $p; }
function get_permalink( $id = 0 ) { return 'https://test.ch/suche/'; }
function add_query_arg( $k, $v, $u ) { return $u . ( str_contains( $u, '?' ) ? '&' : '?' ) . $k . '=' . rawurlencode( (string) $v ); }
function remove_query_arg( $k, $u ) { return $u; }
function status_header( $c ) { $GLOBALS['status'] = $c; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function wp_unslash( $s ) { return $s; }
function wp_enqueue_style( $s ) {}

require __DIR__ . '/../sappdose/includes/kasse/class-sappdose-qr.php';
require __DIR__ . '/../sappdose/includes/kasse/class-sappdose-pdf.php';
require __DIR__ . '/../sappdose/includes/kasse/class-sappdose-rechnung.php';
require __DIR__ . '/../sappdose/includes/kasse/class-sappdose-bestand.php';
require __DIR__ . '/../sappdose/includes/kasse/class-sappdose-kasse.php';
require __DIR__ . '/../sappdose/includes/kasse/class-sappdose-kasse-einstellungen.php';

final class Sappdose_Sql_Pdo implements Sappdose_Sql {
	public PDO $pdo;
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:', null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC ) );
		$this->anlegen();
	}
	public function tabelle(): string { return 'bestellung'; }
	public function anlegen(): void {
		$this->pdo->exec( 'CREATE TABLE IF NOT EXISTS bestellung (id INTEGER PRIMARY KEY AUTOINCREMENT, produkt TEXT NOT NULL, name TEXT NOT NULL, email TEXT NOT NULL, betrag TEXT NOT NULL, waehrung TEXT NOT NULL, referenz TEXT UNIQUE, rechnung_schluessel TEXT NOT NULL UNIQUE, erstellt INTEGER NOT NULL, bezahlt INTEGER, download_schluessel TEXT UNIQUE, gueltig_bis INTEGER, downloads INTEGER NOT NULL DEFAULT 0, erinnert INTEGER)' );
	}
	public function zeilen( string $sql, array $werte = array() ): array {
		$st = $this->pdo->prepare( $sql );
		$st->execute( $werte );
		return $st->fetchAll();
	}
	public function ausfuehren( string $sql, array $werte = array() ): int {
		$st = $this->pdo->prepare( $sql );
		$st->execute( $werte );
		return $st->rowCount();
	}
	public function letzte_id(): int { return (int) $this->pdo->lastInsertId(); }
}

// ------------------------------------------------------------- Prüfen
$fehler = 0;
function pruefe( bool $ok, string $was ) {
	global $fehler;
	echo ( $ok ? 'ok    ' : 'FEHLER ' ) . $was . "\n";
	$fehler += $ok ? 0 : 1;
}
function wirft( callable $f, string $was, string $enthaelt = '' ) {
	try {
		$f();
		pruefe( false, "$was (keine Ausnahme)" );
	} catch ( Throwable $e ) {
		pruefe( '' === $enthaelt || str_contains( $e->getMessage(), $enthaelt ), "$was: " . $e->getMessage() );
	}
}

// ----------------------------------------------------- Rechnung (rustpay rechnung.rs)
pruefe( 'CH9300762011623852957' === Sappdose_Rechnung::iban_pruefen( 'CH93 0076 2011 6238 5295 7' ), 'IBAN mit Leerzeichen' );
wirft( fn() => Sappdose_Rechnung::iban_pruefen( 'CH9300762011623852958' ), 'IBAN Prüfziffer', 'Prüfziffer' );
wirft( fn() => Sappdose_Rechnung::iban_pruefen( 'CH4431999123000889012' ), 'QR-IBAN', 'QR-IBAN' );
wirft( fn() => Sappdose_Rechnung::iban_pruefen( 'DE89370400440532013000' ), 'IBAN nicht CH/LI', 'CH/LI' );
pruefe( 'RF18539007547034' === Sappdose_Rechnung::scor( '539007547034' ), 'SCOR Beispiel ISO 11649' );
pruefe( Sappdose_Rechnung::scor_gueltig( 'RF18539007547034' ) && ! Sappdose_Rechnung::scor_gueltig( 'RF19539007547034' ), 'SCOR prüfen' );

$g = array( 'iban' => 'CH9300762011623852957', 'name' => 'Muster AG', 'strasse' => 'Weg', 'hausnr' => '1', 'plz' => '8000', 'ort' => 'Zürich', 'uid' => 'CHE-123.456.789 MWST' );
$z = explode( "\r\n", ( new Sappdose_Rechnung( $g, '50.00', 'CHF', 'RF18539007547034', 'Test' ) )->nutzdaten() );
pruefe( '50.00' === $z[18] && 'SCOR' === $z[27] && 'RF18539007547034' === $z[28] && 'EPD' === $z[30] && '//S1/30/123456789' === $z[31], 'Nutzdaten Feld für Feld (SIX IG 2.3)' );
pruefe( 'SPC' === $z[0] && '0200' === $z[1] && 'S' === $z[4] && 'Zürich' === $z[9] && 'CH' === $z[10], 'Kopf und Adresse' );

// ----------------------------------------------------- Konfiguration
$ordner = sys_get_temp_dir() . '/sappdose-kasse-' . bin2hex( random_bytes( 4 ) );
mkdir( $ordner );
file_put_contents( "$ordner/paracetamol.pdf", '%PDF-1.4 Testinhalt' );
file_put_contents( "$ordner/daten.sqlite", 'SQLite format 3' );
$konfig = array(
	'absender'   => 'SAPP <info@sappinfo.ch>',
	'kopie'      => 'info@sappinfo.ch',
	'antwort_an' => 'info@sappinfo.ch',
	'glaeubiger' => $g,
	'produkte'   => array(
		array(
			'id'           => 'paracetamol',
			'titel'        => 'SAPP-Monographie Paracetamol',
			'preis'        => '30.00',
			'gueltig_tage' => 30,
			'wirkstoffe'   => array( 'Paracetamol' ),
			'dateien'      => array( array( 'name' => 'SAPP_Paracetamol.pdf', 'pfad' => "$ordner/paracetamol.pdf" ) ),
		),
		array(
			'id'           => 'monographien',
			'titel'        => 'Zugang zu allen SAPP-Monographien',
			'preis'        => '50.00',
			'zeitraum'     => 'pro Jahr',
			'gueltig_tage' => 365,
			'dateien'      => array( array( 'name' => 'SAPP_Paracetamol.pdf', 'pfad' => "$ordner/paracetamol.pdf", 'titel' => 'Paracetamol', 'auch' => array( 'Morphin' ) ) ),
			'positionen'   => array(
				array( 'id' => 'person', 'titel' => '1 Person', 'preis' => '50.00', 'monographien' => true ),
				array( 'id' => 'institution', 'titel' => 'Institution (Webzugang)', 'preis' => '400.00', 'monographien' => true ),
				array( 'id' => 'sqlite', 'titel' => 'Daten als SQLite-Datenbank', 'preis' => '1000.00', 'dateien' => array( array( 'name' => 'sappdose.sqlite', 'pfad' => "$ordner/daten.sqlite" ) ) ),
			),
		),
	),
);
wirft( fn() => Sappdose_Kasse::pruefen( array_merge( $konfig, array( 'glaeubiger' => array_merge( $g, array( 'iban' => 'CH4431999123000889012' ) ) ) ), $ordner ), 'Konfiguration mit QR-IBAN', 'QR-IBAN' );
wirft( fn() => Sappdose_Kasse::pruefen( array_merge( $konfig, array( 'produkte' => array( array_merge( $konfig['produkte'][0], array( 'preis' => '30' ) ) ) ) ), $ordner ), 'Preis ohne Rappen', 'preis' );
wirft( fn() => Sappdose_Kasse::pruefen( array_merge( $konfig, array( 'absender' => 'niemand' ) ), $ordner ), 'Absender ohne Adresse', 'absender' );
wirft( fn() => Sappdose_Kasse::pruefen( array_merge( $konfig, array( 'antwort_an' => 'niemand' ) ), $ordner ), 'Antwort-an ohne Adresse', 'antwort_an' );
wirft( fn() => Sappdose_Kasse::pruefen( array_merge( $konfig, array( 'produkte' => array( array_merge( $konfig['produkte'][1], array( 'positionen' => array( array( 'id' => 'x', 'titel' => 'X', 'preis' => '1.00' ) ) ) ) ) ) ), $ordner ), 'Position ohne Dateien', 'weder' );
$rel = Sappdose_Kasse::pruefen( array_merge( $konfig, array( 'produkte' => array( array_merge( $konfig['produkte'][0], array( 'dateien' => array( array( 'name' => 'x.pdf', 'pfad' => 'pdf/x.pdf' ) ) ) ) ) ) ), '/srv/htdocs/.sappdose' );
pruefe( '/srv/htdocs/.sappdose/pdf/x.pdf' === $rel['produkte']['paracetamol']['dateien'][0]['pfad'], 'relativer Dateipfad ab dem Ordner der Konfiguration' );

$sql = new Sappdose_Sql_Pdo();
Sappdose_Kasse::konfig_setzen( $konfig, new Sappdose_Bestand( $sql ) );
$post = array();
Sappdose_Kasse::$senden = static function ( $an, $betreff, $text, $anhang ) use ( &$post ) {
	$post[] = compact( 'an', 'betreff', 'text', 'anhang' );
	return true;
};
pruefe( 1 === count( Sappdose_Kasse::produkte_fuer( 'paracetamol' ) ) && ! Sappdose_Kasse::produkte_fuer( 'Ibuprofen' ), 'Produkt zum Wirkstoff (Gross/klein egal)' );

// ----------------------------------------------------- Positionen (frei kombinierbar)
pruefe( null === Sappdose_Kasse::produkt( 'monographien' ), 'Produkt mit Positionen: ohne Position keine Bestellung' );
$x = Sappdose_Kasse::produkt( 'monographien+person' );
pruefe( '50.00' === $x['preis'] && 1 === count( $x['dateien'] ) && 'Zugang zu allen SAPP-Monographien: 1 Person' === $x['titel'], 'Position 1 Person' );
$x = Sappdose_Kasse::produkt( 'monographien+sqlite+person+institution' );
pruefe( 'monographien+institution+person+sqlite' === $x['id'] && '1450.00' === $x['preis'] && 2 === count( $x['dateien'] ), 'alle drei zusammen: Summe, Code sortiert, Dateien ohne Doppel' );
$x = Sappdose_Kasse::produkt( 'monographien+sqlite' );
pruefe( '1000.00' === $x['preis'] && 'sappdose.sqlite' === $x['dateien'][0]['name'] && 1 === count( $x['dateien'] ), 'nur SQLite: nur die Datenbank' );
pruefe( null === Sappdose_Kasse::produkt( 'monographien+gibtsnicht' ) && null === Sappdose_Kasse::produkt( 'paracetamol+person' ) && null === Sappdose_Kasse::produkt( 'Monographien+person' ), 'unbekannte Positionen und Codes' );
$_GET = array( 'kaufen' => 'monographien' );
$h    = Sappdose_Kasse::seite( 'https://test.ch/suche/' );
pruefe( 3 === substr_count( $h, 'name="position[]"' ) && 1 === substr_count( $h, ' checked' ) && str_contains( $h, 'CHF 1000.– pro Jahr' ), 'Kaufseite mit drei Kästchen, erstes angekreuzt' );
$_GET = array();

// ----------------------------------------------------- Ganzer Ablauf (rustpay ganzer_ablauf)
$r = Sappdose_Kasse::bestellen( 'paracetamol', 'Anna Müller', 'anna@example.org' );
$b = $r['bestellung'];
pruefe( 1 === $b['id'] && $r['mail'], 'Bestellung angelegt, Mail gesendet' );
pruefe( Sappdose_Rechnung::scor_gueltig( $b['referenz'] ) && 'RF81K00000001' === $b['referenz'], "SCOR-Referenz aus der Nummer: {$b['referenz']}" );
pruefe( 1 === count( $post ) && 'anna@example.org' === $post[0]['an'] && str_starts_with( $post[0]['anhang'][1], '%PDF' ) && 'Rechnung_1.pdf' === $post[0]['anhang'][0], 'Rechnungsmail mit PDF im Anhang' );
pruefe( str_contains( $post[0]['text'], $b['referenz'] ) && str_contains( $post[0]['text'], 'wp-json/sappdose/v1/rechnung/' . $b['rechnung_schluessel'] ), 'Mail nennt Referenz und Rechnungslink' );
pruefe( null !== Sappdose_Kasse::bestand()->nach_rechnung( $b['rechnung_schluessel'] ) && null === Sappdose_Kasse::bestand()->nach_rechnung( str_repeat( '0', 64 ) ), 'Rechnung über ihren Schlüssel' );
pruefe( str_contains( Sappdose_Kasse::rechnung( Sappdose_Kasse::produkt( 'paracetamol' ), $b )->nutzdaten(), "SAPP-Monographie Paracetamol (Bestellung 1)" ), 'Mitteilung im QR-Code' );
pruefe( is_string( Sappdose_Kasse::gueltige_bestellung( str_repeat( 'a', 64 ) ) ), 'vor der Freigabe kein Download' );

pruefe( Sappdose_Kasse::freigeben( 1 ), 'Freigabe, Mail gesendet' );
$f = Sappdose_Kasse::bestand()->nach_id( 1 );
pruefe( 2 === count( $post ) && str_contains( $post[1]['text'], 'sappdose_download=' . $f['download_schluessel'] ), 'Download-Mail mit Link' );
pruefe( Sappdose_Bestand::schluessel_gueltig( $f['download_schluessel'] ) && $f['gueltig_bis'] > time() + 29 * 86400, 'Download-Schlüssel 64 Hex, 30 Tage gültig' );
Sappdose_Kasse::freigeben( 1 );
pruefe( Sappdose_Kasse::bestand()->nach_id( 1 )['download_schluessel'] === $f['download_schluessel'], 'zweite Freigabe behält den Schlüssel' );
$gb = Sappdose_Kasse::gueltige_bestellung( $f['download_schluessel'] );
pruefe( is_array( $gb ) && 'paracetamol' === $gb[1]['id'], 'Download gültig' );
Sappdose_Kasse::bestand()->download_zaehlen( 1 );
pruefe( 1 === Sappdose_Kasse::bestand()->nach_id( 1 )['downloads'], 'Downloads gezählt' );
$sql->ausfuehren( 'UPDATE bestellung SET gueltig_bis = ? WHERE id = 1', array( time() - 1 ) );
pruefe( str_contains( (string) Sappdose_Kasse::gueltige_bestellung( $f['download_schluessel'] ), 'abgelaufen' ), 'abgelaufener Link' );
pruefe( str_contains( (string) Sappdose_Kasse::gueltige_bestellung( 'falsch' ), 'nicht gültig' ), 'falscher Schlüssel' );

// ----------------------------------------------------- Falsche Eingaben (rustpay falsche_eingaben)
wirft( fn() => Sappdose_Kasse::bestellen( 'paracetamol', 'A', 'keine' ), 'Mailadresse ungültig', 'Mailadresse' );
wirft( fn() => Sappdose_Kasse::bestellen( 'paracetamol', 'A', "a@b.ch\r\nBcc: x@y.ch" ), 'Kopfzeilen in der Mailadresse', 'Mailadresse' );
wirft( fn() => Sappdose_Kasse::bestellen( 'paracetamol', '', 'a@b.ch' ), 'Name fehlt', 'Namen' );
wirft( fn() => Sappdose_Kasse::bestellen( 'gibtsnicht', 'A', 'a@b.ch' ), 'unbekanntes Produkt', 'Angebot' );
$vorher = count( Sappdose_Kasse::bestand()->alle() );
pruefe( null === Sappdose_Kasse::bestellen( 'paracetamol', 'A', 'a@b.ch', 'http://spam' ) && count( Sappdose_Kasse::bestand()->alle() ) === $vorher, 'Roboter-Falle: keine Bestellung' );
for ( $i = 0; $i < 4; $i++ ) {
	Sappdose_Kasse::bestellen( 'paracetamol', 'Anna', 'anna@example.org' );
}
wirft( fn() => Sappdose_Kasse::bestellen( 'paracetamol', 'Anna', 'anna@example.org' ), 'höchstens 5 Bestellungen je Adresse und Stunde', 'Zu viele' );

// ----------------------------------------------------- Seiten
$_GET = array( 'kaufen' => 'paracetamol' );
$h    = Sappdose_Kasse::seite( 'https://test.ch/suche/' );
pruefe( str_contains( $h, 'CHF 30.–' ) && str_contains( $h, 'name="sappdose_kaufen" value="paracetamol"' ) && str_contains( $h, 'name="webseite"' ), 'Kaufseite mit Formular und Falle' );
$_GET = array( 'kaufen' => 'gibtsnicht' );
$GLOBALS['status'] = 200;
Sappdose_Kasse::seite( 'https://test.ch/suche/' );
pruefe( 404 === $GLOBALS['status'], 'Kaufseite unbekannt: 404' );
$_GET = array( 'sappdose_bestellt' => $b['rechnung_schluessel'] );
pruefe( str_contains( Sappdose_Kasse::seite( 'x' ), $b['referenz'] ), 'Dankeseite mit Referenz' );
$frisch = Sappdose_Kasse::bestand()->freigeben( 2, 30 );
$_GET   = array( 'sappdose_download' => $frisch['download_schluessel'] );
pruefe( str_contains( Sappdose_Kasse::seite( 'x' ), 'sappdose/v1/datei/' . $frisch['download_schluessel'] . '/1' ), 'Downloadseite mit Dateilink' );
$GLOBALS['optionen']['sappdose_kasse_aktiv'] = '0';
pruefe( '' === Sappdose_Kasse::knopf( 'Paracetamol', 'x' ), 'Kasse aus: kein Kauf-Knopf' );
pruefe( str_contains( Sappdose_Kasse::seite( 'x' ), 'sappdose/v1/datei/' ), 'Kasse aus: verkaufte Download-Links gelten weiter' );
$GLOBALS['optionen']['sappdose_kasse_aktiv'] = '1';
pruefe( str_contains( Sappdose_Kasse::knopf( 'Paracetamol', 'https://test.ch/suche/?wirkstoff=paracetamol' ), 'kaufen=paracetamol' ), 'Kasse an: Kauf-Knopf' );
pruefe( 'CHF 50.– für ein Jahr' === Sappdose_Kasse::preis( array( 'waehrung' => 'CHF', 'preis' => '50.00', 'zeitraum' => 'für ein Jahr' ) ), 'Preis ganze Franken mit Zeitraum' );
pruefe( 'CHF 12.50' === Sappdose_Kasse::preis( array( 'waehrung' => 'CHF', 'preis' => '12.50' ) ), 'Preis mit Rappen' );
pruefe( 'paracetamol' === ( Sappdose_Kasse::produkt_fuer_titel( 'Paracetamol' )['id'] ?? null ), 'Beitragstitel → Produkt' );
pruefe( null === Sappdose_Kasse::produkt_fuer_titel( 'Omeprazol' ), 'Beitragstitel ohne Monographie → kein Produkt' );
pruefe( null === Sappdose_Kasse::produkt_fuer_titel( 'Para' ), 'zu kurzer Titel → kein Produkt' );
$GLOBALS['optionen']['sappdose_seite'] = 1048;
$GLOBALS['seite_id'] = 173;
pruefe( '' === Sappdose_Kasse::knopf( 'Paracetamol', 'x' ), 'Kasse an, aber andere Seite: kein Kauf-Knopf' );
$GLOBALS['seite_id'] = 1048;
pruefe( '' !== Sappdose_Kasse::knopf( 'Paracetamol', 'x' ), 'Kasse an, Kassenseite: Kauf-Knopf' );
unset( $GLOBALS['optionen']['sappdose_seite'] );
$GLOBALS['seite_id'] = 0;

$rp = Sappdose_Kasse::bestellen( 'monographien+person+sqlite', 'Institut X', 'x@example.org' );
pruefe( '1050.00' === $rp['bestellung']['betrag'] && 'monographien+person+sqlite' === $rp['bestellung']['produkt'], 'Bestellung mit zwei Positionen: Betrag und Code' );

// ----------------------------------------------------- Verborgene Positionen
$verb = json_decode( json_encode( Sappdose_Kasse::grundprodukt( 'monographien' ) ), true );
foreach ( $verb['positionen'] as $i => $o ) {
	$verb['positionen'][ $i ]['verborgen'] = 'person' !== $o['id'];
}
$ref  = new ReflectionMethod( 'Sappdose_Kasse', 'angebot' );
$ref->setAccessible( true );
pruefe( array( 'person' ) === array_keys( $ref->invoke( null, $verb ) ), 'verborgene Positionen nicht im Angebot' );

// ----------------------------------------------------- Persönliche Bestellseite
$bp   = $rp['bestellung'];
$mail = end( $post );
pruefe( str_contains( $mail['text'], 'sappdose_bestellt=' . $bp['rechnung_schluessel'] ), 'Rechnungsmail mit Link zur persönlichen Bestellseite' );
$_GET = array( 'sappdose_bestellt' => $bp['rechnung_schluessel'] );
$h    = Sappdose_Kasse::seite( 'x' );
pruefe( str_contains( $h, 'Zahlung ausstehend' ) && str_contains( $h, 'Lesezeichen' ) && ! str_contains( $h, 'sappdose/v1/datei/' ), 'Bestellseite vor der Zahlung: Stand, keine Dateien' );
Sappdose_Kasse::freigeben( (int) $bp['id'] );
$dl = Sappdose_Kasse::bestand()->nach_id( (int) $bp['id'] )['download_schluessel'];
pruefe( str_contains( end( $post )['text'], 'sappdose_bestellt=' . $bp['rechnung_schluessel'] ), 'Download-Mail nennt auch die Bestellseite' );
$h = Sappdose_Kasse::seite( 'x' );
pruefe( str_contains( $h, 'Zahlung eingegangen' ) && str_contains( $h, 'sappdose/v1/datei/' . $dl . '/2' ), 'Bestellseite nach der Zahlung: Dateien ohne Mail' );
$_GET = array();

// ----------------------------------------------------- Verweis (Morphin → Codein) und Stand aus dem Admin
$mono = Sappdose_Kasse::grundprodukt( 'monographien' );
$h    = Sappdose_Kasse::monographie_kasten( 'Morphin', $mono );
pruefe( str_contains( $h, 'SAPP-Monographie Paracetamol' ) && str_contains( $h, 'Morphin wird in der SAPP-Monographie Paracetamol behandelt' ), 'Verweis über «auch»' );
pruefe( 'monographien' === ( Sappdose_Kasse::produkt_fuer_titel( 'Morphin' )['id'] ?? null ), 'Beitrag mit Verweis → Produkt' );
pruefe( ! str_contains( Sappdose_Kasse::monographie_kasten( 'Paracetamol', $mono ), 'behandelt' ), 'ohne Verweis kein Hinweis' );
$GLOBALS['optionen']['sappdose_datei_stand'] = array( "$ordner/paracetamol.pdf" => '7.2026' );
$_GET = array( 'kaufen' => 'monographien' );
pruefe( str_contains( Sappdose_Kasse::seite( 'x' ), 'Paracetamol <span class="sappdose-stand-klein">7.2026</span>' ), 'Stand aus dem Admin' );
$_GET = array();

// ----------------------------------------------------- Rechnungskopf (A4)
$E  = 'Sappdose_Kasse_Einstellungen';
$pr = Sappdose_Kasse::produkt( 'monographien+person' );
pruefe( null === $E::kopf( $pr, $bp ) && str_contains( Sappdose_Kasse::rechnung( $pr, $bp )->pdf(), '/MediaBox [0 0 595.276 297.638]' ), 'ohne Logo und Text: nur der Zahlteil' );
$GLOBALS['optionen'][ $E::OPTION ] = array( 'text' => "Zahlbar innert 30 Tagen.\n\nVielen Dank!" );
$re  = Sappdose_Kasse::rechnung( $pr, $bp );
$pdf = $re->pdf();
pruefe( str_contains( $pdf, '/MediaBox [0 0 595.276 841.89]' ) && str_contains( $pdf, 'Zahlbar innert 30 Tagen.' ) && str_contains( $pdf, 'Rechnung Nr. ' . $bp['id'] ), 'mit Text: A4 mit Nummer und Text' );
$re->kopf = null;
pruefe( $re->nutzdaten() === Sappdose_Kasse::rechnung( $pr, $bp )->nutzdaten(), 'QR-Daten mit und ohne Kopf gleich' );
pruefe( Sappdose_Rechnung::text_hoehe( str_repeat( "Zeile\n", 20 ) ) > Sappdose_Rechnung::TEXT_MAX && Sappdose_Rechnung::text_hoehe( "kurz\n\nkurz" ) < Sappdose_Rechnung::TEXT_MAX, 'zu langer Text wird erkannt' );
// Kleinstes JPEG-Gerüst (SOF0, 100 × 50, 3 Farben): nur die Masse zählen.
$jpg = hex2bin( 'ffd8ffc00011080032006403012200021101031101ffd9' );
$pp  = new Sappdose_Pdf( 210, 297 );
pruefe( abs( $pp->jpeg( $jpg, 20, 12, 95, 28 ) - 28 ) < 0.01 && str_contains( $pp->ausgeben(), '/Width 100 /Height 50 /ColorSpace /DeviceRGB' ), 'Logo eingepasst und eingebettet' );
wirft( fn() => $pp->jpeg( 'kein Bild', 0, 0, 10, 10 ), 'Logo kein JPEG', 'JPEG' );

// ----------------------------------------------------- Erinnerungen
pruefe( array( 30, 7 ) === $E::tage_lesen( ' 7; 30,7 ' ), 'Tage lesen: sortiert, ohne Doppel' );
wirft( fn() => $E::tage_lesen( '30, bald' ), 'Tage ungültig', 'Tage' );
wirft( fn() => $E::tage_lesen( '' ), 'Tage leer', '1 bis 5' );
$sql->ausfuehren( 'DELETE FROM bestellung WHERE id <> ?', array( (int) $bp['id'] ) );
$ab    = Sappdose_Kasse::bestand()->nach_id( (int) $bp['id'] )['gueltig_bis'];
$post  = array();
$lauf  = fn( $vorher ) => $E::erinnern( $ab - $vorher * 86400 )['gesendet'];
pruefe( 0 === $lauf( 20 ) && ! $post, 'Erinnerungen ausgeschaltet: keine Mail' );
$GLOBALS['optionen'][ $E::OPTION ]['erinnern'] = true;
pruefe( 0 === $lauf( 31 ), '31 Tage vorher: noch nichts' );
pruefe( 1 === $lauf( 30 ) && 0 === $lauf( 30 ) && 0 === $lauf( 8 ), '30 Tage vorher: genau eine Mail' );
pruefe( str_contains( $post[0]['text'], 'Guten Tag Institut X' ) && str_contains( $post[0]['text'], 'kaufen=monographien' ) && str_contains( $post[0]['betreff'], Sappdose_Kasse::datum( $ab ) ) && ! preg_match( '/\{[a-z]+\}/', $post[0]['text'] . $post[0]['betreff'] ), 'Erinnerung mit Name, Link und Datum' );
pruefe( str_ends_with( rtrim( $post[0]['text'] ), "Grüsse\nSAPP" ) && 'SAPP' === Sappdose_Kasse::absender_name(), 'Erinnerung unterschreibt mit dem Namen aus «absender», nicht mit dem Gläubiger' );
$gut = Sappdose_Kasse::$senden;
Sappdose_Kasse::$senden = static fn() => false;
pruefe( 1 === $E::erinnern( $ab - 7 * 86400 )['fehler'], 'Mail geht nicht weg: Fehler gezählt' );
Sappdose_Kasse::$senden = $gut;
pruefe( 1 === $lauf( 6 ) && 0 === $lauf( 1 ), 'am nächsten Tag nachgeholt, dann keine mehr' );
pruefe( 0 === $lauf( 0 ) && 0 === $lauf( -1 ), 'abgelaufen: keine Mail' );
Sappdose_Kasse::freigeben( (int) $bp['id'] );
pruefe( $ab === Sappdose_Kasse::bestand()->nach_id( (int) $bp['id'] )['gueltig_bis'], '«Link erneut senden» verlängert nicht' );
$sql->ausfuehren( 'UPDATE bestellung SET erinnert = NULL', array() );
$nb = Sappdose_Kasse::bestellen( 'monographien+sqlite', 'Institut X', 'x@example.org' )['bestellung'];
Sappdose_Kasse::freigeben( (int) $nb['id'] );
$nb = Sappdose_Kasse::bestand()->nach_id( (int) $nb['id'] );
pruefe( abs( $nb['gueltig_bis'] - time() - 365 * 86400 ) < 5, 'andere Position: Laufzeit ab heute' );
$neu = Sappdose_Kasse::bestellen( 'monographien+person+sqlite', 'Institut X', 'X@example.org' )['bestellung'];
Sappdose_Kasse::freigeben( (int) $neu['id'] );
$neu = Sappdose_Kasse::bestand()->nach_id( (int) $neu['id'] );
pruefe( $ab + 365 * 86400 === $neu['gueltig_bis'] && is_array( Sappdose_Kasse::gueltige_bestellung( $neu['download_schluessel'] ) ), 'Erneuerung schliesst an das alte Jahr an und gilt sofort' );
pruefe( 0 === $E::erinnern( $ab - 7 * 86400 )['gesendet'], 'schon erneuert: keine Erinnerung' );
$sql->ausfuehren( 'UPDATE bestellung SET bezahlt = NULL WHERE id = ?', array( (int) $neu['id'] ) );
pruefe( 1 <= $E::erinnern( $ab - 7 * 86400 )['gesendet'], 'Erneuerung bestellt, aber nicht bezahlt: Erinnerung' );
$sql->ausfuehren( 'UPDATE bestellung SET gueltig_bis = ? WHERE id = ?', array( time() - 1, (int) $bp['id'] ) );
wirft( fn() => Sappdose_Kasse::freigeben( (int) $bp['id'] ), 'abgelaufen: kein erneutes Senden', 'abgelaufen' );
pruefe( null === $E::stufe( array( 'bezahlt' => 1, 'gueltig_bis' => 30 * 86400, 'erinnert' => null ), array( 30 ), 30, 0 ), 'Stufe nicht kürzer als die Laufzeit: gilt nicht' );
$sql->ausfuehren( 'DELETE FROM bestellung', array() );
for ( $i = 0; $i < $E::JE_LAUF + 3; $i++ ) {
	$bm = Sappdose_Kasse::bestand()->anlegen( 'monographien+person', "M $i", "m$i@example.org", '50.00', 'CHF' );
	Sappdose_Kasse::bestand()->freigeben( $bm['id'], 5 );
}
$l1 = $E::erinnern();
pruefe( $E::JE_LAUF === $l1['gesendet'] && 3 === $l1['rest'] && 3 === $E::erinnern()['gesendet'], 'viele Mitglieder: in Portionen, niemand doppelt' );
$sql->ausfuehren( 'UPDATE bestellung SET erinnert = NULL', array() );
$weg = $konfig;
foreach ( $weg['produkte'] as $i => $wp ) {
	$weg['produkte'][ $i ]['verborgen'] = true;
}
Sappdose_Kasse::konfig_setzen( $weg, new Sappdose_Bestand( $sql ) );
pruefe( 0 === $E::erinnern()['gesendet'], 'ausgeblendetes Produkt: keine Erinnerung (Link ginge ins Leere)' );
Sappdose_Kasse::konfig_setzen( $konfig, new Sappdose_Bestand( $sql ) );
unset( $GLOBALS['optionen'][ $E::OPTION ] );

// ----------------------------------------------------- Öffentliche Kaufseite und Testbetrieb
$eins = $konfig;
$eins['produkte'][0]['verborgen'] = true;
$_GET = array();
$_POST = array();
Sappdose_Kasse::konfig_setzen( $eins, new Sappdose_Bestand( $sql ) );
$h = Sappdose_Kasse::shortcode();
pruefe( str_contains( $h, 'value="monographien"' ) && ! str_contains( $h, 'name="name"' ) && str_contains( $h, 'Rechnung anfordern' ) && ! str_contains( $h, 'Testbetrieb' ), '[sappdose_kasse] mit einem Angebot: gleich das Formular' );
$_GET = array( 'kaufen' => 'paracetamol' );
pruefe( str_contains( Sappdose_Kasse::seite( 'x' ), 'gibt es nicht' ), 'verborgenes Produkt nicht käuflich' );
$_GET = array();
$eins['glaeubiger']['name'] = 'TEST Muster AG';
Sappdose_Kasse::konfig_setzen( $eins, new Sappdose_Bestand( $sql ) );
$tb = Sappdose_Kasse::bestellen( 'monographien+person', 'T', 't@example.org' )['bestellung'];
$h  = Sappdose_Kasse::shortcode();
$_GET = array( 'sappdose_bestellt' => $tb['rechnung_schluessel'] );
pruefe( str_contains( $h, 'Testbetrieb' ) && str_starts_with( end( $post )['text'], 'TESTBETRIEB' ) && str_contains( Sappdose_Kasse::seite( 'x' ), 'Testbetrieb' ), 'Testkonto: Hinweis auf Kaufseite, Bestellseite und in der Mail' );
$_GET = array();

array_map( 'unlink', glob( "$ordner/*" ) );
rmdir( $ordner );
echo $fehler ? "\n$fehler Fehler\n" : "\nalles in Ordnung\n";
exit( $fehler ? 1 : 0 );
