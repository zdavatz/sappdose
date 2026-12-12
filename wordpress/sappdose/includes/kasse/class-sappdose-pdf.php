<?php
/**
 * Kleinstes PDF für die QR-Rechnung: eine Seite, Text in Helvetica und
 * Helvetica-Bold (Standardschriften, nicht eingebettet; SIX erlaubt
 * Helvetica), gefüllte Rechtecke, Linien und ein JPEG (Logo). Masse in mm,
 * y von oben.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

final class Sappdose_Pdf {

	private const PT_JE_MM = 72 / 25.4;

	private float $breite;
	private float $hoehe;
	private string $inhalt = '';
	private float $versatz = 0.0;
	private ?array $bild   = null;
	private static ?array $masse = null;

	public function __construct( float $breite_mm, float $hoehe_mm ) {
		$this->breite = $breite_mm;
		$this->hoehe  = $hoehe_mm;
	}

	/** Alles Folgende um so viele mm nach unten (Zahlteil auf A4). */
	public function versetzen( float $mm ): void {
		$this->versatz = $mm;
	}

	private function x( float $mm ): string {
		return self::zahl( $mm * self::PT_JE_MM );
	}

	private function y( float $mm ): string {
		return self::zahl( ( $this->hoehe - $this->versatz - $mm ) * self::PT_JE_MM );
	}

	private static function zahl( float $z ): string {
		return rtrim( rtrim( sprintf( '%.3F', $z ), '0' ), '.' );
	}

	/** UTF-8 → Windows-1252, nicht darstellbare Zeichen als «?». */
	private static function ansi( string $s ): string {
		$r = @iconv( 'UTF-8', 'Windows-1252//TRANSLIT', $s );
		return false === $r ? (string) mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' ) : $r;
	}

	/** Breite eines Texts in mm. */
	public static function breite( string $s, float $pt, bool $fett = false ): float {
		if ( null === self::$masse ) {
			self::$masse = require __DIR__ . '/schriftbreiten.php';
		}
		$tab = self::$masse[ $fett ? 'fett' : 'normal' ];
		$w   = 0;
		foreach ( str_split( self::ansi( $s ) ) as $c ) {
			$o  = ord( $c );
			$w += $o >= 32 ? $tab[ $o - 32 ] : 0;
		}
		return $w / 1000 * $pt / self::PT_JE_MM;
	}

	/** Text mit Grundlinie bei y (mm von oben). */
	public function text( string $s, float $pt, float $x, float $y, bool $fett = false ): void {
		$t = strtr( self::ansi( $s ), array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ' ) );
		$this->inhalt .= sprintf( "0 g BT /%s %s Tf %s %s Td (%s) Tj ET\n", $fett ? 'F2' : 'F1', self::zahl( $pt ), $this->x( $x ), $this->y( $y ), $t );
	}

	/** Gefülltes Rechteck, grau: 0 = schwarz, 1 = weiss. */
	public function flaeche( float $x, float $y, float $b, float $h, float $grau = 0.0 ): void {
		$this->inhalt .= sprintf(
			"%s g %s %s %s %s re f\n",
			self::zahl( $grau ),
			$this->x( $x ),
			$this->y( $y + $h ),
			self::zahl( $b * self::PT_JE_MM ),
			self::zahl( $h * self::PT_JE_MM )
		);
	}

	/** Linienzug; Dicke in pt, gestrichelt optional (Strich/Lücke in pt). */
	public function strich( array $punkte, float $dicke = 0.75, ?array $strichelung = null ): void {
		$s = self::zahl( $dicke ) . ' w 0 G ' . ( $strichelung ? '[' . implode( ' ', array_map( array( self::class, 'zahl' ), $strichelung ) ) . '] 0 d ' : '[] 0 d ' );
		foreach ( $punkte as $i => $p ) {
			$s .= $this->x( $p[0] ) . ' ' . $this->y( $p[1] ) . ( 0 === $i ? ' m ' : ' l ' );
		}
		$this->inhalt .= $s . "S\n";
	}

	/** JPEG in das Feld $b × $h mm einpassen (Seitenverhältnis bleibt); gibt die Höhe in mm zurück. */
	public function jpeg( string $daten, float $x, float $y, float $b, float $h ): float {
		$m = @getimagesizefromstring( $daten ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $m || IMAGETYPE_JPEG !== $m[2] || ! in_array( $m['channels'] ?? 3, array( 1, 3 ), true ) ) {
			throw new InvalidArgumentException( 'Logo ist kein JPEG in RGB oder Grau' );
		}
		$f          = min( $b / $m[0], $h / $m[1] );
		$this->bild = array( 'daten' => $daten, 'b' => $m[0], 'h' => $m[1], 'farbe' => 1 === ( $m['channels'] ?? 3 ) ? '/DeviceGray' : '/DeviceRGB' );
		$this->inhalt .= sprintf( "q %s 0 0 %s %s %s cm /B1 Do Q\n", self::zahl( $m[0] * $f * self::PT_JE_MM ), self::zahl( $m[1] * $f * self::PT_JE_MM ), $this->x( $x ), $this->y( $y + $m[1] * $f ) );
		return $m[1] * $f;
	}

	public function ausgeben( string $titel = '' ): string {
		$objekte = array(
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			3 => sprintf(
				'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Resources << /Font << /F1 4 0 R /F2 5 0 R >>%s >> /Contents 6 0 R >>',
				self::zahl( $this->breite * self::PT_JE_MM ),
				self::zahl( $this->hoehe * self::PT_JE_MM ),
				$this->bild ? ' /XObject << /B1 8 0 R >>' : ''
			),
			4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
			5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
			6 => '<< /Length ' . strlen( $this->inhalt ) . " >>\nstream\n" . $this->inhalt . "endstream",
			7 => '<< /Title (' . strtr( self::ansi( $titel ), array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)' ) ) . ') /Producer (SAPPdose) >>',
		);
		if ( $this->bild ) {
			$objekte[8] = sprintf(
				"<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
				$this->bild['b'],
				$this->bild['h'],
				$this->bild['farbe'],
				strlen( $this->bild['daten'] ),
				$this->bild['daten']
			);
		}
		$pdf    = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offset = array();
		foreach ( $objekte as $nr => $o ) {
			$offset[ $nr ] = strlen( $pdf );
			$pdf          .= "$nr 0 obj\n$o\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= 'xref' . "\n0 " . ( count( $objekte ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $offset as $o ) {
			$pdf .= sprintf( "%010d 00000 n \n", $o );
		}
		return $pdf . 'trailer' . "\n<< /Size " . ( count( $objekte ) + 1 ) . " /Root 1 0 R /Info 7 0 R >>\nstartxref\n$xref\n%%EOF\n";
	}
}
