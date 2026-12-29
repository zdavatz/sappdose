<?php
/**
 * Was die SAPP an der Kasse selber einstellt (WordPress-Admin «SAPPdose
 * Kasse»): Logo und Text auf der Rechnung, Erinnerungen vor Ablauf des
 * Zugangs. Dazu der tägliche Versand der Erinnerungen (WP-Cron).
 *
 * Gespeichert in der Option «sappdose_kasse_einstellungen», das Logo als
 * JPEG neben kasse.json (nicht öffentlich).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

final class Sappdose_Kasse_Einstellungen {

	public const OPTION = 'sappdose_kasse_einstellungen';
	public const CRON   = 'sappdose_erinnern';

	/** Höchstens so viele Erinnerungen je Durchgang; der Rest folgt nach 10 Minuten. */
	public const JE_LAUF = 40;

	private const STANDARD = array(
		'text'              => '',
		'erinnern'          => false,
		'tage'              => array( 30, 7 ),
		'erinnerung_betreff' => 'Ihr Zugang läuft am {datum} ab',
		'erinnerung_text'   => "Guten Tag {name}\n\nIhr Zugang «{titel}» läuft am {datum} ab.\n\nHier können Sie ihn erneuern:\n{link}\n\nWenn Sie den Zugang nicht erneuern möchten, müssen Sie nichts tun.\n\nFreundliche Grüsse\n{absender}",
	);

	public static function start(): void {
		add_action( 'init', array( self::class, 'planen' ) );
		add_action( self::CRON, array( self::class, 'cron' ) );
		add_action( 'admin_post_sappdose_kasse_einstellungen', array( self::class, 'admin_speichern' ) );
		add_action( 'admin_post_sappdose_rechnung_muster', array( self::class, 'admin_muster' ) );
	}

	public static function lesen(): array {
		$o = get_option( self::OPTION, array() );
		return array_merge( self::STANDARD, is_array( $o ) ? $o : array() );
	}

	/* ------------------------------------------------------ Rechnungskopf */

	public static function logo_pfad(): string {
		return dirname( Sappdose_Kasse::konfig_pfad() ) . '/rechnung-logo.jpg';
	}

	/** Kopf für die Rechnung, oder null: dann nur der Zahlteil (210 × 105 mm). */
	public static function kopf( array $p, array $b ): ?array {
		$text = trim( self::lesen()['text'] );
		$pfad = self::logo_pfad();
		$logo = is_readable( $pfad ) ? (string) file_get_contents( $pfad ) : '';
		if ( '' === $text && '' === $logo ) {
			return null;
		}
		$k = Sappdose_Kasse::konfig();
		return array(
			'logo'     => $logo,
			'text'     => $text,
			'kontakt'  => (string) ( $k['antwort_an'] ?? '' ),
			'nr'       => (int) $b['id'],
			'datum'    => Sappdose_Kasse::datum( (int) $b['erstellt'] ),
			'name'     => $b['name'],
			'email'    => $b['email'],
			'leistung' => $p['titel'],
			'zeitraum' => trim( (string) ( $p['zeitraum'] ?? '' ) ),
		);
	}

	/* -------------------------------------------------------- Erinnerungen */

	/** «30, 7» → array( 30, 7 ): absteigend, ohne Doppel, 1 bis 180 Tage, höchstens 5. */
	public static function tage_lesen( string $s ): array {
		$tage = array();
		foreach ( preg_split( '/[\s,;]+/', trim( $s ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $t ) {
			if ( ! ctype_digit( $t ) || (int) $t < 1 || (int) $t > 180 ) {
				throw new InvalidArgumentException( 'Tage bitte wie «30, 7» (1 bis 180).' );
			}
			$tage[] = (int) $t;
		}
		$tage = array_values( array_unique( $tage ) );
		rsort( $tage );
		if ( ! $tage || count( $tage ) > 5 ) {
			throw new InvalidArgumentException( 'Bitte 1 bis 5 Zeitpunkte angeben, wie «30, 7».' );
		}
		return $tage;
	}

	/**
	 * Fällige Stufe einer Bestellung (z.B. 30 oder 7), sonst null. Verpasste
	 * Stufen werden nicht nachgeholt: bei 5 Resttagen gilt nur die 7.
	 * Stufen, die nicht kürzer sind als die Laufzeit, gelten nicht.
	 */
	public static function stufe( array $b, array $tage, int $laufzeit, int $jetzt ): ?int {
		if ( ! $b['bezahlt'] || ! $b['gueltig_bis'] || $b['gueltig_bis'] <= $jetzt ) {
			return null;
		}
		$rest   = (int) ceil( ( $b['gueltig_bis'] - $jetzt ) / 86400 );
		$passend = array_filter( $tage, static fn( $t ) => $t >= $rest && $t < $laufzeit );
		if ( ! $passend ) {
			return null;
		}
		$stufe = min( $passend );
		return null === $b['erinnert'] || $b['erinnert'] > $stufe ? $stufe : null;
	}

	/** Hat dieselbe Person schon erneuert (bezahlt, länger gültig, mindestens dieselben Positionen)? */
	private static function erneuert( array $b, array $alle ): bool {
		$teile = explode( '+', $b['produkt'] );
		foreach ( $alle as $a ) {
			if ( $a['id'] !== $b['id'] && $a['bezahlt'] && $a['gueltig_bis'] > $b['gueltig_bis']
				&& ! array_diff( $teile, explode( '+', $a['produkt'] ) ) && 0 === strcasecmp( $a['email'], $b['email'] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function einsetzen( string $s, array $werte ): string {
		$paare = array();
		foreach ( $werte as $k => $w ) {
			$paare[ '{' . $k . '}' ] = $w;
		}
		return strtr( $s, $paare );
	}

	/** Verschickt die fälligen Erinnerungen. Gibt array( gesendet, fehler, rest ) zurück. */
	public static function erinnern( ?int $jetzt = null ): array {
		$jetzt = $jetzt ?? time();
		$e     = self::lesen();
		$aus   = array( 'gesendet' => 0, 'fehler' => 0, 'rest' => 0 );
		if ( ! $e['erinnern'] || ! Sappdose_Kasse::aktiv() ) {
			return $aus;
		}
		$bestand = Sappdose_Kasse::bestand();
		$alle    = $bestand->alle();
		foreach ( $alle as $b ) {
			$p      = Sappdose_Kasse::produkt( $b['produkt'] );
			$grund  = Sappdose_Kasse::grundprodukt( (string) strtok( $b['produkt'], '+' ) );
			$stufe  = $p ? self::stufe( $b, $e['tage'], (int) $p['gueltig_tage'], $jetzt ) : null;
			// Ausgeblendete Produkte kann man nicht erneuern: keine Erinnerung mit totem Link.
			if ( null === $stufe || ! $grund || ! empty( $grund['verborgen'] ) || self::erneuert( $b, $alle ) ) {
				continue;
			}
			if ( $aus['gesendet'] + $aus['fehler'] >= self::JE_LAUF ) {
				++$aus['rest'];
				continue;
			}
			// Zuerst vormerken, dann senden: zwei gleichzeitige Läufe schicken nicht doppelt.
			if ( ! $bestand->erinnerung_vormerken( $b['id'], $stufe ) ) {
				continue;
			}
			$werte = array(
				'name'     => $b['name'],
				'titel'    => $p['titel'],
				'datum'    => Sappdose_Kasse::datum( (int) $b['gueltig_bis'] ),
				'tage'     => (string) (int) ceil( ( $b['gueltig_bis'] - $jetzt ) / 86400 ),
				'link'     => Sappdose_Kasse::kauf_url( $grund ),
				'absender' => Sappdose_Kasse::absender_name(),
			);
			if ( Sappdose_Kasse::mail( $b['email'], self::einsetzen( $e['erinnerung_betreff'], $werte ), self::einsetzen( $e['erinnerung_text'], $werte ) . "\n", null, false ) ) {
				++$aus['gesendet'];
			} else {
				$bestand->erinnerung_setzen( $b['id'], $b['erinnert'] ); // morgen nochmals
				++$aus['fehler'];
			}
		}
		return $aus;
	}

	public static function cron(): void {
		$r = self::erinnern();
		if ( $r['rest'] > 0 ) {
			wp_schedule_single_event( time() + 600, self::CRON, array( 'rest' ) );
		}
		if ( $r['fehler'] > 0 ) {
			error_log( "SAPPdose Kasse: {$r['fehler']} Erinnerung(en) gingen nicht weg" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/** Täglich um 8 Uhr (Zeitzone der Webseite), nur wenn eingeschaltet. */
	public static function planen(): void {
		$an   = self::lesen()['erinnern'];
		$naechster = wp_next_scheduled( self::CRON );
		if ( $an && ! $naechster ) {
			wp_schedule_event( ( new DateTimeImmutable( 'tomorrow 08:00', wp_timezone() ) )->getTimestamp(), 'daily', self::CRON );
		} elseif ( ! $an && $naechster ) {
			self::abschalten();
		}
	}

	public static function abschalten(): void {
		wp_unschedule_hook( self::CRON );
	}

	/* --------------------------------------------------------------- Admin */

	/** Hochgeladenes PNG/JPG → JPEG auf weissem Grund, höchstens 1600 Pixel breit. */
	public static function logo_umwandeln( string $roh ): string {
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			throw new RuntimeException( 'Die Bildfunktionen (GD) fehlen auf dem Server.' );
		}
		$mass = @getimagesizefromstring( $roh ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $mass || ! in_array( $mass[2], array( IMAGETYPE_PNG, IMAGETYPE_JPEG ), true ) ) {
			throw new RuntimeException( 'Das Logo muss ein PNG oder JPG sein.' );
		}
		if ( $mass[0] * $mass[1] > 25000000 ) {
			throw new RuntimeException( 'Das Logo ist zu gross (höchstens 25 Megapixel).' );
		}
		$bild = @imagecreatefromstring( $roh ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $bild ) {
			throw new RuntimeException( 'Das Logo lässt sich nicht lesen.' );
		}
		$b    = min( 1600, $mass[0] );
		$h    = max( 1, (int) round( $mass[1] * $b / $mass[0] ) );
		$ziel = imagecreatetruecolor( $b, $h );
		imagefill( $ziel, 0, 0, imagecolorallocate( $ziel, 255, 255, 255 ) );
		imagecopyresampled( $ziel, $bild, 0, 0, 0, 0, $b, $h, $mass[0], $mass[1] );
		ob_start();
		imagejpeg( $ziel, null, 92 );
		return (string) ob_get_clean();
	}

	public static function admin_speichern(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Keine Berechtigung.', 403 );
		}
		check_admin_referer( 'sappdose_kasse_einstellungen' );
		// phpcs:disable WordPress.Security.NonceVerification
		$feld    = static fn( $k ) => trim( str_replace( "\r", '', sanitize_textarea_field( wp_unslash( (string) ( $_POST[ $k ] ?? '' ) ) ) ) );
		$datei   = $_FILES['logo'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$meldung = 'einstellungen';
		try {
			$neu = array(
				'text'               => $feld( 'text' ),
				'erinnern'           => ! empty( $_POST['erinnern'] ),
				'tage'               => self::tage_lesen( $feld( 'tage' ) ),
				'erinnerung_betreff' => str_replace( "\n", ' ', $feld( 'erinnerung_betreff' ) ),
				'erinnerung_text'    => $feld( 'erinnerung_text' ),
			);
			if ( '' === $neu['erinnerung_betreff'] || '' === $neu['erinnerung_text'] ) {
				throw new InvalidArgumentException( 'Betreff und Text der Erinnerung dürfen nicht leer sein.' );
			}
			if ( Sappdose_Rechnung::text_hoehe( $neu['text'] ) > Sappdose_Rechnung::TEXT_MAX ) {
				throw new InvalidArgumentException( 'Der Text ist zu lang, er muss über dem Zahlteil Platz haben. Bitte kürzen.' );
			}
			$logo = null;
			if ( $datei && UPLOAD_ERR_NO_FILE !== $datei['error'] ) {
				if ( UPLOAD_ERR_OK !== $datei['error'] || ! is_uploaded_file( $datei['tmp_name'] ) || $datei['size'] > 10 * 1024 * 1024 ) {
					throw new RuntimeException( 'Das Logo konnte nicht hochgeladen werden (höchstens 10 MB).' );
				}
				$logo = self::logo_umwandeln( (string) file_get_contents( $datei['tmp_name'] ) );
			}
			$pfad = self::logo_pfad();
			if ( null !== $logo ) {
				if ( false === file_put_contents( "$pfad.neu", $logo ) || ! rename( "$pfad.neu", $pfad ) ) {
					throw new RuntimeException( 'Das Logo konnte nicht gespeichert werden.' );
				}
			} elseif ( ! empty( $_POST['logo_weg'] ) && is_file( $pfad ) ) {
				rename( $pfad, "$pfad.alt" );
			}
			update_option( self::OPTION, $neu, true );
			self::planen();
		} catch ( Throwable $e ) {
			$meldung = 'upload:' . $e->getMessage();
		}
		// phpcs:enable
		wp_safe_redirect( add_query_arg( array( 'page' => 'sappdose-kasse', 'meldung' => rawurlencode( $meldung ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Muster der Rechnung mit den gespeicherten Einstellungen (keine Bestellung). */
	public static function admin_muster(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Keine Berechtigung.', 403 );
		}
		check_admin_referer( 'sappdose_rechnung_muster' );
		$k = Sappdose_Kasse::konfig();
		if ( ! $k ) {
			wp_die( esc_html( (string) Sappdose_Kasse::konfig_fehler() ) );
		}
		$p = reset( $k['produkte'] );
		if ( $p['positionen'] ) {
			$p = Sappdose_Kasse::produkt( $p['id'] . '+' . array_key_first( $p['positionen'] ) );
		}
		$b = array(
			'id'       => 0,
			'name'     => 'MUSTER, bitte nicht bezahlen',
			'email'    => 'muster@example.org',
			'betrag'   => $p['preis'],
			'waehrung' => $p['waehrung'],
			'referenz' => Sappdose_Rechnung::scor( 'K00000000' ),
			'erstellt' => time(),
		);
		$pdf = Sappdose_Kasse::rechnung( $p, $b )->pdf();
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="Rechnung_Muster.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function admin_formular(): void {
		$e      = self::lesen();
		$logo   = is_file( self::logo_pfad() );
		$muster = wp_nonce_url( admin_url( 'admin-post.php?action=sappdose_rechnung_muster' ), 'sappdose_rechnung_muster' );
		$next   = wp_next_scheduled( self::CRON );
		echo '<h2>Rechnung und Erinnerungen</h2>'
			. '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sappdose_kasse_einstellungen">';
		wp_nonce_field( 'sappdose_kasse_einstellungen' );
		echo '<table class="form-table"><tbody>'
			. '<tr><th scope="row"><label for="sd-logo">Logo auf der Rechnung</label></th><td>'
			. ( $logo ? '<p>Ein Logo ist gespeichert. <label><input type="checkbox" name="logo_weg" value="1"> entfernen</label></p>' : '' )
			. '<input type="file" id="sd-logo" name="logo" accept="image/png,image/jpeg"><p class="description">PNG oder JPG, am besten mindestens 1000 Pixel breit.</p></td></tr>'
			. '<tr><th scope="row"><label for="sd-text">Text auf der Rechnung</label></th><td><textarea id="sd-text" name="text" rows="6" class="large-text">' . esc_textarea( $e['text'] ) . '</textarea>'
			. '<p class="description">Steht unter dem Betrag. Leerzeile = neuer Absatz. Ohne Logo und Text besteht die Rechnung nur aus dem Zahlteil.</p>'
			. '<p><a class="button" href="' . esc_url( $muster ) . '" target="_blank" rel="noopener">Muster ansehen (PDF)</a> <span class="description">zeigt die gespeicherten Angaben</span></p></td></tr>'
			. '<tr><th scope="row">Erinnerungen</th><td><label><input type="checkbox" name="erinnern" value="1"' . checked( $e['erinnern'], true, false ) . '> vor Ablauf des Zugangs per Mail erinnern</label>'
			. '<p class="description">' . ( $next ? 'Nächster Versand: ' . esc_html( wp_date( 'd.m.Y H:i', $next ) ) . '.' : 'Im Moment ausgeschaltet.' ) . ' Wer schon erneuert hat, erhält keine Erinnerung.</p></td></tr>'
			. '<tr><th scope="row"><label for="sd-tage">Tage vor Ablauf</label></th><td><input type="text" id="sd-tage" name="tage" value="' . esc_attr( implode( ', ', $e['tage'] ) ) . '"></td></tr>'
			. '<tr><th scope="row"><label for="sd-betreff">Betreff</label></th><td><input type="text" id="sd-betreff" name="erinnerung_betreff" class="large-text" value="' . esc_attr( $e['erinnerung_betreff'] ) . '"></td></tr>'
			. '<tr><th scope="row"><label for="sd-etext">Text der Erinnerung</label></th><td><textarea id="sd-etext" name="erinnerung_text" rows="10" class="large-text">' . esc_textarea( $e['erinnerung_text'] ) . '</textarea>'
			. '<p class="description">Platzhalter: {name}, {titel}, {datum}, {tage}, {link} (Kaufseite), {absender} (Name des Absenders, z.B. «SAPP»).</p></td></tr>'
			. '</tbody></table><p><button type="submit" class="button button-primary">Speichern</button></p></form>';
	}
}
