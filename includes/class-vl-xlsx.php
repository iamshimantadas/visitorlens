<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dependency-free .xlsx writer (streams every sheet to a temp file, so large exports stay light).
 * Falls back to an Excel-compatible "XML Spreadsheet 2003" file when the PHP zip extension is missing.
 */
class VL_XLSX {

	private $sheets = array();
	private $tmp    = array();

	public static function supported() {
		return class_exists( 'ZipArchive' );
	}

	public static function col( $i ) {
		$s = '';
		for ( $i++; $i > 0; $i = intdiv( $i - 1, 26 ) ) {
			$s = chr( 65 + ( $i - 1 ) % 26 ) . $s;
		}
		return $s;
	}

	private static function esc( $v ) {
		$v = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $v );
		return htmlspecialchars( $v, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	private static function sheet_name( $name, $used ) {
		$name = preg_replace( '/[\[\]\*\?\/\\\\:]/', ' ', $name );
		$name = trim( mb_substr( $name, 0, 31 ) );
		$base = $name ? $name : 'Sheet';
		$i    = 2;
		while ( in_array( strtolower( $name ), $used, true ) || '' === $name ) {
			$suffix = ' ' . $i++;
			$name   = mb_substr( $base, 0, 31 - strlen( $suffix ) ) . $suffix;
		}
		return $name;
	}

	/**
	 * @param string          $name  Sheet name.
	 * @param string[]        $heads Column headers.
	 * @param iterable        $rows  Rows (arrays of int|float|string).
	 * @param string[]        $intro Optional lines shown above the table (first one is the title).
	 */
	public function sheet( $name, $heads, $rows, $intro = array() ) {
		$used = array_map( function ( $s ) {
			return strtolower( $s['name'] );
		}, $this->sheets );
		$name = self::sheet_name( $name, $used );
		$file = wp_tempnam( 'vlx' );
		$this->tmp[] = $file;
		$fh   = fopen( $file, 'w' );

		$ncols  = count( $heads );
		$widths = array_map( function ( $h ) {
			return max( 8, min( 60, mb_strlen( (string) $h ) + 4 ) );
		}, $heads );

		$row_no = 0;
		$xml    = '';
		foreach ( $intro as $i => $line ) {
			$row_no++;
			$xml .= '<row r="' . $row_no . '"><c r="A' . $row_no . '" t="inlineStr" s="' . ( 0 === $i ? 2 : 3 ) . '"><is><t xml:space="preserve">' . self::esc( $line ) . '</t></is></c></row>';
		}
		if ( $intro ) {
			$row_no++; // blank spacer.
		}
		$head_row = ++$row_no;
		$xml     .= '<row r="' . $head_row . '" ht="22" customHeight="1">';
		foreach ( $heads as $c => $h ) {
			$xml .= '<c r="' . self::col( $c ) . $head_row . '" t="inlineStr" s="1"><is><t xml:space="preserve">' . self::esc( $h ) . '</t></is></c>';
		}
		$xml .= '</row>';
		fwrite( $fh, $xml );

		$sampled = 0;
		foreach ( $rows as $row ) {
			$row_no++;
			$x = '<row r="' . $row_no . '">';
			$c = 0;
			foreach ( $row as $v ) {
				if ( $c >= $ncols ) {
					break;
				}
				$ref = self::col( $c ) . $row_no;
				if ( is_int( $v ) ) {
					$x .= '<c r="' . $ref . '" s="4"><v>' . $v . '</v></c>';
					$len = strlen( (string) $v ) + 2;
				} elseif ( is_float( $v ) ) {
					$x  .= '<c r="' . $ref . '" s="5"><v>' . rtrim( rtrim( number_format( $v, 4, '.', '' ), '0' ), '.' ) . '</v></c>';
					$len = 10;
				} elseif ( null === $v || '' === $v ) {
					$len = 0;
				} else {
					$v   = (string) $v;
					$x  .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc( $v ) . '</t></is></c>';
					$len = mb_strlen( $v ) + 2;
				}
				if ( $sampled < 400 && $len > $widths[ $c ] ) {
					$widths[ $c ] = min( 60, $len );
				}
				$c++;
			}
			$sampled++;
			fwrite( $fh, $x . '</row>' );
		}
		fclose( $fh );

		$this->sheets[] = array( 'name' => $name, 'file' => $file, 'widths' => $widths, 'head_row' => $head_row, 'last_row' => $row_no, 'ncols' => $ncols );
	}

	/* ------------------------------------------------------------------ */

	private function sheet_xml( $s ) {
		$cols = '';
		foreach ( $s['widths'] as $i => $w ) {
			$cols .= '<col min="' . ( $i + 1 ) . '" max="' . ( $i + 1 ) . '" width="' . $w . '" customWidth="1"/>';
		}
		$pane = '<sheetViews><sheetView workbookViewId="0" showGridLines="0"><pane ySplit="' . $s['head_row'] . '" topLeftCell="A' . ( $s['head_row'] + 1 ) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
		$ref  = 'A' . $s['head_row'] . ':' . self::col( max( 0, $s['ncols'] - 1 ) ) . max( $s['head_row'], $s['last_row'] );
		$head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $pane . '<sheetFormatPr defaultRowHeight="15"/><cols>' . $cols . '</cols><sheetData>';
		$tail = '</sheetData>' . ( $s['last_row'] > $s['head_row'] ? '<autoFilter ref="' . $ref . '"/>' : '' ) . '</worksheet>';
		return array( $head, $tail );
	}

	private function styles_xml() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="16"/><color rgb="FF1E3A8A"/><name val="Calibri"/></font><font><i/><sz val="10"/><color rgb="FF6B7280"/><name val="Calibri"/></font></fonts>'
			. '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1E3A8A"/><bgColor indexed="64"/></patternFill></fill></fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
			. '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
			. '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
			. '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
			. '<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
			. '<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
	}

