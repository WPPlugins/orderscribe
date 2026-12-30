<?php
defined( 'ABSPATH' ) || exit;

/**
 * Turns an attachment into something the extractor can send:
 * PDF and images go as files, spreadsheets and documents as plain text.
 */
class Potoorder_File_Reader {
	const MAX_BYTES = 20971520; // 20 MB, under the API's 32 MB request limit after base64.
	// The OrderScribe service takes requests up to 12 MB: 8 MB of file after base64.
	const SERVICE_BYTES = 8388608;
	// A scan or photo may arrive bigger: it is made smaller before sending (see Potoorder_Scan). The limit keeps
	// the copies in memory well under a usual 256 MB PHP limit.
	const SCAN_BYTES = 31457280;

	/** The error for a file too big to send this way, or null. */
	private static function too_big( $bytes ) {
		if ( $bytes > self::MAX_BYTES ) {
			return new WP_Error( 'potoorder_file', __( 'File is larger than 20 MB.', 'orderscribe' ) );
		}
		if ( Potoorder_Service::active() && $bytes > self::SERVICE_BYTES ) {
			return new WP_Error( 'potoorder_file', __( 'The OrderScribe service reads files up to 8 MB. Split the order into smaller files.', 'orderscribe' ) );
		}
		return null;
	}

