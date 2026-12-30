<?php
defined( 'ABSPATH' ) || exit;

/**
 * Reads a purchase order with Claude (Messages API, structured outputs) and
 * returns its header and lines as an array that follows SCHEMA.
 *
 * Plain HTTP through wp_remote_post on purpose: WordPress plugins share one
 * PHP process, and a bundled SDK with its own dependencies can clash with
 * another plugin's copies.
 */
class Potoorder_Extractor {
	// Models that accept server-side refusal fallbacks in "default" mode.
	const FALLBACK_MODELS = array( 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5' );
	// A key that no longer works or money that ran out: shown on every admin page until a read works again.
	const PROBLEM = 'potoorder_api_error';
	// Answers worth trying again later: busy, overloaded, the server or the network failed.
	const RETRY_CODES = array( 408, 409, 425, 429, 500, 502, 503, 504, 529 );

	public static function schema() {
		$str = array( 'type' => array( 'string', 'null' ) );
		// The API allows at most 16 nullable fields per schema, so address fields use "" for unknown.
		$txt  = array( 'type' => 'string' );
		$addr = array(
			'type'                 => 'object',
			'properties'           => array(
				'company'   => $txt,
				'name'      => $txt,
				'email'     => $txt,
				'phone'     => $txt,
				'address_1' => $txt,
				'address_2' => $txt,
				'city'      => $txt,
				'state'     => $txt,
				'postcode'  => $txt,
				'country'   => $txt,
			),
			'required'             => array( 'company', 'name', 'email', 'phone', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ),
			'additionalProperties' => false,
		);
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'is_purchase_order' => array( 'type' => 'boolean' ),
				'po_number'         => $str,
				'order_date'        => $str,
				'currency'          => $str,
				'buyer'             => $addr,
				'ship_to'           => $addr,
				'notes'             => $str,
				'lines'             => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'sku'          => $str,
							'customer_sku' => $str,
							'description'    => array( 'type' => 'string' ),
							'description_en' => array( 'type' => 'string' ),
							'quantity'       => array( 'type' => 'number' ),
							'unit'           => $str,
							'unit_price'     => array( 'type' => array( 'number', 'null' ) ),
						),
						'required'             => array( 'sku', 'customer_sku', 'description', 'description_en', 'quantity', 'unit', 'unit_price' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'is_purchase_order', 'po_number', 'order_date', 'currency', 'buyer', 'ship_to', 'notes', 'lines' ),
			'additionalProperties' => false,
		);
	}

	private static function instructions( $email_context ) {
		$t = "You read a purchase order that a business customer sent to a wholesale supplier.\n"
			. "Return every ordered line exactly as written. Rules:\n"
			. "- sku: the SUPPLIER's item code if the document shows one (columns like 'Supplier SKU', 'Vendor item', 'Your ref'). Otherwise null.\n"
			. "- customer_sku: the BUYER's own item code (columns like 'Our item', 'Item #', 'Part no.'). Otherwise null.\n"
			. "- A barcode number (EAN, UPC, GTIN) is an item code too: put it in sku when the line has no supplier code, never only in the description.\n"
			. "- description: the product text as written, including size, colour or pack size.\n"
			. "- description_en: the same item in plain English shop words (translate, expand abbreviations such as 'lge' = large, 'cs' = case), keeping every size, colour and pack size.\n"
			. "- quantity: number of units ordered as a number. If quantity is given in cases or packs, keep that number and put the unit in 'unit'. If the buyer counts single pieces ('x 1000 cups'), keep that number and set unit to 'pcs'.\n"
			. "- Text between ~~ marks is struck through in the file: a struck-out line is cancelled (leave it out), a struck-out value is replaced by the value next to it.\n"
			. "- unit_price: price per unit as a number without currency symbols, or null if not shown.\n"
			. "- currency: the ISO 4217 code (EUR, GBP, USD) when the document shows the currency, otherwise null.\n"
			. "- Do not include subtotal, tax, shipping or discount rows as lines.\n"
			. "- buyer: who is ordering (bill-to). ship_to: delivery address, or the same as buyer if only one address is given.\n"
			. "- buyer and ship_to fields: an empty string when not shown.\n"
			. "- country: ISO 3166-1 alpha-2 code when you can tell, otherwise an empty string.\n"
			. "- po_number: this order's own number. In an email reply, numbers of earlier orders in the quoted text are not this order's number.\n"
			. "- order_date: YYYY-MM-DD when you can tell, otherwise null.\n"
			. "- is_purchase_order: false if this document is not an order (for example an invoice to us, a newsletter or a question). Then return an empty lines list.\n"
			. "Never invent values: unknown fields are null.";
		if ( $email_context ) {
			$t .= "\n\nThe email that carried the order:\n" . $email_context;
		}
		return $t;
	}

	/**
	 * @param array  $file          Output of Potoorder_File_Reader::read(), or null for an email body only.
	 * @param string $email_context Sender, subject and body text of the email (may be empty).
	 * @return array|WP_Error
	 */
	public static function extract( $file, $email_context = '' ) {
		// Lets tests and add-ons supply the result without an API call.
		$pre = apply_filters( 'potoorder_pre_extract', null, $file, $email_context );
		if ( null !== $pre ) {
			return $pre;
		}

		if ( ! Potoorder_Settings::ready() ) {
			return new WP_Error( 'potoorder_api', __( 'Connect the OrderScribe service in OrderScribe settings.', 'orderscribe' ) );
		}
		if ( $file && ! empty( $file['pages'] ) ) {
			return self::extract_pages( $file['pages'], $email_context );
		}

		self::$unsure = false;
		$mark         = $file && ! empty( $file['digital'] ) ? 'digital' : '';
		$content      = array();
		if ( $file && 'document' === $file['kind'] ) {
			$content[] = array( 'type' => 'document', 'source' => array( 'type' => 'base64', 'media_type' => $file['media_type'], 'data' => $file['data'] ) );
		} elseif ( $file && 'image' === $file['kind'] ) {
			$content[] = array( 'type' => 'image', 'source' => array( 'type' => 'base64', 'media_type' => $file['media_type'], 'data' => $file['data'] ) );
		} elseif ( $file && 'text' === $file['kind'] ) {
			$content[] = array( 'type' => 'text', 'text' => "Purchase order file contents:\n" . self::cap( $file['text'], 300000 ) );
		}
		$rules     = self::instructions( self::cap( $email_context, 100000 ) );
		$content[] = array( 'type' => 'text', 'text' => $rules );

		// A long order is read in parts, so it never fails for being long. On a scan or photo the model thinks
		// before it answers; on 300 lines that thinking alone used the whole 32 000-token answer (2026-11-13 test),
		// so a file is read PART_LINES lines at a time. Any answer cut off at the limit keeps its complete lines
		// and the rest is asked for in the next part.
		$file_read = self::has_file( $content );
		$done      = array();
		$whole     = null;
		for ( $part = 1; $part <= self::MAX_PARTS; $part++ ) {
			$content[ count( $content ) - 1 ]['text'] = $rules . self::part_rule( $done, $file_read );

			$po   = self::request( $content, self::schema(), $mark );
			$data = is_wp_error( $po ) ? $po->get_error_data() : null;
			$cut  = is_array( $data ) && isset( $data['partial'] );
			if ( is_wp_error( $po ) && ! $cut ) {
				return $po;
			}
			if ( ! $cut && ! isset( $po['lines'] ) ) {
				return new WP_Error( 'potoorder_api', __( 'The API answer did not contain an order.', 'orderscribe' ) );
			}
			$got = $cut ? self::salvage( $data['partial'] ) : array_values( (array) $po['lines'] );
			if ( $done && $got && self::same_line( end( $done ), $got[0] ) ) {
				array_shift( $got ); // the model started again at the last line it had already given
			}
			$done = array_merge( $done, $got );
			if ( $cut ) {
				if ( ! $got ) {
					return $po; // nothing new came back: stop instead of paying for the same part again
				}
				continue;
			}
			if ( ! $file_read || count( $got ) < self::PART_LINES || empty( $po['is_purchase_order'] ) ) {
				$whole = $po;
				break;
			}
		}
		if ( ! $whole ) {
			return new WP_Error( 'potoorder_api', __( 'The order is too long to read in one go. Split it into smaller files.', 'orderscribe' ) );
		}
		$whole['lines'] = $done;
		if ( self::$unsure && $done ) {
			$whole['doubt'] = __( 'This scan could only be read once, without a second look. Check every line against the original before creating the order.', 'orderscribe' );
		}
		return $whole;
	}

	// ---------- scans and photos: every page is read twice ----------

	/** Pages of one scan at most: about 12 minutes of reading. */
	const MAX_PAGES = 30;

	/** Set when the service read a file with the quick model although it needed the careful one. */
	private static $unsure = false;

	/** The purchase order being read: all its requests carry this, so the service counts one order, not every page. */
	private static $order = '';

	public static function set_order( $id ) {
		self::$order = preg_match( '/^[a-f0-9]{32}$/', (string) $id ) ? (string) $id : '';
	}

	/**
	 * A scan or photo, page by page. Each page is read twice from different pictures: the whole page, and its two
	 * overlapping halves. Only a page where both readings agree on every line is trusted; line by line is not enough
	 * (2026-12-17 test on 80 spoiled pages: 25 wrong lines of 2 280 were the same in both readings, none of them a
	 * code or quantity on a page that agreed completely). Any difference makes the whole order wait for a person.
	 *
	 * @param string[] $pages JPEG bytes, from Potoorder_Scan::pages()
	 */
	private static function extract_pages( array $pages, $email_context ) {
		$count = count( $pages );
		if ( $count > self::MAX_PAGES ) {
			/* translators: %d: number of pages */
			return new WP_Error( 'potoorder_api', sprintf( __( 'The scan has more than %d pages. Split it into smaller files.', 'orderscribe' ), self::MAX_PAGES ) );
		}
		$with_mail = self::instructions( self::cap( $email_context, 8000 ) );
		$plain     = self::instructions( '' );
		$whole     = null;
		$lines     = array();
		$checks    = array();
		$nothing   = 0;
		foreach ( $pages as $i => $jpeg ) {
			$rule = "\n\nIf the picture shows an order but it cannot be read, set is_purchase_order to true and return an empty lines list. Never guess a code or number you cannot see clearly.";
			if ( $count > 1 ) {
				$rule = sprintf( "\n\nThis picture is page %1\$d of %2\$d of one document. Return only the ordered lines on this page. Header fields that are not on it stay empty.", $i + 1, $count ) . $rule;
			}
			$a = self::look( $jpeg, ( $i ? $plain : $with_mail ) . $rule );
			if ( is_wp_error( $a ) ) {
				return $a;
			}
			$halves = Potoorder_Scan::halves( $jpeg );
			$res    = self::compare( $a['lines'], array() );
			// When most lines differ, one reading usually went wrong as a whole: the halves are read once more. A page
			// that is really blurred differs again.
			for ( $try = 1; $halves && $try <= 2; $try++ ) {
				$part = "\n\nThis picture is one part of a page that was cut across. Return only the ordered lines that are completely visible in it, also when the page heading is missing; it is part of a purchase order.";
				$help = "\nThe first line of this page, to show which column belongs to which field (do not return it unless it is in the picture): ";
				$keep = array_flip( array( 'sku', 'customer_sku', 'description', 'quantity', 'unit', 'unit_price' ) );
				$top  = self::look( $halves[0], $plain . $part . ( $try > 1 && $a['lines'] ? $help . wp_json_encode( array_intersect_key( $a['lines'][0], $keep ) ) : '' ) );
				if ( is_wp_error( $top ) ) {
					return $top;
				}
				// The lower half has no column headings: one line of the page shows which column is which.
				$like   = $a['lines'] ? $a['lines'][0] : ( $top['lines'] ? $top['lines'][0] : null );
				$bottom = self::look( $halves[1], $plain . $part . ( $like ? $help . wp_json_encode( array_intersect_key( $like, $keep ) ) : '' ) );
				if ( is_wp_error( $bottom ) ) {
					return $bottom;
				}
				$res = self::compare( $a['lines'], self::join( $top['lines'], $bottom['lines'] ) );
				if ( $res['differ'] <= 2 || $res['differ'] * 2 <= count( $res['lines'] ) ) {
					break;
				}
			}
			if ( $res['differ'] || ! empty( $a['cut'] ) || ! $halves ) {
				$checks[] = self::page_note( $i + 1, $count, $res );
			}
			$lines = array_merge( $lines, $res['lines'] );
			unset( $a['cut'] );
			if ( ! $whole ) {
				$whole = $a;
			} elseif ( empty( $whole['is_purchase_order'] ) && ! empty( $a['is_purchase_order'] ) && $res['lines'] ) {
				$whole = $a; // page 1 was a cover sheet
			} else {
				$whole = self::fill( $whole, $a );
			}
			// An invoice or a catalogue in the mailbox: two pages without a single ordered line are enough to know.
			$nothing = $lines ? 0 : $nothing + 1;
			if ( $nothing >= 2 && empty( $whole['is_purchase_order'] ) ) {
				break;
			}
		}
		$whole['lines'] = $lines;
		if ( $lines ) {
			$whole['is_purchase_order'] = true;
		}
		if ( $checks ) {
			$whole['doubt'] = __( 'Scans and photos are read twice, and the two readings did not agree.', 'orderscribe' ) . ' ' . implode( ' ', $checks ) . ' ' . __( 'Compare with the original before creating the order.', 'orderscribe' );
		}
		return $whole;
	}

	/** One reading of one picture: the order array with a clean lines list ('cut' when the answer was too long), or WP_Error. */
	private static function look( $jpeg, $rules ) {
		$po   = self::request(
			array(
				array( 'type' => 'image', 'source' => array( 'type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode( $jpeg ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- API needs base64.
				array( 'type' => 'text', 'text' => $rules ),
			),
			self::schema(),
			'view'
		);
		$data = is_wp_error( $po ) ? $po->get_error_data() : null;
		if ( is_array( $data ) && isset( $data['partial'] ) ) {
			return array( 'is_purchase_order' => true, 'lines' => self::salvage( $data['partial'] ), 'cut' => true );
		}
		if ( is_wp_error( $po ) ) {
			return $po;
		}
		$po['lines'] = isset( $po['lines'] ) ? array_values( array_filter( (array) $po['lines'], 'is_array' ) ) : array();
		return $po;
	}

	/** The item codes of a line, in one spelling; which column they came from does not matter. */
	private static function codes( array $l ) {
		$out = array();
		foreach ( array( 'sku', 'customer_sku' ) as $k ) {
			$c = isset( $l[ $k ] ) ? strtoupper( preg_replace( '/\s+/', '', (string) $l[ $k ] ) ) : '';
			if ( '' !== $c ) {
				$out[ $c ] = true;
			}
		}
		ksort( $out );
		return array_keys( $out );
	}

	/** The same product text: the same numbers in it, and nearly the same letters. */
	private static function same_text( $a, $b ) {
		preg_match_all( '/\d+/', (string) $a, $na );
		preg_match_all( '/\d+/', (string) $b, $nb );
		if ( $na[0] !== $nb[0] ) {
			return false;
		}
		$a = strtolower( preg_replace( '/[\s[:punct:]]+/', '', (string) $a ) );
		$b = strtolower( preg_replace( '/[\s[:punct:]]+/', '', (string) $b ) );
		similar_text( $a, $b, $pct );
		return $a === $b || $pct >= 85;
	}

	/** The same item in both readings (quantity and price may still differ). */
	private static function same_item( array $a, array $b ) {
		$ca = self::codes( $a );
		$cb = self::codes( $b );
		if ( $ca || $cb ) {
			return $ca == $cb; // phpcs:ignore Universal.Operators.StrictComparisons -- a code of digits only becomes an integer key
		}
		return self::same_text( isset( $a['description'] ) ? $a['description'] : '', isset( $b['description'] ) ? $b['description'] : '' );
	}

	/** What the two readings of one line disagree on: 'code', 'quantity', 'price', 'unit', or '' when they agree. */
	private static function difference( array $a, array $b ) {
		if ( ! self::same_item( $a, $b ) ) {
			return 'code';
		}
		if ( ! isset( $a['quantity'], $b['quantity'] ) || abs( (float) $a['quantity'] - (float) $b['quantity'] ) > 0.0001 ) {
			return 'quantity';
		}
		$pa = isset( $a['unit_price'] ) ? (float) $a['unit_price'] : null;
		$pb = isset( $b['unit_price'] ) ? (float) $b['unit_price'] : null;
		// A price only one picture shows as a price (its column heading is cut off in the other) is kept: it is compared
		// with the store's price anyway. Only a store that charges the buyer's price needs it seen twice.
		if ( ( null === $pa ) !== ( null === $pb ) ? 'po' === Potoorder_Settings::get( 'price_source' ) : ( null !== $pa && abs( $pa - $pb ) > 0.0005 ) ) {
			return 'price';
		}
		// A unit only one reading gives can come from a column heading the other picture does not show. Pieces, rolls and
		// units in another language are all single things: only a case, pack or box changes how many to send.
		$big = array( 'case', 'pack', 'box' );
		$ua  = isset( $a['unit'] ) ? Potoorder_Matcher::unit_kind( $a['unit'] ) : '';
		$ub  = isset( $b['unit'] ) ? Potoorder_Matcher::unit_kind( $b['unit'] ) : '';
		return '' !== $ua && '' !== $ub && $ua !== $ub && ( in_array( $ua, $big, true ) || in_array( $ub, $big, true ) ) ? 'unit' : '';
	}

	/** Lines of the two halves as one list: the lines both halves show (the overlap) are taken once. */
	private static function join( array $top, array $bottom ) {
		for ( $n = min( count( $top ), count( $bottom ) ); $n > 0; $n-- ) {
			$tail = array_slice( $top, -$n );
			$same = true;
			foreach ( $tail as $k => $l ) {
				if ( ! self::same_item( $l, $bottom[ $k ] ) ) {
					$same = false;
					break;
				}
			}
			if ( $same ) {
				return array_merge( $top, array_slice( $bottom, $n ) );
			}
		}
		return array_merge( $top, $bottom );
	}

	/**
	 * Two readings of one page. 'lines' is the list to show; a line the readings do not agree on carries 'second'
	 * (what the other reading says). 'differ' counts them, 'extra' are lines only the second reading has.
	 *
	 * @return array{lines:array,differ:int,extra:array}
	 */
	public static function compare( array $a, array $b ) {
		$show   = $a ? $a : $b;
		$other  = $a ? $b : array();
		$differ = $a ? 0 : count( $b );
		$extra  = array();
		if ( count( $show ) === count( $other ) ) {
			foreach ( $show as $i => $l ) {
				if ( '' !== self::difference( $l, $other[ $i ] ) ) {
					++$differ;
					$show[ $i ]['second'] = self::line_text( $other[ $i ] );
				} elseif ( ! isset( $l['unit_price'] ) && isset( $other[ $i ]['unit_price'] ) ) {
					$show[ $i ]['unit_price'] = $other[ $i ]['unit_price'];
				}
			}
		} elseif ( $a ) {
			$used = array();
			foreach ( $show as $i => $l ) {
				$hit = null;
				foreach ( $other as $k => $o ) {
					if ( ! isset( $used[ $k ] ) && self::same_item( $l, $o ) ) {
						$hit = $k;
						break;
					}
				}
				if ( null === $hit ) {
					++$differ;
					$show[ $i ]['second'] = '';
					continue;
				}
				$used[ $hit ] = true;
				if ( '' !== self::difference( $l, $other[ $hit ] ) ) {
					++$differ;
					$show[ $i ]['second'] = self::line_text( $other[ $hit ] );
				}
			}
			$extra   = array_values( array_diff_key( $other, $used ) );
			$differ += max( count( $extra ), $differ ? 0 : 1 );
		}
		return array( 'lines' => $show, 'differ' => $differ, 'extra' => $extra );
	}

	/** One line in words: "20 x SUP-G-299 C-35871 at 15.34". */
	private static function line_text( array $l ) {
		$codes = trim( ( isset( $l['sku'] ) ? $l['sku'] : '' ) . ' ' . ( isset( $l['customer_sku'] ) ? $l['customer_sku'] : '' ) );
		$name  = '' !== $codes ? $codes : ( isset( $l['description'] ) ? $l['description'] : '' );
		return trim( ( isset( $l['quantity'] ) ? $l['quantity'] : '?' ) . ' x ' . $name . ( isset( $l['unit_price'] ) ? ' @ ' . $l['unit_price'] : '' ) );
	}

	private static function page_note( $page, $count, array $res ) {
		$n = max( 1, $res['differ'] );
		/* translators: 1: page number, 2: number of lines */
		$t = $count > 1 ? sprintf( _n( 'Page %1$d: %2$d line differs.', 'Page %1$d: %2$d lines differ.', $n, 'orderscribe' ), $page, $n )
			/* translators: %d: number of lines */
			: sprintf( _n( '%d line differs.', '%d lines differ.', $n, 'orderscribe' ), $n );
		if ( $n > 3 && $n * 2 > count( $res['lines'] ) ) {
			$t .= ' ' . __( 'The picture is too unclear to trust: ask the customer for a sharper photo or the original file.', 'orderscribe' );
			return $t;
		}
		if ( $res['extra'] ) {
			/* translators: %s: order lines */
			$t .= ' ' . sprintf( __( 'Only the second reading has: %s.', 'orderscribe' ), implode( '; ', array_map( array( __CLASS__, 'line_text' ), array_slice( $res['extra'], 0, 5 ) ) ) );
		}
		return $t;
	}

	/** Header fields a first page left empty, from a later page. */
	private static function fill( array $to, array $from ) {
		foreach ( array( 'po_number', 'order_date', 'currency', 'notes' ) as $k ) {
			if ( empty( $to[ $k ] ) && ! empty( $from[ $k ] ) ) {
				$to[ $k ] = $from[ $k ];
			}
		}
		foreach ( array( 'buyer', 'ship_to' ) as $k ) {
			if ( empty( $to[ $k ] ) || ! array_filter( (array) $to[ $k ] ) ) {
				$to[ $k ] = isset( $from[ $k ] ) ? $from[ $k ] : array();
			}
		}
		return $to;
	}

	/** Lines asked for in one answer when the model reads a PDF or image itself. */
	const PART_LINES = 100;

	/** The part-reading rule added to the instructions ('' for a text order read in one answer). */
	private static function part_rule( array $done, $file_read ) {
		if ( ! $done ) {
			return $file_read ? "\n\nLong orders are read in parts: in this answer return at most the first " . self::PART_LINES . ' ordered lines. The rest is asked for in the next answer.' : '';
		}
		$last = end( $done );
		return "\n\n" . sprintf(
			"This order is read in parts. Ordered lines 1 to %1\$d are already read; line %1\$d is: %2\$s\nReturn the header fields again, and in lines only the next ordered lines, starting with line %3\$d, in document order%4\$s. If no ordered lines come after line %1\$d, return an empty lines list.",
			count( $done ),
			wp_json_encode( array_intersect_key( $last, array_flip( array( 'sku', 'customer_sku', 'description', 'quantity' ) ) ) ),
			count( $done ) + 1,
			$file_read ? ', at most ' . self::PART_LINES . ' of them' : ''
		);
	}

	/** Answers per order at most (a scan: about 1 000 lines). The service's input limit stops a bigger file first. */
	const MAX_PARTS = 10;

	/**
	 * The complete line objects of an answer that was cut off at the answer limit (the line being written is dropped).
	 *
	 * @param string $text the cut-off JSON answer
	 * @return array
	 */
	public static function salvage( $text ) {
		$text = (string) $text;
		if ( ! preg_match( '/"lines"\s*:\s*\[/', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out   = array();
		$depth = 0;
		$start = 0;
		$in    = false;
		$esc   = false;
		$n     = strlen( $text );
		for ( $i = $m[0][1] + strlen( $m[0][0] ); $i < $n; $i++ ) {
			$c = $text[ $i ];
			if ( $in ) {
				if ( $esc ) {
					$esc = false;
				} elseif ( '\\' === $c ) {
					$esc = true;
				} elseif ( '"' === $c ) {
					$in = false;
				}
				continue;
			}
			if ( '"' === $c ) {
				$in = true;
			} elseif ( '{' === $c ) {
				if ( 0 === $depth ) {
					$start = $i;
				}
				++$depth;
			} elseif ( '}' === $c ) {
				--$depth;
				if ( 0 === $depth ) {
					$line = json_decode( substr( $text, $start, $i - $start + 1 ), true );
					if ( is_array( $line ) ) {
						$out[] = $line;
					}
				}
			} elseif ( ']' === $c && 0 === $depth ) {
				break;
			}
		}
		return $out;
	}

	/** The same order line given twice (where one part ends and the next begins). */
	private static function same_line( $a, $b ) {
		foreach ( array( 'sku', 'customer_sku', 'description', 'quantity' ) as $k ) {
			if ( ( isset( $a[ $k ] ) ? $a[ $k ] : null ) != ( isset( $b[ $k ] ) ? $b[ $k ] : null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- 5 and 5.0 are the same quantity
				return false;
			}
		}
		return true;
	}

	/** True when the request carries a PDF or an image (the model must read the page itself). */
	private static function has_file( array $content ) {
		foreach ( $content as $block ) {
			if ( isset( $block['type'] ) && in_array( $block['type'], array( 'document', 'image' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Keeps a runaway text (a huge CSV or email) from becoming a very expensive request. */
	public static function cap( $text, $max ) {
		$text = (string) $text;
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * One Messages API call with a JSON schema answer, through the OrderScribe service.
	 * Errors carry data: status (HTTP code, if any) and retry (true when trying again later can work).
	 *
	 * @return array|WP_Error the decoded answer
	 */
	public static function request( array $content, array $schema, $mark = '' ) {
		list( $endpoint, $auth ) = Potoorder_Service::endpoint();
		$model                   = Potoorder_Settings::get( 'model' );
		$via                     = __( 'OrderScribe service', 'orderscribe' );
		$body                    = array(
			'model'         => $model,
			// About 300 text lines or 100 scanned lines per answer; longer orders are read in parts (extract()).
			'max_tokens'    => 32000,
			'output_config' => array(
				// A scan or photo read at low effort sometimes takes each quantity from the next row (3 of 7 reads
				// in a 2026-11-13 test, 0 of 5 at high). Text files, email bodies and product matching stay low.
				'effort' => self::has_file( $content ) ? 'high' : 'low',
				'format' => array( 'type' => 'json_schema', 'schema' => $schema ),
			),
			'messages'      => array( array( 'role' => 'user', 'content' => $content ) ),
		);
		$headers = array_merge(
			$auth,
			array(
				'anthropic-version' => '2023-06-01',
				'content-type'      => 'application/json',
				// For the service: what kind of file this is ('view' = one picture of a page read twice, 'digital' = a PDF
				// with real text), and which purchase order the request belongs to.
				'x-orderscribe-file' => $mark,
			)
		);
		if ( '' !== self::$order ) {
			$headers['x-orderscribe-order'] = self::$order;
		}
		if ( in_array( $model, self::FALLBACK_MODELS, true ) ) {
			$body['fallbacks']         = 'default';
			$headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
		}

		$res = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 600,
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $res ) ) {
			/* translators: %s: "OrderScribe service" */
			return new WP_Error( 'potoorder_api', sprintf( __( 'Could not reach the %s: ', 'orderscribe' ), $via ) . $res->get_error_message(), array( 'retry' => true ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( Potoorder_Service::active() ) {
			Potoorder_Service::forget_usage();
		}
		if ( 200 !== $code ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
			/* translators: %s: "OrderScribe service" */
			$msg     = sprintf( __( '%s error: ', 'orderscribe' ), $via ) . $msg;
			$account = in_array( $code, array( 401, 402, 403 ), true ) || false !== stripos( $msg, 'credit balance' );
			if ( $account ) {
				update_option( self::PROBLEM, array( 'message' => $msg, 'time' => time() ), false );
			}
			// A spent allowance or credit comes back (a licence key, a top-up, a new key): the email is read then.
			$retry = $account || in_array( $code, self::RETRY_CODES, true );
			return new WP_Error( 'potoorder_api', $msg, array( 'status' => $code, 'retry' => $retry ) );
		}
		self::clear_problem();
		if ( '1' === (string) wp_remote_retrieve_header( $res, 'x-orderscribe-unsure' ) ) {
			self::$unsure = true;
		}
		$stop = isset( $data['stop_reason'] ) ? $data['stop_reason'] : '';
		if ( 'refusal' === $stop ) {
			return new WP_Error( 'potoorder_api', __( 'The model declined to read this document.', 'orderscribe' ) );
		}
		if ( 'max_tokens' === $stop ) {
			// The cut-off answer goes along: extract() keeps its complete lines and asks for the rest.
			$cut = '';
			foreach ( (array) ( isset( $data['content'] ) ? $data['content'] : array() ) as $block ) {
				if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
					$cut .= $block['text'];
				}
			}
			return new WP_Error( 'potoorder_api', __( 'The order is too long to read in one go. Split it into smaller files.', 'orderscribe' ), array( 'partial' => $cut ) );
		}
		foreach ( (array) ( isset( $data['content'] ) ? $data['content'] : array() ) as $block ) {
			if ( isset( $block['type'] ) && 'text' === $block['type'] ) {
				$out = json_decode( $block['text'], true );
				if ( is_array( $out ) ) {
					return $out;
				}
			}
		}
		return new WP_Error( 'potoorder_api', __( 'The API answer was empty.', 'orderscribe' ) );
	}

	/** The last account problem (wrong key, no credit, allowance used up), or ''. */
	public static function problem() {
		$p = get_option( self::PROBLEM );
		return is_array( $p ) && ! empty( $p['message'] ) ? (string) $p['message'] : '';
	}

	public static function clear_problem() {
		if ( false !== get_option( self::PROBLEM ) ) {
			delete_option( self::PROBLEM );
		}
	}

	/** True when an error from request() or extract() can go away by itself, so the email is kept for later. */
	public static function retriable( $error ) {
		$d = is_wp_error( $error ) ? $error->get_error_data() : null;
		return is_array( $d ) && ! empty( $d['retry'] );
	}
}
