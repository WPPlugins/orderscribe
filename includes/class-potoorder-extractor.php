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
	const ENDPOINT = 'https://api.anthropic.com/v1/messages';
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
			return new WP_Error( 'potoorder_api', __( 'Connect the OrderScribe service or add your Anthropic API key in OrderScribe settings.', 'orderscribe' ) );
		}

		$content = array();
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

			$po   = self::request( $content, self::schema() );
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
		return $whole;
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
	 * One Messages API call with a JSON schema answer, to Anthropic or through the OrderScribe service.
	 * Errors carry data: status (HTTP code, if any) and retry (true when trying again later can work).
	 *
	 * @return array|WP_Error the decoded answer
	 */
	public static function request( array $content, array $schema ) {
		if ( 'wp' === Potoorder_Settings::get( 'mode' ) ) {
			return self::request_wp( $content, $schema );
		}
		list( $endpoint, $auth ) = Potoorder_Service::endpoint();
		$model                   = Potoorder_Settings::get( 'model' );
		$via                     = Potoorder_Service::active() ? __( 'OrderScribe service', 'orderscribe' ) : __( 'Anthropic API', 'orderscribe' );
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
			)
		);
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
			/* translators: %s: "Anthropic API" or "OrderScribe service" */
			return new WP_Error( 'potoorder_api', sprintf( __( 'Could not reach the %s: ', 'orderscribe' ), $via ) . $res->get_error_message(), array( 'retry' => true ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( Potoorder_Service::active() ) {
			Potoorder_Service::forget_usage();
		}
		if ( 200 !== $code ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
			/* translators: %s: "Anthropic API" or "OrderScribe service" */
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

	/**
	 * The same call through the WordPress AI Client (WordPress 7.0+): the site owner picks the provider and
	 * keeps its key in Settings > Connectors. Same content blocks and JSON schema as request().
	 *
	 * @return array|WP_Error the decoded answer
	 */
	private static function request_wp( array $content, array $schema ) {
		$via = __( 'WordPress AI', 'orderscribe' );
		if ( ! Potoorder_Settings::wp_ai() ) {
			return new WP_Error( 'potoorder_api', __( 'This WordPress has no AI Client (it needs WordPress 7.0 or later). Choose another way to read orders in OrderScribe settings.', 'orderscribe' ) );
		}
		$prompt = wp_ai_client_prompt();
		foreach ( $content as $block ) {
			if ( 'text' === $block['type'] ) {
				$prompt->with_text( $block['text'] );
			} else {
				$prompt->with_file( 'data:' . $block['source']['media_type'] . ';base64,' . $block['source']['data'], $block['source']['media_type'] );
			}
		}
		$prompt->using_max_tokens( 32000 );
		$prompt->as_json_response( $schema );
		if ( ! $prompt->is_supported_for_text_generation() ) {
			$msg = __( 'No AI provider in Settings > Connectors can read this purchase order. Set one up there (for example Anthropic), or choose another way to read orders in OrderScribe settings.', 'orderscribe' );
			update_option( self::PROBLEM, array( 'message' => $msg, 'time' => time() ), false );
			// Comes back once a provider is set up: the email is read then.
			return new WP_Error( 'potoorder_api', $msg, array( 'retry' => true ) );
		}
		$text = $prompt->generate_text();
		if ( is_wp_error( $text ) ) {
			/* translators: %s: "WordPress AI" */
			return new WP_Error( 'potoorder_api', sprintf( __( '%s error: ', 'orderscribe' ), $via ) . $text->get_error_message(), array( 'retry' => true ) );
		}
		self::clear_problem();
		$out = json_decode( (string) $text, true );
		return is_array( $out ) ? $out : new WP_Error( 'potoorder_api', __( 'The API answer was empty.', 'orderscribe' ) );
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
