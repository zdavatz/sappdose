<?php
/**
 * Bestellungen. Eine Bestellung trägt zwei Geheimnisse: den
 * Rechnungs-Schlüssel (Link auf die QR-Rechnung, gleich nach der Bestellung)
 * und den Download-Schlüssel (erst nach der Freigabe von Hand). Wie
 * rustpay/src/bestand.rs, aber in der WordPress-Datenbank (MySQL), nicht in
 * einer SQLite-Datei: auf WordPress.com teilen sich mehrere Webserver das
 * Dateisystem, dort ist Schreiben in SQLite nicht sicher.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

/** Kleine Schnittstelle zur Datenbank: $wpdb im Betrieb, PDO/SQLite in den Tests. */
interface Sappdose_Sql {
	public function tabelle(): string;
	public function anlegen(): void;
	/** Parameter mit «?», Werte int oder string. */
	public function zeilen( string $sql, array $werte = array() ): array;
	public function ausfuehren( string $sql, array $werte = array() ): int;
	public function letzte_id(): int;
}

final class Sappdose_Sql_Wpdb implements Sappdose_Sql {

	public function tabelle(): string {
		global $wpdb;
		return $wpdb->prefix . 'sappdose_bestellung';
	}

	public function anlegen(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . $this->tabelle() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			produkt varchar(100) NOT NULL,
			name varchar(200) NOT NULL,
			email varchar(254) NOT NULL,
			betrag varchar(20) NOT NULL,
			waehrung char(3) NOT NULL,
			referenz varchar(30) DEFAULT NULL,
			rechnung_schluessel char(64) NOT NULL,
			erstellt bigint(20) NOT NULL,
			bezahlt bigint(20) DEFAULT NULL,
			download_schluessel char(64) DEFAULT NULL,
			gueltig_bis bigint(20) DEFAULT NULL,
			downloads int(11) NOT NULL DEFAULT 0,
			erinnert int(11) DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY referenz (referenz),
			UNIQUE KEY rechnung_schluessel (rechnung_schluessel),
			UNIQUE KEY download_schluessel (download_schluessel)
			) " . $wpdb->get_charset_collate() . ';'
		);
	}

	private function vorbereiten( string $sql, array $werte ): string {
		global $wpdb;
		if ( ! $werte ) {
			return $sql;
		}
		$i   = 0;
		$sql = preg_replace_callback( '/\?/', static function () use ( $werte, &$i ) {
			return is_int( $werte[ $i++ ] ) ? '%d' : '%s';
		}, $sql );
		return $wpdb->prepare( $sql, ...$werte ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function zeilen( string $sql, array $werte = array() ): array {
		global $wpdb;
		$r = $wpdb->get_results( $this->vorbereiten( $sql, $werte ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Datenbank: ' . $wpdb->last_error );
		}
		return $r ?: array();
	}

	public function ausfuehren( string $sql, array $werte = array() ): int {
		global $wpdb;
		$r = $wpdb->query( $this->vorbereiten( $sql, $werte ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( false === $r ) {
			throw new RuntimeException( 'Datenbank: ' . $wpdb->last_error );
		}
		return (int) $r;
	}

	public function letzte_id(): int {
		global $wpdb;
		return (int) $wpdb->insert_id;
	}
}

final class Sappdose_Bestand {

	private const SPALTEN = 'id, produkt, name, email, betrag, waehrung, referenz, rechnung_schluessel, erstellt, bezahlt, download_schluessel, gueltig_bis, downloads, erinnert';

	public function __construct( private Sappdose_Sql $db ) {}

	/** 32 zufällige Bytes als Hex: nicht zu erraten. */
	public static function schluessel(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	public static function schluessel_gueltig( string $s ): bool {
		return 1 === preg_match( '/^[0-9a-f]{64}$/', $s );
	}

	private function eine( string $wo, array $werte ): ?array {
		$r = $this->db->zeilen( 'SELECT ' . self::SPALTEN . ' FROM ' . $this->db->tabelle() . " WHERE $wo", $werte );
		return $r ? self::typen( $r[0] ) : null;
	}

	private static function typen( array $b ): array {
		foreach ( array( 'id', 'erstellt', 'downloads' ) as $f ) {
			$b[ $f ] = (int) $b[ $f ];
		}
		foreach ( array( 'bezahlt', 'gueltig_bis', 'erinnert' ) as $f ) {
			$b[ $f ] = null === $b[ $f ] ? null : (int) $b[ $f ];
		}
		return $b;
	}

	/**
	 * Legt eine Bestellung an; die SCOR-Referenz entsteht aus der laufenden
	 * Nummer («K» und die Nummer mit Nullen auf 8 Stellen, wie rustpay),
	 * darum erst einfügen, dann die Referenz setzen.
	 */
	public function anlegen( string $produkt, string $name, string $email, string $betrag, string $waehrung ): array {
		$this->db->ausfuehren(
			'INSERT INTO ' . $this->db->tabelle() . ' (produkt, name, email, betrag, waehrung, rechnung_schluessel, erstellt) VALUES (?, ?, ?, ?, ?, ?, ?)',
			array( $produkt, $name, $email, $betrag, $waehrung, self::schluessel(), time() )
		);
		$id = $this->db->letzte_id();
		$this->db->ausfuehren(
			'UPDATE ' . $this->db->tabelle() . ' SET referenz = ? WHERE id = ?',
			array( Sappdose_Rechnung::scor( sprintf( 'K%08d', $id ) ), $id )
		);
		return $this->nach_id( $id ) ?? throw new RuntimeException( 'Bestellung verschwunden' );
	}

	public function nach_id( int $id ): ?array {
		return $this->eine( 'id = ?', array( $id ) );
	}

	public function nach_rechnung( string $s ): ?array {
		return self::schluessel_gueltig( $s ) ? $this->eine( 'rechnung_schluessel = ?', array( $s ) ) : null;
	}

	public function nach_download( string $s ): ?array {
		return self::schluessel_gueltig( $s ) ? $this->eine( 'download_schluessel = ?', array( $s ) ) : null;
	}

	public function alle(): array {
		return array_map( array( self::class, 'typen' ), $this->db->zeilen( 'SELECT ' . self::SPALTEN . ' FROM ' . $this->db->tabelle() . ' ORDER BY id DESC' ) );
	}

	/** Anzahl Bestellungen mit dieser Mailadresse seit $seit (gegen Missbrauch). */
	public function anzahl_seit( string $email, int $seit ): int {
		$r = $this->db->zeilen( 'SELECT COUNT(*) AS n FROM ' . $this->db->tabelle() . ' WHERE email = ? AND erstellt >= ?', array( $email, $seit ) );
		return (int) ( $r[0]['n'] ?? 0 );
	}

	/**
	 * Freigabe von Hand: bezahlt, Download-Schlüssel, Ablaufdatum. Die
	 * Laufzeit beginnt jetzt; hat dieselbe Person dasselbe noch laufen
	 * (Erneuerung), schliesst sie daran an. Der Zugang gilt in jedem Fall
	 * sofort. Eine zweite Freigabe ändert nichts (nur die Mail geht nochmals).
	 */
	public function freigeben( int $id, int $tage ): array {
		$b     = $this->nach_id( $id ) ?? throw new RuntimeException( 'Bestellung nicht gefunden' );
		$jetzt = time();
		$r     = $this->db->zeilen(
			'SELECT MAX(gueltig_bis) AS bis FROM ' . $this->db->tabelle() . ' WHERE id <> ? AND bezahlt IS NOT NULL AND produkt = ? AND LOWER(email) = LOWER(?)',
			array( $id, $b['produkt'], $b['email'] )
		);
		$ab = max( $jetzt, (int) ( $r[0]['bis'] ?? 0 ) );
		$this->db->ausfuehren(
			'UPDATE ' . $this->db->tabelle() . ' SET bezahlt = ?, download_schluessel = ?, gueltig_bis = ? WHERE id = ? AND bezahlt IS NULL',
			array( $jetzt, self::schluessel(), $ab + $tage * 86400, $id )
		);
		return $this->nach_id( $id ) ?? throw new RuntimeException( 'Bestellung verschwunden' );
	}

	/**
	 * Erinnerung «$tage Tage vor Ablauf» vormerken. Falsch, wenn sie (oder
	 * eine spätere) schon vorgemerkt ist.
	 */
	public function erinnerung_vormerken( int $id, int $tage ): bool {
		return 1 === $this->db->ausfuehren( 'UPDATE ' . $this->db->tabelle() . ' SET erinnert = ? WHERE id = ? AND (erinnert IS NULL OR erinnert > ?)', array( $tage, $id, $tage ) );
	}

	/** Vormerkung zurücksetzen (Mail ging nicht weg). */
	public function erinnerung_setzen( int $id, ?int $tage ): void {
		if ( null === $tage ) {
			$this->db->ausfuehren( 'UPDATE ' . $this->db->tabelle() . ' SET erinnert = NULL WHERE id = ?', array( $id ) );
		} else {
			$this->db->ausfuehren( 'UPDATE ' . $this->db->tabelle() . ' SET erinnert = ? WHERE id = ?', array( $tage, $id ) );
		}
	}

	public function download_zaehlen( int $id ): void {
		$this->db->ausfuehren( 'UPDATE ' . $this->db->tabelle() . ' SET downloads = downloads + 1 WHERE id = ?', array( $id ) );
	}
}