	/** Write the zip package to $zipfile. */
	private function build_zip( $zipfile ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zipfile, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return false;
		}
		$ct  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
		$wb  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView/></bookViews><sheets>';
		$rel = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

		foreach ( $this->sheets as $i => $s ) {
			$n = $i + 1;
			list( $head, $tail ) = $this->sheet_xml( $s );
			$full        = wp_tempnam( 'vls' );
			$this->tmp[] = $full;
			$out         = fopen( $full, 'w' );
			fwrite( $out, $head );
			$in = fopen( $s['file'], 'r' );
			stream_copy_to_stream( $in, $out );
			fclose( $in );
			fwrite( $out, $tail );
			fclose( $out );
			$zip->addFile( $full, 'xl/worksheets/sheet' . $n . '.xml' );
			$ct  .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
			$wb  .= '<sheet name="' . self::esc( $s['name'] ) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
			$rel .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
		}
		$rel .= '<Relationship Id="rId' . ( count( $this->sheets ) + 1 ) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';

		$zip->addFromString( '[Content_Types].xml', $ct . '</Types>' );
		$zip->addFromString( '_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>' );
		$zip->addFromString( 'xl/workbook.xml', $wb . '</sheets></workbook>' );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', $rel );
		$zip->addFromString( 'xl/styles.xml', $this->styles_xml() );
		return $zip->close();
	}

	/** Save the workbook to a path (also used by tests). */
	public function save( $path ) {
		$ok = $this->build_zip( $path );
		$this->cleanup();
		return $ok;
	}

	/** Stream the workbook to the browser. */
	public function output( $filename ) {
		if ( ! self::supported() ) {
			$this->output_xml2003( preg_replace( '/\.xlsx$/', '.xls', $filename ) );
			return;
		}
		$zipfile = wp_tempnam( 'vlz' );
		if ( ! $this->build_zip( $zipfile ) ) {
			$this->cleanup();
			wp_die( esc_html__( 'Could not create the Excel file.', 'visitorlens' ) );
		}
		nocache_headers();
		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . filesize( $zipfile ) );
		readfile( $zipfile ); // phpcs:ignore
		@unlink( $zipfile ); // phpcs:ignore
		$this->cleanup();
	}

	/** Excel 2003 XML fallback (opens in Excel / LibreOffice without the zip extension). */
	private function output_xml2003( $filename ) {
		nocache_headers();
		header( 'Content-Type: application/vnd.ms-excel; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		echo '<?xml version="1.0" encoding="UTF-8"?><?mso-application progid="Excel.Sheet"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Styles><Style ss:ID="h"><Font ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#1E3A8A" ss:Pattern="Solid"/></Style><Style ss:ID="t"><Font ss:Bold="1" ss:Size="14"/></Style></Styles>';
		foreach ( $this->sheets as $s ) {
			echo '<Worksheet ss:Name="' . self::esc( $s['name'] ) . '"><Table>';
			// Our temp files hold <row> markup of the xlsx dialect; convert row by row.
			$data = file_get_contents( $s['file'] );
			$doc  = new DOMDocument();
			@$doc->loadXML( '<r xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $data . '</r>' ); // phpcs:ignore
			foreach ( $doc->getElementsByTagName( 'row' ) as $row ) {
				echo '<Row>';
				foreach ( $row->getElementsByTagName( 'c' ) as $c ) {
					$st = $c->getAttribute( 's' );
					if ( 't' === $c->getAttribute( 't' ) || 'inlineStr' === $c->getAttribute( 't' ) ) {
						echo '<Cell' . ( '1' === $st ? ' ss:StyleID="h"' : ( '2' === $st ? ' ss:StyleID="t"' : '' ) ) . '><Data ss:Type="String">' . self::esc( $c->textContent ) . '</Data></Cell>';
					} else {
						echo '<Cell><Data ss:Type="Number">' . self::esc( $c->textContent ) . '</Data></Cell>';
					}
				}
				echo '</Row>';
			}
			echo '</Table></Worksheet>';
		}
		echo '</Workbook>';
		$this->cleanup();
	}

	private function cleanup() {
		foreach ( $this->tmp as $f ) {
			@unlink( $f ); // phpcs:ignore
		}
		foreach ( $this->sheets as $s ) {
			@unlink( $s['file'] ); // phpcs:ignore
		}
		$this->tmp = array();
	}
}
