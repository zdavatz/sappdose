<?php
/**
 * Schweizer QR-Rechnung (Zahlteil mit Empfangsschein, 210 × 105 mm) als PDF,
 * nach SIX Implementation Guidelines QR-Rechnung 2.3: «SPC» 0200, UTF-8,
 * Fehlerkorrektur M, 46 × 46 mm mit Schweizerkreuz, SCOR-Referenz
 * (ISO 11649) je Bestellung. Übernommen aus rustpay (src/rechnung.rs).
 *
 * Mit $kopf (Logo, Text der SAPP) eine A4-Seite, der Zahlteil unten; ohne
 * $kopf nur der Zahlteil.
 *
 * Gewöhnliche IBAN: Referenztyp SCOR. Eine QR-IBAN (IID 30000–31999) bräuchte
 * eine QR-Referenz und wird abgewiesen.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

final class Sappdose_Rechnung {

	private const BREITE  = 210.0;
	private const HOEHE   = 105.0;
	private const EMPFANG = 62.0;

	/** Höhe in mm, die der Text der SAPP über dem Zahlteil höchstens braucht. */
	public const TEXT_MAX    = 58.0;
	private const TEXT_PT    = 10;
	private const TEXT_ZEILE = 4.8;
	private const TEXT_BREIT = 170.0;

	/**
	 * @param array  $glaeubiger iban, name, strasse, hausnr, plz, ort, land, uid
	 * @param string $betrag     «50.00»
	 * @param string $referenz   SCOR ohne Leerzeichen
	 * @param ?array $kopf       logo (JPEG), text, kontakt, nr, datum, name, email, leistung, zeitraum
	 */
	public function __construct(
		public array $glaeubiger,
		public string $betrag,
		public string $waehrung,
		public string $referenz,
		public string $mitteilung,
		public ?array $kopf = null
	) {}

	/** IBAN ohne Leerzeichen, gross, geprüft (CH/LI, 21 Stellen, mod 97, keine QR-IBAN). */
	public static function iban_pruefen( string $iban ): string {
		$iban = strtoupper( preg_replace( '/\s+/', '', $iban ) );
		if ( ! preg_match( '/^(CH|LI)[0-9]{2}[0-9A-Z]{17}$/', $iban ) ) {
			throw new InvalidArgumentException( "IBAN $iban: nur CH/LI mit 21 Stellen" );
		}
		if ( 1 !== self::mod97( substr( $iban, 4 ) . substr( $iban, 0, 4 ) ) ) {
			throw new InvalidArgumentException( "IBAN $iban: Prüfziffer falsch" );
		}
		$iid = (int) substr( $iban, 4, 5 );
		if ( $iid >= 30000 && $iid <= 31999 ) {
			throw new InvalidArgumentException( "$iban ist eine QR-IBAN: dafür braucht es eine QR-Referenz statt SCOR" );
		}
		return $iban;
	}

	/** Rest modulo 97 einer Zeichenkette aus Ziffern und Buchstaben (A=10 … Z=35). */
	private static function mod97( string $s ): int {
		$rest = 0;
		foreach ( str_split( strtoupper( $s ) ) as $c ) {
			if ( ! ctype_alnum( $c ) ) {
				throw new InvalidArgumentException( "Zeichen «{$c}»" );
			}
			foreach ( str_split( (string) base_convert( $c, 36, 10 ) ) as $d ) {
				$rest = ( $rest * 10 + (int) $d ) % 97;
			}
		}
		return $rest;
	}

	/** SCOR-Referenz nach ISO 11649 zu $basis (1–21 Ziffern/Buchstaben). */
	public static function scor( string $basis ): string {
		$basis = strtoupper( $basis );
		if ( ! preg_match( '/^[0-9A-Z]{1,21}$/', $basis ) ) {
			throw new InvalidArgumentException( "SCOR-Basis «{$basis}»: 1–21 Ziffern oder Buchstaben" );
		}
		return sprintf( 'RF%02d%s', 98 - self::mod97( $basis . 'RF00' ), $basis );
	}

	public static function scor_gueltig( string $r ): bool {
		if ( strlen( $r ) <= 4 || ! str_starts_with( $r, 'RF' ) || ! ctype_alnum( $r ) ) {
			return false;
		}
		return 1 === self::mod97( substr( $r, 4 ) . substr( $r, 0, 4 ) );
	}

	private function rechnungsinfo(): ?string {
		$uid = preg_replace( '/\D/', '', (string) ( $this->glaeubiger['uid'] ?? '' ) );
		return 9 === strlen( $uid ) ? "//S1/30/$uid" : null;
	}

	/** Die Daten im QR-Code, Feld für Feld nach SIX IG 2.3, Kapitel 4. */
	public function nutzdaten(): string {
		$g = $this->glaeubiger;
		$z = array( 'SPC', '0200', '1', self::iban_pruefen( $g['iban'] ) );
		array_push( $z, 'S', $g['name'], $g['strasse'] ?? '', $g['hausnr'] ?? '', $g['plz'], $g['ort'], $g['land'] ?? 'CH' );
		array_push( $z, ...array_fill( 0, 7, '' ) ); // endgültiger Zahlungsempfänger
		array_push( $z, $this->betrag, $this->waehrung );
		array_push( $z, ...array_fill( 0, 7, '' ) ); // Zahlungspflichtiger
		array_push( $z, 'SCOR', $this->referenz, $this->mitteilung, 'EPD' );
		$info = $this->rechnungsinfo();
		if ( null !== $info ) {
			$z[] = $info;
		}
		return implode( "\r\n", $z );
	}

	private static function gruppen( string $s, int $n ): string {
		return implode( ' ', str_split( $s, $n ) );
	}

	private static function umbrechen( string $s, float $pt, float $max ): array {
		$zeilen = array();
		$z      = '';
		foreach ( preg_split( '/\s+/u', trim( $s ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $w ) {
			$probe = '' === $z ? $w : "$z $w";
			if ( '' !== $z && Sappdose_Pdf::breite( $probe, $pt ) > $max ) {
				$zeilen[] = $z;
				$z        = $w;
			} else {
				$z = $probe;
			}
		}
		if ( '' !== $z ) {
			$zeilen[] = $z;
		}
		return $zeilen;
	}

	/** Überschrift und umbrochene Werte; gibt die nächste freie Zeile zurück. */
	private static function block( Sappdose_Pdf $p, string $titel, array $werte, float $x, float $y, float $kopf_pt, float $pt, float $max ): float {
		$zeile = $pt * 0.42;
		$p->text( $titel, $kopf_pt, $x, $y, true );
		$y += $zeile;
		foreach ( $werte as $w ) {
			foreach ( self::umbrechen( $w, $pt, $max ) as $t ) {
				$p->text( $t, $pt, $x, $y );
				$y += $zeile;
			}
		}
		return $y + 2.5;
	}

	private static function eckfeld( Sappdose_Pdf $p, float $x, float $y, float $b, float $h ): void {
		$e = 3.0;
		$p->strich( array( array( $x, $y + $e ), array( $x, $y ), array( $x + $e, $y ) ) );
		$p->strich( array( array( $x + $b - $e, $y ), array( $x + $b, $y ), array( $x + $b, $y + $e ) ) );
		$p->strich( array( array( $x, $y + $h - $e ), array( $x, $y + $h ), array( $x + $e, $y + $h ) ) );
		$p->strich( array( array( $x + $b - $e, $y + $h ), array( $x + $b, $y + $h ), array( $x + $b, $y + $h - $e ) ) );
	}

	private static function qr_zeichnen( Sappdose_Pdf $p, string $daten, float $x0, float $y0 ): void {
		$code = Sappdose_Qr::erzeugen( $daten );
		$n    = $code->groesse;
		$m    = 46.0 / $n;
		for ( $y = 0; $y < $n; $y++ ) {
			for ( $x = 0; $x < $n; ) {
				if ( ! $code->module[ $y ][ $x ] ) {
					$x++;
					continue;
				}
				$start = $x;
				while ( $x < $n && $code->module[ $y ][ $x ] ) {
					$x++;
				}
				$p->flaeche( $x0 + $start * $m, $y0 + $y * $m, ( $x - $start ) * $m + 0.01, $m + 0.01 );
			}
		}
		// Schweizerkreuz: 7 mm, weisser Rand, schwarzes Feld, weisses Kreuz
		$cx = $x0 + 23.0;
		$cy = $y0 + 23.0;
		$p->flaeche( $cx - 3.5, $cy - 3.5, 7.0, 7.0, 1.0 );
		$p->flaeche( $cx - 3.0, $cy - 3.0, 6.0, 6.0, 0.0 );
		$lang = 3.9;
		$dick = 1.17;
		$p->flaeche( $cx - $dick / 2, $cy - $lang / 2, $dick, $lang, 1.0 );
		$p->flaeche( $cx - $lang / 2, $cy - $dick / 2, $lang, $dick, 1.0 );
	}

	/** Zeilen des Texts auf der Rechnung, null = Abstand zwischen Absätzen. */
	private static function text_zeilen( string $text ): array {
		$aus = array();
		foreach ( preg_split( '/\R/u', trim( $text ) ) ?: array() as $z ) {
			if ( '' === trim( $z ) ) {
				$aus[] = null;
			} else {
				array_push( $aus, ...self::umbrechen( $z, self::TEXT_PT, self::TEXT_BREIT ) );
			}
		}
		return $aus;
	}

	/** Höhe des Texts auf der Rechnung in mm. */
	public static function text_hoehe( string $text ): float {
		return array_sum( array_map( static fn( $z ) => null === $z ? self::TEXT_ZEILE / 2 : self::TEXT_ZEILE, self::text_zeilen( $text ) ) );
	}

	/** Oberer Teil der A4-Rechnung: Logo, Absender, Empfänger, Leistung, Text. */
	private function kopf_zeichnen( Sappdose_Pdf $p ): void {
		$k = $this->kopf;
		$g = $this->glaeubiger;
		if ( '' !== $k['logo'] ) {
			$p->jpeg( $k['logo'], 20, 12, 95, 28 );
		}
		$y = 16.0;
		foreach ( array_filter( array( $g['name'], trim( ( $g['strasse'] ?? '' ) . ' ' . ( $g['hausnr'] ?? '' ) ), $g['plz'] . ' ' . $g['ort'], $k['kontakt'] ) ) as $w ) {
			foreach ( self::umbrechen( $w, 9, 65 ) as $t ) {
				$p->text( $t, 9, 125, $y );
				$y += 4.2;
			}
		}
		$y = 54.0;
		foreach ( array( $k['name'], $k['email'] ) as $w ) {
			foreach ( self::umbrechen( $w, 10, 95 ) as $t ) {
				$p->text( $t, 10, 20, $y );
				$y += 4.8;
			}
		}
		$p->text( 'Rechnung Nr. ' . $k['nr'], 14, 20, 80, true );
		$p->text( 'Datum: ' . $k['datum'], 10, 20, 87 );
		$betrag = $this->waehrung . ' ' . $this->betrag;
		$rechts = static fn( string $s, float $yy, bool $fett ) => $p->text( $s, 10, 190 - Sappdose_Pdf::breite( $s, 10, $fett ), $yy, $fett );
		$p->text( 'Leistung', 10, 20, 97, true );
		$rechts( 'Betrag', 97, true );
		$p->strich( array( array( 20, 99 ), array( 190, 99 ) ), 0.5 );
		$y      = 104.0;
		$zeilen = self::umbrechen( $k['leistung'] . ( '' !== $k['zeitraum'] ? ', ' . $k['zeitraum'] : '' ), 10, 135 );
		$rechts( $betrag, $y, false );
		foreach ( array_slice( $zeilen, 0, 3 ) as $t ) {
			$p->text( $t, 10, 20, $y );
			$y += 4.8;
		}
		$p->strich( array( array( 20, $y - 2 ), array( 190, $y - 2 ) ), 0.5 );
		$p->text( 'Total', 10, 20, $y + 3, true );
		$rechts( $betrag, $y + 3, true );
		$y  += 13;
		$ende = $y + self::TEXT_MAX;
		foreach ( self::text_zeilen( $k['text'] ) as $t ) {
			if ( $y > $ende ) {
				break; // nie in den Zahlteil hinein
			}
			if ( null !== $t ) {
				$p->text( $t, self::TEXT_PT, 20, $y );
			}
			$y += null === $t ? self::TEXT_ZEILE / 2 : self::TEXT_ZEILE;
		}
		$hinweis = 'Vor der Einzahlung abzutrennen';
		$p->text( $hinweis, 7, ( self::BREITE - Sappdose_Pdf::breite( $hinweis, 7 ) ) / 2, 190.5 );
		$p->strich( array( array( 0, 192 ), array( self::BREITE, 192 ) ), 0.5, array( 2, 2 ) );
	}

	/** Die QR-Rechnung als PDF-Bytes. */
	public function pdf(): string {
		if ( ! self::scor_gueltig( $this->referenz ) ) {
			throw new InvalidArgumentException( "Referenz {$this->referenz} ist keine gültige SCOR-Referenz" );
		}
		$g     = $this->glaeubiger;
		$daten = $this->nutzdaten();
		$p     = new Sappdose_Pdf( self::BREITE, $this->kopf ? 297.0 : self::HOEHE );
		if ( $this->kopf ) {
			$this->kopf_zeichnen( $p );
			$p->versetzen( 297.0 - self::HOEHE );
		}

		$konto   = array( self::gruppen( self::iban_pruefen( $g['iban'] ), 4 ), $g['name'] );
		$strasse = trim( ( $g['strasse'] ?? '' ) . ' ' . ( $g['hausnr'] ?? '' ) );
		if ( '' !== $strasse ) {
			$konto[] = $strasse;
		}
		$konto[]  = $g['plz'] . ' ' . $g['ort'];
		$referenz = array( self::gruppen( $this->referenz, 4 ) );
		$zusatz   = array( $this->mitteilung );
		$info     = $this->rechnungsinfo();
		if ( null !== $info ) {
			$zusatz[] = $info;
		}

		// Trennlinie Empfangsschein | Zahlteil, gestrichelt
		$p->strich( array( array( self::EMPFANG, 0 ), array( self::EMPFANG, self::HOEHE ) ), 0.5, array( 2, 2 ) );

		// Empfangsschein: Überschriften 6 pt, Werte 8 pt
		$p->text( 'Empfangsschein', 11, 5, 9, true );
		$y = self::block( $p, 'Konto / Zahlbar an', $konto, 5, 14, 6, 8, 52 ); // auch bei zweizeiligem Namen Platz bis zum Betrag
		$y = self::block( $p, 'Referenz', $referenz, 5, $y, 6, 8, 52 );
		$p->text( 'Zahlbar durch (Name/Adresse)', 6, 5, $y, true );
		self::eckfeld( $p, 5, $y + 1, 52, 20 );
		$p->text( 'Währung', 6, 5, 70, true );
		$p->text( 'Betrag', 6, 18, 70, true );
		$p->text( $this->waehrung, 8, 5, 74 );
		$p->text( $this->betrag, 8, 18, 74 );
		$p->text( 'Annahmestelle', 6, self::EMPFANG - 5 - Sappdose_Pdf::breite( 'Annahmestelle', 6, true ), 88, true );

		// Zahlteil: Überschriften 8 pt, Werte 10 pt
		$x = self::EMPFANG + 5;
		$p->text( 'Zahlteil', 11, $x, 9, true );
		self::qr_zeichnen( $p, $daten, $x, 17 );
		$p->text( 'Währung', 8, $x, 70, true );
		$p->text( 'Betrag', 8, $x + 15, 70, true );
		$p->text( $this->waehrung, 10, $x, 75 );
		$p->text( $this->betrag, 10, $x + 15, 75 );
		$xr    = self::EMPFANG + 56;
		$platz = self::BREITE - $xr - 5;
		$y     = self::block( $p, 'Konto / Zahlbar an', $konto, $xr, 9, 8, 10, $platz );
		$y     = self::block( $p, 'Referenz', $referenz, $xr, $y, 8, 10, $platz );
		$y     = self::block( $p, 'Zusätzliche Informationen', $zusatz, $xr, $y, 8, 10, $platz );
		$p->text( 'Zahlbar durch (Name/Adresse)', 8, $xr, $y, true );
		self::eckfeld( $p, $xr, $y + 1.5, 65, 20 );

		return $p->ausgeben( 'QR-Rechnung' );
	}
}
