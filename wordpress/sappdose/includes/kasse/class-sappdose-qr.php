<?php
/**
 * QR-Code (ISO/IEC 18004) im Byte-Modus mit Fehlerkorrektur M, wie ihn die
 * Schweizer QR-Rechnung verlangt. Liefert nur die Matrix; gezeichnet wird im
 * PDF. Aufbau nach Project Nayuki «QR Code generator» (MIT), auf das
 * Nötige gekürzt: ein Modus, eine Korrekturstufe, Version 1–40.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

final class Sappdose_Qr {

	/** Fehlerkorrektur-Codewörter je Block, Stufe M, Index = Version. */
	private const ECC_JE_BLOCK = array( -1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28 );

	/** Anzahl Blöcke, Stufe M, Index = Version. */
	private const BLOECKE = array( -1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49 );

	public int $version;
	public int $groesse;
	/** @var bool[][] [y][x], true = dunkel */
	public array $module = array();
	/** @var bool[][] */
	private array $funktion = array();

	/** QR-Code für $daten (Bytes, etwa UTF-8). */
	public static function erzeugen( string $daten ): self {
		$laenge = strlen( $daten );
		for ( $v = 1; $v <= 40; $v++ ) {
			$bits = 4 + ( $v <= 9 ? 8 : 16 ) + 8 * $laenge;
			if ( $bits <= self::datencodewoerter( $v ) * 8 ) {
				return new self( $v, $daten );
			}
		}
		throw new InvalidArgumentException( 'QR-Code: Daten zu lang' );
	}

	private function __construct( int $version, string $daten ) {
		$this->version = $version;
		$this->groesse = $version * 4 + 17;
		$leer          = array_fill( 0, $this->groesse, array_fill( 0, $this->groesse, false ) );
		$this->module  = $leer;
		$this->funktion = $leer;

		$this->funktionsmuster();
		$this->codewoerter_zeichnen( $this->mit_fehlerkorrektur( $this->datenbytes( $daten ) ) );

		// Maske mit der kleinsten Strafpunktzahl.
		$beste  = 0;
		$minimum = PHP_INT_MAX;
		for ( $m = 0; $m < 8; $m++ ) {
			$this->maske( $m );
			$this->formatbits( $m );
			$p = $this->strafpunkte();
			if ( $p < $minimum ) {
				$minimum = $p;
				$beste   = $m;
			}
			$this->maske( $m ); // XOR: wieder entfernen
		}
		$this->maske( $beste );
		$this->formatbits( $beste );
	}

	/* ------------------------------------------------------------ Kapazität */

	private static function rohmodule( int $v ): int {
		$r = ( 16 * $v + 128 ) * $v + 64;
		if ( $v >= 2 ) {
			$n  = intdiv( $v, 7 ) + 2;
			$r -= ( 25 * $n - 10 ) * $n - 55;
			if ( $v >= 7 ) {
				$r -= 36;
			}
		}
		return $r;
	}

	private static function datencodewoerter( int $v ): int {
		return intdiv( self::rohmodule( $v ), 8 ) - self::ECC_JE_BLOCK[ $v ] * self::BLOECKE[ $v ];
	}

	/* ------------------------------------------------------------- Daten */

	/** Modus, Länge, Daten, Abschluss und Füllbytes. */
	private function datenbytes( string $daten ): array {
		$bits = array();
		$an   = static function ( int $wert, int $anzahl ) use ( &$bits ) {
			for ( $i = $anzahl - 1; $i >= 0; $i-- ) {
				$bits[] = ( $wert >> $i ) & 1;
			}
		};
		$an( 0b0100, 4 );
		$an( strlen( $daten ), $this->version <= 9 ? 8 : 16 );
		foreach ( str_split( $daten ) as $c ) {
			$an( ord( $c ), 8 );
		}
		$kapazitaet = self::datencodewoerter( $this->version ) * 8;
		$an( 0, min( 4, $kapazitaet - count( $bits ) ) );
		$an( 0, ( 8 - count( $bits ) % 8 ) % 8 );
		$bytes = array();
		foreach ( array_chunk( $bits, 8 ) as $b ) {
			$bytes[] = array_reduce( $b, static fn( $a, $x ) => ( $a << 1 ) | $x, 0 );
		}
		for ( $f = 0xEC; count( $bytes ) < $kapazitaet / 8; $f ^= 0xEC ^ 0x11 ) {
			$bytes[] = $f;
		}
		return $bytes;
	}

	private function mit_fehlerkorrektur( array $daten ): array {
		$v        = $this->version;
		$bloecke  = self::BLOECKE[ $v ];
		$ecc      = self::ECC_JE_BLOCK[ $v ];
		$roh      = intdiv( self::rohmodule( $v ), 8 );
		$kurze    = $bloecke - $roh % $bloecke;
		$kurz_len = intdiv( $roh, $bloecke );
		$teiler   = self::rs_teiler( $ecc );

		$alle = array();
		for ( $i = 0, $k = 0; $i < $bloecke; $i++ ) {
			$n     = $kurz_len - $ecc + ( $i < $kurze ? 0 : 1 );
			$dat   = array_slice( $daten, $k, $n );
			$k    += $n;
			$rest  = self::rs_rest( $dat, $teiler );
			if ( $i < $kurze ) {
				$dat[] = 0; // Platzhalter, wird beim Verschränken übersprungen
			}
			$alle[] = array_merge( $dat, $rest );
		}
		$aus = array();
		$len = count( $alle[0] );
		for ( $i = 0; $i < $len; $i++ ) {
			foreach ( $alle as $j => $b ) {
				if ( $i !== $kurz_len - $ecc || $j >= $kurze ) {
					$aus[] = $b[ $i ];
				}
			}
		}
		return $aus;
	}

	private static function gf_mal( int $x, int $y ): int {
		$z = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$z  = ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D );
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}
		return $z & 0xFF;
	}

	private static function rs_teiler( int $grad ): array {
		$r       = array_fill( 0, $grad, 0 );
		$r[ $grad - 1 ] = 1;
		$wurzel  = 1;
		for ( $i = 0; $i < $grad; $i++ ) {
			for ( $j = 0; $j < $grad; $j++ ) {
				$r[ $j ] = self::gf_mal( $r[ $j ], $wurzel );
				if ( $j + 1 < $grad ) {
					$r[ $j ] ^= $r[ $j + 1 ];
				}
			}
			$wurzel = self::gf_mal( $wurzel, 0x02 );
		}
		return $r;
	}

	private static function rs_rest( array $daten, array $teiler ): array {
		$r = array_fill( 0, count( $teiler ), 0 );
		foreach ( $daten as $b ) {
			$faktor = $b ^ array_shift( $r );
			$r[]    = 0;
			foreach ( $teiler as $i => $t ) {
				$r[ $i ] ^= self::gf_mal( $t, $faktor );
			}
		}
		return $r;
	}

	/* ------------------------------------------------------------ Zeichnen */

	private function setzen( int $x, int $y, bool $dunkel ): void {
		$this->module[ $y ][ $x ]   = $dunkel;
		$this->funktion[ $y ][ $x ] = true;
	}

	private function funktionsmuster(): void {
		$n = $this->groesse;
		for ( $i = 0; $i < $n; $i++ ) {
			$this->setzen( 6, $i, 0 === $i % 2 );
			$this->setzen( $i, 6, 0 === $i % 2 );
		}
		foreach ( array( array( 3, 3 ), array( $n - 4, 3 ), array( 3, $n - 4 ) ) as list( $cx, $cy ) ) {
			for ( $dy = -4; $dy <= 4; $dy++ ) {
				for ( $dx = -4; $dx <= 4; $dx++ ) {
					$x = $cx + $dx;
					$y = $cy + $dy;
					if ( $x >= 0 && $x < $n && $y >= 0 && $y < $n ) {
						$d = max( abs( $dx ), abs( $dy ) );
						$this->setzen( $x, $y, 2 !== $d && 4 !== $d );
					}
				}
			}
		}
		$pos = $this->ausrichtung();
		$k   = count( $pos );
		for ( $i = 0; $i < $k; $i++ ) {
			for ( $j = 0; $j < $k; $j++ ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $j === $k - 1 ) || ( $i === $k - 1 && 0 === $j ) ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$this->setzen( $pos[ $i ] + $dx, $pos[ $j ] + $dy, 1 !== max( abs( $dx ), abs( $dy ) ) );
					}
				}
			}
		}
		$this->formatbits( 0 ); // Platz reservieren, echte Bits später
		if ( $this->version >= 7 ) {
			$rest = $this->version;
			for ( $i = 0; $i < 12; $i++ ) {
				$rest = ( $rest << 1 ) ^ ( ( $rest >> 11 ) * 0x1F25 );
			}
			$bits = ( $this->version << 12 ) | $rest;
			for ( $i = 0; $i < 18; $i++ ) {
				$b = 1 === ( ( $bits >> $i ) & 1 );
				$a = $n - 11 + $i % 3;
				$c = intdiv( $i, 3 );
				$this->setzen( $a, $c, $b );
				$this->setzen( $c, $a, $b );
			}
		}
	}

	/** Mittelpunkte der Ausrichtungsmuster. */
	private function ausrichtung(): array {
		if ( 1 === $this->version ) {
			return array();
		}
		$anzahl = intdiv( $this->version, 7 ) + 2;
		$schritt = intdiv( $this->version * 8 + $anzahl * 3 + 5, $anzahl * 4 - 4 ) * 2;
		$pos     = array();
		for ( $i = 0, $p = $this->groesse - 7; $i < $anzahl - 1; $i++, $p -= $schritt ) {
			array_unshift( $pos, $p );
		}
		array_unshift( $pos, 6 );
		return $pos;
	}

	private function formatbits( int $maske ): void {
		$daten = ( 0 << 3 ) | $maske; // Stufe M = 00
		$rest  = $daten;
		for ( $i = 0; $i < 10; $i++ ) {
			$rest = ( $rest << 1 ) ^ ( ( $rest >> 9 ) * 0x537 );
		}
		$bits = ( ( $daten << 10 ) | $rest ) ^ 0x5412;
		$bit  = static fn( $i ) => 1 === ( ( $bits >> $i ) & 1 );
		$n    = $this->groesse;
		for ( $i = 0; $i <= 5; $i++ ) {
			$this->setzen( 8, $i, $bit( $i ) );
		}
		$this->setzen( 8, 7, $bit( 6 ) );
		$this->setzen( 8, 8, $bit( 7 ) );
		$this->setzen( 7, 8, $bit( 8 ) );
		for ( $i = 9; $i < 15; $i++ ) {
			$this->setzen( 14 - $i, 8, $bit( $i ) );
		}
		for ( $i = 0; $i < 8; $i++ ) {
			$this->setzen( $n - 1 - $i, 8, $bit( $i ) );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$this->setzen( 8, $n - 15 + $i, $bit( $i ) );
		}
		$this->setzen( 8, $n - 8, true );
	}

	private function codewoerter_zeichnen( array $daten ): void {
		$n    = $this->groesse;
		$i    = 0;
		$bits = count( $daten ) * 8;
		for ( $rechts = $n - 1; $rechts >= 1; $rechts -= 2 ) {
			if ( 6 === $rechts ) {
				$rechts = 5;
			}
			for ( $vert = 0; $vert < $n; $vert++ ) {
				for ( $j = 0; $j < 2; $j++ ) {
					$x    = $rechts - $j;
					$hoch = 0 === ( ( $rechts + 1 ) & 2 );
					$y    = $hoch ? $n - 1 - $vert : $vert;
					if ( ! $this->funktion[ $y ][ $x ] && $i < $bits ) {
						$this->module[ $y ][ $x ] = 1 === ( ( $daten[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) ) & 1 );
						$i++;
					}
				}
			}
		}
	}

	private function maske( int $m ): void {
		$n = $this->groesse;
		for ( $y = 0; $y < $n; $y++ ) {
			for ( $x = 0; $x < $n; $x++ ) {
				if ( $this->funktion[ $y ][ $x ] ) {
					continue;
				}
				switch ( $m ) {
					case 0: $u = 0 === ( $x + $y ) % 2; break;
					case 1: $u = 0 === $y % 2; break;
					case 2: $u = 0 === $x % 3; break;
					case 3: $u = 0 === ( $x + $y ) % 3; break;
					case 4: $u = 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2; break;
					case 5: $u = 0 === $x * $y % 2 + $x * $y % 3; break;
					case 6: $u = 0 === ( $x * $y % 2 + $x * $y % 3 ) % 2; break;
					default: $u = 0 === ( ( $x + $y ) % 2 + $x * $y % 3 ) % 2;
				}
				if ( $u ) {
					$this->module[ $y ][ $x ] = ! $this->module[ $y ][ $x ];
				}
			}
		}
	}

	/** Strafpunkte nach ISO 18004, Abschnitt 7.8.3 (Regeln 1–4). */
	private function strafpunkte(): int {
		$n = $this->groesse;
		$p = 0;
		$m = $this->module;
		$muster = array( array( 1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0 ), array( 0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1 ) );
		for ( $richtung = 0; $richtung < 2; $richtung++ ) {
			for ( $a = 0; $a < $n; $a++ ) {
				$zeile = array();
				for ( $b = 0; $b < $n; $b++ ) {
					$zeile[] = $richtung ? (int) $m[ $b ][ $a ] : (int) $m[ $a ][ $b ];
				}
				// Regel 1: fünf und mehr gleiche in Folge
				$lauf = 1;
				for ( $b = 1; $b <= $n; $b++ ) {
					if ( $b < $n && $zeile[ $b ] === $zeile[ $b - 1 ] ) {
						$lauf++;
						continue;
					}
					if ( $lauf >= 5 ) {
						$p += 3 + $lauf - 5;
					}
					$lauf = 1;
				}
				// Regel 3: Suchmuster-ähnlich (1:1:3:1:1 mit vier hellen daneben)
				$rand = array_merge( array( 0, 0, 0, 0 ), $zeile, array( 0, 0, 0, 0 ) );
				for ( $b = 0; $b + 11 <= count( $rand ); $b++ ) {
					$stueck = array_slice( $rand, $b, 11 );
					if ( $stueck === $muster[0] || $stueck === $muster[1] ) {
						$p += 40;
					}
				}
			}
		}
		// Regel 2: 2×2-Blöcke gleicher Farbe
		for ( $y = 0; $y < $n - 1; $y++ ) {
			for ( $x = 0; $x < $n - 1; $x++ ) {
				$c = $m[ $y ][ $x ];
				if ( $c === $m[ $y ][ $x + 1 ] && $c === $m[ $y + 1 ][ $x ] && $c === $m[ $y + 1 ][ $x + 1 ] ) {
					$p += 3;
				}
			}
		}
		// Regel 4: Anteil dunkler Module
		$dunkel = 0;
		foreach ( $m as $zeile ) {
			$dunkel += count( array_filter( $zeile ) );
		}
		$gesamt = $n * $n;
		$k      = (int) ceil( abs( $dunkel * 20 - $gesamt * 10 ) / $gesamt ) - 1;
		return $p + max( 0, $k ) * 10;
	}
}
