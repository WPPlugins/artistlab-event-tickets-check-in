<?php
/**
 * A small QR code encoder (ISO/IEC 18004): byte mode, error correction level M (about 15% of the code can be damaged
 * or covered and it still scans), versions 1–20 (up to 666 bytes), automatic mask choice. Output is SVG, so tickets
 * stay sharp on screens and in print. Written for this plugin (GPL); the algorithm follows the standard and
 * Project Nayuki's public description of it.
 *
 *   BFES_QR::svg( 'https://example.com/?bfes_ticket=…' )
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_QR {

	/** Level M per version: [ EC codewords per block, blocks in group 1, data codewords each, blocks in group 2, data codewords each ]. */
	const BLOCKS = array(
		1  => array( 10, 1, 16, 0, 0 ),
		2  => array( 16, 1, 28, 0, 0 ),
		3  => array( 26, 1, 44, 0, 0 ),
		4  => array( 18, 2, 32, 0, 0 ),
		5  => array( 24, 2, 43, 0, 0 ),
		6  => array( 16, 4, 27, 0, 0 ),
		7  => array( 18, 4, 31, 0, 0 ),
		8  => array( 22, 2, 38, 2, 39 ),
		9  => array( 22, 3, 36, 2, 37 ),
		10 => array( 26, 4, 43, 1, 44 ),
		11 => array( 30, 1, 50, 4, 51 ),
		12 => array( 22, 6, 36, 2, 37 ),
		13 => array( 22, 8, 37, 1, 38 ),
		14 => array( 24, 4, 40, 5, 41 ),
		15 => array( 24, 5, 41, 5, 42 ),
		16 => array( 28, 7, 45, 3, 46 ),
		17 => array( 28, 10, 46, 1, 47 ),
		18 => array( 26, 9, 43, 4, 44 ),
		19 => array( 26, 3, 44, 11, 45 ),
		20 => array( 26, 3, 41, 13, 42 ),
	);

	const ALIGN = array(
		1 => array(), 2 => array( 6, 18 ), 3 => array( 6, 22 ), 4 => array( 6, 26 ), 5 => array( 6, 30 ), 6 => array( 6, 34 ),
		7 => array( 6, 22, 38 ), 8 => array( 6, 24, 42 ), 9 => array( 6, 26, 46 ), 10 => array( 6, 28, 50 ),
		11 => array( 6, 30, 54 ), 12 => array( 6, 32, 58 ), 13 => array( 6, 34, 62 ), 14 => array( 6, 26, 46, 66 ),
		15 => array( 6, 26, 48, 70 ), 16 => array( 6, 26, 50, 74 ), 17 => array( 6, 30, 54, 78 ), 18 => array( 6, 30, 56, 82 ),
		19 => array( 6, 30, 58, 86 ), 20 => array( 6, 34, 62, 90 ),
	);

	private $size;
	private $mod  = array(); // [y][x] bool, dark.
	private $func = array(); // [y][x] bool, part of a fixed pattern.

	/**
	 * The code as an SVG image.
	 *
	 * @param string $text  Up to 666 bytes.
	 * @param int    $px    Rendered width and height (the SVG scales).
	 * @param string $label Accessible name.
	 * @return string '' when the text is too long.
	 */
	public static function svg( $text, $px = 240, $label = 'QR code' ) {
		$m = self::matrix( $text );
		if ( ! $m ) {
			return '';
		}
		$n    = count( $m );
		$q    = 4; // Quiet zone, in modules.
		$path = '';
		foreach ( $m as $y => $row ) {
			foreach ( $row as $x => $dark ) {
				if ( $dark ) {
					$path .= 'M' . ( $x + $q ) . ',' . ( $y + $q ) . 'h1v1h-1z';
				}
			}
		}
		$w = $n + 2 * $q;
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $w . '" width="' . (int) $px . '" height="' . (int) $px . '" shape-rendering="crispEdges" role="img" aria-label="' . esc_attr( $label ) . '">'
			. '<rect width="100%" height="100%" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
	}

	/** @return bool[][]|null Rows of modules (true = dark), or null when the text is too long. */
	public static function matrix( $text ) {
		$bytes = array_values( unpack( 'C*', (string) $text ) ?: array() );
		$len   = count( $bytes );
		foreach ( self::BLOCKS as $v => $b ) {
			$cap = $b[1] * $b[2] + $b[3] * $b[4];
			if ( 4 + ( $v < 10 ? 8 : 16 ) + 8 * $len <= 8 * $cap ) {
				$qr = new self( $v );
				return $qr->build( $bytes, $v, $cap );
			}
		}
		return null;
	}

	private function __construct( $version ) {
		$this->size = 17 + 4 * $version;
		$row        = array_fill( 0, $this->size, false );
		$this->mod  = array_fill( 0, $this->size, $row );
		$this->func = $this->mod;
	}

	private function build( array $bytes, $v, $cap ) {
		// Data bits: byte mode, length, the bytes, terminator, padding.
		$bits = array();
		$put  = static function ( $val, $n ) use ( &$bits ) {
			for ( $i = $n - 1; $i >= 0; $i-- ) {
				$bits[] = ( $val >> $i ) & 1;
			}
		};
		$put( 4, 4 );
		$put( count( $bytes ), $v < 10 ? 8 : 16 );
		foreach ( $bytes as $b ) {
			$put( $b, 8 );
		}
		$put( 0, min( 4, 8 * $cap - count( $bits ) ) );
		$put( 0, ( 8 - count( $bits ) % 8 ) % 8 );
		for ( $pad = 0xEC; count( $bits ) < 8 * $cap; $pad ^= 0xEC ^ 0x11 ) {
			$put( $pad, 8 );
		}
		$data = array();
		foreach ( array_chunk( $bits, 8 ) as $chunk ) {
			$data[] = bindec( implode( '', $chunk ) );
		}

		// Split into blocks, add error correction, interleave.
		list( $ecn, $g1, $d1, $g2, $d2 ) = self::BLOCKS[ $v ];
		$div    = self::rs_divisor( $ecn );
		$blocks = array();
		$k      = 0;
		for ( $i = 0; $i < $g1 + $g2; $i++ ) {
			$dl       = $i < $g1 ? $d1 : $d2;
			$dat      = array_slice( $data, $k, $dl );
			$k       += $dl;
			$blocks[] = array( $dat, self::rs_remainder( $dat, $div ) );
		}
		$final = array();
		for ( $i = 0; $i < max( $d1, $d2 ); $i++ ) {
			foreach ( $blocks as $b ) {
				if ( $i < count( $b[0] ) ) {
					$final[] = $b[0][ $i ];
				}
			}
		}
		for ( $i = 0; $i < $ecn; $i++ ) {
			foreach ( $blocks as $b ) {
				$final[] = $b[1][ $i ];
			}
		}

		$this->function_patterns( $v );
		$this->place( $final );

		// Pick the mask with the lowest penalty.
		$best = null;
		$plain = $this->mod;
		for ( $mask = 0; $mask < 8; $mask++ ) {
			$this->mod = $plain;
			$this->apply_mask( $mask );
			$this->format_bits( $mask );
			$score = $this->penalty();
			if ( null === $best || $score < $best[0] ) {
				$best = array( $score, $this->mod );
			}
		}
		return $best[1];
	}

	private function set( $x, $y, $dark ) {
		$this->mod[ $y ][ $x ]  = (bool) $dark;
		$this->func[ $y ][ $x ] = true;
	}

	private function function_patterns( $v ) {
		$n = $this->size;
		for ( $i = 0; $i < $n; $i++ ) {
			$this->set( 6, $i, 0 === $i % 2 );
			$this->set( $i, 6, 0 === $i % 2 );
		}
		foreach ( array( array( 3, 3 ), array( $n - 4, 3 ), array( 3, $n - 4 ) ) as $c ) {
			for ( $dy = -4; $dy <= 4; $dy++ ) {
				for ( $dx = -4; $dx <= 4; $dx++ ) {
					$x = $c[0] + $dx;
					$y = $c[1] + $dy;
					if ( $x >= 0 && $x < $n && $y >= 0 && $y < $n ) {
						$d = max( abs( $dx ), abs( $dy ) );
						$this->set( $x, $y, 2 !== $d && 4 !== $d );
					}
				}
			}
		}
		$pos = self::ALIGN[ $v ];
		$na  = count( $pos );
		for ( $i = 0; $i < $na; $i++ ) {
			for ( $j = 0; $j < $na; $j++ ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $na - 1 === $j ) || ( $na - 1 === $i && 0 === $j ) ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$this->set( $pos[ $i ] + $dx, $pos[ $j ] + $dy, 1 !== max( abs( $dx ), abs( $dy ) ) );
					}
				}
			}
		}
		$this->format_bits( 0 ); // Reserves the area; drawn for real once the mask is chosen.
		if ( $v >= 7 ) {
			$rem = $v;
			for ( $i = 0; $i < 12; $i++ ) {
				$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
			}
			$bits = ( $v << 12 ) | $rem;
			for ( $i = 0; $i < 18; $i++ ) {
				$bit = ( $bits >> $i ) & 1;
				$a   = $n - 11 + $i % 3;
				$b   = intdiv( $i, 3 );
				$this->set( $a, $b, $bit );
				$this->set( $b, $a, $bit );
			}
		}
	}

	private function format_bits( $mask ) {
		$n    = $this->size;
		$data = ( 0 << 3 ) | $mask; // Level M = 00.
		$rem  = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		$bits = ( ( $data << 10 ) | $rem ) ^ 0x5412;
		$bit  = static function ( $i ) use ( $bits ) { return ( $bits >> $i ) & 1; };
		for ( $i = 0; $i <= 5; $i++ ) {
			$this->set( 8, $i, $bit( $i ) );
		}
		$this->set( 8, 7, $bit( 6 ) );
		$this->set( 8, 8, $bit( 7 ) );
		$this->set( 7, 8, $bit( 8 ) );
		for ( $i = 9; $i < 15; $i++ ) {
			$this->set( 14 - $i, 8, $bit( $i ) );
		}
		for ( $i = 0; $i < 8; $i++ ) {
			$this->set( $n - 1 - $i, 8, $bit( $i ) );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$this->set( 8, $n - 15 + $i, $bit( $i ) );
		}
		$this->set( 8, $n - 8, true ); // The dark module.
	}

	private function place( array $codewords ) {
		$n     = $this->size;
		$total = count( $codewords ) * 8;
		$i     = 0;
		for ( $right = $n - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			for ( $vert = 0; $vert < $n; $vert++ ) {
				for ( $j = 0; $j < 2; $j++ ) {
					$x  = $right - $j;
					$up = 0 === ( ( $right + 1 ) & 2 );
					$y  = $up ? $n - 1 - $vert : $vert;
					if ( ! $this->func[ $y ][ $x ] && $i < $total ) {
						$this->mod[ $y ][ $x ] = (bool) ( ( $codewords[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) ) & 1 );
						$i++;
					}
				}
			}
		}
	}

	private function apply_mask( $mask ) {
		$n = $this->size;
		for ( $y = 0; $y < $n; $y++ ) {
			for ( $x = 0; $x < $n; $x++ ) {
				if ( $this->func[ $y ][ $x ] ) {
					continue;
				}
				switch ( $mask ) {
					case 0: $inv = 0 === ( $x + $y ) % 2; break;
					case 1: $inv = 0 === $y % 2; break;
					case 2: $inv = 0 === $x % 3; break;
					case 3: $inv = 0 === ( $x + $y ) % 3; break;
					case 4: $inv = 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2; break;
					case 5: $inv = 0 === ( $x * $y ) % 2 + ( $x * $y ) % 3; break;
					case 6: $inv = 0 === ( ( $x * $y ) % 2 + ( $x * $y ) % 3 ) % 2; break;
					default: $inv = 0 === ( ( $x + $y ) % 2 + ( $x * $y ) % 3 ) % 2;
				}
				if ( $inv ) {
					$this->mod[ $y ][ $x ] = ! $this->mod[ $y ][ $x ];
				}
			}
		}
	}

	/** The standard's four penalty rules (runs, 2×2 boxes, finder-like patterns, dark/light balance). */
	private function penalty() {
		$n     = $this->size;
		$score = 0;
		$dark  = 0;
		for ( $pass = 0; $pass < 2; $pass++ ) {
			for ( $a = 0; $a < $n; $a++ ) {
				$line = array();
				for ( $b = 0; $b < $n; $b++ ) {
					$line[] = $pass ? $this->mod[ $b ][ $a ] : $this->mod[ $a ][ $b ];
				}
				$run = 1;
				for ( $b = 1; $b <= $n; $b++ ) {
					if ( $b < $n && $line[ $b ] === $line[ $b - 1 ] ) {
						$run++;
						continue;
					}
					if ( $run >= 5 ) {
						$score += 3 + $run - 5;
					}
					$run = 1;
				}
				$s = implode( '', array_map( 'intval', $line ) );
				$score += 40 * ( substr_count( '0000' . $s . '0000', '10111010000' ) + substr_count( '0000' . $s . '0000', '00001011101' ) );
			}
		}
		for ( $y = 0; $y < $n; $y++ ) {
			for ( $x = 0; $x < $n; $x++ ) {
				$c = $this->mod[ $y ][ $x ];
				if ( $c ) {
					$dark++;
				}
				if ( $x < $n - 1 && $y < $n - 1 && $c === $this->mod[ $y ][ $x + 1 ] && $c === $this->mod[ $y + 1 ][ $x ] && $c === $this->mod[ $y + 1 ][ $x + 1 ] ) {
					$score += 3;
				}
			}
		}
		$score += 10 * intdiv( abs( $dark * 20 - $n * $n * 10 ), $n * $n );
		return $score;
	}

	private static function gf_mul( $x, $y ) {
		$z = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$z  = ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D );
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}
		return $z & 0xFF;
	}

	private static function rs_divisor( $degree ) {
		$r       = array_fill( 0, $degree, 0 );
		$r[ $degree - 1 ] = 1;
		$root    = 1;
		for ( $i = 0; $i < $degree; $i++ ) {
			for ( $j = 0; $j < $degree; $j++ ) {
				$r[ $j ] = self::gf_mul( $r[ $j ], $root );
				if ( $j + 1 < $degree ) {
					$r[ $j ] ^= $r[ $j + 1 ];
				}
			}
			$root = self::gf_mul( $root, 2 );
		}
		return $r;
	}

	private static function rs_remainder( array $data, array $div ) {
		$r = array_fill( 0, count( $div ), 0 );
		foreach ( $data as $b ) {
			$f = $b ^ array_shift( $r );
			$r[] = 0;
			foreach ( $div as $i => $d ) {
				$r[ $i ] ^= self::gf_mul( $d, $f );
			}
		}
		return $r;
	}
}
