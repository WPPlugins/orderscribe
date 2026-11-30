<?php
/**
 * Scanned pages and photos: straightened and made smaller before the model reads them.
 *
 * Why: on a page tilted ~6 degrees the model took item codes from the next row (2026-11-13 test, 22 of 25
 * lines on that page), and a long scan passed the service's 8 MB file limit. A scan PDF that is only JPEG
 * pictures (most office scanners) is rebuilt from its own pictures, each turned straight and kept to at most
 * MAX_EDGE pixels, about what the model looks at anyway. Anything else (text PDFs, other picture formats,
 * no GD) is sent as it is.
 *
 * @package OrderScribe
 */

defined( 'ABSPATH' ) || exit;

class Potoorder_Scan {

	/** Longest page side in pixels after the rebuild. */
	const MAX_EDGE = 1600;

	/** JPEG quality of the rebuilt pages. */
	const QUALITY = 75;

	/** Tilt that is turned back: smaller is left alone, larger is not a tilt but a sideways page. */
	const MIN_TILT = 0.3;
	const MAX_TILT = 12.0;

	/** A photographed page must cover at least this share of the photo to be cut out and flattened. */
	const MIN_PAGE = 0.2;

	/**
	 * What the last pdf() or image() call did, page by page: tilt turned back (degrees), whether a page photographed
	 * at an angle was flattened, the phone's own turn (EXIF). 'why' says why a file was sent as it came.
	 *
	 * @var array{pages:array,why:string}
	 */
	private static $done = array( 'pages' => array(), 'why' => '' );

	/** True when this server can turn pictures (PHP GD). */
	public static function available() {
		return function_exists( 'imagecreatefromstring' ) && function_exists( 'imagerotate' ) && function_exists( 'imagejpeg' );
	}

