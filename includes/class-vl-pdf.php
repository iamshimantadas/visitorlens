<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal dependency-free PDF writer (A4, Helvetica, tables, charts, bars).
 * Coordinates are in points with the origin at the TOP-left corner.
 */
class VL_PDF {

	public $w = 595.28;
	public $h = 841.89;
	public $m = 38;
	public $y = 0;

	private $pages  = array();
	private $cur    = -1;
	private $title;
	private $footer;

	// Helvetica advance widths for ASCII 32..126 (per 1000 em).
	private static $reg = array( 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584 );
	private static $bold = array( 278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584 );

	public function __construct( $title, $footer = '' ) {
		$this->title  = $title;
		$this->footer = $footer;
		$this->add_page();
	}

	/* ---------------- text helpers ---------------- */

	/** UTF-8 => Windows-1252 bytes ('?' for unsupported characters). */
	public static function enc( $s ) {
		$s = (string) $s;
		$s = preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/u', '', $s );
		$s = str_replace( array( "\r", "\n", "\t" ), ' ', $s );
		$s = str_replace( array( '→', '←', '↑', '↓', '▲', '▼', '●' ), array( '>', '<', '^', 'v', '+', '-', '*' ), $s );
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$prev = mb_substitute_character();
			mb_substitute_character( 'none' );
			$o = mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' );
			mb_substitute_character( $prev );
			return $o;
		}
		return preg_replace( '/[^\x20-\x7E]/', '?', $s );
	}

	public function width( $s, $size, $bold = false ) {
		$tab = $bold ? self::$bold : self::$reg;
		$w   = 0;
		$s   = self::enc( $s );
		$n   = strlen( $s );
		for ( $i = 0; $i < $n; $i++ ) {
			$o  = ord( $s[ $i ] );
			$w += ( $o >= 32 && $o <= 126 ) ? $tab[ $o - 32 ] : 556;
		}
		return $w * $size / 1000;
	}

	public function fit( $s, $maxw, $size, $bold = false ) {
		$s = trim( preg_replace( '/\s+/', ' ', (string) $s ) );
		if ( $this->width( $s, $size, $bold ) <= $maxw ) {
			return $s;
		}
		$chars = preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY );
		$out   = '';
		foreach ( $chars as $ch ) {
			if ( $this->width( $out . $ch . '...', $size, $bold ) > $maxw ) {
				break;
			}
			$out .= $ch;
		}
		return $out . '...';
	}

	public function wrap( $s, $maxw, $size, $bold = false ) {
		$words = preg_split( '/\s+/', trim( (string) $s ) );
		$lines = array();
		$line  = '';
		foreach ( $words as $wd ) {
			$try = '' === $line ? $wd : $line . ' ' . $wd;
			if ( $this->width( $try, $size, $bold ) <= $maxw || '' === $line ) {
				$line = $try;
			} else {
				$lines[] = $line;
				$line    = $wd;
			}
		}
		if ( '' !== $line ) {
			$lines[] = $line;
		}
		return $lines;
	}

	private static function rgb( $c ) {
		if ( is_string( $c ) ) {
			$c = ltrim( $c, '#' );
			$c = array( hexdec( substr( $c, 0, 2 ) ), hexdec( substr( $c, 2, 2 ) ), hexdec( substr( $c, 4, 2 ) ) );
		}
		return sprintf( '%.3F %.3F %.3F', $c[0] / 255, $c[1] / 255, $c[2] / 255 );
	}

	private static function f( $n ) {
		return rtrim( rtrim( sprintf( '%.2F', $n ), '0' ), '.' );
	}

	/* ---------------- drawing primitives ---------------- */

	private function out( $s ) {
		$this->pages[ $this->cur ] .= $s . "\n";
	}

	public function add_page() {
		$this->pages[] = '';
		$this->cur     = count( $this->pages ) - 1;
		$this->y       = $this->m;
		if ( $this->cur > 0 ) {
			// Slim running header.
			$this->rect( 0, 0, $this->w, 22, '#1E3A8A' );
			$this->text( $this->m, 15, $this->title, 8.5, true, '#FFFFFF' );
			$this->y = 40;
		}
	}

	public function text( $x, $y, $s, $size = 10, $bold = false, $color = '#1F2937', $align = 'L', $boxw = 0 ) {
		$s = self::enc( $s );
		if ( 'R' === $align || 'C' === $align ) {
			$tw = $this->width( $s, $size, $bold );
			$x  = ( 'R' === $align ) ? $x + $boxw - $tw : $x + ( $boxw - $tw ) / 2;
		}
		$s = str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $s );
		$this->out( 'BT /' . ( $bold ? 'F2' : 'F1' ) . ' ' . self::f( $size ) . ' Tf ' . self::rgb( $color ) . ' rg ' . self::f( $x ) . ' ' . self::f( $this->h - $y ) . ' Td (' . $s . ') Tj ET' );
	}

	public function rect( $x, $y, $w, $h, $fill = null, $stroke = null, $lw = 0.5 ) {
		$op = '';
		if ( $fill ) {
			$op .= self::rgb( $fill ) . ' rg ';
		}
		if ( $stroke ) {
			$op .= self::rgb( $stroke ) . ' RG ' . self::f( $lw ) . ' w ';
		}
		$paint = $fill && $stroke ? 'B' : ( $fill ? 'f' : 'S' );
		$this->out( $op . self::f( $x ) . ' ' . self::f( $this->h - $y - $h ) . ' ' . self::f( $w ) . ' ' . self::f( $h ) . ' re ' . $paint );
	}

	public function line( $x1, $y1, $x2, $y2, $color = '#E5E7EB', $lw = 0.5 ) {
		$this->out( self::rgb( $color ) . ' RG ' . self::f( $lw ) . ' w ' . self::f( $x1 ) . ' ' . self::f( $this->h - $y1 ) . ' m ' . self::f( $x2 ) . ' ' . self::f( $this->h - $y2 ) . ' l S' );
	}

	public function polyline( $pts, $color, $lw = 1.4 ) {
		if ( count( $pts ) < 2 ) {
			return;
		}
		$d = '';
		foreach ( $pts as $i => $p ) {
			$d .= self::f( $p[0] ) . ' ' . self::f( $this->h - $p[1] ) . ( 0 === $i ? ' m ' : ' l ' );
		}
		$this->out( self::rgb( $color ) . ' RG ' . self::f( $lw ) . ' w 1 j 1 J ' . $d . 'S' );
	}

	/* ---------------- flow layout ---------------- */

	public function ensure( $need ) {
		if ( $this->y + $need > $this->h - 46 ) {
			$this->add_page();
		}
	}

	public function content_width() {
		return $this->w - 2 * $this->m;
	}

	public function heading( $s, $level = 1 ) {
		$size = 1 === $level ? 14 : 11;
		$this->ensure( $size + 30 );
		$this->y += 8;
		$this->text( $this->m, $this->y + $size, $s, $size, true, '#1E3A8A' );
		$this->line( $this->m, $this->y + $size + 5, $this->w - $this->m, $this->y + $size + 5, '#CBD5E1', 0.8 );
		$this->y += $size + 12;
	}

	public function paragraph( $s, $size = 9, $color = '#4B5563' ) {
		foreach ( $this->wrap( $s, $this->content_width(), $size ) as $ln ) {
			$this->ensure( $size + 4 );
			$this->text( $this->m, $this->y + $size, $ln, $size, false, $color );
			$this->y += $size + 3;
		}
		$this->y += 4;
	}

	/** Title banner for page 1. */
	public function banner( $title, $sub1, $sub2 ) {
		$this->rect( 0, 0, $this->w, 96, '#1E3A8A' );
		$this->rect( 0, 96, $this->w, 3, '#3B82F6' );
		$this->text( $this->m, 40, $title, 22, true, '#FFFFFF' );
		$this->text( $this->m, 60, $sub1, 11, false, '#DBEAFE' );
		$this->text( $this->m, 76, $sub2, 9, false, '#BFDBFE' );
		$this->y = 118;
	}

	/** Row of KPI boxes: items = [ [label, value, sub?], ... ]. */
	public function kpis( $items, $per_row = 4 ) {
		$gap = 8;
		$bw  = ( $this->content_width() - $gap * ( $per_row - 1 ) ) / $per_row;
		$bh  = 50;
		foreach ( array_chunk( $items, $per_row ) as $row ) {
			$this->ensure( $bh + $gap );
			foreach ( $row as $i => $it ) {
				$x = $this->m + $i * ( $bw + $gap );
				$this->rect( $x, $this->y, $bw, $bh, '#F1F5F9', '#E2E8F0', 0.6 );
				$this->rect( $x, $this->y, 3, $bh, '#3B82F6' );
				$this->text( $x + 11, $this->y + 16, $this->fit( $it[0], $bw - 16, 8 ), 8, false, '#64748B' );
				$this->text( $x + 11, $this->y + 36, $this->fit( $it[1], $bw - 16, 17, true ), 17, true, '#0F172A' );
				if ( ! empty( $it[2] ) ) {
					$pos = 0 === strpos( $it[2], '+' );
					$neg = 0 === strpos( $it[2], '-' );
					$this->text( $x + 11, $this->y + 46, $this->fit( $it[2], $bw - 16, 7 ), 7, false, $pos ? '#15803D' : ( $neg ? '#B91C1C' : '#64748B' ) );
				}
			}
			$this->y += $bh + $gap;
		}
	}

	/** Multi-series line chart. */
	public function line_chart( $labels, $series, $height = 150 ) {
		$this->ensure( $height + 36 );
		$x0 = $this->m + 34;
		$x1 = $this->w - $this->m - 6;
		$y0 = $this->y + 6;
		$y1 = $this->y + $height;
		$max = 1;
		foreach ( $series as $s ) {
			foreach ( $s['data'] as $v ) {
				$max = max( $max, $v );
			}
		}
		$p    = pow( 10, floor( log10( $max ) ) );
		$mm   = $max / $p;
		$max  = ( $mm <= 1 ? 1 : ( $mm <= 2 ? 2 : ( $mm <= 5 ? 5 : 10 ) ) ) * $p;
		for ( $g = 0; $g <= 4; $g++ ) {
			$gy = $y1 - ( $y1 - $y0 ) * $g / 4;
			$this->line( $x0, $gy, $x1, $gy, '#E5E7EB', 0.5 );
			$this->text( $this->m, $gy + 3, number_format( $max / 4 * $g ), 7, false, '#6B7280', 'R', 28 );
		}
		$n = max( 1, count( $labels ) - 1 );
		foreach ( $series as $s ) {
			$pts = array();
			foreach ( $s['data'] as $i => $v ) {
				$pts[] = array( $x0 + ( $x1 - $x0 ) * $i / $n, $y1 - ( $y1 - $y0 ) * $v / $max );
			}
			$this->polyline( $pts, $s['color'], 1.5 );
		}
		$step = max( 1, (int) ceil( count( $labels ) / 9 ) );
		foreach ( $labels as $i => $lb ) {
			if ( $i % $step ) {
				continue;
			}
			$this->text( $x0 + ( $x1 - $x0 ) * $i / $n - 18, $y1 + 11, $lb, 6.5, false, '#6B7280', 'C', 36 );
		}
		$lx = $x0;
		foreach ( $series as $s ) {
			$this->rect( $lx, $y1 + 20, 8, 8, $s['color'] );
			$this->text( $lx + 12, $y1 + 27, $s['name'], 8, false, '#374151' );
			$lx += 24 + $this->width( $s['name'], 8 );
		}
		$this->y = $y1 + 38;
	}

	/**
	 * Table with header, zebra rows and automatic page breaks.
	 *
	 * @param string[] $heads
	 * @param array[]  $rows
	 * @param float[]  $ratios Relative column widths.
	 * @param string[] $align  'L' or 'R' per column.
	 */
	public function table( $heads, $rows, $ratios = array(), $align = array() ) {
		$n = count( $heads );
		if ( ! $ratios ) {
			$ratios = array_fill( 0, $n, 1 );
		}
		$sum   = array_sum( $ratios );
		$cw    = $this->content_width();
		$ws    = array();
		foreach ( $ratios as $r ) {
			$ws[] = $cw * $r / $sum;
		}
		$rh = 17;
		$draw_head = function () use ( $heads, $ws, $align, $rh ) {
			$this->rect( $this->m, $this->y, $this->content_width(), $rh, '#1E3A8A' );
			$x = $this->m;
			foreach ( $heads as $i => $h ) {
				$a = isset( $align[ $i ] ) ? $align[ $i ] : 'L';
				$this->text( $x + 5, $this->y + 11.5, $this->fit( $h, $ws[ $i ] - 10, 7.5, true ), 7.5, true, '#FFFFFF', $a, $ws[ $i ] - 10 );
				$x += $ws[ $i ];
			}
			$this->y += $rh;
		};
		$this->ensure( $rh * 3 );
		$draw_head();
		if ( ! $rows ) {
			$this->text( $this->m + 5, $this->y + 12, 'No data for this period.', 8.5, false, '#9CA3AF' );
			$this->y += $rh + 6;
			return;
		}
		foreach ( $rows as $ri => $row ) {
			if ( $this->y + $rh > $this->h - 46 ) {
				$this->add_page();
				$draw_head();
			}
			if ( 0 === $ri % 2 ) {
				$this->rect( $this->m, $this->y, $cw, $rh, '#F8FAFC' );
			}
			$x = $this->m;
			foreach ( $row as $i => $v ) {
				if ( $i >= $n ) {
					break;
				}
				$a = isset( $align[ $i ] ) ? $align[ $i ] : 'L';
				if ( is_float( $v ) ) {
					$v = number_format( $v, 1 );
				} elseif ( is_int( $v ) ) {
					$v = number_format( $v );
				}
				$this->text( $x + 5, $this->y + 11.5, $this->fit( (string) $v, $ws[ $i ] - 10, 8 ), 8, false, '#1F2937', $a, $ws[ $i ] - 10 );
				$x += $ws[ $i ];
			}
			$this->y += $rh;
		}
		$this->line( $this->m, $this->y, $this->w - $this->m, $this->y, '#CBD5E1', 0.6 );
		$this->y += 10;
	}

	/** Horizontal bar list: items = [ [label, value], ... ]. */
	public function bars( $items, $color = '#3B82F6' ) {
		$max = 1;
		foreach ( $items as $it ) {
			$max = max( $max, $it[1] );
		}
		$lw = 150;
		$bw = $this->content_width() - $lw - 60;
		foreach ( $items as $it ) {
			$this->ensure( 16 );
			$this->text( $this->m, $this->y + 9, $this->fit( $it[0], $lw - 8, 8 ), 8, false, '#1F2937' );
			$this->rect( $this->m + $lw, $this->y + 1.5, max( 1, $bw * $it[1] / $max ), 9, $color );
			$this->text( $this->m + $lw + max( 1, $bw * $it[1] / $max ) + 5, $this->y + 9, number_format( $it[1] ), 8, true, '#374151' );
			$this->y += 15;
		}
		$this->y += 6;
	}

	/* ---------------- output ---------------- */

	public function build() {
		$total = count( $this->pages );
		$objs  = array();
		$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$kids  = array();
		$objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		$next = 5;
		$deflate = function_exists( 'gzcompress' );
		foreach ( $this->pages as $i => $content ) {
			// Footer.
			$cur_backup = $this->cur;
			$this->pages[ $i ] = $content;
			$this->cur         = $i;
			$this->line( $this->m, $this->h - 30, $this->w - $this->m, $this->h - 30, '#E5E7EB', 0.6 );
			$this->text( $this->m, $this->h - 19, $this->footer, 7.5, false, '#9CA3AF' );
			$this->text( $this->m, $this->h - 19, 'Page ' . ( $i + 1 ) . ' of ' . $total, 7.5, false, '#9CA3AF', 'R', $this->content_width() );
			$this->cur = $cur_backup;
			$stream    = $this->pages[ $i ];

			$pid = $next++;
			$cid = $next++;
			$kids[] = $pid . ' 0 R';
			if ( $deflate ) {
				$data = gzcompress( $stream, 6 );
				$objs[ $cid ] = array( '<< /Length ' . strlen( $data ) . ' /Filter /FlateDecode >>', $data );
			} else {
				$objs[ $cid ] = array( '<< /Length ' . strlen( $stream ) . ' >>', $stream );
			}
			$objs[ $pid ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::f( $this->w ) . ' ' . self::f( $this->h ) . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $cid . ' 0 R >>';
		}
		$objs[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . count( $kids ) . ' >>';

		$info = $next++;
		$objs[ $info ] = '<< /Title (' . str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), self::enc( $this->title ) ) . ') /Producer (VisitorLens) /CreationDate (D:' . gmdate( 'YmdHis' ) . 'Z) >>';

		ksort( $objs );
		$pdf  = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offs = array();
		foreach ( $objs as $id => $o ) {
			$offs[ $id ] = strlen( $pdf );
			if ( is_array( $o ) ) {
				$pdf .= $id . " 0 obj\n" . $o[0] . "\nstream\n" . $o[1] . "\nendstream\nendobj\n";
			} else {
				$pdf .= $id . " 0 obj\n" . $o . "\nendobj\n";
			}
		}
		$xref = strlen( $pdf );
		$max  = max( array_keys( $objs ) );
		$pdf .= "xref\n0 " . ( $max + 1 ) . "\n0000000000 65535 f \n";
		for ( $i = 1; $i <= $max; $i++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", isset( $offs[ $i ] ) ? $offs[ $i ] : 0 );
		}
		$pdf .= 'trailer << /Size ' . ( $max + 1 ) . ' /Root 1 0 R /Info ' . $info . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
		return $pdf;
	}

	public function output( $filename ) {
		$pdf = $this->build();
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		echo $pdf; // phpcs:ignore
	}
}
