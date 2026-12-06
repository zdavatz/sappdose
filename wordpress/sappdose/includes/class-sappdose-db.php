<?php
/**
 * Lesender Zugriff auf sappdose.sqlite (erzeugt mit dem Rust-Programm sappdose).
 *
 * Die Datei wird nur gelesen. Aus jeder neuen XLSX-Datei der SAPP erzeugt
 * ywesee eine neue sappdose.sqlite und lädt sie per SSH auf den Server.
 */

defined( 'ABSPATH' ) || exit;

final class Sappdose_DB {

	/** Felder einer Zeile, wie in der Tabelle eintrag. */
	public const FELDER = array(
		'id', 'zeile', 'wirkstoff', 'atc_code', 'empfehlung_monographie', 'kurzempfehlung',
		'indikation', 'applikationsart', 'td_trim1', 'td_trim2', 'td_trim3',
		'stillzeit', 'peripartal', 'bemerkung', 'monographie_link', 'offene_punkte', 'stand',
	);

	/** Erst ab der XLSX vom 05.12.2026; in älteren Datenbanken fehlen sie. */
	public const FELDER_NEU = array( 'stabile_id', 'titel_monographie', 'letztes_update' );

	private PDO $pdo;

	/**
	 * Wo die Datenbank liegt, in dieser Reihenfolge:
	 * 1. Konstante SAPPDOSE_DB (wp-config.php)
	 * 2. Einstellung «Pfad zur Datenbank»
	 * 3. .sappdose/sappdose.sqlite neben wp-content (auf sappdose.ch
	 *    /srv/htdocs/.sappdose/; Verzeichnisse mit Punkt liefert der Webserver
	 *    nicht aus, die Datei ist also nicht herunterladbar)
	 * 4. ~/sappdose/sappdose.sqlite (lokal; auf WordPress.com sieht das Web-PHP
	 *    das Home-Verzeichnis nicht)
	 *
	 * Nie unter wp-content ablegen: dort ist die Datei öffentlich abrufbar.
	 *
	 * @return string[] die Kandidaten, der erste lesbare gilt.
	 */
	public static function kandidaten(): array {
		$k = array();
		if ( defined( 'SAPPDOSE_DB' ) && SAPPDOSE_DB ) {
			$k[] = (string) SAPPDOSE_DB;
		}
		$option = (string) get_option( 'sappdose_db_pfad', '' );
		if ( '' !== $option ) {
			$k[] = $option;
		}
		$k[]  = dirname( WP_CONTENT_DIR ) . '/.sappdose/sappdose.sqlite';
		$home = getenv( 'HOME' );
		if ( ! $home && function_exists( 'posix_getpwuid' ) && function_exists( 'posix_geteuid' ) ) {
			$info = posix_getpwuid( posix_geteuid() );
			$home = is_array( $info ) ? ( $info['dir'] ?? '' ) : '';
		}
		if ( $home ) {
			$k[] = rtrim( $home, '/' ) . '/sappdose/sappdose.sqlite';
		}
		return array_values( array_unique( $k ) );
	}

	public static function pfad(): ?string {
		foreach ( self::kandidaten() as $p ) {
			if ( is_file( $p ) && is_readable( $p ) ) {
				return $p;
			}
		}
		return null;
	}

	public function __construct( string $pfad ) {
		$this->pdo = new PDO(
			'sqlite:' . $pfad,
			null,
			null,
			array(
				PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				PDO::SQLITE_ATTR_OPEN_FLAGS  => PDO::SQLITE_OPEN_READONLY,
			)
		);
	}

	/** Die importierte Version: Datei, Zeitpunkt, Anzahl Einträge. */
	public function stand(): ?array {
		$r = $this->pdo->query( 'SELECT id, dateiname, importiert_am, anzahl FROM import ORDER BY id DESC LIMIT 1' )->fetch();
		return $r ?: null;
	}

