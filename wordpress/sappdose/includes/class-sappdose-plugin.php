<?php
/**
 * Shortcode [sappdose], REST-Schnittstelle für die Suchvorschläge und die
 * Einstellungsseite.
 */

defined( 'ABSPATH' ) || exit;

final class Sappdose_Plugin {

	/** Fassung des Disclaimers: bei neuem Text erhöhen, dann wird wieder gefragt. */
	private const DISCLAIMER = '1';

	private static string $datei;
	private static ?Sappdose_DB $db     = null;
	private static ?string $db_fehler   = null;

	public static function start( string $datei ): void {
		self::$datei = $datei;
		add_action( 'init', array( self::class, 'init' ) );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'einstellungen' ) );
		add_action( 'template_redirect', array( self::class, 'status_404' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'links' ) );
		add_action( 'wp_head', array( self::class, 'zustimmung_kopf' ), 1 );
	}

	/** Unbekannter Wirkstoff: 404 setzen, bevor die Seite ausgegeben wird. */
	public static function status_404(): void {
		if ( ! isset( $_GET['wirkstoff'] ) || ! is_singular() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$post = get_post();
		if ( ! $post || ! has_shortcode( $post->post_content, 'sappdose' ) && false === strpos( (string) get_post_meta( $post->ID, '_elementor_data', true ), '[sappdose' ) ) {
			return;
		}
		$db = self::db();
		if ( $db && null === self::wirkstoff_name( $db, sanitize_title( wp_unslash( $_GET['wirkstoff'] ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			status_header( 404 );
			nocache_headers();
		}
	}

	private static function wirkstoff_name( Sappdose_DB $db, string $slug ): ?string {
		foreach ( $db->wirkstoffe() as $w ) {
			if ( self::slug( $w ) === $slug ) {
				return $w;
			}
		}
		return null;
	}

	public static function init(): void {
		add_shortcode( 'sappdose', array( self::class, 'shortcode' ) );
		add_shortcode( 'sappdose_disclaimer', array( self::class, 'disclaimer_shortcode' ) );
		$url = plugins_url( 'assets/', self::$datei );
		wp_register_style( 'sappdose', $url . 'sappdose.css', array(), SAPPDOSE_VERSION );
		wp_register_script( 'sappdose', $url . 'sappdose.js', array(), SAPPDOSE_VERSION, true );
	}

	/**
	 * Wer dem Disclaimer schon zugestimmt hat (Cookie), sieht ihn nicht mehr:
	 * auf der Startseite bleibt nur der Knopf, vor der Suche gar nichts. Im
	 * Browser entschieden, weil die Seiten für alle gleich im Cache liegen;
	 * im Kopf, damit der Kasten nicht kurz aufblitzt.
	 */
	public static function zustimmung_kopf(): void {
		echo '<script>if((";"+document.cookie.replace(/ /g,"")+";").indexOf(";sappdose_disclaimer=' . self::DISCLAIMER . ';")>=0)document.documentElement.classList.add("sappdose-ja")</script>'
			. '<style>.sappdose-ja .sappdose-disclaimer[data-vor-suche],.sappdose-ja .sappdose-disclaimer>:not(.sappdose-zur-suche){display:none!important}'
			. '.sappdose-ja .sappdose-disclaimer{border:0!important;padding:0!important;text-align:center}'
			// Elementor macht den Block auf Handy und Tablet nur so breit wie den
			// Knopf und stellt ihn links hin: volle Breite, dann ist er zentriert.
			. '.e-con .elementor-widget-shortcode{width:100%!important;align-self:stretch!important}'
			. '.sappdose-ja .sappdose-zur-suche[hidden],.sappdose-ja .sappdose-inhalt[hidden]{display:block!important}</style>' . "\n";
	}

	/** Cookie vom Server, ein Jahr: von JavaScript gesetzte löscht Safari nach 7 Tagen. */
	public static function rest_zustimmung(): WP_REST_Response {
		nocache_headers();
		setcookie(
			'sappdose_disclaimer',
			self::DISCLAIMER,
			array(
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => false, // der Kopf der Seite liest es
				'samesite' => 'Lax',
			)
		);
		return new WP_REST_Response( array( 'ok' => true ) );
	}

	/** Auf jeder Seite: fremde Links und PDFs in einem neuen Tab (assets/links.js). */
	public static function links(): void {
		wp_enqueue_script( 'sappdose-links', plugins_url( 'assets/links.js', self::$datei ), array(), SAPPDOSE_VERSION, true );
	}

	/** Die Datenbank, oder null mit Fehler in self::$db_fehler. */
	public static function db(): ?Sappdose_DB {
		if ( self::$db || self::$db_fehler ) {
			return self::$db;
		}
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			self::$db_fehler = 'PHP-Erweiterung pdo_sqlite fehlt.';
			return null;
		}
		$pfad = Sappdose_DB::pfad();
		if ( ! $pfad ) {
			self::$db_fehler = 'Datenbank nicht gefunden. Gesucht: ' . implode( ', ', Sappdose_DB::kandidaten() );
			return null;
		}
		try {
			self::$db = new Sappdose_DB( $pfad );
		} catch ( Throwable $e ) {
			self::$db_fehler = 'Datenbank lässt sich nicht öffnen: ' . $e->getMessage();
		}
		return self::$db;
	}

	private static function db_version(): string {
		$db = self::db();
		$s  = $db ? $db->stand() : null;
		return $s ? substr( hash( 'sha256', $s['id'] . $s['importiert_am'] ), 0, 8 ) : '0';
	}

	private static function ohne_offene(): bool {
		return 'verbergen' === get_option( 'sappdose_offene', 'hinweis' );
	}

	private static function empfehlung_feld(): string {
		$f = get_option( 'sappdose_empfehlung', 'kurzempfehlung' );
		return 'empfehlung_monographie' === $f ? $f : 'kurzempfehlung';
	}

	public static function slug( string $wirkstoff ): string {
		return sanitize_title( $wirkstoff );
	}

	/** Adresse der Wirkstoffseite: die Seite mit dem Shortcode, ?wirkstoff=<slug>. */
	private static function wirkstoff_url( string $wirkstoff, string $basis ): string {
		return add_query_arg( 'wirkstoff', self::slug( $wirkstoff ), $basis );
	}

	/* ---------------------------------------------------------------- REST */

	public static function rest(): void {
		register_rest_route(
			'sappdose/v1',
			'/zustimmung',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'rest_zustimmung' ),
			)
		);
		register_rest_route(
			'sappdose/v1',
			'/suche',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => array(
					'q'     => array( 'type' => 'string', 'required' => false, 'default' => '' ),
					'seite' => array( 'type' => 'string', 'required' => false ),
				),
				'callback'            => array( self::class, 'rest_suche' ),
			)
		);
	}

	public static function rest_suche( WP_REST_Request $req ) {
		$q = mb_substr( sanitize_text_field( (string) $req->get_param( 'q' ) ), 0, 100 );
		$db = self::db();
		if ( ! $db ) {
			$meldung = current_user_can( 'manage_options' ) ? self::$db_fehler : 'Die Wirkstoffsuche ist im Moment nicht verfügbar.';
			return new WP_Error( 'sappdose_db', $meldung, array( 'status' => 503 ) );
		}
		$basis = esc_url_raw( (string) $req->get_param( 'seite' ) ) ?: home_url( '/' );
		$aus   = array();
		if ( '' === trim( $q ) ) {
			// Leeres Suchfeld: alle Wirkstoffe, alphabetisch.
			$atc = $db->atc_je_wirkstoff();
			foreach ( $db->wirkstoffe( self::ohne_offene() ) as $w ) {
				$aus[] = array(
					'wirkstoff' => $w,
					'atc'       => implode( ', ', $atc[ $w ] ?? array() ),
					'url'       => self::wirkstoff_url( $w, $basis ),
				);
			}
			$antwort = rest_ensure_response( $aus );
			$antwort->header( 'Cache-Control', 'public, max-age=300' );
			return $antwort;
		}
		$atc = $db->atc_je_wirkstoff();
		foreach ( $db->suche( $q, 20, self::ohne_offene() ) as $r ) {
			$aus[] = array(
				'wirkstoff'       => $r['wirkstoff'],
				'atc'             => implode( ', ', $atc[ $r['wirkstoff'] ] ?? array() ),
				'indikation'      => $r['indikation'],
				'applikationsart' => self::eine_zeile( $r['applikationsart'] ),
				'url'             => self::wirkstoff_url( $r['wirkstoff'], $basis ),
			);
		}
		$antwort = rest_ensure_response( $aus );
		$antwort->header( 'Cache-Control', 'public, max-age=300' );
		return $antwort;
	}

	/* ----------------------------------------------------------- Shortcode */

	public static function shortcode( $atts = array() ): string {
		wp_enqueue_style( 'sappdose' );
		wp_enqueue_script( 'sappdose' );
		$basis = get_permalink() ?: home_url( '/' );
		wp_localize_script(
			'sappdose',
			'sappdose',
			array(
				// Version von Plugin und Datenbank in der URL: nach einem Update
				// holen Browser und CDN die Antworten neu.
				'rest'  => esc_url_raw( add_query_arg( 'v', SAPPDOSE_VERSION . '-' . self::db_version(), rest_url( 'sappdose/v1/suche' ) ) ),
				'seite' => $basis,
			)
		);

		// Kauf-, Danke- und Download-Seite der Kasse
		$kasse = Sappdose_Kasse::seite( $basis );
		if ( null !== $kasse ) {
			return '<div class="sappdose">' . $kasse . '</div>';
		}

		$db = self::db();
		if ( ! $db ) {
			return current_user_can( 'manage_options' )
				? '<div class="sappdose sappdose-fehler">SAPPdose: ' . esc_html( self::$db_fehler ) . '</div>'
				: '<div class="sappdose sappdose-fehler">Die Wirkstoffsuche ist im Moment nicht verfügbar.</div>';
		}

		$slug = isset( $_GET['wirkstoff'] ) ? sanitize_title( wp_unslash( $_GET['wirkstoff'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$q    = isset( $_GET['sappdose_q'] ) ? sanitize_text_field( wp_unslash( $_GET['sappdose_q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		try {
			$html = '' !== $slug ? self::wirkstoff_seite( $db, $slug, $basis ) : self::suchseite( $db, $q, $basis );
		} catch ( Throwable $e ) {
			$html = '<div class="sappdose-fehler">' . esc_html( current_user_can( 'manage_options' ) ? $e->getMessage() : 'Fehler beim Lesen der Datenbank.' ) . '</div>';
		}
		// Ohne Zustimmung zum Disclaimer bleibt die Suche verborgen (sappdose.js).
		return '<div class="sappdose">' . self::disclaimer( '' )
			. '<div class="sappdose-inhalt" hidden>' . $html . self::datenstand( $db ) . '</div>'
			. '<noscript><style>.sappdose-inhalt[hidden]{display:block!important}.sappdose-zustimmen{display:none}</style></noscript></div>';
	}

	/** [sappdose_disclaimer ziel="/wirkstoffdosierungen/"]: Disclaimer für die Startseite. */
	public static function disclaimer_shortcode( $atts = array() ): string {
		wp_enqueue_style( 'sappdose' );
		wp_enqueue_script( 'sappdose' );
		$a = shortcode_atts( array( 'ziel' => '/wirkstoffdosierungen/' ), (array) $atts );
		return '<div class="sappdose">' . self::disclaimer( home_url( $a['ziel'] ) ) . '</div>';
	}

	/**
	 * Disclaimer der SAPP (Text vom 12.12.2026) mit Kästchen. Mit $ziel (Start-
	 * seite) erscheint nach dem Ankreuzen der Link zur Suche, ohne $ziel (vor
	 * der Suche) die Suche selbst. Die Zustimmung steht ein Jahr in
	 * einem Cookie, danach erscheint der Kasten nicht mehr.
	 */
	private static function disclaimer( string $ziel ): string {
		return '<section class="sappdose-disclaimer" data-fassung="' . self::DISCLAIMER . '" data-rest="' . esc_url( rest_url( 'sappdose/v1/zustimmung' ) ) . '"' . ( '' === $ziel ? ' data-vor-suche' : '' ) . '>'
			. '<h2>SAPPdose – Arzneimittel in Schwangerschaft und Stillzeit</h2>'
			. '<p>Die Applikation dient Gesundheitsfachpersonen als Entscheidungsunterstützung bei Fragestellungen zur Anwendung von Arzneimitteln während Schwangerschaft, peripartal und während der Stillzeit.</p>'
			. '<p>Die Basis dieser Angaben ist die Publikation von L Schenkel et al. 2022 (DOI: <a href="https://doi.org/10.1055/a-1520-5233" target="_blank" rel="noopener">10.1055/a-1520-5233</a>), ergänzt mit den Angaben der SAPP-Monographien und klinischem Wissen ausgewiesener Fachexpert:innen.</p>'
			. '<p>Die SAPP lehnt jegliche Haftung bzgl. SAPPdose ab. Die Verantwortung liegt beim Nutzer.</p>'
			. '<p class="sappdose-zustimmen"><label><input type="checkbox" autocomplete="off"> Ich bin mit den oben genannten Bestimmungen einverstanden.</label></p>'
			. ( '' !== $ziel ? '<p class="sappdose-zur-suche" hidden><a href="' . esc_url( $ziel ) . '">Zur Wirkstoffsuche</a></p><noscript><p><a href="' . esc_url( $ziel ) . '">Zur Wirkstoffsuche</a></p></noscript>' : '' )
			. '</section>';
	}

	private static function suchformular( string $q, string $basis ): string {
		return '<form class="sappdose-suche" role="search" method="get" action="' . esc_url( $basis ) . '">'
			. '<label for="sappdose-q" class="sappdose-label">Wirkstoff, ATC-Code oder Indikation</label>'
			. '<div class="sappdose-feld">'
			. '<input id="sappdose-q" name="sappdose_q" type="search" autocomplete="off" spellcheck="false" value="' . esc_attr( $q ) . '" placeholder="z.B. Paracetamol, N02BE01, Hypertonie" aria-autocomplete="list" aria-controls="sappdose-treffer">'
			. '<button type="submit">Suchen</button>'
			. '</div>'
			. '<ul id="sappdose-treffer" class="sappdose-treffer" role="listbox" hidden></ul>'
			. '</form>';
	}

	private static function suchseite( Sappdose_DB $db, string $q, string $basis ): string {
		$html = self::suchformular( $q, $basis );
		if ( '' === $q ) {
			return $html;
		}
		$treffer = $db->suche( $q, 50, self::ohne_offene() );
		if ( ! $treffer ) {
			return $html . '<p class="sappdose-leer">Keine Treffer für «' . esc_html( $q ) . '».</p>';
		}
		$atc   = $db->atc_je_wirkstoff();
		$html .= '<ul class="sappdose-liste">';
		foreach ( $treffer as $r ) {
			$html .= '<li>' . self::treffer_html( $r, $basis, $atc[ $r['wirkstoff'] ] ?? array() ) . '</li>';
		}
		return $html . '</ul>';
	}

	private static function treffer_html( array $r, string $basis, array $atc ): string {
		$neben = array_filter( array( $r['indikation'], self::eine_zeile( $r['applikationsart'] ) ) );
		return '<a href="' . esc_url( self::wirkstoff_url( $r['wirkstoff'], $basis ) ) . '">'
			. '<strong>' . esc_html( $r['wirkstoff'] ) . '</strong>'
			. ( $atc ? ' <span class="sappdose-atc-code">' . esc_html( implode( ', ', $atc ) ) . '</span>' : '' )
			. ( $neben ? ' <span class="sappdose-neben">' . esc_html( implode( ' · ', $neben ) ) . '</span>' : '' )
			. '</a>';
	}

	private static function wirkstoff_seite( Sappdose_DB $db, string $slug, string $basis ): string {
		$name = self::wirkstoff_name( $db, $slug );
		// Suchfeld auch auf der Wirkstoffseite, damit man direkt weitersuchen kann.
		$zurueck = self::suchformular( '', $basis );
		$zeilen  = $name ? $db->eintraege( $name, self::ohne_offene() ) : array();
		if ( ! $zeilen ) {
			return $zurueck . '<p class="sappdose-leer">Dieser Wirkstoff ist nicht in der Datenbank.</p>';
		}

		$feld        = self::empfehlung_feld();
		// «keine» in der XLSX heisst: keine Empfehlung für SAPPdose, also kein Kasten.
		$empfehlung  = array_values( array_unique( array_filter( array_map( static fn( $z ) => self::fliesstext( $z[ $feld ] ), $zeilen ), static fn( $e ) => '' !== $e && 'keine' !== mb_strtolower( rtrim( $e, '.' ) ) ) ) );
		$atc         = $db->atc_je_wirkstoff()[ $name ] ?? array();
		$staende     = array_filter( array_column( $zeilen, 'stand' ) );
		$stand       = $staende ? max( $staende ) : null;
		$links       = array();
		foreach ( $zeilen as $z ) {
			$l = trim( (string) $z['monographie_link'] );
			if ( '' !== $l && ! isset( $links[ $l ] ) ) {
				$links[ $l ] = trim( (string) ( $z['titel_monographie'] ?? '' ) );
			}
		}

		$html  = $zurueck . '<article class="sappdose-wirkstoff">';
		$html .= '<h2>' . esc_html( $name ) . '</h2>';
		if ( $atc ) {
			$html .= '<p class="sappdose-atc">ATC: ' . esc_html( implode( ', ', $atc ) ) . '</p>';
		}
		$html .= self::fachinformation( $atc );
		if ( $empfehlung ) {
			$html .= '<section class="sappdose-empfehlung"><h3>SAPP-Empfehlung</h3>';
			foreach ( $empfehlung as $e ) {
				$html .= '<p>' . esc_html( $e ) . '</p>';
			}
			$html .= '</section>';
		}

		$spalten = array(
			'indikation'      => 'Indikation',
			'applikationsart' => 'Applikationsart',
			'td_trim1'        => '1. Trimenon',
			'td_trim2'        => '2. Trimenon',
			'td_trim3'        => '3. Trimenon',
			'stillzeit'       => 'Stillzeit',
			'peripartal'      => 'Peripartal',
			'bemerkung'       => 'Bemerkung',
		);
		$html .= '<h3>Dosierung (max. Tagesdosis)</h3>';
		$html .= '<div class="sappdose-tabelle-rahmen"><table class="sappdose-tabelle"><thead><tr>';
		foreach ( $spalten as $titel ) {
			$html .= '<th scope="col">' . esc_html( $titel ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $zeilen as $z ) {
			$offen = ! empty( $z['offene_punkte'] );
			$html .= '<tr' . ( $offen ? ' class="sappdose-offen"' : '' ) . '>';
			foreach ( $spalten as $f => $titel ) {
				// Leer in der XLSX bleibt leer; «–» nur, wo die SAPP «-» schreibt.
				$wert  = self::text( $z[ $f ] );
				$html .= '<td data-label="' . esc_attr( $titel ) . '">' . ( '-' === $wert ? '–' : nl2br( esc_html( $wert ) ) );
				if ( $offen && 'indikation' === $f ) {
					$html .= ' <span class="sappdose-badge">in Klärung</span>';
				}
				$html .= '</td>';
			}
			$html .= '</tr>';
		}
		$html .= '</tbody></table></div>';

		// Monographie-Links aus der XLSX erst zeigen, wenn die Monographien hinter
		// der Kasse liegen (Option «sappdose_monographie_links» = '1').
		if ( '1' !== (string) get_option( 'sappdose_monographie_links', '0' ) ) {
			$links = array();
		}
		foreach ( $links as $l => $titel ) {
			if ( wp_http_validate_url( $l ) ) {
				$html .= '<p class="sappdose-monographie"><a href="' . esc_url( $l ) . '">' . esc_html( '' !== $titel ? $titel : 'SAPP-Monographie' ) . '</a></p>';
			}
		}
		$knopf = Sappdose_Kasse::knopf( $name, $basis );
		if ( '' === $knopf && Sappdose_Kasse::aktiv() ) {
			// Seite ohne Kasse (öffentlich): Kasten mit Link zur Kaufseite.
			$p     = Sappdose_Kasse::produkte_fuer( $name )[0] ?? null;
			$knopf = $p ? Sappdose_Kasse::monographie_kasten( $name, $p ) : '';
		}
		$html .= $knopf;
		if ( $stand ) {
			$html .= '<p class="sappdose-stand">Stand der Empfehlung: ' . esc_html( self::monat( $stand ) ) . '</p>';
		}
		return $html . '</article>';
	}

	/**
	 * Link zu den Präparaten mit diesem ATC-Code in AmiKo (dort die
	 * Fachinformationen). Nur vollständige Codes (Wirkstoffebene, 7 Zeichen).
	 */
	private static function fachinformation( array $atc ): string {
		$teile = array();
		foreach ( $atc as $code ) {
			if ( preg_match( '/^[A-Z]\d\d[A-Z][A-Z]\d\d$/', $code ) ) {
				$teile[] = '<a href="' . esc_url( 'https://amiko.oddb.org/?atc_query=' . rawurlencode( $code ) ) . '" target="_blank" rel="noopener">' . esc_html( $code ) . '</a>';
			}
		}
		if ( ! $teile ) {
			return '';
		}
		return '<p class="sappdose-fi">Präparate und Fachinformation (AmiKo): ' . implode( ', ', $teile ) . '</p>';
	}

	private static function datenstand( Sappdose_DB $db ): string {
		$s = $db->stand();
		if ( ! $s ) {
			return '';
		}
		$t = strtotime( $s['importiert_am'] );
		return '<p class="sappdose-datenstand">Datenstand: ' . esc_html( $t ? wp_date( 'j.n.Y', $t ) : $s['importiert_am'] )
			. ' · ' . (int) $s['anzahl'] . ' Einträge</p>';
	}

	/** Zellentext aufräumen: Leerzeilen und Leerzeichen am Zeilenrand entfernen. */
	private static function text( ?string $t ): string {
		if ( null === $t ) {
			return '';
		}
		$zeilen = array_filter( array_map( 'trim', preg_split( '/\R/u', $t ) ?: array() ), 'strlen' );
		return implode( "\n", $zeilen );
	}

	/**
	 * Empfehlungstext: Zeilenumbrüche aus der Excel-Zelle werden Leerzeichen,
	 * das Prüfdatum «MM.JJJJ» am Ende fällt weg (steht als «Stand» darunter).
	 */
	private static function fliesstext( ?string $t ): string {
		$t = preg_replace( '/\s+/u', ' ', self::text( $t ) );
		return trim( preg_replace( '/\s*\(?(0[1-9]|1[0-2])\.(19|20)\d{2}\)?\s*$/u', '', $t ) );
	}

	private static function eine_zeile( ?string $t ): string {
		return implode( ', ', array_unique( preg_split( '/\s*[\n,]\s*/u', self::text( $t ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) );
	}

	/** «2025-12» → «12.2025». */
	private static function monat( string $jm ): string {
		return preg_match( '/^(\d{4})-(\d{2})$/', $jm, $m ) ? $m[2] . '.' . $m[1] : $jm;
	}

	/* -------------------------------------------------------- Einstellungen */

	public static function menu(): void {
		add_options_page( 'SAPPdose', 'SAPPdose', 'manage_options', 'sappdose', array( self::class, 'einstellungsseite' ) );
	}

	public static function einstellungen(): void {
		register_setting( 'sappdose', 'sappdose_db_pfad', array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
		register_setting(
			'sappdose',
			'sappdose_empfehlung',
			array(
				'type'              => 'string',
				'default'           => 'kurzempfehlung',
				'sanitize_callback' => static fn( $v ) => 'empfehlung_monographie' === $v ? $v : 'kurzempfehlung',
			)
		);
		register_setting(
			'sappdose',
			'sappdose_offene',
			array(
				'type'              => 'string',
				'default'           => 'hinweis',
				'sanitize_callback' => static fn( $v ) => 'verbergen' === $v ? $v : 'hinweis',
			)
		);
		register_setting(
			'sappdose',
			'sappdose_kasse_aktiv',
			array(
				'type'              => 'string',
				'default'           => '0',
				'sanitize_callback' => static fn( $v ) => '1' === (string) $v ? '1' : '0',
			)
		);
		register_setting( 'sappdose', 'sappdose_seite', array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint' ) );
	}

	public static function einstellungsseite(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$db = self::db();
		$s  = $db ? $db->stand() : null;
		$emp = self::empfehlung_feld();
		$off = get_option( 'sappdose_offene', 'hinweis' );
		?>
		<div class="wrap">
			<h1>SAPPdose</h1>
			<h2>Datenbank</h2>
			<?php if ( $db && $s ) : ?>
				<p>Datei: <code><?php echo esc_html( Sappdose_DB::pfad() ); ?></code><br>
				Quelle: <?php echo esc_html( $s['dateiname'] ); ?>, importiert am <?php echo esc_html( $s['importiert_am'] ); ?>, <?php echo (int) $s['anzahl']; ?> Einträge</p>
			<?php else : ?>
				<p style="color:#b32d2e"><?php echo esc_html( self::$db_fehler ?: 'Keine Daten.' ); ?></p>
			<?php endif; ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'sappdose' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="sappdose_db_pfad">Pfad zur Datenbank</label></th>
						<td><input name="sappdose_db_pfad" id="sappdose_db_pfad" type="text" class="large-text code" value="<?php echo esc_attr( get_option( 'sappdose_db_pfad', '' ) ); ?>">
						<p class="description">Leer lassen für die Standardorte: <?php echo esc_html( implode( ', ', Sappdose_DB::kandidaten() ) ); ?></p></td>
					</tr>
					<tr>
						<th scope="row">Frei sichtbare Empfehlung</th>
						<td>
							<label><input type="radio" name="sappdose_empfehlung" value="kurzempfehlung" <?php checked( $emp, 'kurzempfehlung' ); ?>> «Empfehlung für SAPPdose» (Kurzempfehlung)</label><br>
							<label><input type="radio" name="sappdose_empfehlung" value="empfehlung_monographie" <?php checked( $emp, 'empfehlung_monographie' ); ?>> «Empfehlung gemäss SAPP-Monographie»</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Gelb markierte Einträge</th>
						<td>
							<label><input type="radio" name="sappdose_offene" value="hinweis" <?php checked( $off, 'hinweis' ); ?>> mit Hinweis «in Klärung» anzeigen</label><br>
							<label><input type="radio" name="sappdose_offene" value="verbergen" <?php checked( $off, 'verbergen' ); ?>> verbergen</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Seite mit der Suche</th>
						<td><?php wp_dropdown_pages( array( 'name' => 'sappdose_seite', 'selected' => (int) get_option( 'sappdose_seite', 0 ), 'show_option_none' => '– Startseite –', 'option_none_value' => '0', 'post_status' => array( 'publish', 'private' ) ) ); ?>
						<p class="description">Die Seite mit <code>[sappdose]</code>; dorthin führen die Download-Links in den Mails der Kasse.</p></td>
					</tr>
					<tr>
						<th scope="row">Kasse</th>
						<td><input type="hidden" name="sappdose_kasse_aktiv" value="0">
						<label><input type="checkbox" name="sappdose_kasse_aktiv" value="1" <?php checked( get_option( 'sappdose_kasse_aktiv', '0' ), '1' ); ?>> aktiv: Kauf-Knöpfe und Bestellformular anzeigen</label>
						<p class="description"><?php echo Sappdose_Kasse::konfig() ? 'Konfiguration in Ordnung: ' . esc_html( Sappdose_Kasse::konfig_pfad() ) : '<span style="color:#b32d2e">' . esc_html( (string) Sappdose_Kasse::konfig_fehler() ) . '</span>'; ?><br>
						Ausgeschaltet nimmt die Kasse keine Bestellungen an; Rechnungs- und Download-Links bereits verkaufter Monographien gelten weiter.</p></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<p>Einbinden: Shortcode <code>[sappdose]</code> auf einer Seite (in Elementor: Widget «Shortcode»).</p>
		</div>
		<?php
	}
}
