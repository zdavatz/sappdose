<?php
/**
 * Kasse: Verkauf der SAPP-Monographien gegen Schweizer QR-Rechnung, wie
 * rustpay (github.com/zdavatz/rustpay), aber in PHP auf sappdose.ch:
 *
 *   1. Kaufseite (?kaufen=<produkt>): Name und Mailadresse eingeben.
 *   2. Bestellung mit eigener SCOR-Referenz anlegen, QR-Rechnung erzeugen und
 *      mailen (PDF im Anhang, Kopie an «kopie»).
 *   3. Die SAPP prüft den Zahlungseingang im E-Banking und klickt im
 *      WordPress-Admin unter «SAPPdose Kasse» auf «bezahlt – Link senden».
 *   4. Der Käufer bekommt einen Download-Link, «gueltig_tage» lang gültig.
 *      Die PDFs liegen in .sappdose/ (nicht öffentlich), die Kasse liefert sie.
 *
 * Konfiguration: .sappdose/kasse.json neben wp-content (Vorlage
 * wordpress/kasse.json.beispiel), Schalter «Kasse aktiv» in den Einstellungen.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

final class Sappdose_Kasse {

	/** Höchstens so viele Bestellungen je Mailadresse und Stunde. */
	public const JE_STUNDE = 5;

	private static ?array $konfig       = null;
	private static ?string $konfig_fehler = null;
	private static ?Sappdose_Bestand $bestand = null;
	private static ?string $formular_fehler = null;

	/** Für Tests: anderer Mailversand, andere Datenbank, andere Konfiguration. */
	public static $senden = null;

	public static function start(): void {
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		add_action( 'template_redirect', array( self::class, 'formular_verarbeiten' ), 5 );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_sappdose_freigeben', array( self::class, 'admin_freigeben' ) );
		add_action( 'admin_post_sappdose_hochladen', array( self::class, 'admin_hochladen' ) );
		add_shortcode( 'sappdose_kasse', array( self::class, 'shortcode' ) );
		add_filter( 'the_content', array( self::class, 'beitrag_kasten' ), 20 );
	}

	public static function aktiv(): bool {
		return '1' === (string) get_option( 'sappdose_kasse_aktiv', '0' ) && null !== self::konfig();
	}

	/**
	 * Kauf-Knöpfe und Bestellformular gibt es nur auf der Seite aus der
	 * Einstellung «sappdose_seite» (falls gesetzt). So kann die Suche schon auf
	 * einer öffentlichen Seite stehen, während die Kasse nur auf der Testseite
	 * läuft. Rechnungs- und Download-Links gelten überall.
	 */
	public static function hier_aktiv(): bool {
		if ( ! self::aktiv() ) {
			return false;
		}
		$id = (int) get_option( 'sappdose_seite', 0 );
		return $id <= 0 || ! function_exists( 'get_queried_object_id' ) || get_queried_object_id() === $id;
	}

	/** Testkonto: der Name des Gläubigers beginnt mit «TEST». */
	public static function testbetrieb(): bool {
		return str_starts_with( (string) ( self::konfig()['glaeubiger']['name'] ?? '' ), 'TEST' );
	}

	private static function test_hinweis(): string {
		return self::testbetrieb() ? '<p class="sappdose-fehler"><strong>Testbetrieb:</strong> Auf der Rechnung steht ein Testkonto. Bitte noch nicht bezahlen.</p>' : '';
	}

	/* ------------------------------------------------------- Konfiguration */

	public static function konfig_pfad(): string {
		return defined( 'SAPPDOSE_KASSE' ) && SAPPDOSE_KASSE ? (string) SAPPDOSE_KASSE : dirname( WP_CONTENT_DIR ) . '/.sappdose/kasse.json';
	}

	/** Für Tests. */
	public static function konfig_setzen( ?array $k, ?Sappdose_Bestand $b = null ): void {
		self::$konfig        = $k ? self::pruefen( $k, sys_get_temp_dir() ) : null;
		self::$konfig_fehler = null;
		self::$bestand       = $b;
	}

	/** Geprüfte Konfiguration oder null (Fehler in konfig_fehler()). */
	public static function konfig(): ?array {
		if ( null !== self::$konfig || null !== self::$konfig_fehler ) {
			return self::$konfig;
		}
		$pfad = self::konfig_pfad();
		try {
			if ( ! is_readable( $pfad ) ) {
				throw new RuntimeException( "Konfiguration fehlt: $pfad" );
			}
			$k = json_decode( (string) file_get_contents( $pfad ), true, 32, JSON_THROW_ON_ERROR );
			self::$konfig = self::pruefen( is_array( $k ) ? $k : array(), dirname( $pfad ) );
		} catch ( Throwable $e ) {
			self::$konfig_fehler = $e->getMessage();
		}
		return self::$konfig;
	}

	public static function konfig_fehler(): ?string {
		self::konfig();
		return self::$konfig_fehler;
	}

	/** Prüft und ergänzt die Konfiguration; relative Dateipfade gelten ab $ordner. */
	public static function pruefen( array $k, string $ordner ): array {
		$g = $k['glaeubiger'] ?? null;
		if ( ! is_array( $g ) ) {
			throw new InvalidArgumentException( 'glaeubiger fehlt' );
		}
		foreach ( array( 'iban', 'name', 'plz', 'ort' ) as $f ) {
			if ( '' === trim( (string) ( $g[ $f ] ?? '' ) ) ) {
				throw new InvalidArgumentException( "glaeubiger.$f fehlt" );
			}
		}
		$g['iban']       = Sappdose_Rechnung::iban_pruefen( $g['iban'] );
		$g['land']       = $g['land'] ?? 'CH';
		$k['glaeubiger'] = $g;
		if ( ! self::adresse_gueltig( self::nur_adresse( (string) ( $k['absender'] ?? '' ) ) ) ) {
			throw new InvalidArgumentException( 'absender fehlt oder ist keine Mailadresse, etwa «SAPP <info@sappinfo.ch>»' );
		}
		if ( ! empty( $k['antwort_an'] ) && ! self::adresse_gueltig( (string) $k['antwort_an'] ) ) {
			throw new InvalidArgumentException( 'antwort_an ist keine Mailadresse' );
		}
		if ( ! empty( $k['kopie'] ) && ! self::adresse_gueltig( (string) $k['kopie'] ) ) {
			throw new InvalidArgumentException( 'kopie ist keine Mailadresse' );
		}
		$produkte = array();
		foreach ( (array) ( $k['produkte'] ?? array() ) as $p ) {
			$id = (string) ( $p['id'] ?? '' );
			if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', $id ) ) {
				throw new InvalidArgumentException( "Produkt-ID «{$id}»: Kleinbuchstaben, Ziffern, Bindestrich" );
			}
			if ( isset( $produkte[ $id ] ) ) {
				throw new InvalidArgumentException( "Produkt $id doppelt" );
			}
			if ( '' === trim( (string) ( $p['titel'] ?? '' ) ) ) {
				throw new InvalidArgumentException( "Produkt $id: titel fehlt" );
			}
			if ( ! preg_match( '/^\d{1,7}\.\d{2}$/', (string) ( $p['preis'] ?? '' ) ) || (float) $p['preis'] <= 0 ) {
				throw new InvalidArgumentException( "Produkt $id: preis wie «50.00»" );
			}
			$p['waehrung']     = $p['waehrung'] ?? 'CHF';
			if ( ! in_array( $p['waehrung'], array( 'CHF', 'EUR' ), true ) ) {
				throw new InvalidArgumentException( "Produkt $id: waehrung CHF oder EUR" );
			}
			$p['gueltig_tage'] = max( 1, (int) ( $p['gueltig_tage'] ?? 30 ) );
			$p['beschreibung'] = (string) ( $p['beschreibung'] ?? '' );
			$p['wirkstoffe']   = array_values( array_map( 'strval', (array) ( $p['wirkstoffe'] ?? array() ) ) );
			$dateien_von       = static function ( $liste, string $wo ) use ( $ordner ): array {
				$dateien = array();
				foreach ( (array) $liste as $d ) {
					$pfad = (string) ( $d['pfad'] ?? '' );
					if ( '' === $pfad || '' === trim( (string) ( $d['name'] ?? '' ) ) ) {
						throw new InvalidArgumentException( "$wo: Datei braucht name und pfad" );
					}
					$dateien[] = array(
						'name'  => (string) $d['name'],
						'titel' => trim( (string) ( $d['titel'] ?? '' ) ),
						'stand' => trim( (string) ( $d['stand'] ?? '' ) ),
						'auch'  => array_values( array_map( 'strval', (array) ( $d['auch'] ?? array() ) ) ),
						'pfad'  => str_starts_with( $pfad, '/' ) ? $pfad : rtrim( $ordner, '/' ) . '/' . $pfad,
					);
				}
				if ( ! $dateien ) {
					throw new InvalidArgumentException( "$wo: keine Dateien" );
				}
				return $dateien;
			};
			$p['dateien'] = $dateien_von( $p['dateien'] ?? array(), "Produkt $id" );
			// Positionen (Kästchen beim Kauf, frei kombinierbar), z.B. «1 Person»,
			// «Institution», «SQLite-Datenbank». «monographien»: true heisst, die
			// Dateien des Produkts gehören dazu; eigene Dateien unter «dateien».
			$liste = array();
			foreach ( (array) ( $p['positionen'] ?? array() ) as $o ) {
				$oid = (string) ( $o['id'] ?? '' );
				if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,19}$/', $oid ) || isset( $liste[ $oid ] ) ) {
					throw new InvalidArgumentException( "Produkt $id: Position braucht eindeutige id (Kleinbuchstaben, Ziffern, Bindestrich)" );
				}
				if ( '' === trim( (string) ( $o['titel'] ?? '' ) ) || ! preg_match( '/^\d{1,7}\.\d{2}$/', (string) ( $o['preis'] ?? '' ) ) ) {
					throw new InvalidArgumentException( "Produkt $id, $oid: titel und preis wie «50.00»" );
				}
				$o['monographien'] = ! empty( $o['monographien'] );
				$o['verborgen']    = ! empty( $o['verborgen'] ); // nicht anbieten, bestehende Bestellungen gelten weiter
				$o['dateien']      = empty( $o['dateien'] ) ? array() : $dateien_von( $o['dateien'], "Produkt $id, $oid" );
				if ( ! $o['monographien'] && ! $o['dateien'] ) {
					throw new InvalidArgumentException( "Produkt $id, $oid: weder monographien noch dateien" );
				}
				$liste[ $oid ] = $o;
			}
			$p['positionen'] = $liste;
			$produkte[ $id ] = $p;
		}
		$k['produkte'] = $produkte;
		return $k;
	}

	/**
	 * Produkt zu einem Bestell-Code: «monographien+person», «monographien+person+sqlite»,
	 * «monographien+institution+person+sqlite». Hat das Produkt Positionen, muss
	 * mindestens eine gewählt sein; Titel, Preis und Dateien werden daraus
	 * zusammengesetzt, «id» ist danach der vollständige Code (Positionen sortiert).
	 */
	public static function produkt( string $code ): ?array {
		if ( ! preg_match( '/^([a-z0-9][a-z0-9-]*)((?:\+[a-z0-9-]+)*)$/', $code, $m ) ) {
			return null;
		}
		$p = self::konfig()['produkte'][ $m[1] ] ?? null;
		if ( ! $p ) {
			return null;
		}
		$gewaehlt = array_values( array_unique( array_filter( explode( '+', $m[2] ?? '' ) ) ) );
		if ( empty( $p['positionen'] ) ) {
			return $gewaehlt ? null : $p;
		}
		if ( ! $gewaehlt ) {
			return null;
		}
		sort( $gewaehlt );
		$rappen  = 0;
		$titel   = array();
		$dateien = array();
		foreach ( array_keys( $p['positionen'] ) as $oid ) { // Reihenfolge wie in der Konfiguration
			if ( ! in_array( $oid, $gewaehlt, true ) ) {
				continue;
			}
			$o       = $p['positionen'][ $oid ];
			$rappen += (int) round( (float) $o['preis'] * 100 );
			$titel[] = $o['titel'];
			foreach ( array_merge( $o['monographien'] ? $p['dateien'] : array(), $o['dateien'] ) as $d ) {
				$dateien[ $d['pfad'] ] = $d;
			}
		}
		if ( count( $titel ) !== count( $gewaehlt ) ) {
			return null; // unbekannte Position
		}
		$p['basis']   = $m[1];
		$p['id']      = $m[1] . '+' . implode( '+', $gewaehlt );
		$p['titel']   = $p['titel'] . ': ' . implode( ', ', $titel );
		$p['preis']   = sprintf( '%d.%02d', intdiv( $rappen, 100 ), $rappen % 100 );
		$p['dateien'] = array_values( $dateien );
		return $p;
	}

	/** Grundprodukt so, wie es in der Konfiguration steht (für die Kaufseite). */
	public static function grundprodukt( string $id ): ?array {
		return self::konfig()['produkte'][ $id ] ?? null;
	}

	/** Positionen, die zum Kauf angeboten werden (ohne «verborgen»: true). */
	private static function angebot( array $p ): array {
		return array_filter( $p['positionen'] ?? array(), static fn( $o ) => empty( $o['verborgen'] ) );
	}

	/** Produkte zu einem Wirkstoff (Liste «wirkstoffe» im Produkt, Gross/klein egal). */
	public static function produkte_fuer( string $wirkstoff ): array {
		$w = mb_strtolower( $wirkstoff );
		return array_values( array_filter( self::konfig()['produkte'] ?? array(), static fn( $p ) => in_array( $w, array_map( 'mb_strtolower', $p['wirkstoffe'] ), true ) ) );
	}

	/**
	 * Produkt zu einem Beitrags- oder Wirkstofftitel. Die Titel der Beiträge
	 * weichen von den Wirkstoffen der XLSX ab («Valproinsäure» ↔ «Valproat»,
	 * «Baldrian» ↔ «Baldrianpräparate»), darum Vergleich über die ersten
	 * sechs Buchstaben.
	 */
	public static function produkt_fuer_titel( string $titel ): ?array {
		$t = self::stamm( $titel );
		if ( strlen( $t ) < 5 ) {
			return null;
		}
		foreach ( self::konfig()['produkte'] ?? array() as $p ) {
			// Auch die Dateinamen («Amitriptylin-SAPP-final4-….pdf»), falls die
			// XLSX den Wirkstoff anders schreibt («Amitryptilin»).
			$namen = array_merge(
				$p['wirkstoffe'],
				array_map( static fn( $d ) => strtok( (string) $d['name'], '-' ), $p['dateien'] ?? array() ),
				...array_map( static fn( $d ) => $d['auch'] ?? array(), $p['dateien'] ?? array() )
			);
			foreach ( $namen as $w ) {
				$s = self::stamm( (string) $w );
				if ( $s === $t || substr( $s, 0, 6 ) === substr( $t, 0, 6 ) ) {
					return $p;
				}
			}
		}
		return null;
	}

	private static function stamm( string $s ): string {
		$s = strtr( mb_strtolower( $s ), array( 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss' ) );
		return (string) preg_replace( '/[^a-z]/', '', $s );
	}

	public static function kauf_url( array $p ): string {
		return add_query_arg( 'kaufen', $p['id'], self::seite_url() );
	}

	/**
	 * Die Monographie zu einem Namen: über Titel bzw. Dateiname, sonst über
	 * «auch» (z.B. Codein mit «auch»: ["Morphin"]). Zweiter Wert: über «auch».
	 */
	public static function datei_fuer( string $name, array $p ): array {
		$t = self::stamm( $name );
		foreach ( array( false, true ) as $verweis ) {
			foreach ( $p['dateien'] ?? array() as $d ) {
				$namen = $verweis ? ( $d['auch'] ?? array() ) : array( $d['titel'] ?? '', strtok( (string) $d['name'], '-' ) );
				foreach ( $namen as $n ) {
					$s = self::stamm( (string) $n );
					if ( strlen( $s ) >= 5 && ( $s === $t || substr( $s, 0, 6 ) === substr( $t, 0, 6 ) ) ) {
						return array( $d, $verweis );
					}
				}
			}
		}
		return array( null, false );
	}

	/** Kasten «SAPP-Monographie …» mit Link zur Kaufseite. */
	public static function monographie_kasten( string $name, array $p ): string {
		list( $d, $verweis ) = self::datei_fuer( $name, $p );
		$titel = $verweis && '' !== ( $d['titel'] ?? '' ) ? $d['titel'] : $name;
		return '<section class="sappdose sappdose-kaufen sappdose-monographie-kasten"><h3>SAPP-Monographie ' . esc_html( $titel ) . '</h3>'
			. ( $verweis ? '<p>' . esc_html( $name ) . ' wird in der SAPP-Monographie ' . esc_html( $titel ) . ' behandelt.</p>' : '' )
			. '<p>Die vollständige Monographie (PDF) gibt es mit dem «' . esc_html( $p['titel'] ) . '» (' . esc_html( self::preis( $p ) ) . ').</p>'
			. '<p><a class="sappdose-knopf" href="' . esc_url( self::kauf_url( $p ) ) . '">Monographie lesen</a></p></section>';
	}

	/** Unter Beiträgen zu Wirkstoffen mit Monographie (z.B. /2024/11/03/aciclovir/). */
	public static function beitrag_kasten( $html ) {
		if ( ! is_string( $html ) || ! self::aktiv() || ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
			return $html;
		}
		$titel = html_entity_decode( wp_strip_all_tags( get_the_title() ), ENT_QUOTES, 'UTF-8' );
		$p     = self::produkt_fuer_titel( $titel );
		if ( ! $p || str_contains( $html, 'sappdose-monographie-kasten' ) ) {
			return $html;
		}
		wp_enqueue_style( 'sappdose' );
		return $html . self::monographie_kasten( $titel, $p );
	}

	public static function bestand(): Sappdose_Bestand {
		if ( null === self::$bestand ) {
			$sql = new Sappdose_Sql_Wpdb();
			if ( '2' !== (string) get_option( 'sappdose_kasse_db' ) ) { // 2: Spalte «erinnert»
				$sql->anlegen();
				update_option( 'sappdose_kasse_db', '2' );
			}
			self::$bestand = new Sappdose_Bestand( $sql );
		}
		return self::$bestand;
	}

	/* ------------------------------------------------------------- Ablauf */

	/** «SAPP <info@sappinfo.ch>» → «info@sappinfo.ch». */
	/** Name aus «absender» («SAPP <info@sappinfo.ch>» → «SAPP»), sonst der Gläubiger. */
	public static function absender_name(): string {
		$k = self::konfig();
		if ( preg_match( '/^\s*"?([^"<]*?)"?\s*<[^>]+>\s*$/', (string) $k['absender'], $m ) && '' !== $m[1] ) {
			return $m[1];
		}
		return (string) $k['glaeubiger']['name'];
	}

	private static function nur_adresse( string $s ): string {
		return preg_match( '/<([^>]+)>\s*$/', $s, $m ) ? $m[1] : trim( $s );
	}

	/** Genau ein @, Punkt im Domainteil, keine Leer- oder Steuerzeichen. */
	public static function adresse_gueltig( string $s ): bool {
		$s = trim( $s );
		return strlen( $s ) <= 254
			&& 1 === substr_count( $s, '@' )
			&& ! preg_match( '/[\s<>,;"\x00-\x1f\x7f]/', $s )
			&& (bool) preg_match( '/^[^@]+@[^@.][^@]*\.[^@.]+$/', $s )
			&& ( ! function_exists( 'is_email' ) || false !== is_email( $s ) );
	}

	public static function rechnung( array $p, array $b ): Sappdose_Rechnung {
		$mitteilung = $p['titel'] . ' (Bestellung ' . $b['id'] . ')';
		if ( mb_strlen( $mitteilung ) > 140 ) {
			$mitteilung = mb_substr( $p['titel'], 0, 120 ) . '… (Bestellung ' . $b['id'] . ')';
		}
		return new Sappdose_Rechnung( self::konfig()['glaeubiger'], $b['betrag'], $b['waehrung'], $b['referenz'], $mitteilung, Sappdose_Kasse_Einstellungen::kopf( $p, $b ) );
	}

	/**
	 * Bestellung aufnehmen. Gibt array( 'bestellung' => …, 'mail' => bool )
	 * zurück oder wirft InvalidArgumentException mit einer Meldung für den Käufer.
	 * Ausgefülltes Feld «webseite» (Falle für Roboter): so tun, als sei alles gut.
	 */
	public static function bestellen( string $produkt_id, string $name, string $email, string $webseite = '' ): ?array {
		$p = self::produkt( $produkt_id );
		if ( ! $p ) {
			throw new InvalidArgumentException( 'Dieses Angebot gibt es nicht.' );
		}
		if ( '' !== $webseite ) {
			return null;
		}
		$name  = trim( $name );
		$email = trim( $email );
		if ( '' === $name || mb_strlen( $name ) > 100 || preg_match( '/[\x00-\x1f\x7f]/', $name ) ) {
			throw new InvalidArgumentException( 'Bitte einen Namen angeben.' );
		}
		if ( ! self::adresse_gueltig( $email ) ) {
			throw new InvalidArgumentException( 'Diese Mailadresse ist nicht gültig.' );
		}
		if ( self::bestand()->anzahl_seit( $email, time() - 3600 ) >= self::JE_STUNDE ) {
			throw new InvalidArgumentException( 'Zu viele Bestellungen mit dieser Mailadresse. Bitte später noch einmal versuchen.' );
		}
		$b    = self::bestand()->anlegen( $p['id'], $name, $email, $p['preis'], $p['waehrung'] );
		$pdf  = self::rechnung( $p, $b )->pdf();
		$link = self::rechnung_url( $b['rechnung_schluessel'] );
		$k    = self::konfig();
		$mail = self::mail(
			$b['email'],
			'Rechnung: ' . $p['titel'],
			( self::testbetrieb() ? "TESTBETRIEB: Auf der Rechnung steht ein Testkonto. Bitte noch nicht bezahlen.\n\n" : '' )
			. "Guten Tag {$b['name']}\n\nvielen Dank für Ihre Bestellung «{$p['titel']}».\n\n"
			. "Betrag: {$b['waehrung']} {$b['betrag']}\nReferenz: {$b['referenz']}\n\n"
			. "Die QR-Rechnung liegt dieser Mail bei; Sie finden sie auch hier:\n$link\n\n"
			. "Bitte zahlen Sie mit dem QR-Code oder mit der Referenz. Sobald die Zahlung eingegangen ist, "
			. "erhalten Sie einen Link zum Herunterladen ({$p['gueltig_tage']} Tage gültig).\n\n"
			. "Ihre persönliche Bestellseite (bitte als Lesezeichen speichern). Dort sehen Sie den Stand und laden nach der Zahlung "
			. "die Dateien herunter, auch wenn eine Mail nicht ankommt:\n" . self::bestellung_url( $b['rechnung_schluessel'] ) . "\n\n"
			. "Freundliche Grüsse\n{$k['glaeubiger']['name']}\n",
			array( 'Rechnung_' . $b['id'] . '.pdf', $pdf )
		);
		return array( 'bestellung' => $b, 'mail' => $mail );
	}

	/** Freigabe von Hand und Mail mit dem Download-Link. Gibt zurück, ob die Mail ging. */
	public static function freigeben( int $id ): bool {
		$b0 = self::bestand()->nach_id( $id ) ?? throw new RuntimeException( 'Bestellung nicht gefunden' );
		if ( $b0['bezahlt'] && (int) $b0['gueltig_bis'] < time() ) {
			throw new RuntimeException( "Bestellung $id ist abgelaufen, dafür braucht es eine neue Bestellung" );
		}
		$p  = self::produkt( $b0['produkt'] ) ?? throw new RuntimeException( "Produkt {$b0['produkt']} nicht mehr im Angebot" );
		$b  = self::bestand()->freigeben( $id, $p['gueltig_tage'] );
		$k  = self::konfig();
		return self::mail(
			$b['email'],
			'Download: ' . $p['titel'],
			"Guten Tag {$b['name']}\n\nIhre Zahlung für «{$p['titel']}» ist eingegangen, vielen Dank.\n\n"
			. "Hier können Sie die Dateien herunterladen:\n" . self::download_url( $b['download_schluessel'] ) . "\n\n"
			. "Die Dateien finden Sie auch auf Ihrer persönlichen Bestellseite:\n" . self::bestellung_url( $b['rechnung_schluessel'] ) . "\n\n"
			. 'Der Link gilt bis ' . self::datum( (int) $b['gueltig_bis'] ) . ". Bitte geben Sie ihn nicht weiter.\n\n"
			. "Freundliche Grüsse\n{$k['glaeubiger']['name']}\n"
		);
	}

	/**
	 * Bestellung zu einem Download-Schlüssel, nur wenn freigegeben und gültig.
	 * Gibt array( $bestellung, $produkt ) oder eine Meldung (string) zurück.
	 */
	public static function gueltige_bestellung( string $s ): array|string {
		$b = self::bestand()->nach_download( $s );
		if ( ! $b ) {
			return 'Dieser Link ist nicht gültig.';
		}
		if ( (int) $b['gueltig_bis'] < time() ) {
			return 'Dieser Zugang ist abgelaufen. Mit einer neuen Bestellung können Sie ihn erneuern.';
		}
		$p = self::produkt( $b['produkt'] );
		return $p ? array( $b, $p ) : 'Dieses Angebot gibt es nicht mehr.';
	}

	/** $kopie: auch an «kopie» aus der Konfiguration (nicht bei Erinnerungen). */
	public static function mail( string $an, string $betreff, string $text, ?array $anhang = null, bool $kopie = true ): bool {
		$k = self::konfig();
		if ( is_callable( self::$senden ) ) {
			return (bool) call_user_func( self::$senden, $an, $betreff, $text, $anhang, $k );
		}
		$kopf = array( 'From: ' . $k['absender'], 'Content-Type: text/plain; charset=UTF-8' );
		if ( ! empty( $k['antwort_an'] ) ) {
			$kopf[] = 'Reply-To: ' . $k['antwort_an'];
		}
		if ( $kopie && ! empty( $k['kopie'] ) ) {
			$kopf[] = 'Bcc: ' . $k['kopie'];
		}
		$dateien = array();
		$ordner  = null;
		if ( $anhang ) {
			$ordner = trailingslashit( get_temp_dir() ) . 'sappdose-' . Sappdose_Bestand::schluessel();
			wp_mkdir_p( $ordner );
			$dateien[] = $ordner . '/' . $anhang[0];
			file_put_contents( $dateien[0], $anhang[1] );
		}
		$ok = wp_mail( $an, str_replace( array( "\r", "\n" ), ' ', $betreff ), $text, $kopf, $dateien );
		foreach ( $dateien as $d ) {
			@unlink( $d ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( $ordner ) {
			@rmdir( $ordner ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( ! $ok ) {
			error_log( "SAPPdose Kasse: Mail an $an ging nicht weg ($betreff)" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		return $ok;
	}

	/** Unix-Zeit → «17.11.2026» (Zeitzone der Webseite). */
	public static function datum( int $t ): string {
		return function_exists( 'wp_date' ) ? wp_date( 'd.m.Y', $t ) : gmdate( 'd.m.Y', $t );
	}

	public static function rechnung_url( string $s ): string {
		return rest_url( 'sappdose/v1/rechnung/' . $s );
	}

	public static function download_url( string $s ): string {
		return add_query_arg( 'sappdose_download', $s, self::seite_url() );
	}

	/** Seite mit dem Shortcode, für Kauf- und Download-Seite (Einstellung, sonst Startseite). */
	/** Persönliche Seite einer Bestellung: Rechnung, Stand, nach der Zahlung die Dateien. */
	public static function bestellung_url( string $s ): string {
		return add_query_arg( 'sappdose_bestellt', $s, self::seite_url() );
	}

	public static function seite_url(): string {
		$id = (int) get_option( 'sappdose_seite', 0 );
		return $id && get_permalink( $id ) ? get_permalink( $id ) : home_url( '/' );
	}

	/* ---------------------------------------------------------------- REST */

	public static function rest(): void {
		register_rest_route(
			'sappdose/v1',
			'/rechnung/(?P<s>[0-9a-f]{64})',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'rest_rechnung' ),
			)
		);
		register_rest_route(
			'sappdose/v1',
			'/datei/(?P<s>[0-9a-f]{64})/(?P<nr>\d{1,3})',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'rest_datei' ),
			)
		);
	}

	private static function fehler( int $status, string $text ): WP_Error {
		return new WP_Error( 'sappdose_kasse', $text, array( 'status' => $status ) );
	}

	/** Rohe Antwort (PDF, Datei) statt JSON, nie im Cache. */
	private static function roh( string $typ, string $dateiname, string $art, int $laenge ): void {
		nocache_headers();
		header( 'Cache-Control: no-store, private' );
		header( 'X-Robots-Tag: noindex' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: ' . $typ );
		header( 'Content-Length: ' . $laenge );
		$ascii = preg_replace( '/[^A-Za-z0-9._-]/', '_', $dateiname );
		header( "Content-Disposition: $art; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode( $dateiname ) );
	}

	public static function rest_rechnung( WP_REST_Request $req ) {
		if ( ! self::konfig() ) {
			return self::fehler( 503, 'Die Kasse ist im Moment nicht verfügbar.' );
		}
		$b = self::bestand()->nach_rechnung( (string) $req['s'] );
		$p = $b ? self::produkt( $b['produkt'] ) : null;
		if ( ! $b || ! $p ) {
			return self::fehler( 404, 'Diese Rechnung gibt es nicht.' );
		}
		$pdf = self::rechnung( $p, $b )->pdf();
		self::roh( 'application/pdf', 'Rechnung_' . $b['id'] . '.pdf', 'inline', strlen( $pdf ) );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function rest_datei( WP_REST_Request $req ) {
		if ( ! self::konfig() ) {
			return self::fehler( 503, 'Die Kasse ist im Moment nicht verfügbar.' );
		}
		$g = self::gueltige_bestellung( (string) $req['s'] );
		if ( is_string( $g ) ) {
			return self::fehler( 403, $g );
		}
		list( $b, $p ) = $g;
		$d = $p['dateien'][ (int) $req['nr'] - 1 ] ?? null;
		if ( ! $d ) {
			return self::fehler( 404, 'Diese Datei gibt es nicht.' );
		}
		if ( ! is_readable( $d['pfad'] ) ) {
			error_log( 'SAPPdose Kasse: Datei fehlt: ' . $d['pfad'] ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return self::fehler( 500, 'Die Datei ist im Moment nicht verfügbar. Bitte melden Sie sich bei uns.' );
		}
		self::bestand()->download_zaehlen( $b['id'] );
		$endung = strtolower( pathinfo( $d['pfad'], PATHINFO_EXTENSION ) ?: 'pdf' );
		$typ    = array( 'sqlite' => 'application/vnd.sqlite3', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'mp3' => 'audio/mpeg' )[ $endung ] ?? 'application/pdf';
		$name   = str_contains( $d['name'], '.' ) ? $d['name'] : $d['name'] . '.' . $endung;
		self::roh( $typ, $name, 'attachment', (int) filesize( $d['pfad'] ) );
		readfile( $d['pfad'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/* ------------------------------------------------------------ Seiten */

	private static function absaetze( string $s ): string {
		$aus = '';
		foreach ( preg_split( '/\R\s*\R/u', trim( $s ) ) ?: array() as $a ) {
			if ( '' !== trim( $a ) ) {
				$aus .= '<p>' . implode( '<br>', array_map( 'esc_html', preg_split( '/\R/u', trim( $a ) ) ) ) . '</p>';
			}
		}
		return $aus;
	}

	/** «CHF 50.– für ein Jahr»: ganze Franken mit «.–», dazu «zeitraum» aus der Konfiguration. */
	public static function preis( array $p ): string {
		$betrag = (string) $p['preis'];
		if ( preg_match( '/^(\d+)(?:\.00?)?$/', $betrag, $m ) ) {
			$betrag = $m[1] . '.–';
		}
		$z = trim( (string) ( $p['zeitraum'] ?? '' ) );
		return $p['waehrung'] . ' ' . $betrag . ( '' !== $z ? ' ' . $z : '' );
	}

	/** Bestellformular abschicken (vor der Ausgabe, damit nach Erfolg umgeleitet werden kann). */
	public static function formular_verarbeiten(): void {
		$hat = isset( $_GET['kaufen'] ) || isset( $_GET['sappdose_bestellt'] ) || isset( $_GET['sappdose_download'] ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $hat ) {
			nocache_headers();
			header( 'X-Robots-Tag: noindex' );
		}
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['sappdose_kaufen'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( ! self::hier_aktiv() ) {
			self::$formular_fehler = 'Die Kasse ist im Moment geschlossen.';
			return;
		}
		$f = static fn( $k ) => sanitize_text_field( wp_unslash( (string) ( $_POST[ $k ] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		try {
			$code = sanitize_key( $f( 'sappdose_kaufen' ) );
			if ( ! empty( self::grundprodukt( $code )['verborgen'] ) ) {
				throw new InvalidArgumentException( 'Dieses Angebot gibt es nicht.' );
			}
			$pos  = array_filter( array_map( 'sanitize_key', array_map( 'strval', (array) wp_unslash( $_POST['position'] ?? array() ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			if ( ! empty( self::grundprodukt( $code )['positionen'] ) && ! $pos ) {
				throw new InvalidArgumentException( 'Bitte mindestens eine Option ankreuzen.' );
			}
			if ( array_diff( $pos, array_keys( self::angebot( self::grundprodukt( $code ) ?? array() ) ) ) ) {
				throw new InvalidArgumentException( 'Diese Option wird im Moment nicht angeboten.' );
			}
			$code .= $pos ? '+' . implode( '+', $pos ) : '';
			$r     = self::bestellen( $code, $f( 'kaeufer' ), $f( 'email' ), $f( 'webseite' ) );
		} catch ( InvalidArgumentException $e ) {
			self::$formular_fehler = $e->getMessage();
			status_header( 400 );
			return;
		} catch ( Throwable $e ) {
			error_log( 'SAPPdose Kasse: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			self::$formular_fehler = 'Da ist etwas schiefgegangen. Bitte später noch einmal versuchen.';
			status_header( 500 );
			return;
		}
		$basis = remove_query_arg( array( 'kaufen' ), get_permalink() ?: self::seite_url() );
		if ( null === $r ) {
			wp_safe_redirect( add_query_arg( 'sappdose_bestellt', 'danke', $basis ), 303 );
			exit;
		}
		$ziel = add_query_arg( 'sappdose_bestellt', $r['bestellung']['rechnung_schluessel'], $basis );
		if ( ! $r['mail'] ) {
			$ziel = add_query_arg( 'mail', '0', $ziel );
		}
		wp_safe_redirect( $ziel, 303 );
		exit;
	}

	/**
	 * Kauf-, Danke- oder Download-Seite, wenn die Adresse danach fragt; sonst
	 * null (dann zeigt [sappdose] die Suche).
	 */
	public static function seite( string $basis ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_GET['sappdose_download'] ) ) {
			return self::download_seite( sanitize_text_field( wp_unslash( $_GET['sappdose_download'] ) ) );
		}
		if ( isset( $_GET['sappdose_bestellt'] ) ) {
			return self::danke_seite( sanitize_text_field( wp_unslash( $_GET['sappdose_bestellt'] ) ), isset( $_GET['mail'] ) );
		}
		if ( isset( $_GET['kaufen'] ) ) {
			return self::kauf_seite( sanitize_key( wp_unslash( $_GET['kaufen'] ) ), $basis );
		}
		// phpcs:enable
		return null;
	}

	// Das Feld heisst «kaeufer»: «name» ist in WordPress reserviert (Seitensuche, ergibt 404).
	private static function kauf_seite( string $id, string $basis ): string {
		$p = self::hier_aktiv() ? self::grundprodukt( $id ) : null;
		if ( ! $p || ! empty( $p['verborgen'] ) ) {
			status_header( 404 );
			return '<p class="sappdose-leer">Dieses Angebot gibt es nicht.</p>';
		}
		// Ohne Formular-Rückgabe ist die erste Position angekreuzt.
		// phpcs:ignore WordPress.Security.NonceVerification
		$angekreuzt = isset( $_POST['sappdose_kaufen'] ) ? array_map( 'sanitize_key', array_map( 'strval', (array) wp_unslash( $_POST['position'] ?? array() ) ) ) : array( (string) array_key_first( self::angebot( $p ) ) );
		$optionen   = '';
		$angebot    = self::angebot( $p );
		if ( 1 === count( $angebot ) ) {
			// Nur eine Position: nichts anzukreuzen.
			$o         = reset( $angebot );
			$optionen .= '<input type="hidden" name="position[]" value="' . esc_attr( $o['id'] ) . '"><p><strong>' . esc_html( $o['titel'] . ': ' . self::preis( array_merge( $p, $o ) ) ) . '</strong></p>';
		} elseif ( $angebot ) {
			$optionen .= '<fieldset class="sappdose-optionen"><legend>Bitte wählen (auch mehrere)</legend>';
			foreach ( $angebot as $o ) {
				$optionen .= '<label><input type="checkbox" name="position[]" value="' . esc_attr( $o['id'] ) . '"' . ( in_array( $o['id'], $angekreuzt, true ) ? ' checked' : '' ) . '> '
					. esc_html( $o['titel'] ) . ' <span class="sappdose-neben-inline">' . esc_html( self::preis( array_merge( $p, $o ) ) ) . '</span></label>';
			}
			$optionen .= '</fieldset>';
		}
		$dateien = implode( '', array_map( static fn( $d ) => '<li>' . self::datei_text( $d ) . '</li>', $p['dateien'] ) );
		$fehler  = self::$formular_fehler ? '<p class="sappdose-fehler" role="alert">' . esc_html( self::$formular_fehler ) . '</p>' : '';
		// phpcs:ignore WordPress.Security.NonceVerification
		$wert = static fn( $k ) => isset( $_POST[ $k ] ) ? esc_attr( sanitize_text_field( wp_unslash( (string) $_POST[ $k ] ) ) ) : '';
		return '<article class="sappdose-kauf"><h2>' . esc_html( $p['titel'] ) . '</h2>'
			. self::test_hinweis()
			. self::absaetze( $p['beschreibung'] )
			. ( empty( $p['positionen'] ) ? '<p><strong>Preis: ' . esc_html( self::preis( $p ) ) . '</strong></p>' : '' )
			. '<p>Enthalten (' . count( $p['dateien'] ) . '):</p><ul class="sappdose-dateiliste">' . $dateien . '</ul>'
			. '<p class="sappdose-hinweis-box">Sie erhalten die Rechnung mit Schweizer QR-Code per Mail. Sobald die Zahlung eingegangen ist, schicken wir Ihnen einen Link zum Herunterladen (' . (int) $p['gueltig_tage'] . ' Tage gültig).</p>'
			. $fehler
			. '<form class="sappdose-bestellen" method="post" action="' . esc_url( add_query_arg( 'kaufen', $p['id'], $basis ) ) . '">'
			. '<input type="hidden" name="sappdose_kaufen" value="' . esc_attr( $p['id'] ) . '">'
			. $optionen
			. '<div class="sappdose-zeile">'
			. '<p><label>Name<br><input type="text" name="kaeufer" required maxlength="100" autocomplete="name" value="' . $wert( 'kaeufer' ) . '"></label></p>'
			. '<p><label>E-Mail<br><input type="email" name="email" required maxlength="254" autocomplete="email" value="' . $wert( 'email' ) . '"></label></p>'
			. '<p class="sappdose-senden"><button type="submit">Rechnung anfordern</button></p>'
			. '</div>'
			. '<p class="sappdose-falle" aria-hidden="true"><label>Webseite<input type="text" name="webseite" tabindex="-1" autocomplete="off"></label></p>'
			. '</form></article>';
	}

	/**
	 * Persönliche Bestellseite (?sappdose_bestellt=<Rechnungs-Schlüssel>): gleich
	 * nach der Bestellung Rechnung und Stand; sobald die SAPP die Zahlung
	 * freigegeben hat, dieselbe Seite mit den Dateien. So kommt der Käufer
	 * auch ohne Mail an die Monographien.
	 */
	private static function danke_seite( string $s, bool $mail_fehlte ): string {
		$b = 'danke' === $s ? null : self::bestand()->nach_rechnung( $s );
		if ( ! $b ) {
			return '<h2>Danke</h2><p>Die Rechnung ist unterwegs.</p>';
		}
		$rechnung = '<p><a href="' . esc_url( self::rechnung_url( $b['rechnung_schluessel'] ) ) . '" target="_blank" rel="noopener">QR-Rechnung öffnen (PDF)</a></p>'
			. '<p>Betrag: ' . esc_html( $b['waehrung'] . ' ' . $b['betrag'] ) . '<br>Referenz: ' . esc_html( $b['referenz'] ) . '</p>';
		$lesezeichen = '<p class="sappdose-hinweis-box"><strong>Bitte speichern Sie diese Seite als Lesezeichen.</strong> Sie ist nur für Sie bestimmt. '
			. 'Sobald die Zahlung eingegangen ist, können Sie hier die Dateien herunterladen, auch wenn eine Mail nicht ankommt.</p>';
		if ( $b['bezahlt'] && $b['download_schluessel'] ) {
			$g = self::konfig() ? self::gueltige_bestellung( $b['download_schluessel'] ) : 'Die Kasse ist im Moment nicht verfügbar.';
			if ( is_string( $g ) ) {
				return '<h2>Ihre Bestellung</h2><p class="sappdose-fehler">' . esc_html( $g ) . '</p>' . $rechnung;
			}
			return '<p class="sappdose-ok">Zahlung eingegangen am ' . esc_html( self::datum( (int) $b['bezahlt'] ) ) . '. Vielen Dank!</p>'
				. self::download_liste( $g[0], $g[1], $b['download_schluessel'] ) . $lesezeichen;
		}
		$mail = $mail_fehlte
			? '<p class="sappdose-fehler">Die Mail an <strong>' . esc_html( $b['email'] ) . '</strong> konnte nicht gesendet werden. Bitte öffnen Sie die Rechnung hier.</p>'
			: '<p>Die Rechnung ist an <strong>' . esc_html( $b['email'] ) . '</strong> unterwegs. Sie können sie auch gleich hier öffnen und mit Ihrer Banking-App bezahlen:</p>';
		return '<h2>Danke für Ihre Bestellung</h2>' . self::test_hinweis() . $mail . $rechnung
			. '<p><strong>Stand: Zahlung ausstehend.</strong></p>' . $lesezeichen;
	}

	private static function download_seite( string $s ): string {
		$g = self::konfig() ? self::gueltige_bestellung( $s ) : 'Die Kasse ist im Moment nicht verfügbar.';
		if ( is_string( $g ) ) {
			status_header( 403 );
			return '<p class="sappdose-fehler">' . esc_html( $g ) . '</p>';
		}
		list( $b, $p ) = $g;
		return self::download_liste( $b, $p, $s );
	}

	private static function download_liste( array $b, array $p, string $s ): string {
		$liste = '';
		foreach ( $p['dateien'] as $i => $d ) {
			$liste .= '<li><a href="' . esc_url( rest_url( 'sappdose/v1/datei/' . $s . '/' . ( $i + 1 ) ) ) . '">' . self::datei_text( $d ) . '</a></li>';
		}
		return '<h2>' . esc_html( $p['titel'] ) . '</h2><p>Guten Tag ' . esc_html( $b['name'] ) . ', hier sind Ihre Dateien:</p><ul class="sappdose-dateiliste">' . $liste
			. '</ul><p>Gültig bis ' . esc_html( self::datum( (int) $b['gueltig_bis'] ) ) . '.</p>';
	}

	/** Stand einer Datei: zuletzt im Admin gesetzt (Option «sappdose_datei_stand»), sonst aus kasse.json. */
	public static function stand( array $d ): string {
		$o = get_option( 'sappdose_datei_stand', array() );
		return (string) ( is_array( $o ) && isset( $o[ $d['pfad'] ] ) ? $o[ $d['pfad'] ] : ( $d['stand'] ?? '' ) );
	}

	/** «Acetylsalicylsäure 16.9.2025» (Titel und Stand aus der Konfiguration), sonst der Dateiname. */
	private static function datei_text( array $d ): string {
		$t = '' !== ( $d['titel'] ?? '' ) ? $d['titel'] : $d['name'];
		$d['stand'] = self::stand( $d );
		return esc_html( $t ) . ( '' !== ( $d['stand'] ?? '' ) ? ' <span class="sappdose-stand-klein">' . esc_html( $d['stand'] ) . '</span>' : '' );
	}

	/** Kasten «Monographie kaufen» auf der Wirkstoffseite. */
	public static function knopf( string $wirkstoff, string $basis ): string {
		if ( ! self::hier_aktiv() ) {
			return '';
		}
		$html = '';
		foreach ( self::produkte_fuer( $wirkstoff ) as $p ) {
			$html .= '<section class="sappdose-kaufen"><h3>' . esc_html( $p['titel'] ) . '</h3>'
				. '<p>' . esc_html( self::preis( $p ) ) . ' · Rechnung mit QR-Code, Download nach Zahlungseingang</p>'
				. '<p><a class="sappdose-knopf" href="' . esc_url( add_query_arg( 'kaufen', $p['id'], remove_query_arg( 'wirkstoff', $basis ) ) ) . '">Kaufen</a></p></section>';
		}
		return $html;
	}

	/** [sappdose_kasse]: alle Produkte mit Kauf-Link; zeigt auch Kauf-, Danke- und Download-Seite. */
	/** [sappdose_kasse]: die Kaufseite; bei mehreren Angeboten zuerst die Liste. */
	public static function shortcode(): string {
		wp_enqueue_style( 'sappdose' );
		$basis = get_permalink() ?: home_url( '/' );
		$seite = self::seite( $basis );
		if ( null !== $seite ) {
			return '<div class="sappdose">' . $seite . '</div>';
		}
		if ( ! self::hier_aktiv() ) {
			return '';
		}
		$angebote = array_filter( self::konfig()['produkte'], static fn( $p ) => empty( $p['verborgen'] ) );
		if ( 1 === count( $angebote ) ) {
			return '<div class="sappdose">' . self::kauf_seite( (string) array_key_first( $angebote ), $basis ) . '</div>';
		}
		$html = '<div class="sappdose"><ul class="sappdose-liste">';
		foreach ( $angebote as $p ) {
			$html .= '<li><a href="' . esc_url( add_query_arg( 'kaufen', $p['id'], $basis ) ) . '"><strong>' . esc_html( $p['titel'] ) . '</strong> <span class="sappdose-neben">' . esc_html( self::preis( $p ) ) . '</span></a></li>';
		}
		return $html . '</ul></div>';
	}

	/* --------------------------------------------------------------- Admin */

	public static function menu(): void {
		add_menu_page( 'SAPPdose Kasse', 'SAPPdose Kasse', 'manage_options', 'sappdose-kasse', array( self::class, 'admin_seite' ), 'dashicons-cart', 58 );
	}

	/** Tabelle «Monographien aktualisieren» im Admin. */
	private static function admin_monographien( array $k ): void {
		echo '<h2>Monographien aktualisieren</h2><p>Neue Fassung als PDF wählen und den Stand eintragen (z.B. «7.2026»). '
			. 'Die bisherige Datei wird aufbewahrt (Ordner «alt»), die Kasse liefert sofort die neue.</p>';
		foreach ( $k['produkte'] as $pid => $p ) {
			if ( empty( $p['wirkstoffe'] ) ) {
				continue; // altes Einzelprodukt
			}
			echo '<details><summary><strong>' . esc_html( $p['titel'] ) . '</strong> (' . count( $p['dateien'] ) . ' Dateien)</summary>'
				. '<table class="widefat striped" style="max-width:60rem"><thead><tr><th>Monographie</th><th>Stand</th><th>Datei vom</th><th>Neue Fassung</th></tr></thead><tbody>';
			foreach ( $p['dateien'] as $i => $d ) {
				$vom = is_file( $d['pfad'] ) ? wp_date( 'j.n.Y', (int) filemtime( $d['pfad'] ) ) : '<span style="color:#b32d2e">fehlt</span>';
				echo '<tr><td>' . esc_html( '' !== $d['titel'] ? $d['titel'] : $d['name'] ) . '</td><td>' . esc_html( self::stand( $d ) ) . '</td><td>' . wp_kses( $vom, array( 'span' => array( 'style' => array() ) ) ) . '</td><td>'
					. '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:.5rem;align-items:center">'
					. '<input type="hidden" name="action" value="sappdose_hochladen"><input type="hidden" name="produkt" value="' . esc_attr( $pid ) . '"><input type="hidden" name="nr" value="' . (int) $i . '">'
					. '<input type="file" name="datei" accept="application/pdf"> <input type="text" name="stand" size="8" placeholder="Stand">';
				wp_nonce_field( 'sappdose_hochladen' );
				echo '<button type="submit" class="button">Speichern</button></form></td></tr>';
			}
			echo '</tbody></table></details>';
		}
	}

	public static function admin_freigeben(): void {
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Keine Berechtigung.', 403 );
		}
		check_admin_referer( 'sappdose_freigeben_' . $id );
		try {
			$meldung = self::freigeben( $id ) ? 'gesendet' : 'mailfehler';
		} catch ( Throwable $e ) {
			error_log( 'SAPPdose Kasse: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$meldung = 'fehler';
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'sappdose-kasse', 'meldung' => $meldung, 'nr' => $id ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Neue Fassung einer Monographie hochladen (Admin «SAPPdose Kasse»). Die
	 * bisherige Datei kommt nach «alt/<Name>-<Zeitpunkt>» (nichts wird
	 * überschrieben), der Stand in die Option «sappdose_datei_stand».
	 */
	public static function admin_hochladen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Keine Berechtigung.', 403 );
		}
		check_admin_referer( 'sappdose_hochladen' );
		// phpcs:disable WordPress.Security.NonceVerification
		$p     = self::grundprodukt( sanitize_key( wp_unslash( (string) ( $_POST['produkt'] ?? '' ) ) ) );
		$nr    = (int) ( $_POST['nr'] ?? -1 );
		$stand = trim( sanitize_text_field( wp_unslash( (string) ( $_POST['stand'] ?? '' ) ) ) );
		$datei = $_FILES['datei'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// phpcs:enable
		$d       = $p['dateien'][ $nr ] ?? null;
		$meldung = 'hochgeladen';
		try {
			if ( ! $d ) {
				throw new RuntimeException( 'Diese Datei gibt es nicht.' );
			}
			if ( '' !== $stand && ! preg_match( '/^(\d{1,2}\.){1,2}\d{4}$/', $stand ) ) {
				throw new RuntimeException( 'Stand bitte wie «7.2026» oder «31.7.2026».' );
			}
			if ( $datei && UPLOAD_ERR_NO_FILE !== $datei['error'] ) {
				if ( UPLOAD_ERR_OK !== $datei['error'] || ! is_uploaded_file( $datei['tmp_name'] ) ) {
					throw new RuntimeException( 'Hochladen fehlgeschlagen (Fehler ' . (int) $datei['error'] . ').' );
				}
				if ( $datei['size'] > 50 * 1024 * 1024 ) {
					throw new RuntimeException( 'Die Datei ist grösser als 50 MB.' );
				}
				$kopf = (string) file_get_contents( $datei['tmp_name'], false, null, 0, 5 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				if ( str_ends_with( strtolower( $d['pfad'] ), '.pdf' ) && '%PDF-' !== $kopf ) {
					throw new RuntimeException( 'Das ist keine PDF-Datei.' );
				}
				$alt = dirname( $d['pfad'] ) . '/alt';
				if ( ! is_dir( $alt ) && ! mkdir( $alt, 0755, true ) ) {
					throw new RuntimeException( 'Ordner für alte Fassungen fehlt.' );
				}
				$neu = $d['pfad'] . '.neu';
				if ( ! move_uploaded_file( $datei['tmp_name'], $neu ) ) {
					throw new RuntimeException( 'Die Datei konnte nicht gespeichert werden.' );
				}
				if ( is_file( $d['pfad'] ) ) {
					rename( $d['pfad'], $alt . '/' . basename( $d['pfad'] ) . '-' . gmdate( 'Ymd-His' ) );
				}
				rename( $neu, $d['pfad'] );
			} elseif ( '' === $stand ) {
				throw new RuntimeException( 'Bitte eine Datei wählen oder den Stand ändern.' );
			}
			if ( '' !== $stand ) {
				$o                = get_option( 'sappdose_datei_stand', array() );
				$o                = is_array( $o ) ? $o : array();
				$o[ $d['pfad'] ] = $stand;
				update_option( 'sappdose_datei_stand', $o, false );
			}
		} catch ( Throwable $e ) {
			$meldung = 'upload:' . $e->getMessage();
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'sappdose-kasse', 'meldung' => rawurlencode( $meldung ), 'nr' => $nr ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function admin_seite(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$k = self::konfig();
		echo '<div class="wrap"><h1>SAPPdose Kasse</h1>';
		// phpcs:disable WordPress.Security.NonceVerification
		$meldungen = array(
			'gesendet'   => array( 'success', 'Freigegeben, der Download-Link ist an den Käufer unterwegs.' ),
			'mailfehler' => array( 'warning', 'Freigegeben, aber die Mail an den Käufer ging nicht weg. Bitte den Link von Hand schicken oder erneut senden.' ),
			'fehler'     => array( 'error', 'Freigabe fehlgeschlagen (Einzelheiten im PHP-Fehlerprotokoll).' ),
		);
		$roh = wp_unslash( (string) ( $_GET['meldung'] ?? '' ) );
		$m   = $meldungen[ sanitize_key( $roh ) ] ?? null;
		if ( 'hochgeladen' === $roh ) {
			$m = array( 'success', 'Gespeichert. Die Kasse liefert ab sofort die neue Fassung.' );
		} elseif ( 'einstellungen' === $roh ) {
			$m = array( 'success', 'Einstellungen gespeichert.' );
		} elseif ( str_starts_with( $roh, 'upload:' ) ) {
			$m = array( 'error', substr( sanitize_text_field( $roh ), 7 ) );
		}
		// phpcs:enable
		if ( $m ) {
			echo '<div class="notice notice-' . esc_attr( $m[0] ) . '"><p>' . esc_html( $m[1] ) . '</p></div>';
		}
		if ( ! $k ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) self::konfig_fehler() ) . '</p></div>';
		} else {
			$g = $k['glaeubiger'];
			echo '<p>Kasse: <strong>' . ( self::aktiv() ? 'aktiv' : 'aus' ) . '</strong> (<a href="' . esc_url( admin_url( 'options-general.php?page=sappdose' ) ) . '">Einstellungen</a>) · '
				. 'Zahlbar an: ' . esc_html( $g['name'] . ', ' . implode( ' ', str_split( $g['iban'], 4 ) ) ) . '</p>';
			echo '<h2>Angebot</h2><ul>';
			foreach ( $k['produkte'] as $p ) {
				$fehlt = array_filter( $p['dateien'], static fn( $d ) => ! is_readable( $d['pfad'] ) );
				echo '<li><strong>' . esc_html( $p['titel'] ) . '</strong> – ' . esc_html( self::preis( $p ) ) . ', ' . count( $p['dateien'] ) . ' Datei(en)'
					. ( $p['wirkstoffe'] ? ', Wirkstoffe: ' . esc_html( implode( ', ', $p['wirkstoffe'] ) ) : '' )
					. ( $fehlt ? ' <span style="color:#b32d2e">Datei fehlt: ' . esc_html( implode( ', ', array_column( $fehlt, 'pfad' ) ) ) . '</span>' : '' ) . '</li>';
			}
			echo '</ul>';
			self::admin_monographien( $k );
			Sappdose_Kasse_Einstellungen::admin_formular();
		}
		echo '<h2>Bestellungen</h2><p>Zahlung im E-Banking anhand der Referenz prüfen, dann «bezahlt» klicken: der Käufer erhält den Download-Link per Mail.</p>';
		try {
			$alle = self::bestand()->alle();
		} catch ( Throwable $e ) {
			echo '<p>' . esc_html( $e->getMessage() ) . '</p></div>';
			return;
		}
		if ( ! $alle ) {
			echo '<p>Noch keine Bestellungen.</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Nr.</th><th>Datum</th><th>Produkt</th><th>Käufer</th><th>Betrag</th><th>Referenz</th><th>Status</th><th>Downloads</th><th></th></tr></thead><tbody>';
		foreach ( $alle as $b ) {
			$status = $b['bezahlt'] ? 'bezahlt ' . self::datum( $b['bezahlt'] ) . '<br>Link bis ' . self::datum( (int) $b['gueltig_bis'] ) . ( $b['erinnert'] ? '<br>erinnert (' . $b['erinnert'] . ' Tage)' : '' ) : 'offen';
			$knopf  = $b['bezahlt'] ? 'Link erneut senden' : 'bezahlt – Link senden';
			$frage  = $b['bezahlt'] ? 'Mail mit dem Link nochmals senden? Die Laufzeit bleibt gleich.' : sprintf( 'Zahlung von %s %s erhalten?', $b['waehrung'], $b['betrag'] );
			$vorbei = $b['bezahlt'] && (int) $b['gueltig_bis'] < time();
			echo '<tr><td>' . (int) $b['id'] . '</td><td>' . esc_html( self::datum( $b['erstellt'] ) ) . '</td><td>' . esc_html( $b['produkt'] ) . '</td>'
				. '<td>' . esc_html( $b['name'] ) . '<br>' . esc_html( $b['email'] ) . '</td><td>' . esc_html( $b['waehrung'] . ' ' . $b['betrag'] ) . '</td>'
				. '<td><code>' . esc_html( $b['referenz'] ) . '</code></td><td>' . wp_kses( $status, array( 'br' => array() ) ) . '</td><td>' . (int) $b['downloads'] . '</td><td>';
			if ( $vorbei ) {
				echo 'abgelaufen</td></tr>';
				continue;
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( $frage ) ) . ')">'
				. '<input type="hidden" name="action" value="sappdose_freigeben"><input type="hidden" name="id" value="' . (int) $b['id'] . '">';
			wp_nonce_field( 'sappdose_freigeben_' . $b['id'] );
			echo '<button type="submit" class="button">' . esc_html( $knopf ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