	/**
	 * Volltextsuche über Wirkstoff, ATC-Code, Indikation, Applikationsart und
	 * Kurzempfehlung. Jedes Wort wird als Präfix gesucht («parac», «N02B»).
	 */
	public function suche( string $anfrage, int $limit = 20, bool $ohne_offene = false ): array {
		$fts = self::fts_anfrage( $anfrage );
		if ( '' === $fts ) {
			return array();
		}
		$sql = 'SELECT e.id, e.wirkstoff, e.atc_code, e.indikation, e.applikationsart, e.offene_punkte
			FROM suche JOIN aktuell e ON e.id = suche.rowid
			WHERE suche MATCH :q' . ( $ohne_offene ? ' AND e.offene_punkte IS NULL' : '' ) . '
			ORDER BY bm25(suche, 10.0, 5.0, 2.0, 1.0, 0.5), e.wirkstoff
			LIMIT :n';
		$st  = $this->pdo->prepare( $sql );
		$st->bindValue( ':q', $fts );
		$st->bindValue( ':n', max( 1, min( 100, $limit ) ), PDO::PARAM_INT );
		$st->execute();
		return $st->fetchAll();
	}

	/** «Para cet"amol» → «"Para"* "cet"*» (FTS5, Präfixe, ohne Sonderzeichen). */
	public static function fts_anfrage( string $anfrage ): string {
		$woerter = preg_split( '/[\s"*()^:+\-]+/u', $anfrage, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		$woerter = array_slice( $woerter, 0, 8 );
		return implode( ' ', array_map( static fn( $w ) => '"' . str_replace( '"', '', $w ) . '"*', $woerter ) );
	}

	/** Alle Wirkstoffe der aktuellen Version, alphabetisch. */
	public function wirkstoffe( bool $ohne_offene = false ): array {
		$sql = $ohne_offene
			? 'SELECT DISTINCT wirkstoff FROM aktuell WHERE offene_punkte IS NULL'
			: 'SELECT DISTINCT wirkstoff FROM aktuell';
		$w   = $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN );
		// Alphabetisch wie im Deutschen: Ä bei A, nicht hinter Z.
		usort( $w, static fn( $a, $b ) => strcmp( remove_accents( mb_strtolower( $a ) ), remove_accents( mb_strtolower( $b ) ) ) );
		return $w;
	}

	/**
	 * Geprüfte ATC-Codes je Wirkstoff (Tabelle atc), in der Reihenfolge der
	 * XLSX-Datei, ohne Doppelte: array( 'Paracetamol' => array( 'N02BE01', … ) ).
	 */
	public function atc_je_wirkstoff(): array {
		$aus = array();
		$st  = $this->pdo->query( 'SELECT e.wirkstoff, a.code FROM aktuell e JOIN atc a ON a.eintrag_id = e.id ORDER BY e.zeile, a.rowid' );
		foreach ( $st as $r ) {
			if ( ! in_array( $r['code'], $aus[ $r['wirkstoff'] ] ?? array(), true ) ) {
				$aus[ $r['wirkstoff'] ][] = $r['code'];
			}
		}
		return $aus;
	}

	/** Alle Zeilen eines Wirkstoffs, in der Reihenfolge der XLSX-Datei. */
	public function eintraege( string $wirkstoff, bool $ohne_offene = false ): array {
		$st = $this->pdo->prepare(
			'SELECT ' . implode( ', ', $this->felder() ) . ' FROM aktuell WHERE wirkstoff = :w'
			. ( $ohne_offene ? ' AND offene_punkte IS NULL' : '' ) . ' ORDER BY zeile'
		);
		$st->execute( array( ':w' => $wirkstoff ) );
		return $st->fetchAll();
	}

	/** FELDER plus die neuen Spalten, soweit die Datenbank sie hat. */
	private function felder(): array {
		$da = $this->pdo->query( "SELECT name FROM pragma_table_info('eintrag')" )->fetchAll( PDO::FETCH_COLUMN );
		return array_merge( self::FELDER, array_values( array_intersect( self::FELDER_NEU, $da ) ) );
	}
}