	/**
	 * @return array{kind:string,media_type?:string,data?:string,text?:string}|WP_Error
	 */
	public static function read( $path, $name ) {
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'potoorder_file', __( 'File cannot be read.', 'orderscribe' ) );
		}
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		// A scan or photo is straightened and made smaller first (Potoorder_Scan), so the size limits below
		// apply to what is sent: a long scan that was too big as it came usually fits after that.
		$scan = in_array( $ext, array( 'pdf', 'png', 'jpg', 'jpeg', 'webp' ), true ) && Potoorder_Scan::available();
		if ( filesize( $path ) > ( $scan ? self::SCAN_BYTES : self::MAX_BYTES ) ) {
			return new WP_Error( 'potoorder_file', $scan ? __( 'File is larger than 30 MB.', 'orderscribe' ) : __( 'File is larger than 20 MB.', 'orderscribe' ) );
		}
		if ( $scan ) {
			$raw   = (string) file_get_contents( $path );
			$fixed = 'pdf' === $ext ? Potoorder_Scan::pdf( $raw ) : Potoorder_Scan::image( $raw );
			// A turned, straightened or flattened picture is sent even when it came out bigger than the original.
			$send  = null !== $fixed && ( strlen( $fixed ) < strlen( $raw ) || 'pdf' === $ext || Potoorder_Scan::changed() ) ? $fixed : $raw;
			$type  = 'pdf' === $ext ? 'application/pdf' : ( $send === $fixed ? 'image/jpeg' : ( 'png' === $ext ? 'image/png' : ( 'webp' === $ext ? 'image/webp' : 'image/jpeg' ) ) );
			$size  = Potoorder_Scan::pages() ? null : self::too_big( strlen( $send ) ); // pages are sent one by one
			if ( $size ) {
				return $size;
			}
			return array( 'kind' => 'pdf' === $ext ? 'document' : 'image', 'media_type' => $type, 'data' => base64_encode( $send ), 'scan' => Potoorder_Scan::summary( strlen( $raw ), strlen( $send ) ), 'pages' => Potoorder_Scan::pages(), 'digital' => Potoorder_Scan::digital() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- API needs base64.
		}
		$size = self::too_big( filesize( $path ) );
		if ( $size ) {
			return $size;
		}
		switch ( $ext ) {
			case 'pdf':
				return array( 'kind' => 'document', 'media_type' => 'application/pdf', 'data' => self::b64( $path ) );
			case 'png':
				return array( 'kind' => 'image', 'media_type' => 'image/png', 'data' => self::b64( $path ) );
			case 'jpg':
			case 'jpeg':
				return array( 'kind' => 'image', 'media_type' => 'image/jpeg', 'data' => self::b64( $path ) );
			case 'gif':
				return array( 'kind' => 'image', 'media_type' => 'image/gif', 'data' => self::b64( $path ) );
			case 'webp':
				return array( 'kind' => 'image', 'media_type' => 'image/webp', 'data' => self::b64( $path ) );
			case 'heic':
			case 'heif':
			case 'tif':
			case 'tiff':
			case 'bmp':
				return self::to_jpeg( $path, $ext );
			case 'csv':
			case 'txt':
			case 'eml':
				return array( 'kind' => 'text', 'text' => self::utf8( file_get_contents( $path ) ) );
			case 'xlsx':
			case 'xlsm':
				return self::xlsx( $path );
			case 'xls':
				return self::xls( $path );
			case 'docx':
				return self::docx( $path );
			case 'htm':
			case 'html':
				return self::text_or_empty( self::html_text( self::utf8( file_get_contents( $path ) ) ) );
			case 'xml':
				return self::text_or_empty( self::xml_text( self::utf8( file_get_contents( $path ) ) ) );
			case 'edi':
			case 'edifact':
			case 'x12':
			case '850':
				return self::text_or_empty( self::edi_text( self::utf8( file_get_contents( $path ) ) ) );
			case 'ods':
				return self::ods( $path );
			case 'odt':
				return self::odt( $path );
			case 'rtf':
				return self::text_or_empty( self::rtf_text( file_get_contents( $path ) ) );
		}
		/* translators: %s: file extension */
		return new WP_Error( 'potoorder_file', sprintf( __( 'File type .%s is not supported. Use PDF, Excel (.xlsx, .xls), LibreOffice (.ods, .odt), Word (.docx, .rtf), CSV, TXT, HTML, XML (UBL, Peppol, cXML), EDI (EDIFACT, X12) or a photo (JPG, PNG, HEIC, WebP).', 'orderscribe' ), $ext ) );
	}

	/** Every attachment type read() can turn into an order. Mailbox, Microsoft 365 and the upload form all use this list. */
	const EXT = array( 'pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'heic', 'heif', 'tif', 'tiff', 'bmp', 'csv', 'txt', 'eml', 'xlsx', 'xlsm', 'xls', 'docx', 'htm', 'html', 'xml', 'edi', 'edifact', 'x12', '850', 'ods', 'odt', 'rtf' );

	private static function text_or_empty( $text ) {
		if ( '' === trim( (string) $text ) ) {
			return new WP_Error( 'potoorder_file', __( 'The document is empty.', 'orderscribe' ) );
		}
		return array( 'kind' => 'text', 'text' => $text );
	}

	/**
	 * HTML (an order email body or an .html file) -> text that keeps the table: one row per line, cells split by tabs.
	 * Plain tag stripping glued neighbouring cells together ("ABC-12" and "5" became "ABC-125").
	 * Struck-through text (<s>, <del>, <strike>) stays, marked ~~text~~, like in Excel and Word files.
	 */
	public static function html_text( $html ) {
		$h = preg_replace( '#<!--.*?-->|<(script|style|head|title)\b[^>]*>.*?</\1\s*>#is', ' ', (string) $html );
		$h = preg_replace( '#<(s|del|strike)\b[^>]*>(.*?)</\1\s*>#is', '~~$2~~', $h );
		$h = preg_replace( '#\s+#', ' ', $h );
		// Outlook and Word put each cell's text in its own <p>: inside a cell (no table nested in it) a break is a space.
		$h = preg_replace_callback(
			'#(<t([dh])\b[^>]*>)((?:(?!<t[dh]\b|<table\b).)*?)(</t\2\s*>)#is',
			function ( $m ) {
				return $m[1] . preg_replace( '#<br\b[^>]*>|</?(p|div|span|h[1-6])\b[^>]*>#i', ' ', $m[3] ) . $m[4];
			},
			$h
		);
		$h = preg_replace( '#</t[dh]\s*>#i', "\t", $h );
		$h = preg_replace( '#<li\b[^>]*>#i', "\n- ", $h );
		$h = preg_replace( '#<br\b[^>]*>|</tr\s*>|</?(p|div|table|thead|tbody|tfoot|ul|ol|li|h[1-6]|blockquote|pre|section|article|header|footer|address|dt|dd)\b[^>]*>#i', "\n", $h );
		$t = html_entity_decode( wp_strip_all_tags( $h ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$t = str_replace( "\xC2\xA0", ' ', $t );
		$lines = array();
		foreach ( explode( "\n", $t ) as $line ) {
			$cells   = array_map( 'trim', explode( "\t", $line ) );
			$line    = rtrim( implode( "\t", $cells ), "\t" );
			$lines[] = preg_replace( '/ {2,}/', ' ', $line );
		}
		return trim( preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
	}

	/**
	 * XML order (UBL / Peppol BIS Order, cXML OrderRequest, openTRANS, xCBL): the model reads the tags as they are.
	 * Embedded files (a base64 PDF copy of the order) and signatures are left out: they are large and add nothing.
	 */
	public static function xml_text( $xml ) {
		$x = preg_replace( '#<(\w+:)?Signature\b.*?</(\w+:)?Signature>#s', '', (string) $xml );
		$x = preg_replace( '#>\s*[A-Za-z0-9+/=\s]{2000,}\s*<#', '>[attached file left out]<', $x );
		return trim( preg_replace( "#>\s+<#", ">\n<", $x ) );
	}

	/**
	 * EDI order (EDIFACT ORDERS, ANSI X12 850): one segment per line, so the model sees the structure.
	 * The segment end is ' for EDIFACT (or what UNA sets) and the character after the ISA header for X12.
	 */
	public static function edi_text( $s ) {
		$s       = trim( (string) $s );
		$release = '';
		if ( 0 === strpos( $s, 'UNA' ) && strlen( $s ) >= 9 ) {
			$end     = $s[8];
			$release = ' ' !== $s[6] ? $s[6] : '';
		} elseif ( 0 === strpos( $s, 'UNB' ) || 0 === strpos( $s, 'UNH' ) ) {
			$end     = "'";
			$release = '?';
		} elseif ( 0 === strpos( $s, 'ISA' ) && strlen( $s ) > 105 ) {
			$end = $s[105];
		} else {
			return $s;
		}
		$q    = preg_quote( $end, '/' );
		$rule = '' !== $release ? '/(?<!' . preg_quote( $release, '/' ) . ')' . $q . '\s*/' : '/' . $q . '\s*/';
		return implode( "\n", array_filter( array_map( 'trim', preg_split( $rule, $s ) ), 'strlen' ) );
	}

	/** Names of automatic styles that strike text through (LibreOffice). */
	private static function od_struck_styles( $x ) {
		$names = array();
		foreach ( $x->xpath( '//*[local-name()="style"]' ) as $st ) {
			foreach ( $st->xpath( './*[local-name()="text-properties"]' ) as $tp ) {
				foreach ( $tp->attributes( 'urn:oasis:names:tc:opendocument:xmlns:style:1.0' ) as $k => $a ) {
					if ( 'text-line-through-style' === $k && 'none' !== (string) $a ) {
						foreach ( $st->attributes( 'urn:oasis:names:tc:opendocument:xmlns:style:1.0' ) as $k2 => $n ) {
							if ( 'name' === $k2 ) {
								$names[ (string) $n ] = true;
							}
						}
					}
				}
			}
		}
		return $names;
	}

	private static function od_attr( $node, $ns, $name ) {
		foreach ( $node->attributes( $ns ) as $k => $a ) {
			if ( $name === $k ) {
				return (string) $a;
			}
		}
		return '';
	}

	/** Text of a LibreOffice paragraph/cell, struck-through spans as ~~text~~. */
	private static function od_text( $node, $struck ) {
		$xml = $node->asXML();
		$xml = preg_replace_callback(
			'#<text:span\b([^>]*)>(.*?)</text:span>#s',
			function ( $m ) use ( $struck ) {
				return preg_match( '#text:style-name="([^"]+)"#', $m[1], $n ) && isset( $struck[ $n[1] ] ) ? '~~' . $m[2] . '~~' : $m[2];
			},
			$xml
		);
		$xml = preg_replace( '#<text:s\b[^>]*/>#', ' ', $xml );
		$xml = preg_replace( '#<text:tab\b[^>]*/>#', "\t", $xml );
		$xml = preg_replace( '#<text:line-break\b[^>]*/>|</text:p>|</text:h>#', "\n", $xml );
		return trim( html_entity_decode( wp_strip_all_tags( $xml ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
	}

	/** LibreOffice / OpenOffice spreadsheet: like .xlsx, one "### Sheet N: name" block per sheet, tab-separated. */
	private static function ods( $path ) {
		$xml = self::zip_part( $path, 'content.xml' );
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}
		$x = '' !== $xml ? self::xml( $xml ) : false;
		// A root with only namespaced children casts to false: test for a parse failure, not truthiness.
		if ( ! $x instanceof SimpleXMLElement ) {
			return new WP_Error( 'potoorder_file', __( 'File is not a valid Office file.', 'orderscribe' ) );
		}
		$t      = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
		$o      = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
		$struck = self::od_struck_styles( $x );
		$out    = '';
		foreach ( array_slice( $x->xpath( '//*[local-name()="table" and namespace-uri()="' . $t . '"]' ), 0, 20 ) as $n => $sheet ) {
			$out  .= '### Sheet ' . ( $n + 1 ) . ': ' . self::od_attr( $sheet, $t, 'name' ) . "\n";
			$lines = 0;
			foreach ( $sheet->xpath( './/*[local-name()="table-row"]' ) as $row ) {
				$cells = array();
				foreach ( $row->xpath( './*[local-name()="table-cell" or local-name()="covered-table-cell"]' ) as $c ) {
					$type = self::od_attr( $c, $o, 'value-type' );
					$v    = in_array( $type, array( 'float', 'currency', 'percentage' ), true ) ? self::od_attr( $c, $o, 'value' ) : self::od_text( $c, $struck );
					$v    = str_replace( array( "\t", "\n" ), ' ', $v );
					if ( '' !== $v && isset( $struck[ self::od_attr( $c, $t, 'style-name' ) ] ) && 0 !== strpos( $v, '~~' ) ) {
						$v = '~~' . $v . '~~';
					}
					// Repeated empty cells fill a sheet to its last column; only repeat cells that hold something.
					$rep   = '' === $v ? 1 : min( 100, max( 1, (int) self::od_attr( $c, $t, 'number-columns-repeated' ) ) );
					$cells = array_merge( $cells, array_fill( 0, $rep, $v ) );
				}
				$line = rtrim( implode( "\t", $cells ), "\t" );
				if ( '' === $line ) {
					continue;
				}
				$rep = min( 100, max( 1, (int) self::od_attr( $row, $t, 'number-rows-repeated' ) ) );
				for ( $i = 0; $i < $rep && $lines < 20000; $i++, $lines++ ) {
					$out .= $line . "\n";
				}
			}
		}
		return self::text_or_empty( preg_replace( "/^### [^\n]*\n(?=### |\z)/m", '', $out ) );
	}

	/** LibreOffice / OpenOffice text document: paragraphs on lines, table cells split by tabs. */
	private static function odt( $path ) {
		$xml = self::zip_part( $path, 'content.xml' );
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}
		$x = '' !== $xml ? self::xml( $xml ) : false;
		// A root with only namespaced children casts to false: test for a parse failure, not truthiness.
		if ( ! $x instanceof SimpleXMLElement ) {
			return new WP_Error( 'potoorder_file', __( 'File is not a valid Office file.', 'orderscribe' ) );
		}
		$struck = self::od_struck_styles( $x );
		$body   = $x->xpath( '//*[local-name()="body"]' );
		if ( ! $body ) {
			return new WP_Error( 'potoorder_file', __( 'The document is empty.', 'orderscribe' ) );
		}
		$b = $body[0]->asXML();
		$b = preg_replace_callback(
			'#<text:span\b([^>]*)>(.*?)</text:span>#s',
			function ( $m ) use ( $struck ) {
				return preg_match( '#text:style-name="([^"]+)"#', $m[1], $n ) && isset( $struck[ $n[1] ] ) ? '~~' . $m[2] . '~~' : $m[2];
			},
			$b
		);
		$b = preg_replace( '#<text:s\b[^>]*/>#', ' ', $b );
		$b = preg_replace( '#<text:tab\b[^>]*/>#', ' ', $b );
		$b = preg_replace( '#</table:table-cell>#', "\t", $b );
		$b = preg_replace( '#<text:line-break\b[^>]*/>|</table:table-row>#', "\n", $b );
		$b = preg_replace( '#</text:p>|</text:h>#', "\n", $b );
		// Paragraph breaks inside a table cell would split the row: keep the row on one line.
		$b = preg_replace_callback(
			'#<table:table-cell\b[^>]*>(.*?)\t#s',
			function ( $m ) {
				return str_replace( "\n", ' ', $m[0] );
			},
			$b
		);
		$t = html_entity_decode( wp_strip_all_tags( $b ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
		$t = preg_replace( "/[ ]*\t[ ]*/", "\t", $t );
		return self::text_or_empty( trim( preg_replace( "/\n{3,}/", "\n\n", preg_replace( "/\t+\n/", "\n", $t ) ) ) );
	}

	/** RTF (WordPad, old order systems): text with paragraph and table breaks; \'hh bytes in the file's code page. */
	public static function rtf_text( $s ) {
		$s = (string) $s;
		if ( 0 !== strpos( ltrim( $s ), '{\\rtf' ) ) {
			return '';
		}
		$cp = preg_match( '/\\\\ansicpg(\d+)/', $s, $m ) ? 'Windows-' . $m[1] : 'Windows-1252';
		// Groups that hold no visible text: font and colour tables, pictures, \* destinations.
		foreach ( array( 'fonttbl', 'colortbl', 'stylesheet', 'info', 'pict', 'header', 'footer', '\\*' ) as $g ) {
			$q = '\\*' === $g ? '\\{\\\\\\*' : '\\{\\\\' . $g;
			while ( preg_match( '/' . $q . '/', $s, $mm, PREG_OFFSET_CAPTURE ) ) {
				$start = $mm[0][1];
				$depth = 0;
				$len   = strlen( $s );
				for ( $i = $start; $i < $len; $i++ ) {
					if ( '\\' === $s[ $i ] ) {
						$i++;
						continue;
					}
					if ( '{' === $s[ $i ] ) {
						$depth++;
					} elseif ( '}' === $s[ $i ] && 0 === --$depth ) {
						break;
					}
				}
				$s = substr( $s, 0, $start ) . substr( $s, $i + 1 );
			}
		}
		$out = preg_replace_callback(
			// \uN is followed by a stand-in for old readers (\'hh or ?): that stand-in is skipped.
			'/\\\\(\'([0-9a-fA-F]{2})|u(-?\d+) ?(?:\\\\\'[0-9a-fA-F]{2}|\?)?|([a-zA-Z]+)(-?\d+)? ?|([\\\\{}]))|[{}]|\r|\n/',
			function ( $m ) use ( $cp ) {
				if ( '{' === $m[0] || '}' === $m[0] || "\r" === $m[0] || "\n" === $m[0] ) {
					return '';
				}
				if ( isset( $m[6] ) && '' !== $m[6] ) {
					return $m[6];
				}
				if ( '' !== $m[2] ) {
					return self::convert( chr( hexdec( $m[2] ) ), $cp );
				}
				if ( '' !== $m[3] ) {
					$n = (int) $m[3];
					return mb_convert_encoding( pack( 'n', $n < 0 ? $n + 65536 : $n ), 'UTF-8', 'UTF-16BE' );
				}
				switch ( $m[4] ) {
					case 'par':
					case 'line':
					case 'row':
						return "\n";
					case 'cell':
					case 'tab':
						return "\t";
				}
				return '';
			},
			$s
		);
		return trim( preg_replace( "/\n{3,}/", "\n\n", preg_replace( "/\t+\n/", "\n", $out ) ) );
	}

	/**
	 * iPhone photos (HEIC/HEIF), TIFF scans and BMP -> JPEG, because the model reads only JPEG, PNG, GIF and WebP.
	 * First this server (Imagick, or GD for BMP); if it cannot, the OrderScribe service converts it and keeps nothing.
	 */
	private static function to_jpeg( $path, $ext ) {
		if ( class_exists( 'Imagick' ) ) {
			try {
				$im = new Imagick();
				$im->readImage( $path . '[0]' );
				$im->setImageFormat( 'jpeg' );
				$im->setImageCompressionQuality( 88 );
				// Over 2400 px the model gains nothing and the API refuses images over 5 MB.
				if ( $im->getImageWidth() > 2400 || $im->getImageHeight() > 2400 ) {
					$im->thumbnailImage( 2400, 2400, true );
				}
				$blob = $im->getImageBlob();
				$im->clear();
				if ( '' !== $blob ) {
					return self::photo( $blob );
				}
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- this Imagick lacks the format; the service below converts it.
			}
		}
		if ( 'bmp' === $ext && function_exists( 'imagecreatefrombmp' ) ) {
			$g = @imagecreatefrombmp( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a broken BMP only returns false.
			if ( $g ) {
				ob_start();
				imagejpeg( $g, null, 88 );
				$blob = ob_get_clean();
				imagedestroy( $g );
				return self::photo( $blob );
			}
		}
		$blob = Potoorder_Service::jpeg( $path );
		if ( is_wp_error( $blob ) ) {
			/* translators: 1: file extension, 2: reason from the service */
			return new WP_Error( 'potoorder_file', sprintf( __( 'The .%1$s photo could not be converted to JPEG: %2$s Ask the customer for a JPG or PDF.', 'orderscribe' ), $ext, $blob->get_error_message() ) );
		}
		return self::photo( $blob );
	}

	/**
	 * A converted photo (already upright) goes through the same preparation as a JPG: flattened when taken at an
	 * angle, straightened, made smaller. An iPhone photo of a page is the usual case of a sheet shot from the side.
	 */
	private static function photo( $blob ) {
		$fixed = Potoorder_Scan::available() ? Potoorder_Scan::image( $blob, false ) : null;
		$send  = null !== $fixed && ( strlen( $fixed ) < strlen( $blob ) || Potoorder_Scan::changed() ) ? $fixed : $blob;
		return array( 'kind' => 'image', 'media_type' => 'image/jpeg', 'data' => base64_encode( $send ), 'scan' => null !== $fixed ? Potoorder_Scan::summary( strlen( $blob ), strlen( $send ) ) : '', 'pages' => null !== $fixed ? Potoorder_Scan::pages() : array() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- API needs base64.
	}

	/** Old Excel 97-2003 (.xls): the OLE2 container, then its BIFF8 cell records. Same text form as xlsx(). */
	private static function xls( $path ) {
		$wb = self::ole_stream( (string) file_get_contents( $path ), array( 'workbook', 'book' ) );
		if ( is_wp_error( $wb ) ) {
			return $wb;
		}
		$len    = strlen( $wb );
		$sheets = array();
		$sst    = array();
		$fonts  = array();
		$xf     = array();
		$pos    = 0;
		$first  = true;
		// Workbook globals: sheet list, shared strings, fonts and cell styles (for struck-through cells).
		while ( $pos + 4 <= $len ) {
			$h    = unpack( 'vtype/vsize', substr( $wb, $pos, 4 ) );
			$data = (string) substr( $wb, $pos + 4, $h['size'] );
			$pos += 4 + $h['size'];
			if ( $first ) {
				$first = false;
				if ( 0x0809 !== $h['type'] || strlen( $data ) < 2 || 0x0600 !== unpack( 'v', $data )[1] ) {
					return new WP_Error( 'potoorder_file', __( 'This Excel file is from Excel 95 or older. Ask for .xlsx, .xls (97-2003) or CSV.', 'orderscribe' ) );
				}
				continue;
			}
			if ( 0x002F === $h['type'] ) {
				return new WP_Error( 'potoorder_file', __( 'The Excel file is password protected.', 'orderscribe' ) );
			}
			if ( 0x0085 === $h['type'] && strlen( $data ) >= 8 ) {
				$b        = unpack( 'Voffset/Cstate/Cdt/Ccch/Cflags', $data );
				$sheets[] = array( $b['offset'], self::biff_chars( $data, 8, $b['cch'], $b['flags'] & 1 ), 0 !== ( $b['state'] & 3 ), $b['dt'] );
			} elseif ( 0x00FC === $h['type'] ) {
				$chunks = array( $data );
				while ( $pos + 4 <= $len && 0x003C === unpack( 'v', substr( $wb, $pos, 2 ) )[1] ) {
					$c        = unpack( 'vtype/vsize', substr( $wb, $pos, 4 ) );
					$chunks[] = (string) substr( $wb, $pos + 4, $c['size'] );
					$pos     += 4 + $c['size'];
				}
				$sst = self::biff_sst( $chunks );
			} elseif ( 0x0031 === $h['type'] && strlen( $data ) >= 4 ) {
				$fonts[] = 0 !== ( unpack( 'v', substr( $data, 2, 2 ) )[1] & 0x0008 );
				// Font index 4 does not exist in BIFF: the fifth FONT record is index 5.
				if ( 4 === count( $fonts ) ) {
					$fonts[] = false;
				}
			} elseif ( 0x00E0 === $h['type'] && strlen( $data ) >= 2 ) {
				$xf[] = unpack( 'v', $data )[1];
			} elseif ( 0x000A === $h['type'] ) {
				break;
			}
		}
		$struck = array();
		foreach ( $xf as $i => $font ) {
			if ( ! empty( $fonts[ $font ] ) ) {
				$struck[ $i ] = true;
			}
		}
		$out = '';
		$n   = 0;
		foreach ( $sheets as $sh ) {
			if ( 0 !== $sh[3] || ++$n > 20 ) {
				continue; // Charts and macro sheets hold no order lines.
			}
			$rows = self::biff_sheet( $wb, $sh[0], $sst, $struck );
			if ( ! $rows ) {
				continue;
			}
			$out .= "### Sheet {$n}: {$sh[1]}" . ( $sh[2] ? ' (hidden)' : '' ) . "\n";
			ksort( $rows );
			foreach ( $rows as $cells ) {
				$line = array();
				for ( $i = 0, $max = max( array_keys( $cells ) ); $i <= $max; $i++ ) {
					$line[] = isset( $cells[ $i ] ) ? $cells[ $i ] : '';
				}
				$out .= implode( "\t", $line ) . "\n";
			}
		}
		if ( '' === trim( $out ) ) {
			return new WP_Error( 'potoorder_file', __( 'The spreadsheet is empty.', 'orderscribe' ) );
		}
		return array( 'kind' => 'text', 'text' => $out );
	}

	/** One worksheet's cells: [ row => [ col => text ] ]. */
	private static function biff_sheet( $wb, $pos, $sst, $struck ) {
		$len     = strlen( $wb );
		$rows    = array();
		$pending = null;
		$count   = 0;
		$depth   = 0;
		$put     = function ( $r, $c, $x, $v ) use ( &$rows, $struck ) {
			$v = (string) $v;
			if ( '' === trim( $v ) ) {
				return;
			}
			$rows[ $r ][ $c ] = isset( $struck[ $x ] ) ? '~~' . $v . '~~' : $v;
		};
		while ( $pos + 4 <= $len && ++$count < 2000000 ) {
			$h    = unpack( 'vtype/vsize', substr( $wb, $pos, 4 ) );
			$d    = (string) substr( $wb, $pos + 4, $h['size'] );
			$pos += 4 + $h['size'];
			$t    = $h['type'];
			// A chart drawn on the sheet is a nested BOF..EOF block; the sheet ends at its own EOF.
			if ( 0x0809 === $t ) {
				$depth++;
				continue;
			}
			if ( 0x000A === $t ) {
				if ( --$depth <= 0 ) {
					break;
				}
				continue;
			}
			if ( $depth > 1 ) {
				continue;
			}
			if ( strlen( $d ) < 6 && 0x0207 !== $t ) {
				continue;
			}
			if ( 0x00FD === $t && strlen( $d ) >= 10 ) { // LABELSST.
				$c = unpack( 'vr/vc/vx/Vi', $d );
				$put( $c['r'], $c['c'], $c['x'], isset( $sst[ $c['i'] ] ) ? $sst[ $c['i'] ] : '' );
			} elseif ( 0x0203 === $t && strlen( $d ) >= 14 ) { // NUMBER.
				$c = unpack( 'vr/vc/vx', $d );
				$put( $c['r'], $c['c'], $c['x'], self::biff_num( unpack( 'e', substr( $d, 6, 8 ) )[1] ) );
			} elseif ( 0x027E === $t && strlen( $d ) >= 10 ) { // RK.
				$c = unpack( 'vr/vc/vx/Vrk', $d );
				$put( $c['r'], $c['c'], $c['x'], self::biff_num( self::biff_rk( $c['rk'] ) ) );
			} elseif ( 0x00BD === $t ) { // MULRK: one row, several columns.
				$c = unpack( 'vr/vc', $d );
				for ( $i = 4, $col = $c['c']; $i + 6 <= strlen( $d ) - 2; $i += 6, $col++ ) {
					$m = unpack( 'vx/Vrk', substr( $d, $i, 6 ) );
					$put( $c['r'], $col, $m['x'], self::biff_num( self::biff_rk( $m['rk'] ) ) );
				}
			} elseif ( 0x0204 === $t && strlen( $d ) >= 9 ) { // LABEL.
				$c = unpack( 'vr/vc/vx/vcch/Cflags', $d );
				$put( $c['r'], $c['c'], $c['x'], self::biff_chars( $d, 9, $c['cch'], $c['flags'] & 1 ) );
			} elseif ( 0x0205 === $t && strlen( $d ) >= 8 ) { // BOOLERR.
				$c = unpack( 'vr/vc/vx/Cv/Ce', $d );
				$put( $c['r'], $c['c'], $c['x'], $c['e'] ? '#ERROR' : ( $c['v'] ? 'TRUE' : 'FALSE' ) );
			} elseif ( 0x0006 === $t && strlen( $d ) >= 14 ) { // FORMULA: only its last result.
				$c   = unpack( 'vr/vc/vx', $d );
				$res = substr( $d, 6, 8 );
				if ( "\xFF\xFF" === substr( $res, 6, 2 ) ) {
					$kind = ord( $res[0] );
					if ( 0 === $kind ) {
						$pending = $c;
					} elseif ( 1 === $kind ) {
						$put( $c['r'], $c['c'], $c['x'], ord( $res[2] ) ? 'TRUE' : 'FALSE' );
					}
				} else {
					$put( $c['r'], $c['c'], $c['x'], self::biff_num( unpack( 'e', $res )[1] ) );
				}
			} elseif ( 0x0207 === $t && $pending && strlen( $d ) >= 3 ) { // STRING: text result of the formula before it.
				$s = unpack( 'vcch/Cflags', $d );
				$put( $pending['r'], $pending['c'], $pending['x'], self::biff_chars( $d, 3, $s['cch'], $s['flags'] & 1 ) );
				$pending = null;
			}
		}
		return $rows;
	}

	/** Shared string table, which Excel splits over CONTINUE records, even in the middle of a string. */
	private static function biff_sst( $chunks ) {
		$out = array();
		$ci  = 0;
		$c   = $chunks[0];
		$p   = 8;
		$n   = strlen( $c ) >= 8 ? unpack( 'V', substr( $c, 4, 4 ) )[1] : 0;
		for ( $i = 0; $i < $n; $i++ ) {
			if ( $p + 3 > strlen( $c ) ) {
				if ( ++$ci >= count( $chunks ) ) {
					break;
				}
				$c = $chunks[ $ci ];
				$p = 0;
			}
			$cch   = unpack( 'v', substr( $c, $p, 2 ) )[1];
			$flags = ord( $c[ $p + 2 ] );
			$p    += 3;
			$runs  = 0;
			$ext   = 0;
			if ( $flags & 0x08 ) {
				$runs = unpack( 'v', substr( $c, $p, 2 ) )[1];
				$p   += 2;
			}
			if ( $flags & 0x04 ) {
				$ext = unpack( 'V', substr( $c, $p, 4 ) )[1];
				$p  += 4;
			}
			$wide = $flags & 1;
			$s    = '';
			$left = $cch;
			while ( $left > 0 ) {
				$size  = $wide ? 2 : 1;
				$take  = min( $left, intdiv( max( 0, strlen( $c ) - $p ), $size ) );
				$s    .= self::biff_chars( $c, $p, $take, $wide );
				$p    += $take * $size;
				$left -= $take;
				if ( $left > 0 ) {
					if ( ++$ci >= count( $chunks ) ) {
						break 2;
					}
					// A string that goes on in the next CONTINUE record starts there with its own 1-byte flag.
					$c    = $chunks[ $ci ];
					$wide = ord( $c[0] ) & 1;
					$p    = 1;
				}
			}
			$skip = $runs * 4 + $ext;
			while ( $skip > 0 ) {
				$avail = strlen( $c ) - $p;
				if ( $skip <= $avail ) {
					$p   += $skip;
					$skip = 0;
				} else {
					$skip -= $avail;
					if ( ++$ci >= count( $chunks ) ) {
						break 2;
					}
					$c = $chunks[ $ci ];
					$p = 0;
				}
			}
			$out[] = $s;
		}
		return $out;
	}

	/** $cch characters from $at: 2 bytes each (UTF-16LE) or 1 byte each (the low byte of the code point). */
	private static function biff_chars( $s, $at, $cch, $wide ) {
		$raw = (string) substr( $s, $at, $cch * ( $wide ? 2 : 1 ) );
		return self::convert( $raw, $wide ? 'UTF-16LE' : 'ISO-8859-1' );
	}

	/** RK: a compressed number; bit 0 = divided by 100, bit 1 = 30-bit integer, else the top 30 bits of a double. */
	private static function biff_rk( $rk ) {
		if ( $rk & 2 ) {
			$v = $rk >> 2;
			if ( $rk & 0x80000000 ) {
				$v -= 0x40000000;
			}
		} else {
			$v = unpack( 'e', pack( 'V', 0 ) . pack( 'V', $rk & 0xFFFFFFFC ) )[1];
		}
		return ( $rk & 1 ) ? $v / 100 : $v;
	}

	/** 12.0 -> "12", 0.1 -> "0.1": as Excel shows a number in General format. */
	private static function biff_num( $f ) {
		if ( is_float( $f ) && floor( $f ) === $f && abs( $f ) < 1e15 ) {
			return sprintf( '%.0f', $f );
		}
		return (string) ( is_float( $f ) ? round( $f, 10 ) : $f );
	}

	/** One stream (by name, lower case) from an OLE2 compound file: the container of .xls, .doc and .msg. */
	private static function ole_stream( $d, $names ) {
		$bad = new WP_Error( 'potoorder_file', __( 'File is not a valid Excel 97-2003 file.', 'orderscribe' ) );
		if ( strlen( $d ) < 512 || "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" !== substr( $d, 0, 8 ) ) {
			return $bad;
		}
		$sh = unpack( 'vsector/vmini', substr( $d, 0x1E, 4 ) );
		if ( ! in_array( $sh['sector'], array( 9, 12 ), true ) || 6 !== $sh['mini'] ) {
			return $bad;
		}
		$size = 1 << $sh['sector'];
		$f    = unpack( 'Vnfat/Vdir/Vtx/Vcutoff/Vminifat/Vnminifat/Vdifat/Vndifat', substr( $d, 0x2C, 32 ) );
		$sect = function ( $n ) use ( $d, $size ) {
			return (string) substr( $d, ( $n + 1 ) * $size, $size );
		};
		// FAT sector numbers: 109 in the header, the rest in a chain of DIFAT sectors.
		$ids  = array_values( unpack( 'V109', substr( $d, 0x4C, 436 ) ) );
		$next = $f['difat'];
		for ( $i = 0; $i < $f['ndifat'] && $next < 0xFFFFFFFA && $i < 10000; $i++ ) {
			$v    = array_values( unpack( 'V*', $sect( $next ) ) );
			$next = (int) array_pop( $v );
			$ids  = array_merge( $ids, $v );
		}
		$fat = '';
		foreach ( array_slice( $ids, 0, $f['nfat'] ) as $id ) {
			if ( $id < 0xFFFFFFFA ) {
				$fat .= $sect( $id );
			}
		}
		$fat   = '' === $fat ? array() : array_values( unpack( 'V*', $fat ) );
		$chain = function ( $start, $table, $read ) {
			$out  = '';
			$seen = array();
			for ( $n = $start; $n < 0xFFFFFFFA && isset( $table[ $n ] ) && ! isset( $seen[ $n ] ); $n = $table[ $n ] ) {
				$seen[ $n ] = true;
				$out       .= $read( $n );
			}
			return $out;
		};
		$dir  = $chain( $f['dir'], $fat, $sect );
		$root = null;
		for ( $o = 0; $o + 128 <= strlen( $dir ); $o += 128 ) {
			$e    = unpack( 'vnamelen/Ctype', substr( $dir, $o + 64, 3 ) );
			$at   = unpack( 'Vstart/Vsize', substr( $dir, $o + 116, 8 ) );
			$name = strtolower( self::convert( substr( $dir, $o, max( 0, min( 64, $e['namelen'] ) - 2 ) ), 'UTF-16LE' ) );
			if ( 5 === $e['type'] ) {
				$root = $at;
			}
			if ( 2 !== $e['type'] || ! in_array( $name, $names, true ) ) {
				continue;
			}
			if ( $at['size'] >= $f['cutoff'] || ! $root ) {
				return (string) substr( $chain( $at['start'], $fat, $sect ), 0, $at['size'] );
			}
			// Small streams live in 64-byte mini sectors inside the root entry's stream.
			$mini    = $chain( $root['start'], $fat, $sect );
			$minifat = $chain( $f['minifat'], $fat, $sect );
			$minifat = '' === $minifat ? array() : array_values( unpack( 'V*', $minifat ) );
			$read    = function ( $n ) use ( $mini ) {
				return (string) substr( $mini, $n * 64, 64 );
			};
			return (string) substr( $chain( $at['start'], $minifat, $read ), 0, $at['size'] );
		}
		return $bad;
	}

	private static function b64( $path ) {
		return base64_encode( file_get_contents( $path ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- API needs base64.
	}

	/**
	 * A text file in any common encoding -> UTF-8. Excel saves "Unicode text" as UTF-16 and plain CSV in the
	 * computer's own code page: Windows-1251 (Cyrillic), 1257 (Baltic), 1250 (Central Europe) or 1252 (Western).
	 */
	public static function utf8( $s ) {
		$s = (string) $s;
		if ( "\xFF\xFE" === substr( $s, 0, 2 ) || "\xFE\xFF" === substr( $s, 0, 2 ) ) {
			return self::convert( substr( $s, 2 ), "\xFF" === $s[0] ? 'UTF-16LE' : 'UTF-16BE' );
		}
		if ( "\xEF\xBB\xBF" === substr( $s, 0, 3 ) ) {
			$s = substr( $s, 3 );
		}
		if ( ! function_exists( 'mb_check_encoding' ) || mb_check_encoding( $s, 'UTF-8' ) ) {
			return $s;
		}
		return self::convert( $s, self::code_page( $s ) );
	}

	/** Which single-byte code page a non-UTF-8 text most likely uses. */
	public static function code_page( $s ) {
		$letters = preg_match_all( '/[A-Za-z]/', $s );
		$high    = preg_match_all( '/[\xC0-\xFF]/', $s );
		// Cyrillic text is almost all bytes C0-FF; Western and Baltic text is mostly plain a-z with a few accents.
		if ( $high > 20 && $high > $letters ) {
			return 'Windows-1251';
		}
		// S and Z with caron (Latvian, Lithuanian, Estonian) sit on bytes that Western text uses only for Icelandic letters.
		$caron  = preg_match_all( '/[\xD0\xDE\xF0\xFE]/', $s );
		$locale = strtolower( substr( (string) get_locale(), 0, 2 ) );
		if ( $caron || in_array( $locale, array( 'lv', 'lt', 'et' ), true ) ) {
			return 'Windows-1257';
		}
		if ( in_array( $locale, array( 'pl', 'cs', 'sk', 'hu', 'sl', 'hr', 'ro' ), true ) ) {
			return 'Windows-1250';
		}
		if ( in_array( $locale, array( 'ru', 'uk', 'be', 'bg', 'sr', 'mk' ), true ) && $high > $letters / 4 ) {
			return 'Windows-1251';
		}
		return 'Windows-1252';
	}

	private static function convert( $s, $from ) {
		// PHP 7.4 does not refuse a code page mbstring lacks (1257, 1250): it returns question marks. So it is asked first.
		if ( function_exists( 'mb_convert_encoding' ) && in_array( $from, mb_list_encodings(), true ) ) {
			try {
				$out = mb_convert_encoding( $s, 'UTF-8', $from );
				if ( false !== $out ) {
					return $out;
				}
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- unknown to mbstring, iconv below.
			}
		}
		if ( function_exists( 'iconv' ) ) {
			$out = @iconv( $from, 'UTF-8//IGNORE', $s ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- an unknown charset only returns false.
			if ( false !== $out ) {
				return $out;
			}
		}
		return $s;
	}

	private static function zip_part( $path, $part ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'potoorder_file', __( 'The PHP zip extension is missing on this server.', 'orderscribe' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'potoorder_file', __( 'File is not a valid Office file.', 'orderscribe' ) );
		}
		// A small Office file can unpack to gigabytes; refuse parts over 50 MB instead of running out of memory.
		$stat = $zip->statName( $part );
		if ( $stat && $stat['size'] > 52428800 ) {
			$zip->close();
			return new WP_Error( 'potoorder_file', __( 'The file unpacks to more than 50 MB and was not read.', 'orderscribe' ) );
		}
		$xml = $zip->getFromName( $part );
		$zip->close();
		return false === $xml ? '' : $xml;
	}

	private static function xml( $s ) {
		$prev = libxml_use_internal_errors( true );
		$x    = simplexml_load_string( $s, 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		return $x;
	}

	/** <strike/> that is switched on (a val of 0/false switches it off). */
	private static function struck( $node ) {
		if ( ! $node ) {
			return false;
		}
		foreach ( $node->xpath( './/*[local-name()="strike" or local-name()="dstrike"]' ) as $s ) {
			$v = '';
			foreach ( $s->attributes() as $k => $a ) {
				$v = 'val' === $k ? (string) $a : $v;
			}
			if ( ! in_array( strtolower( $v ), array( '0', 'false' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Sheet files in workbook order with their names: array of [ part, label ]. */
	private static function sheets( $path ) {
		$wb   = self::zip_part( $path, 'xl/workbook.xml' );
		$rels = self::zip_part( $path, 'xl/_rels/workbook.xml.rels' );
		$out  = array();
		if ( is_string( $wb ) && '' !== $wb && is_string( $rels ) && ( $w = self::xml( $wb ) ) && ( $r = self::xml( $rels ) ) ) {
			$target = array();
			foreach ( $r->xpath( '//*[local-name()="Relationship"]' ) as $rel ) {
				$target[ (string) $rel['Id'] ] = 'xl/' . ltrim( preg_replace( '#^/?xl/#', '', (string) $rel['Target'] ), '/' );
			}
			$n = 0;
			foreach ( $w->xpath( '//*[local-name()="sheet"]' ) as $s ) {
				$rid = '';
				foreach ( $s->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' ) as $k => $a ) {
					$rid = 'id' === $k ? (string) $a : $rid;
				}
				if ( isset( $target[ $rid ] ) ) {
					$n++;
					$out[] = array( $target[ $rid ], "Sheet {$n}: " . (string) $s['name'] . ( 'visible' !== (string) $s['state'] && '' !== (string) $s['state'] ? ' (hidden)' : '' ) );
				}
			}
		}
		if ( ! $out ) {
			for ( $n = 1; $n <= 20; $n++ ) {
				$out[] = array( "xl/worksheets/sheet{$n}.xml", "Sheet {$n}" );
			}
		}
		return array_slice( $out, 0, 20 );
	}

	/** All sheets as tab-separated text, one "### Sheet N: name" block per sheet; struck-through cells as ~~text~~. */
	private static function xlsx( $path ) {
		$shared_xml = self::zip_part( $path, 'xl/sharedStrings.xml' );
		if ( is_wp_error( $shared_xml ) ) {
			return $shared_xml;
		}
		$shared = array();
		if ( $shared_xml && ( $sx = self::xml( $shared_xml ) ) ) {
			foreach ( $sx->si as $si ) {
				$t    = '';
				$runs = $si->xpath( './*[local-name()="r"]' );
				$all  = (bool) $runs;
				foreach ( $si->xpath( './/*[local-name()="t"]' ) as $node ) {
					$t .= (string) $node;
				}
				foreach ( $runs as $run ) {
					if ( '' !== trim( (string) $run->t ) && ! self::struck( $run ) ) {
						$all = false;
					}
				}
				$shared[] = $all && '' !== trim( $t ) ? '~~' . $t . '~~' : $t;
			}
		}
		// Cell styles whose font is struck through.
		$struck_xf = array();
		$styles    = self::zip_part( $path, 'xl/styles.xml' );
		if ( is_string( $styles ) && '' !== $styles && ( $st = self::xml( $styles ) ) ) {
			$fonts = array();
			foreach ( $st->xpath( '//*[local-name()="fonts"]/*[local-name()="font"]' ) as $i => $font ) {
				$fonts[ $i ] = self::struck( $font );
			}
			foreach ( $st->xpath( '//*[local-name()="cellXfs"]/*[local-name()="xf"]' ) as $i => $xf ) {
				if ( ! empty( $fonts[ (int) $xf['fontId'] ] ) ) {
					$struck_xf[ $i ] = true;
				}
			}
		}
		$out = '';
		foreach ( self::sheets( $path ) as $sh ) {
			$sheet_xml = self::zip_part( $path, $sh[0] );
			if ( '' === $sheet_xml || is_wp_error( $sheet_xml ) ) {
				break;
			}
			$sheet = self::xml( $sheet_xml );
			if ( ! $sheet || ! isset( $sheet->sheetData ) ) {
				continue;
			}
			$out .= "### {$sh[1]}\n";
			foreach ( $sheet->sheetData->row as $row ) {
				$cells = array();
				foreach ( $row->c as $c ) {
					$type = (string) $c['t'];
					if ( 's' === $type ) {
						$v = isset( $shared[ (int) $c->v ] ) ? $shared[ (int) $c->v ] : '';
					} elseif ( 'inlineStr' === $type ) {
						$v = (string) $c->is->t;
					} else {
						$v = (string) $c->v;
					}
					if ( '' !== trim( $v ) && isset( $struck_xf[ (int) $c['s'] ] ) && 0 !== strpos( $v, '~~' ) ) {
						$v = '~~' . $v . '~~';
					}
					$cells[ self::col( (string) $c['r'] ) ] = $v;
				}
				if ( $cells ) {
					$line = array();
					for ( $i = 0, $max = max( array_keys( $cells ) ); $i <= $max; $i++ ) {
						$line[] = isset( $cells[ $i ] ) ? $cells[ $i ] : '';
					}
					$out .= implode( "\t", $line ) . "\n";
				}
			}
		}
		if ( '' === trim( $out ) ) {
			return new WP_Error( 'potoorder_file', __( 'The spreadsheet is empty.', 'orderscribe' ) );
		}
		return array( 'kind' => 'text', 'text' => $out );
	}

	/** "C12" -> 2 (zero-based column index). */
	private static function col( $ref ) {
		$letters = preg_replace( '/[^A-Z]/', '', strtoupper( $ref ) );
		$n       = 0;
		for ( $i = 0, $len = strlen( $letters ); $i < $len; $i++ ) {
			$n = $n * 26 + ( ord( $letters[ $i ] ) - 64 );
		}
		return max( 0, $n - 1 );
	}

	private static function docx( $path ) {
		$xml = self::zip_part( $path, 'word/document.xml' );
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}
		// Struck-through runs keep their text, marked ~~text~~ so a cancelled line is visible as cancelled.
		$xml  = preg_replace_callback(
			'#<w:r\b[^>]*>.*?</w:r>#s',
			function ( $r ) {
				if ( ! preg_match( '#<w:(d?strike)\b(?![^>]*w:val="(0|false)")[^>]*/?>#', $r[0] ) ) {
					return $r[0];
				}
				return preg_replace( '#(<w:t\b[^>]*>)(.*?)(</w:t>)#s', '$1~~$2~~$3', $r[0] );
			},
			$xml
		);
		$xml  = preg_replace( '#</w:p>|</w:tr>#', "\n", $xml );
		$xml  = preg_replace( '#</w:tc>#', "\t", $xml );
		$text = html_entity_decode( wp_strip_all_tags( $xml ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'potoorder_file', __( 'The document is empty.', 'orderscribe' ) );
		}
		return array( 'kind' => 'text', 'text' => $text );
	}
}