	/** True when the last call changed how a page lies (turned, straightened or flattened), not only its size. */
	public static function changed() {
		foreach ( self::$done['pages'] as $p ) {
			if ( $p['tilt'] || $p['flat'] || $p['turn'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One line for the shop owner about what was done to the scan or photo before reading, or '' when nothing was.
	 *
	 * @param int $mb_in  bytes received
	 * @param int $mb_out bytes sent
	 */
	public static function summary( $bytes_in, $bytes_out ) {
		$pages = self::$done['pages'];
		if ( ! $pages ) {
			if ( '' === self::$done['why'] ) {
				return '';
			}
			/* translators: %s: reason */
			return sprintf( __( 'Scan sent as received (%s).', 'orderscribe' ), self::$done['why'] );
		}
		$tilted = 0;
		$most   = 0.0;
		$flat   = 0;
		$turned = 0;
		foreach ( $pages as $p ) {
			if ( $p['tilt'] ) {
				++$tilted;
				$most = max( $most, abs( $p['tilt'] ) );
			}
			$flat   += $p['flat'] ? 1 : 0;
			$turned += $p['turn'] ? 1 : 0;
		}
		$parts = array();
		/* translators: %d: number of pages */
		$parts[] = sprintf( _n( '%d page', '%d pages', count( $pages ), 'orderscribe' ), count( $pages ) );
		if ( $flat ) {
			/* translators: %d: number of pages */
			$parts[] = sprintf( _n( 'photographed at an angle, flattened: %d', 'photographed at an angle, flattened: %d', $flat, 'orderscribe' ), $flat );
		}
		if ( $tilted ) {
			/* translators: 1: number of pages, 2: largest tilt in degrees */
			$parts[] = sprintf( __( 'tilt straightened: %1$d (up to %2$s°)', 'orderscribe' ), $tilted, number_format( $most, 1 ) );
		}
		if ( $turned ) {
			/* translators: %d: number of pages */
			$parts[] = sprintf( __( 'turned upright from the phone setting: %d', 'orderscribe' ), $turned );
		}
		if ( ! $flat && ! $tilted && ! $turned ) {
			$parts[] = __( 'already straight', 'orderscribe' );
		}
		$parts[] = number_format( $bytes_in / 1048576, 1 ) . ' MB -> ' . number_format( $bytes_out / 1048576, 1 ) . ' MB';
		/* translators: %s: list of what was done */
		return sprintf( __( 'Scan prepared for reading: %s.', 'orderscribe' ), implode( '; ', $parts ) );
	}

	private static function why( $why ) {
		self::$done['why'] = $why;
		return null;
	}

	/**
	 * A scan PDF rebuilt from its straightened pictures, or null when the PDF is not a plain picture scan.
	 *
	 * @param string $pdf the PDF file
	 * @return string|null
	 */
	public static function pdf( $pdf ) {
		self::$done = array( 'pages' => array(), 'why' => '' );
		if ( ! self::available() ) {
			return self::why( __( 'this server has no PHP GD', 'orderscribe' ) );
		}
		if ( 0 !== strpos( $pdf, '%PDF' ) ) {
			return self::why( __( 'not a PDF', 'orderscribe' ) );
		}
		// Text, fonts, compressed object lists or encryption: not a plain picture scan, or not readable here.
		if ( false !== strpos( $pdf, '/Font' ) ) {
			return self::why( __( 'the PDF has text, it is read as it is', 'orderscribe' ) );
		}
		foreach ( array( '/ObjStm', '/Encrypt', '/XRefStm' ) as $no ) {
			if ( false !== strpos( $pdf, $no ) ) {
				return self::why( __( 'this PDF layout cannot be rebuilt here', 'orderscribe' ) );
			}
		}
		$objects = self::objects( $pdf );
		if ( ! preg_match_all( '/\/Root\s+(\d+)\s+0\s+R/', $pdf, $roots ) ) {
			return self::why( __( 'this PDF layout cannot be rebuilt here', 'orderscribe' ) );
		}
		$catalog = self::dict( $objects, (int) end( $roots[1] ) );
		if ( null === $catalog || ! preg_match( '/\/Pages\s+(\d+)\s+0\s+R/', $catalog, $m ) ) {
			return self::why( __( 'this PDF layout cannot be rebuilt here', 'orderscribe' ) );
		}
		$pages = array();
		if ( ! self::page_list( $objects, (int) $m[1], $pages, 0 ) || ! $pages || count( $pages ) > 300 ) {
			return self::why( __( 'this PDF layout cannot be rebuilt here', 'orderscribe' ) );
		}
		$jpegs = array();
		foreach ( $pages as $page ) {
			$jpeg = self::page_jpeg( $objects, $page );
			if ( null === $jpeg ) {
				return self::why( __( 'a page is not a single JPEG picture', 'orderscribe' ) );
			}
			$jpegs[] = $jpeg;
		}
		$out = array();
		foreach ( $jpegs as $i => $jpeg ) {
			$fixed = self::straighten( $jpeg['data'], $jpeg['rotate'] );
			if ( null === $fixed ) {
				self::$done['pages'] = array();
				return self::why( __( 'a page picture cannot be opened here', 'orderscribe' ) );
			}
			$out[] = $fixed;
		}
		return self::build( $out );
	}

	/**
	 * A photo or picture made upright, flattened when the page was photographed at an angle, straightened and made
	 * smaller, as JPEG bytes, or null when it cannot be done here.
	 *
	 * @param string $bytes JPEG, PNG or WebP file
	 * @param bool   $exif  false for a picture this plugin or the service already converted (already upright)
	 * @return string|null
	 */
	public static function image( $bytes, $exif = true ) {
		self::$done = array( 'pages' => array(), 'why' => '' );
		if ( ! self::available() ) {
			return self::why( __( 'this server has no PHP GD', 'orderscribe' ) );
		}
		$fixed = self::straighten( $bytes, 0, $exif ? self::exif_turn( $bytes ) : 0 );
		return $fixed ? $fixed['data'] : self::why( __( 'the picture cannot be opened here', 'orderscribe' ) );
	}

	/**
	 * The EXIF orientation of a JPEG (1-8; 1 = as stored), read by hand because the PHP exif extension is often
	 * missing. A phone stores a portrait photo lying on its side and sets this tag; GD ignores it, so without it
	 * the page would be sent sideways.
	 */
	public static function exif_turn( $jpeg ) {
		if ( "\xFF\xD8" !== substr( $jpeg, 0, 2 ) ) {
			return 1;
		}
		$at  = 2;
		$len = strlen( $jpeg );
		while ( $at + 4 <= $len && "\xFF" === $jpeg[ $at ] ) {
			$marker = ord( $jpeg[ $at + 1 ] );
			$size   = unpack( 'n', substr( $jpeg, $at + 2, 2 ) )[1];
			if ( 0xDA === $marker || $size < 2 ) {
				break; // picture data starts: no more headers
			}
			if ( 0xE1 === $marker && "Exif\0\0" === substr( $jpeg, $at + 4, 6 ) ) {
				$tiff = substr( $jpeg, $at + 10, $size - 8 );
				$le   = 'II' === substr( $tiff, 0, 2 );
				$u16  = function ( $o ) use ( $tiff, $le ) {
					return strlen( $tiff ) >= $o + 2 ? unpack( $le ? 'v' : 'n', substr( $tiff, $o, 2 ) )[1] : 0;
				};
				$ifd  = strlen( $tiff ) >= 8 ? unpack( $le ? 'V' : 'N', substr( $tiff, 4, 4 ) )[1] : 0;
				$n    = $u16( $ifd );
				for ( $i = 0; $i < $n && $i < 200; $i++ ) {
					$e = $ifd + 2 + $i * 12;
					if ( 0x0112 === $u16( $e ) ) {
						$o = $u16( $e + 8 );
						return $o >= 1 && $o <= 8 ? $o : 1;
					}
				}
				return 1;
			}
			$at += 2 + $size;
		}
		return 1;
	}

	/** Every "n 0 obj ... endobj" of the file, by number (the last one wins, as in an updated PDF). */
	private static function objects( $pdf ) {
		$objects = array();
		$at      = 0;
		while ( preg_match( '/(\d+)\s+(\d+)\s+obj\b/', $pdf, $m, PREG_OFFSET_CAPTURE, $at ) ) {
			$start = $m[0][1] + strlen( $m[0][0] );
			$num   = (int) $m[1][0];
			$body  = self::object_body( $pdf, $start );
			if ( null === $body ) {
				break;
			}
			$objects[ $num ] = $body['text'];
			$at              = $body['end'];
		}
		return $objects;
	}

	/** One object's text: the dictionary, and the raw stream bytes cut by /Length (so a stream may hold any bytes). */
	private static function object_body( $pdf, $start ) {
		$s = strpos( $pdf, 'stream', $start );
		$e = strpos( $pdf, 'endobj', $start );
		if ( false === $e ) {
			return null;
		}
		if ( false === $s || $s > $e ) {
			return array( 'text' => substr( $pdf, $start, $e - $start ), 'end' => $e + 6 );
		}
		$dict = substr( $pdf, $start, $s - $start );
		$len  = null;
		if ( preg_match( '/\/Length\s+(\d+)(\s+\d+\s+R)?/', $dict, $l ) && empty( $l[2] ) ) {
			$len = (int) $l[1];
		}
		$data_at = $s + 6;
		if ( "\r" === substr( $pdf, $data_at, 1 ) ) {
			++$data_at;
		}
		if ( "\n" === substr( $pdf, $data_at, 1 ) ) {
			++$data_at;
		}
		if ( null === $len ) { // indirect /Length: the stream ends at "endstream"
			$end = strpos( $pdf, 'endstream', $data_at );
			if ( false === $end ) {
				return null;
			}
			$len = $end - $data_at;
		}
		$after = strpos( $pdf, 'endobj', $data_at + $len );
		if ( false === $after ) {
			return null;
		}
		return array( 'text' => $dict . "\0STREAM\0" . substr( $pdf, $data_at, $len ), 'end' => $after + 6 );
	}

	/** The dictionary part of an object (without its stream). */
	private static function dict( array $objects, $num ) {
		if ( ! isset( $objects[ $num ] ) ) {
			return null;
		}
		$p = strpos( $objects[ $num ], "\0STREAM\0" );
		return false === $p ? $objects[ $num ] : substr( $objects[ $num ], 0, $p );
	}

	/** Page objects in reading order, walking /Kids. Inherited /Rotate is passed down. */
	private static function page_list( array $objects, $num, array &$pages, $rotate, $depth = 0 ) {
		$d = self::dict( $objects, $num );
		if ( null === $d || $depth > 20 ) {
			return false;
		}
		if ( preg_match( '/\/Rotate\s+(-?\d+)/', $d, $r ) ) {
			$rotate = (int) $r[1];
		}
		if ( preg_match( '/\/Type\s*\/Pages\b/', $d ) ) {
			if ( ! preg_match( '/\/Kids\s*\[([^\]]*)\]/', $d, $k ) || ! preg_match_all( '/(\d+)\s+0\s+R/', $k[1], $kids ) ) {
				return false;
			}
			foreach ( $kids[1] as $kid ) {
				if ( ! self::page_list( $objects, (int) $kid, $pages, $rotate, $depth + 1 ) ) {
					return false;
				}
			}
			return true;
		}
		if ( ! preg_match( '/\/Type\s*\/Page\b/', $d ) ) {
			return false;
		}
		$pages[] = array( 'dict' => $d, 'rotate' => $rotate );
		return true;
	}

	/** The one JPEG picture a scanned page shows, or null when the page holds anything else. */
	private static function page_jpeg( array $objects, array $page ) {
		$res = $page['dict'];
		if ( preg_match( '/\/Resources\s+(\d+)\s+0\s+R/', $res, $r ) ) {
			$res = (string) self::dict( $objects, (int) $r[1] );
		}
		if ( ! preg_match( '/\/XObject\s*(<<.*?>>|(\d+)\s+0\s+R)/s', $res, $x ) ) {
			return null;
		}
		$xobj = empty( $x[2] ) ? $x[1] : (string) self::dict( $objects, (int) $x[2] );
		if ( ! preg_match_all( '/\/[^\s\/<>\[\]]+\s+(\d+)\s+0\s+R/', $xobj, $refs ) || 1 !== count( $refs[1] ) ) {
			return null;
		}
		$num = (int) $refs[1][0];
		$d   = self::dict( $objects, $num );
		if ( null === $d || ! preg_match( '/\/Subtype\s*\/Image/', $d ) || ! preg_match( '/\/Filter\s*(\[\s*)?\/DCTDecode\s*\]?/', $d ) ) {
			return null;
		}
		if ( preg_match( '/\/(SMask|Mask|Decode)\b/', $d ) || preg_match( '/\/DeviceCMYK/', $d ) ) {
			return null;
		}
		$p = strpos( $objects[ $num ], "\0STREAM\0" );
		if ( false === $p ) {
			return null;
		}
		return array( 'data' => substr( $objects[ $num ], $p + 8 ), 'rotate' => $page['rotate'] );
	}

	/**
	 * Picture -> upright, straight, at most MAX_EDGE pixels, JPEG. Null when GD cannot read it.
	 *
	 * @return array{data:string,w:int,h:int}|null
	 */
	private static function straighten( $bytes, $rotate, $orientation = 1 ) {
		$im = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- an unreadable picture only returns false.
		if ( ! $im ) {
			return null;
		}
		if ( ! imageistruecolor( $im ) ) {
			imagepalettetotruecolor( $im );
		}
		// The phone's EXIF orientation: 2-8 mirror and/or turn the stored picture to how it was held.
		if ( in_array( $orientation, array( 2, 7 ), true ) ) {
			imageflip( $im, IMG_FLIP_HORIZONTAL );
		} elseif ( in_array( $orientation, array( 4, 5 ), true ) ) {
			imageflip( $im, IMG_FLIP_VERTICAL );
		}
		$turn = array( 3 => 180, 5 => -90, 6 => -90, 7 => -90, 8 => 90 );
		if ( isset( $turn[ $orientation ] ) ) {
			$im = imagerotate( $im, $turn[ $orientation ], 0xFFFFFF );
		}
		$rotate = ( ( $rotate % 360 ) + 360 ) % 360;
		if ( $rotate ) { // the page's own /Rotate (clockwise) is applied, so the model gets the page as printed
			$im = imagerotate( $im, -$rotate, 0xFFFFFF );
		}
		$w    = imagesx( $im );
		$h    = imagesy( $im );
		$full = $im;
		$k    = 1.0;
		if ( max( $w, $h ) > self::MAX_EDGE ) {
			$k  = self::MAX_EDGE / max( $w, $h );
			$im = imagescale( $im, max( 1, (int) round( $w * $k ) ), max( 1, (int) round( $h * $k ) ), IMG_BICUBIC );
		}
		// A page photographed from the side is a trapezoid on a darker desk: cut it out and make it a rectangle.
		// The corners are found on the small copy; the page is taken from the full photo, because the sheet is
		// only part of the frame and its far rows are small (measured: from the small copy B and E read as H).
		$flat    = false;
		$corners = self::page_corners( $im );
		if ( $corners ) {
			foreach ( $corners as $j => $p ) {
				$corners[ $j ] = array( $p[0] / $k, $p[1] / $k );
			}
			$flat_im = self::flatten( $full, $corners );
			if ( $flat_im ) {
				$im   = $flat_im;
				$flat = true;
			}
		}
		if ( $full !== $im ) {
			imagedestroy( $full );
		}
		unset( $full );
		$tilt = self::tilt( $im );
		if ( abs( $tilt ) >= self::MIN_TILT ) {
			$im = imagerotate( $im, $tilt, 0xFFFFFF );
		} else {
			$tilt = 0.0;
		}
		ob_start();
		imagejpeg( $im, null, self::QUALITY );
		$data = (string) ob_get_clean();
		self::$done['pages'][] = array( 'tilt' => $tilt, 'flat' => $flat, 'turn' => $orientation > 1 );
		return array( 'data' => $data, 'w' => imagesx( $im ), 'h' => imagesy( $im ) );
	}

	/**
	 * The four corners of a page photographed on a darker or coloured surface, in picture pixels (top-left,
	 * top-right, bottom-right, bottom-left), or null when there is no such page to cut out: a flatbed scan, a
	 * page that fills the photo, a page on a white desk, or a shape that is not a four-cornered sheet.
	 *
	 * Paper is light and grey, a desk is darker or coloured, so each point gets "lightness minus colour"; the
	 * picture is split in two at the best threshold (Otsu); the largest light region is the page. Its outline's
	 * convex hull gives the four corners that enclose the most area.
	 */
	public static function page_corners( $im ) {
		$w  = imagesx( $im );
		$h  = imagesy( $im );
		$k  = min( 1, 360 / max( $w, $h ) );
		$sw = max( 1, (int) round( $w * $k ) );
		$sh = max( 1, (int) round( $h * $k ) );
		$sm = imagescale( $im, $sw, $sh, IMG_BILINEAR_FIXED );
		if ( ! $sm || $sw < 40 || $sh < 40 ) {
			return null;
		}
		$n    = $sw * $sh;
		$val  = array_fill( 0, $n, 0 );
		$hist = array_fill( 0, 256, 0 );
		$i    = 0;
		for ( $y = 0; $y < $sh; $y++ ) {
			for ( $x = 0; $x < $sw; $x++ ) {
				$c = imagecolorat( $sm, $x, $y );
				$r = ( $c >> 16 ) & 255;
				$g = ( $c >> 8 ) & 255;
				$b = $c & 255;
				$v = (int) ( ( $r * 299 + $g * 587 + $b * 114 ) / 1000 - 0.8 * ( max( $r, $g, $b ) - min( $r, $g, $b ) ) );
				$v = $v < 0 ? 0 : $v;
				$val[ $i++ ] = $v;
				++$hist[ $v ];
			}
		}
		// Otsu: the threshold that best splits the picture into a light and a dark group.
		$total = 0;
		foreach ( $hist as $v => $c ) {
			$total += $v * $c;
		}
		$best = -1.0;
		$cut  = 0;
		$wb   = 0;
		$sb   = 0;
		$m0   = 0.0;
		$m1   = 0.0;
		for ( $t = 0; $t < 255; $t++ ) {
			$wb += $hist[ $t ];
			if ( 0 === $wb ) {
				continue;
			}
			$wf = $n - $wb;
			if ( 0 === $wf ) {
				break;
			}
			$sb  += $t * $hist[ $t ];
			$mb   = $sb / $wb;
			$mf   = ( $total - $sb ) / $wf;
			$var  = $wb * $wf * ( $mb - $mf ) * ( $mb - $mf );
			if ( $var > $best ) {
				$best = $var;
				$cut  = $t;
				$m0   = $mb;
				$m1   = $mf;
			}
		}
		if ( $m1 - $m0 < 45 ) {
			return null; // page and surface look alike: nothing to cut out
		}
		// Largest light region, four neighbours.
		$seen = array_fill( 0, $n, false );
		$top  = array();
		for ( $s = 0; $s < $n; $s++ ) {
			if ( $seen[ $s ] || $val[ $s ] <= $cut ) {
				continue;
			}
			$seen[ $s ] = true;
			$stack      = array( $s );
			$region     = array();
			while ( $stack ) {
				$p        = array_pop( $stack );
				$region[] = $p;
				$px       = $p % $sw;
				foreach ( array( $px > 0 ? $p - 1 : -1, $px < $sw - 1 ? $p + 1 : -1, $p - $sw, $p + $sw ) as $q ) {
					if ( $q >= 0 && $q < $n && ! $seen[ $q ] && $val[ $q ] > $cut ) {
						$seen[ $q ] = true;
						$stack[]    = $q;
					}
				}
			}
			if ( count( $region ) > count( $top ) ) {
				$top = $region;
			}
		}
		if ( count( $top ) < self::MIN_PAGE * $n ) {
			return null;
		}
		// Outline: the leftmost and rightmost point of the region on each row; then its convex hull.
		$lo = array();
		$hi = array();
		foreach ( $top as $p ) {
			$y = intdiv( $p, $sw );
			$x = $p % $sw;
			if ( ! isset( $lo[ $y ] ) || $x < $lo[ $y ] ) {
				$lo[ $y ] = $x;
			}
			if ( ! isset( $hi[ $y ] ) || $x > $hi[ $y ] ) {
				$hi[ $y ] = $x;
			}
		}
		$pts = array();
		foreach ( $lo as $y => $x ) {
			$pts[] = array( $x, $y );
			$pts[] = array( $hi[ $y ] + 1, $y );
			$pts[] = array( $x, $y + 1 );
			$pts[] = array( $hi[ $y ] + 1, $y + 1 );
		}
		$hull = self::hull( $pts );
		$hn   = count( $hull );
		if ( $hn < 4 ) {
			return null;
		}
		if ( $hn > 120 ) { // an even sample keeps the search below quick; a page's hull is far smaller anyway
			$keep = array();
			for ( $j = 0.0; $j < $hn; $j += $hn / 120 ) {
				$keep[] = $hull[ (int) $j ];
			}
			$hull = $keep;
			$hn   = count( $hull );
		}
		$area = function ( $a, $b, $c ) {
			return abs( ( $b[0] - $a[0] ) * ( $c[1] - $a[1] ) - ( $c[0] - $a[0] ) * ( $b[1] - $a[1] ) ) / 2;
		};
		// The four hull points that enclose the most: for each diagonal i-k, the farthest point on each side.
		$quad = null;
		$most = 0;
		for ( $a = 0; $a < $hn; $a++ ) {
			for ( $c = $a + 2; $c < $hn; $c++ ) {
				$b1 = 0;
				$bi = -1;
				for ( $b = $a + 1; $b < $c; $b++ ) {
					$t = $area( $hull[ $a ], $hull[ $b ], $hull[ $c ] );
					if ( $t > $b1 ) {
						$b1 = $t;
						$bi = $b;
					}
				}
				$d1 = 0;
				$di = -1;
				for ( $d = $c + 1; $d < $hn + $a; $d++ ) {
					$t = $area( $hull[ $a ], $hull[ $c ], $hull[ $d % $hn ] );
					if ( $t > $d1 ) {
						$d1 = $t;
						$di = $d % $hn;
					}
				}
				if ( $bi >= 0 && $di >= 0 && $b1 + $d1 > $most ) {
					$most = $b1 + $d1;
					$quad = array( $hull[ $a ], $hull[ $bi ], $hull[ $c ], $hull[ $di ] );
				}
			}
		}
		if ( ! $quad ) {
			return null;
		}
		$hull_area = 0;
		for ( $j = 1; $j < $hn - 1; $j++ ) {
			$hull_area += $area( $hull[0], $hull[ $j ], $hull[ $j + 1 ] );
		}
		// A sheet of paper is four-cornered: its hull is almost all quadrilateral, and the light region fills it.
		if ( $most < 0.95 * $hull_area || count( $top ) < 0.6 * $hull_area || $most < self::MIN_PAGE * $n ) {
			return null;
		}
		// Order: top-left has the smallest x+y, then clockwise around the centre.
		$cx = ( $quad[0][0] + $quad[1][0] + $quad[2][0] + $quad[3][0] ) / 4;
		$cy = ( $quad[0][1] + $quad[1][1] + $quad[2][1] + $quad[3][1] ) / 4;
		usort(
			$quad,
			function ( $p, $q ) use ( $cx, $cy ) {
				return atan2( $p[1] - $cy, $p[0] - $cx ) <=> atan2( $q[1] - $cy, $q[0] - $cx );
			}
		);
		$first = 0;
		foreach ( $quad as $j => $p ) {
			if ( $p[0] + $p[1] < $quad[ $first ][0] + $quad[ $first ][1] ) {
				$first = $j;
			}
		}
		$quad = array_merge( array_slice( $quad, $first ), array_slice( $quad, 0, $first ) );
		// Every corner near 90 degrees: a sheet seen from the side, not a triangle or a sliver.
		for ( $j = 0; $j < 4; $j++ ) {
			$p   = $quad[ ( $j + 3 ) % 4 ];
			$q   = $quad[ $j ];
			$r   = $quad[ ( $j + 1 ) % 4 ];
			$v1  = array( $p[0] - $q[0], $p[1] - $q[1] );
			$v2  = array( $r[0] - $q[0], $r[1] - $q[1] );
			$len = sqrt( ( $v1[0] ** 2 + $v1[1] ** 2 ) * ( $v2[0] ** 2 + $v2[1] ** 2 ) );
			$ang = $len > 0 ? rad2deg( acos( max( -1, min( 1, ( $v1[0] * $v2[0] + $v1[1] * $v2[1] ) / $len ) ) ) ) : 0;
			if ( $ang < 50 || $ang > 130 ) {
				return null;
			}
		}
		// A page that already fills the picture square-on needs no cutting (the tilt step still runs).
		$frame = array( array( 0, 0 ), array( $sw, 0 ), array( $sw, $sh ), array( 0, $sh ) );
		$off   = 0;
		foreach ( $quad as $j => $p ) {
			$off = max( $off, abs( $p[0] - $frame[ $j ][0] ) / $sw, abs( $p[1] - $frame[ $j ][1] ) / $sh );
		}
		if ( $off < 0.025 ) {
			return null;
		}
		$out = array();
		foreach ( $quad as $p ) {
			$out[] = array( min( $w, max( 0, $p[0] / $k ) ), min( $h, max( 0, $p[1] / $k ) ) );
		}
		return $out;
	}

	/** Convex hull of points (monotone chain), in order around it. */
	private static function hull( array $pts ) {
		usort(
			$pts,
			function ( $a, $b ) {
				return $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0];
			}
		);
		$cross = function ( $o, $a, $b ) {
			return ( $a[0] - $o[0] ) * ( $b[1] - $o[1] ) - ( $a[1] - $o[1] ) * ( $b[0] - $o[0] );
		};
		$lower = array();
		foreach ( $pts as $p ) {
			while ( count( $lower ) >= 2 && $cross( $lower[ count( $lower ) - 2 ], $lower[ count( $lower ) - 1 ], $p ) <= 0 ) {
				array_pop( $lower );
			}
			$lower[] = $p;
		}
		$upper = array();
		foreach ( array_reverse( $pts ) as $p ) {
			while ( count( $upper ) >= 2 && $cross( $upper[ count( $upper ) - 2 ], $upper[ count( $upper ) - 1 ], $p ) <= 0 ) {
				array_pop( $upper );
			}
			$upper[] = $p;
		}
		array_pop( $lower );
		array_pop( $upper );
		return array_merge( $lower, $upper );
	}

	/**
	 * The page inside four corners (top-left, top-right, bottom-right, bottom-left) as a straight rectangle:
	 * each point of the result is looked up through the perspective map (homography) and blended from the four
	 * nearest picture points. Size: the longer of each pair of opposite sides, at most MAX_EDGE.
	 */
	private static function flatten( $im, array $q ) {
		$len = function ( $a, $b ) {
			return sqrt( ( $a[0] - $b[0] ) ** 2 + ( $a[1] - $b[1] ) ** 2 );
		};
		$ow = max( $len( $q[0], $q[1] ), $len( $q[3], $q[2] ) );
		$oh = max( $len( $q[0], $q[3] ), $len( $q[1], $q[2] ) );
		// Seen from a steep angle the far half is squeezed, so the sides understate the page height. The true
		// width:height follows from the four corners and a camera centred on the photo (Zhang & He 2007).
		$ratio = self::true_ratio( $q, imagesx( $im ) / 2, imagesy( $im ) / 2 );
		if ( $ratio ) {
			$oh = $ow / $ratio;
		}
		$s  = min( 1, self::MAX_EDGE / max( $ow, $oh ) );
		$ow = max( 1, (int) round( $ow * $s ) );
		$oh = max( 1, (int) round( $oh * $s ) );
		$m  = self::homography( array( array( 0, 0 ), array( $ow, 0 ), array( $ow, $oh ), array( 0, $oh ) ), $q );
		if ( ! $m ) {
			return null;
		}
		$out = imagecreatetruecolor( $ow, $oh );
		$w1  = imagesx( $im ) - 1;
		$h1  = imagesy( $im ) - 1;
		list( $a, $b, $c, $d, $e, $f, $g, $hh ) = $m;
		for ( $v = 0; $v < $oh; $v++ ) {
			$vv = $v + 0.5;
			$nx = $b * $vv + $c + $a * 0.5;
			$ny = $e * $vv + $f + $d * 0.5;
			$nz = $hh * $vv + 1 + $g * 0.5;
			for ( $u = 0; $u < $ow; $u++ ) {
				$x  = $nx / $nz - 0.5;
				$y  = $ny / $nz - 0.5;
				$nx += $a;
				$ny += $d;
				$nz += $g;
				$x0 = (int) floor( $x );
				$y0 = (int) floor( $y );
				if ( $x0 < 0 || $y0 < 0 || $x0 >= $w1 || $y0 >= $h1 ) {
					$x0 = max( 0, min( $w1, (int) round( $x ) ) );
					$y0 = max( 0, min( $h1, (int) round( $y ) ) );
					imagesetpixel( $out, $u, $v, imagecolorat( $im, $x0, $y0 ) );
					continue;
				}
				$fx  = $x - $x0;
				$fy  = $y - $y0;
				$p00 = imagecolorat( $im, $x0, $y0 );
				$p10 = imagecolorat( $im, $x0 + 1, $y0 );
				$p01 = imagecolorat( $im, $x0, $y0 + 1 );
				$p11 = imagecolorat( $im, $x0 + 1, $y0 + 1 );
				$w00 = ( 1 - $fx ) * ( 1 - $fy );
				$w10 = $fx * ( 1 - $fy );
				$w01 = ( 1 - $fx ) * $fy;
				$w11 = $fx * $fy;
				$r   = (int) ( ( ( $p00 >> 16 ) & 255 ) * $w00 + ( ( $p10 >> 16 ) & 255 ) * $w10 + ( ( $p01 >> 16 ) & 255 ) * $w01 + ( ( $p11 >> 16 ) & 255 ) * $w11 + 0.5 );
				$gg  = (int) ( ( ( $p00 >> 8 ) & 255 ) * $w00 + ( ( $p10 >> 8 ) & 255 ) * $w10 + ( ( $p01 >> 8 ) & 255 ) * $w01 + ( ( $p11 >> 8 ) & 255 ) * $w11 + 0.5 );
				$bb  = (int) ( ( $p00 & 255 ) * $w00 + ( $p10 & 255 ) * $w10 + ( $p01 & 255 ) * $w01 + ( $p11 & 255 ) * $w11 + 0.5 );
				imagesetpixel( $out, $u, $v, ( $r << 16 ) | ( $gg << 8 ) | $bb );
			}
		}
		return $out;
	}

	/**
	 * Width:height of the real sheet behind four photographed corners (top-left, top-right, bottom-right,
	 * bottom-left), from the camera's focal length worked out of the corners themselves; null when the corners
	 * are almost a parallelogram (no depth to measure) or the result is not believable.
	 */
	public static function true_ratio( array $q, $cx, $cy ) {
		$m1 = array( $q[0][0] - $cx, $q[0][1] - $cy, 1.0 ); // top-left
		$m2 = array( $q[1][0] - $cx, $q[1][1] - $cy, 1.0 ); // top-right
		$m3 = array( $q[3][0] - $cx, $q[3][1] - $cy, 1.0 ); // bottom-left
		$m4 = array( $q[2][0] - $cx, $q[2][1] - $cy, 1.0 ); // bottom-right
		$cross = function ( $a, $b ) {
			return array( $a[1] * $b[2] - $a[2] * $b[1], $a[2] * $b[0] - $a[0] * $b[2], $a[0] * $b[1] - $a[1] * $b[0] );
		};
		$dot = function ( $a, $b ) {
			return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
		};
		$d2 = $dot( $cross( $m2, $m4 ), $m3 );
		$d3 = $dot( $cross( $m3, $m4 ), $m2 );
		if ( abs( $d2 ) < 1e-9 || abs( $d3 ) < 1e-9 ) {
			return null;
		}
		$k2 = $dot( $cross( $m1, $m4 ), $m3 ) / $d2;
		$k3 = $dot( $cross( $m1, $m4 ), $m2 ) / $d3;
		$n2 = array( $k2 * $m2[0] - $m1[0], $k2 * $m2[1] - $m1[1], $k2 - 1 );
		$n3 = array( $k3 * $m3[0] - $m1[0], $k3 * $m3[1] - $m1[1], $k3 - 1 );
		$diag = 2 * sqrt( $cx * $cx + $cy * $cy );
		// Both pairs of sides parallel: seen square-on, the side lengths are already right.
		if ( abs( $k2 - 1 ) < 0.01 && abs( $k3 - 1 ) < 0.01 ) {
			return null;
		}
		// Focal length from the corners. When one pair of sides stays parallel (phone tilted straight back, the
		// usual shot) the corners cannot give it; then a phone main camera's is used: 24-28 mm full-frame
		// equivalent = about 0.6 of the photo diagonal.
		// A side pair only slightly converging gives a focal length that is mostly noise of the corner search.
		$f2 = abs( $k2 - 1 ) > 0.08 && abs( $k3 - 1 ) > 0.08 ? -( $n2[0] * $n3[0] + $n2[1] * $n3[1] ) / ( $n2[2] * $n3[2] ) : 0;
		if ( $f2 < ( 0.4 * $diag ) ** 2 || $f2 > ( 2.0 * $diag ) ** 2 ) {
			$f2 = ( 0.6 * $diag ) ** 2;
		}
		$a = ( $n2[0] ** 2 + $n2[1] ** 2 ) / $f2 + $n2[2] ** 2;
		$b = ( $n3[0] ** 2 + $n3[1] ** 2 ) / $f2 + $n3[2] ** 2;
		if ( $a <= 0 || $b <= 0 ) {
			return null;
		}
		$r = sqrt( $a / $b );
		return $r > 0.25 && $r < 4 ? $r : null;
	}

	/**
	 * The 8 numbers of the perspective map that sends each of four points $from to the matching point of $to:
	 * x = (a u + b v + c) / (g u + h v + 1), y = (d u + e v + f) / (g u + h v + 1). Null when the points are degenerate.
	 */
	private static function homography( array $from, array $to ) {
		$rows = array();
		for ( $i = 0; $i < 4; $i++ ) {
			list( $u, $v ) = $from[ $i ];
			list( $x, $y ) = $to[ $i ];
			$rows[] = array( $u, $v, 1, 0, 0, 0, -$u * $x, -$v * $x, $x );
			$rows[] = array( 0, 0, 0, $u, $v, 1, -$u * $y, -$v * $y, $y );
		}
		for ( $col = 0; $col < 8; $col++ ) { // Gaussian elimination with the largest pivot
			$piv = $col;
			for ( $r = $col + 1; $r < 8; $r++ ) {
				if ( abs( $rows[ $r ][ $col ] ) > abs( $rows[ $piv ][ $col ] ) ) {
					$piv = $r;
				}
			}
			if ( abs( $rows[ $piv ][ $col ] ) < 1e-9 ) {
				return null;
			}
			$tmp          = $rows[ $col ];
			$rows[ $col ] = $rows[ $piv ];
			$rows[ $piv ] = $tmp;
			for ( $r = 0; $r < 8; $r++ ) {
				if ( $r === $col ) {
					continue;
				}
				$k = $rows[ $r ][ $col ] / $rows[ $col ][ $col ];
				for ( $j = $col; $j < 9; $j++ ) {
					$rows[ $r ][ $j ] -= $k * $rows[ $col ][ $j ];
				}
			}
		}
		$m = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$m[] = $rows[ $i ][8] / $rows[ $i ][ $i ];
		}
		return $m;
	}

	/**
	 * Degrees to turn the picture (counter-clockwise, as imagerotate() takes them) so its text lines are level.
	 * Dark points of a small copy are projected at each angle; level lines give the sharpest row histogram.
	 */
	public static function tilt( $im ) {
		$w     = imagesx( $im );
		$h     = imagesy( $im );
		$k     = min( 1, 700 / max( $w, $h ) );
		$sw    = max( 1, (int) round( $w * $k ) );
		$sh    = max( 1, (int) round( $h * $k ) );
		$small = imagescale( $im, $sw, $sh, IMG_BILINEAR_FIXED );
		if ( ! $small ) {
			return 0.0;
		}
		$lum = array();
		$sum = 0;
		for ( $y = 0; $y < $sh; $y++ ) {
			for ( $x = 0; $x < $sw; $x++ ) {
				$c         = imagecolorat( $small, $x, $y );
				$l         = ( ( ( $c >> 16 ) & 255 ) * 299 + ( ( $c >> 8 ) & 255 ) * 587 + ( $c & 255 ) * 114 ) / 1000;
				$lum[]     = $l;
				$sum      += $l;
			}
		}
		$cut = $sum / count( $lum ) - 60; // ink is well darker than the page around it
		$px  = array();
		$py  = array();
		foreach ( $lum as $i => $l ) {
			if ( $l < $cut ) {
				$px[] = $i % $sw - $sw / 2;
				$py[] = intdiv( $i, $sw ) - $sh / 2;
			}
		}
		$n = count( $px );
		if ( $n < 200 ) {
			return 0.0; // nearly empty page: nothing to measure
		}
		if ( $n > 30000 ) { // even sample keeps it fast
			$step = $n / 30000;
			$sx   = array();
			$sy   = array();
			for ( $i = 0.0; $i < $n; $i += $step ) {
				$sx[] = $px[ (int) $i ];
				$sy[] = $py[ (int) $i ];
			}
			$px = $sx;
			$py = $sy;
		}
		$score = function ( $deg ) use ( $px, $py ) {
			$a    = deg2rad( $deg );
			$s    = sin( $a );
			$c    = cos( $a );
			$bins = array();
			foreach ( $px as $i => $x ) {
				$b          = (int) round( $py[ $i ] * $c + $x * $s );
				$bins[ $b ] = ( isset( $bins[ $b ] ) ? $bins[ $b ] : 0 ) + 1;
			}
			$e = 0;
			foreach ( $bins as $v ) {
				$e += $v * $v;
			}
			return $e;
		};
		$best  = 0.0;
		$top   = $score( 0.0 );
		$level = $top;
		for ( $d = -self::MAX_TILT; $d <= self::MAX_TILT; $d += 0.5 ) {
			$e = $score( $d );
			if ( $e > $top ) {
				$top  = $e;
				$best = $d;
			}
		}
		for ( $d = $best - 0.4; $d <= $best + 0.4; $d += 0.1 ) {
			$e = $score( $d );
			if ( $e > $top ) {
				$top  = $e;
				$best = $d;
			}
		}
		// Turn only when level lines are clearly sharper than the picture as it is.
		return $top > $level * 1.05 ? -round( $best, 1 ) : 0.0;
	}

	/** A PDF of one JPEG per page. */
	private static function build( array $pages ) {
		$objs   = array();
		$kids   = array();
		$n      = count( $pages );
		$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		foreach ( $pages as $i => $p ) {
			$page  = 3 + $i * 3;
			$img   = $page + 1;
			$cont  = $page + 2;
			$pw    = 595.0;
			$ph    = round( $pw * $p['h'] / max( 1, $p['w'] ), 2 );
			$draw  = sprintf( 'q %.2F 0 0 %.2F 0 0 cm /Im0 Do Q', $pw, $ph );
			$kids[] = $page . ' 0 R';
			$objs[ $page ] = sprintf( '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /XObject << /Im0 %d 0 R >> >> /Contents %d 0 R >>', $pw, $ph, $img, $cont );
			$objs[ $img ]  = array( sprintf( '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>', $p['w'], $p['h'], strlen( $p['data'] ) ), $p['data'] );
			$objs[ $cont ] = array( '<< /Length ' . strlen( $draw ) . ' >>', $draw );
		}
		$objs[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $n . ' >>';
		ksort( $objs );
		$out  = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$xref = array();
		foreach ( $objs as $num => $o ) {
			$xref[ $num ] = strlen( $out );
			$out         .= $num . " 0 obj\n" . ( is_array( $o ) ? $o[0] . "\nstream\n" . $o[1] . "\nendstream" : $o ) . "\nendobj\n";
		}
		$at   = strlen( $out );
		$size = max( array_keys( $objs ) ) + 1;
		$out .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
		for ( $i = 1; $i < $size; $i++ ) {
			$out .= sprintf( "%010d 00000 n \n", isset( $xref[ $i ] ) ? $xref[ $i ] : 0 );
		}
		return $out . "trailer\n<< /Size " . $size . " /Root 1 0 R >>\nstartxref\n" . $at . "\n%%EOF\n";
	}
}
