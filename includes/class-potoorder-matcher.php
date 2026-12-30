<?php
defined( 'ABSPATH' ) || exit;

/**
 * Finds the store product for each purchase-order line.
 * Order of trust: exact SKU -> remembered alias -> SKU without spaces/dashes -> every word of a product name
 * (the buyer's own item code counts only when the product name agrees: their numbering is not the shop's)
 * -> Claude picks from the catalog (understands synonyms, other languages, cases vs packs and counts in pieces).
 * Every pick then passes plain checks that do not depend on the model: size, colour, price, pack size.
 */
class Potoorder_Matcher {
	private static $catalog = null;
	// Word statistics for candidates(), built once per request from the catalog.
	private static $df  = null;
	private static $sw  = array();
	private static $avg = 1;
	// The customer of the order being matched: the price check uses the price this customer pays.
	private static $customer = 0;

	// A catalog this small is sent whole to the model; a bigger one is cut to the closest names per line.
	const FULL_CATALOG = 400;
	const PER_LINE     = 30;

	const COLOURS = array( 'white', 'black', 'blue', 'red', 'green', 'yellow', 'clear', 'brown', 'grey', 'silver', 'gold', 'pink', 'orange', 'purple', 'natural' );

	// Problems that make a product the wrong item (never pre-filled) and problems that only need a person to look.
	const HARD = array( 'size', 'colour', 'fit' );

	public static function norm( $s ) {
		$s = remove_accents( strtolower( (string) $s ) );
		$s = preg_replace( '/[^a-z0-9]+/', ' ', $s );
		// "5 Litre" and "5L" are the same size.
		$s = preg_replace( '/\b(litres?|liters?|ltrs?)\b/', 'l', $s );
		// "10 mm" and "10mm" are the same size.
		$s = preg_replace( '/\b(\d+)\s+(mm|cm|m|km|mg|g|kg|ml|cl|l|in|ft|oz|lb|pcs|pc|pk)\b/', '$1$2', $s );
		return trim( preg_replace( '/\s+/', ' ', $s ) );
	}

	/** Words for comparing a line with a product name: singular, common abbreviations spelled out, "12 x 10" as one size. */
	public static function words( $s ) {
		$s   = self::norm( $s );
		$s   = preg_replace( '/\b(\d+)\s*x\s*(\d+)(in|mm|cm)?\b/', '$1x$2$3', $s );
		$map = array(
			'lge' => 'large', 'lrg' => 'large', 'lg' => 'large', 'l' => 'large', 'med' => 'medium', 'm' => 'medium', 'sml' => 'small', 'sm' => 'small',
			'xlarge' => 'xl', 'gray' => 'grey', 'blk' => 'black', 'wht' => 'white', 'blu' => 'blue',
			'cs' => 'case', 'ctn' => 'case', 'carton' => 'case', 'pk' => 'pack', 'pkt' => 'pack', 'packet' => 'pack', 'bx' => 'box',
		);
		$out = array();
		foreach ( explode( ' ', $s ) as $w ) {
			if ( '' === $w ) {
				continue;
			}
			if ( isset( $map[ $w ] ) ) {
				$w = $map[ $w ];
			} elseif ( strlen( $w ) > 3 && ! preg_match( '/\d/', $w ) && ! preg_match( '/(ss|us|is)$/', $w ) ) {
				$w = preg_replace( '/(ch|sh|x)es$/', '$1', $w );
				$w = preg_replace( '/ies$/', 'y', $w );
				$w = preg_replace( '/(?<!s)s$/', '', $w );
			}
			$out[] = $w;
		}
		return $out;
	}

	/**
	 * Sizes, colours and fit written in a text.
	 *
	 * @return array{measure:array<string,array<int,float>>,dims:array<int,string>,colour:array<int,string>,fit:array<int,string>,bare:array<int,float>}
	 */
	public static function facts( $s ) {
		$f    = array( 'measure' => array(), 'dims' => array(), 'colour' => array(), 'fit' => array(), 'bare' => array() );
		$base = array( 'mm' => array( 'len', 1 ), 'cm' => array( 'len', 10 ), 'm' => array( 'len', 1000 ), 'ml' => array( 'vol', 1 ), 'cl' => array( 'vol', 10 ), 'l' => array( 'vol', 1000 ), 'g' => array( 'mass', 1 ), 'kg' => array( 'mass', 1000 ), 'oz' => array( 'oz', 1 ), 'in' => array( 'in', 1 ) );
		$prev = '';
		foreach ( self::words( $s ) as $w ) {
			if ( preg_match( '/^(\d+)x(\d+)(in|mm|cm)?$/', $w, $m ) ) {
				$f['dims'][] = $m[1] . 'x' . $m[2];
			} elseif ( preg_match( '/^(\d+)(mm|cm|m|ml|cl|l|g|kg|oz|in)$/', $w, $m ) ) {
				$f['measure'][ $base[ $m[2] ][0] ][] = (float) $m[1] * $base[ $m[2] ][1];
			} elseif ( ctype_digit( $w ) ) {
				$f['bare'][] = (float) $w;
			} elseif ( in_array( $w, self::COLOURS, true ) ) {
				$f['colour'][] = $w;
			} elseif ( in_array( $w, array( 'small', 'medium', 'large', 'xl', 'xxl', 'xs' ), true ) ) {
				$f['fit'][] = ( 'large' === $w && 'extra' === $prev ) ? 'xl' : $w;
			}
			$prev = $w;
		}
		$f['fit'] = array_values( array_unique( $f['fit'] ) );
		if ( in_array( 'xl', $f['fit'], true ) ) {
			$f['fit'] = array_values( array_diff( $f['fit'], array( 'large' ) ) );
		}
		return $f;
	}

	/** "(Case of 500)" or "Box 100" -> array( 'case', 500 ); no pack size in the name -> null. */
	public static function pack_of( $title ) {
		$all = self::packs( $title );
		return $all ? $all[0] : null;
	}

	/** Every pack size written in a text: "box 100 - case of 10 boxes" -> box 100, case 10. */
	public static function packs( $text ) {
		$out = array();
		if ( preg_match_all( '/\b(case|pack|box|carton|bag|sleeve|tub|roll|bundle|pallet)\s+(?:of\s+)?(\d+)\b(?![.,]?\d|x|\s*(?:mm|cm|m|ml|l|g|kg|oz|in)\b)/i', (string) $text, $mm, PREG_SET_ORDER ) ) {
			foreach ( $mm as $m ) {
				$out[] = array( 'carton' === strtolower( $m[1] ) ? 'case' : strtolower( $m[1] ), (int) $m[2] );
			}
		}
		return $out;
	}

	/** What the buyer counts in: case | pack | box | piece | single (one roll, drum, bottle) | '' (not said). */
	public static function unit_kind( $unit ) {
		$u = self::words( (string) $unit );
		$u = $u ? $u[0] : '';
		if ( in_array( $u, array( 'case', 'cases' ), true ) ) {
			return 'case';
		}
		if ( in_array( $u, array( 'pack', 'bag', 'sleeve' ), true ) ) {
			return 'pack';
		}
		if ( 'box' === $u ) {
			return 'box';
		}
		if ( in_array( $u, array( 'pc', 'pcs', 'piece', 'each', 'ea', 'unit', 'item', 'x' ), true ) ) {
			return 'piece';
		}
		return '' === $u ? '' : 'single';
	}

	/** Every word of the product name is in the line text (a wrong product costs more than one review click). */
	private static function covers( $desc, $title ) {
		$d = array_flip( explode( ' ', $desc ) );
		foreach ( explode( ' ', $title ) as $w ) {
			if ( '' !== $w && ! isset( $d[ $w ] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function compact_sku( $s ) {
		return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $s ) );
	}

	/** Published simple products and variations: id, name, normalised title, sku, price. */
	public static function catalog() {
		if ( null !== self::$catalog ) {
			return self::$catalog;
		}
		global $wpdb;
		$limit = (int) apply_filters( 'potoorder_catalog_limit', 20000 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one read of id/title/sku/price; WC_Product objects for 20k items would exhaust memory.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS id, p.post_title AS title, l.sku AS sku, l.min_price AS price, p.post_type AS type
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup l ON l.product_id = p.ID
				 WHERE p.post_type IN ('product','product_variation') AND p.post_status = 'publish'
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		self::$catalog = array();
		foreach ( (array) $rows as $r ) {
			self::$catalog[ (int) $r['id'] ] = array(
				'id'    => (int) $r['id'],
				'name'  => (string) $r['title'],
				'title' => self::norm( $r['title'] ),
				'words' => array_values( array_unique( self::words( $r['title'] ) ) ),
				'sku'   => self::compact_sku( $r['sku'] ),
				'raw'   => (string) $r['sku'],
				'price' => null === $r['price'] ? null : (float) $r['price'],
			);
		}
		return self::$catalog;
	}

	public static function reset_cache() {
		self::$catalog = null;
		self::$df      = null;
		self::$sw      = array();
		Potoorder_Prices::reset_cache();
	}

	private static function orderable( $product_id ) {
		$p = $product_id ? wc_get_product( $product_id ) : null;
		return $p && ! $p->is_type( array( 'variable', 'grouped', 'external' ) );
	}

	/** Dice coefficient on words, and similar_text, both 0-100; the better one counts. */
	public static function similarity( $a, $b ) {
		if ( '' === $a || '' === $b ) {
			return 0;
		}
		$ta   = array_unique( explode( ' ', $a ) );
		$tb   = array_unique( explode( ' ', $b ) );
		$dice = 200 * count( array_intersect( $ta, $tb ) ) / ( count( $ta ) + count( $tb ) );
		similar_text( $a, $b, $pct );
		return (int) round( max( $dice, $pct ) );
	}

	private static function line_text( array $line ) {
		return trim( ( isset( $line['description'] ) ? $line['description'] : '' ) . ' ' . ( isset( $line['description_en'] ) ? $line['description_en'] : '' ) );
	}

	/**
	 * @return array{product_id:int,score:int,how:string}
	 */
	public static function match_line( array $line, $customer_id ) {
		// 'sku' is the supplier's (our) code; 'customer' is the buyer's own numbering, which may hit an unrelated shop SKU.
		$own   = isset( $line['sku'] ) ? trim( (string) $line['sku'] ) : '';
		$their = isset( $line['customer_sku'] ) ? trim( (string) $line['customer_sku'] ) : '';
		$codes = array_filter( array( 'sku' => $own, 'customer' => $their ), 'strlen' );
		$hint  = 0;

		foreach ( $codes as $whose => $code ) {
			$id = wc_get_product_id_by_sku( $code );
			if ( $id && self::orderable( $id ) ) {
				if ( 'sku' === $whose || self::agrees( $line, $id ) ) {
					return array( 'product_id' => (int) $id, 'score' => 100, 'how' => 'sku' );
				}
				$hint = $hint ? $hint : (int) $id;
			}
		}

		// A barcode on the order (EAN, UPC, GTIN) finds the product by WooCommerce's own barcode field (WooCommerce 9.1+).
		foreach ( $codes as $code ) {
			$digits = preg_replace( '/[\s-]/', '', $code );
			if ( preg_match( '/^(\d{8}|\d{12,14})$/', $digits ) && function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
				$id = (int) wc_get_product_id_by_global_unique_id( $digits );
				if ( $id && self::orderable( $id ) ) {
					return array( 'product_id' => $id, 'score' => 100, 'how' => 'barcode' );
				}
			}
		}

		$alias_texts = array_merge( $codes, array( isset( $line['description'] ) ? $line['description'] : '' ) );
		foreach ( $alias_texts as $t ) {
			$id = Potoorder_Settings::find_alias( $customer_id, $t );
			if ( $id && self::orderable( $id ) ) {
				return array( 'product_id' => $id, 'score' => 100, 'how' => 'alias' );
			}
		}

		$catalog = self::catalog();
		foreach ( $codes as $whose => $code ) {
			$c = self::compact_sku( $code );
			if ( strlen( $c ) < 3 ) {
				continue;
			}
			foreach ( $catalog as $p ) {
				if ( $p['sku'] === $c && self::orderable( $p['id'] ) ) {
					if ( 'sku' === $whose || self::agrees( $line, $p['id'] ) ) {
						return array( 'product_id' => $p['id'], 'score' => 95, 'how' => 'sku' );
					}
					$hint = $hint ? $hint : (int) $p['id'];
				}
			}
		}

		$desc = self::norm( isset( $line['description'] ) ? $line['description'] : '' );
		$best    = array( 'product_id' => 0, 'score' => 0, 'how' => 'none' );
		$second  = 0;
		$cover   = array( 'id' => 0, 'words' => 0, 'tie' => false );
		foreach ( $catalog as $p ) {
			$s = self::similarity( $desc, $p['title'] );
			if ( $s > $best['score'] ) {
				$second = $best['score'];
				$best   = array( 'product_id' => $p['id'], 'score' => $s, 'how' => 'name' );
			} elseif ( $s > $second ) {
				$second = $s;
			}
			// The most specific product whose every word is in the line.
			if ( '' !== $p['title'] && self::covers( $desc, $p['title'] ) && self::orderable( $p['id'] ) ) {
				$words = count( explode( ' ', $p['title'] ) );
				if ( $words > $cover['words'] ) {
					$cover = array( 'id' => $p['id'], 'words' => $words, 'tie' => false );
				} elseif ( $words === $cover['words'] ) {
					$cover['tie'] = true;
				}
			}
		}
		if ( $cover['id'] && ! $cover['tie'] ) {
			return array( 'product_id' => $cover['id'], 'score' => 100, 'how' => 'name' );
		}
		// Near-identical text is also safe; anything else waits for a person (a wrong product costs more than a click).
		if ( $best['score'] >= 95 && $best['score'] - $second >= 5 && self::orderable( $best['product_id'] ) && ! array_intersect( self::check( $line, $best['product_id'] ), self::HARD ) ) {
			return $best;
		}
		if ( $hint ) {
			// Shown as the nearest product, never pre-filled: the person decides whether their code means our product.
			return array( 'product_id' => 0, 'score' => $best['score'], 'how' => 'none', 'suggest' => $hint, 'second' => $best['score'] );
		}
		return array( 'product_id' => 0, 'score' => $best['score'], 'how' => 'none', 'suggest' => $best['product_id'], 'second' => $second );
	}

	/** The buyer's code points at this product and its name says the same: half of the name's words are in the line, nothing contradicts. */
	private static function agrees( array $line, $product_id ) {
		$cat = self::catalog();
		if ( ! isset( $cat[ $product_id ] ) ) {
			return false;
		}
		$name = array_filter(
			$cat[ $product_id ]['words'],
			function ( $w ) {
				return ! ctype_digit( $w );
			}
		);
		if ( ! $name ) {
			return false;
		}
		$shared = count( array_intersect( $name, self::words( self::line_text( $line ) ) ) );
		return $shared * 2 >= count( $name ) && ! array_intersect( self::check( $line, $product_id ), self::HARD );
	}

	/**
	 * Plain checks of one product for one line, independent of how it was chosen.
	 *   size   - the line names a size (90mm, 16oz, 9x7) the product does not have
	 *   colour - the line names a colour, the product has another one
	 *   fit    - Medium vs Large and the like
	 *   price  - the buyer's price is far from the shop price (often a case vs a pack)
	 *   unit   - the buyer counts in other units than the shop sells and no price confirms it
	 *   qty    - pieces could not be turned into whole packs, or a big count looks like pieces
	 *
	 * @param float|null $qty quantity in shop units; null = the line's own quantity.
	 * @return string[]
	 */
	public static function check( array $line, $product_id, $qty = null ) {
		$cat = self::catalog();
		if ( isset( $cat[ $product_id ] ) ) {
			$p = $cat[ $product_id ];
		} else {
			$prod = wc_get_product( $product_id );
			if ( ! $prod ) {
				return array( 'size' );
			}
			$p = array( 'name' => $prod->get_name(), 'price' => '' === $prod->get_price() ? null : (float) $prod->get_price() );
		}
		// A wholesale customer may pay half the shop price: compare the buyer's price with theirs, not with the list price.
		$own = self::$customer ? Potoorder_Prices::for_customer( $product_id, self::$customer ) : null;
		if ( $own ) {
			$p['price'] = $own['price'];
		}
		$warn  = array();
		$lf    = self::facts( self::line_text( $line ) );
		$pf    = self::facts( $p['name'] );
		$lqty  = isset( $line['quantity'] ) ? (float) $line['quantity'] : 0;
		$qty   = null === $qty ? $lqty : (float) $qty;

		foreach ( $lf['measure'] as $kind => $vals ) {
			if ( ! empty( $pf['measure'][ $kind ] ) && ! array_intersect( $vals, $pf['measure'][ $kind ] ) ) {
				$warn[] = 'size';
			}
		}
		if ( $lf['dims'] && $pf['dims'] && ! array_intersect( $lf['dims'], $pf['dims'] ) ) {
			$warn[] = 'size';
		}
		if ( $lf['colour'] && $pf['colour'] && ! array_intersect( $lf['colour'], $pf['colour'] ) ) {
			$warn[] = 'colour';
		}
		if ( $lf['fit'] && $pf['fit'] && ! array_intersect( $lf['fit'], $pf['fit'] ) ) {
			$warn[] = 'fit';
		}

		$pack     = self::pack_of( $p['name'] );
		$kind     = self::unit_kind( isset( $line['unit'] ) ? $line['unit'] : '' );
		$price    = isset( $line['unit_price'] ) && is_numeric( $line['unit_price'] ) ? (float) $line['unit_price'] : null;
		$price_ok = null;
		if ( null !== $price && $price > 0 && $p['price'] > 0 && $lqty > 0 && $qty > 0 ) {
			// Line totals, so a price per piece still compares after pieces became packs.
			$ratio    = ( $price * $lqty ) / ( $p['price'] * $qty );
			$price_ok = $ratio >= 0.5 && $ratio <= 2;
			if ( ! $price_ok ) {
				$warn[] = 'price';
			}
		}
		if ( abs( $qty - $lqty ) > 0.0001 ) {
			// The quantity was converted: the line's pieces in whole packs of the size in the name,
			// or the line's cases times the count it says they hold ("2 cases of 10 boxes" = 20 boxes).
			$fits = $pack && abs( $qty * $pack[1] - $lqty ) < 0.0001;
			foreach ( self::packs( self::line_text( $line ) ) as $lp ) {
				$fits = $fits || abs( $qty - $lqty * $lp[1] ) < 0.0001;
			}
			if ( ! $fits ) {
				$warn[] = 'qty';
			}
		} elseif ( true !== $price_ok ) {
			if ( $pack && ( 'piece' === $kind || '' === $kind ) && $pack[1] >= 10 && $lqty >= $pack[1] && 0 == fmod( $lqty, $pack[1] ) ) {
				$warn[] = 'qty'; // "1000" of a "case of 500" is almost always 1000 pieces, not 1000 cases.
			} elseif ( 'piece' === $kind && $pack ) {
				$warn[] = 'unit';
			} elseif ( in_array( $kind, array( 'case', 'pack', 'box' ), true ) && $pack && $kind !== $pack[0] && ! ( 'box' === $kind && 'pack' === $pack[0] ) && ! ( 'pack' === $kind && 'box' === $pack[0] ) ) {
				$warn[] = 'unit';
			} elseif ( in_array( $kind, array( 'case', 'pack', 'box' ), true ) && ! $pack ) {
				$warn[] = 'unit';
			}
		}
		return array_values( array_unique( $warn ) );
	}

	/** The closest products by words, for a catalog too big to send whole. */
	/** Words for finding candidates: as words(), plus "12x10" for "12x10in" so a size written without its unit still meets. */
	private static function search_words( $s ) {
		$out = self::words( $s );
		foreach ( $out as $w ) {
			if ( preg_match( '/^(\d+x\d+)(in|mm|cm)$/', $w, $m ) ) {
				$out[] = $m[1];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The products most like a line, for catalogs too big to send whole. BM25 over name words: a rare shared word
	 * ("centrefeed", "12x10") counts far more than a common one ("blue", "pack"), so short names that share one
	 * common word ("Rolling Pin Blue") no longer push the right product out of the list.
	 */
	public static function candidates( array $line, $k = self::PER_LINE ) {
		$cat = self::catalog();
		if ( null === self::$df ) {
			self::$df  = array();
			$len       = 0;
			foreach ( $cat as $id => $p ) {
				self::$sw[ $id ] = self::search_words( $p['name'] );
				$len            += count( self::$sw[ $id ] );
				foreach ( self::$sw[ $id ] as $w ) {
					self::$df[ $w ] = isset( self::$df[ $w ] ) ? self::$df[ $w ] + 1 : 1;
				}
			}
			self::$avg = $cat ? $len / count( $cat ) : 1;
		}
		$n      = count( $cat );
		$lw     = self::search_words( self::line_text( $line ) );
		$scores = array();
		foreach ( self::$sw as $id => $pw ) {
			$common = array_intersect( $lw, $pw );
			if ( ! $common ) {
				continue;
			}
			$norm = 1 + 1.2 * ( 0.25 + 0.75 * count( $pw ) / self::$avg );
			$s    = 0;
			foreach ( $common as $w ) {
				$s += log( 1 + ( $n - self::$df[ $w ] + 0.5 ) / ( self::$df[ $w ] + 0.5 ) ) * 2.2 / $norm;
			}
			$scores[ $id ] = $s;
		}
		arsort( $scores );
		return array_slice( array_keys( $scores ), 0, $k );
	}

	public static function pick_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'picks' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'line'          => array( 'type' => 'integer' ),
							'product_id'    => array( 'type' => array( 'integer', 'null' ) ),
							'shop_quantity' => array( 'type' => 'number' ),
							'confidence'    => array( 'type' => 'string', 'enum' => array( 'high', 'medium', 'low' ) ),
							'reason'        => array( 'type' => 'string' ),
						),
						'required'             => array( 'line', 'product_id', 'shop_quantity', 'confidence', 'reason' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'picks' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Claude chooses the shop product for lines the plain rules could not settle.
	 *
	 * @param array $lines line index => line
	 * @return array line index => array{product_id:int,qty:float,confidence:string,reason:string}, or WP_Error
	 */
	public static function ai_pick( array $lines ) {
		$cat = self::catalog();
		$ids = array();
		if ( count( $cat ) <= self::FULL_CATALOG ) {
			$ids = array_keys( $cat );
		} else {
			foreach ( $lines as $line ) {
				$ids = array_merge( $ids, self::candidates( $line ) );
			}
			$ids = array_values( array_unique( $ids ) );
		}
		$pre = apply_filters( 'potoorder_pre_match', null, $lines, $ids );
		if ( null === $pre ) {
			if ( ! Potoorder_Settings::ready() || ! $ids ) {
				return array();
			}
			$list = '';
			foreach ( $ids as $id ) {
				$list .= $id . ' | ' . $cat[ $id ]['raw'] . ' | ' . $cat[ $id ]['name'] . ' | ' . ( null === $cat[ $id ]['price'] ? '?' : $cat[ $id ]['price'] ) . "\n";
			}
			$asked = '';
			foreach ( $lines as $i => $l ) {
				$asked .= $i . ': ' . $l['description'] . ( ! empty( $l['description_en'] ) && $l['description_en'] !== $l['description'] ? ' (' . $l['description_en'] . ')' : '' )
					. ' | qty ' . $l['quantity'] . ( ! empty( $l['unit'] ) ? ' ' . $l['unit'] : '' )
					. ( isset( $l['unit_price'] ) && is_numeric( $l['unit_price'] ) ? ' | their price ' . $l['unit_price'] : '' )
					. ( ! empty( $l['sku'] ) || ! empty( $l['customer_sku'] ) ? ' | their code ' . trim( $l['sku'] . ' ' . $l['customer_sku'] ) : '' ) . "\n";
			}
			$text = "A wholesale shop received a purchase order. Pick the shop product for each order line.\n\n"
				. ( count( $cat ) <= self::FULL_CATALOG
					? "Shop catalog (ID | SKU | name | price per selling unit):\n"
					: "Shop catalog, the products closest to these lines (the rest of the shop shares no words with them) (ID | SKU | name | price per selling unit):\n" ) . $list
				. "\nOrder lines (number: buyer's text | quantity and unit | buyer's price | buyer's code):\n" . $asked
				. "\nRules:\n"
				. "- product_id: the catalog ID (first column) of the same item: same type, size, colour and fit. null if the catalog has no such item, or two products fit equally and nothing in the line decides.\n"
				. "- The buyer's code is their own numbering; it is the shop's SKU only when the product also fits the text.\n"
				. "- Use everything in the line: the unit ('cs' = case), the buyer's price (it shows whether they mean a case or a pack), pack sizes, sizes in other words ('large' = 'L', '12oz lid' = the lid that fits 12oz cups).\n"
				. "- shop_quantity: how many of the shop's selling unit to send. If the buyer counts single pieces and the product name has a pack size, divide ('1000 cups' of 'Case of 500' = 2). Otherwise keep the quantity.\n"
				. "- confidence: high = no doubt this is the item and the quantity; medium = probably; low = a guess. A detail the buyer left out does not lower confidence when no other catalog product differs in it ('blue gloves medium' and only one blue medium glove exists = high). Only products that would also fit everything the buyer wrote count as rivals: a black vinyl glove in another size is no rival for 'black gloves medium', and when exactly one product fits, give its product_id, not null.\n"
				. "- reason: a few words why, mention any doubt.\n"
				. "- One answer per line number.";
			$pre = Potoorder_Extractor::request( array( array( 'type' => 'text', 'text' => Potoorder_Extractor::cap( $text, 200000 ) ) ), self::pick_schema() );
		}
		if ( is_wp_error( $pre ) ) {
			return $pre;
		}
		// Products are named by ID: many shops have products without a SKU, which all share the same empty code.
		$offered = array_flip( $ids );
		$out     = array();
		foreach ( isset( $pre['picks'] ) ? (array) $pre['picks'] : array() as $pk ) {
			$i = isset( $pk['line'] ) ? (int) $pk['line'] : -1;
			if ( ! isset( $lines[ $i ] ) ) {
				continue;
			}
			$pid       = isset( $pk['product_id'] ) ? (int) $pk['product_id'] : 0;
			$out[ $i ] = array(
				'product_id' => $pid && isset( $offered[ $pid ] ) && self::orderable( $pid ) ? $pid : 0,
				'qty'        => isset( $pk['shop_quantity'] ) && $pk['shop_quantity'] > 0 ? (float) $pk['shop_quantity'] : (float) $lines[ $i ]['quantity'],
				'confidence' => isset( $pk['confidence'] ) ? (string) $pk['confidence'] : 'low',
				'reason'     => isset( $pk['reason'] ) ? sanitize_text_field( $pk['reason'] ) : '',
			);
		}
		return $out;
	}

	/**
	 * All lines of one order. A line keeps product_id only when it is safe to order without a person;
	 * otherwise product_id is 0 and 'suggest' holds the best candidate for the review form.
	 * Extra keys: qty (shop units), warn (check codes), reason, confidence, unit_check (product sure, quantity not).
	 */
	public static function match_all( array $lines, $customer_id ) {
		self::$customer = (int) $customer_id;
		try {
			return self::match_lines( $lines, $customer_id );
		} finally {
			self::$customer = 0;
		}
	}

	private static function match_lines( array $lines, $customer_id ) {
		$matches = array();
		$open    = array();
		$found   = array();
		$ask     = array();
		// Finding the product looks only at size, colour and fit; prices are asked for once, for all found products.
		self::$customer = 0;
		foreach ( $lines as $i => $line ) {
			$found[ $i ] = self::match_line( $line, $customer_id );
			if ( $found[ $i ]['product_id'] ) {
				$ask[] = array( $found[ $i ]['product_id'], 1 );
			}
		}
		self::$customer = (int) $customer_id;
		Potoorder_Prices::prefetch( $ask, $customer_id );
		foreach ( $lines as $i => $line ) {
			$m = $found[ $i ];
			if ( $m['product_id'] ) {
				$m['qty']  = (float) $line['quantity'];
				$m['warn'] = self::check( $line, $m['product_id'] );
			}
			if ( $m['product_id'] && 'name' === $m['how'] && array_intersect( $m['warn'], self::HARD ) ) {
				// A name match that contradicts the line's size or colour is not a match.
				$m = array( 'product_id' => 0, 'score' => $m['score'], 'how' => 'none', 'suggest' => 0 );
			}
			if ( $m['product_id'] ) {
				// Codes are trusted for the product; any doubt about size, price or units still stops the automatic order.
				if ( $m['warn'] ) {
					$m['unit_check'] = true;
				}
				if ( $m['warn'] && ! array_intersect( $m['warn'], self::HARD ) ) {
					$open[ $i ] = $line; // the model may still settle the quantity ("2 cases of 10 boxes")
				}
			} else {
				$open[ $i ] = $line;
			}
			$matches[ $i ] = $m;
		}
		if ( ! $open ) {
			return $matches;
		}
		$picks = self::ai_pick( $open );
		if ( is_wp_error( $picks ) ) {
			foreach ( $open as $i => $line ) {
				$matches[ $i ]['ai_error'] = $picks->get_error_message();
			}
			return $matches;
		}
		$ask = array();
		foreach ( $picks as $pk ) {
			$ask[] = array( (int) $pk['product_id'], 1 );
		}
		Potoorder_Prices::prefetch( $ask, $customer_id );
		foreach ( $picks as $i => $pk ) {
			$m = $matches[ $i ];
			if ( $m['product_id'] ) {
				// Product already known by code or name: only take the model's quantity, and only for that product.
				if ( (int) $pk['product_id'] === (int) $m['product_id'] ) {
					$warn = self::check( $open[ $i ], $m['product_id'], $pk['qty'] );
					if ( ! $warn && 'high' === $pk['confidence'] ) {
						$m['qty']  = $pk['qty'];
						$m['warn'] = array();
						unset( $m['unit_check'] );
					} elseif ( ! array_intersect( $warn, self::HARD ) ) {
						$m['qty'] = $pk['qty']; // shown in the review form as the suggested quantity
					}
					$m['reason'] = $pk['reason'];
				}
				$matches[ $i ] = $m;
				continue;
			}
			$m['ai']         = true;
			$m['suggest']    = $pk['product_id'];
			$m['qty']        = $pk['qty'];
			$m['confidence'] = $pk['confidence'];
			$m['reason']     = $pk['reason'];
			$m['warn']       = $pk['product_id'] ? self::check( $open[ $i ], $pk['product_id'], $pk['qty'] ) : array();
			if ( $pk['product_id'] && 'high' === $pk['confidence'] && ! $m['warn'] ) {
				$m['product_id'] = $pk['product_id'];
				$m['how']        = 'ai';
			}
			$matches[ $i ] = $m;
		}
		return $matches;
	}

	/** The product pre-filled in the review form for a line that waits, or 0. */
	public static function prefill( array $m ) {
		if ( ! empty( $m['product_id'] ) || empty( $m['suggest'] ) ) {
			return 0;
		}
		if ( ! empty( $m['ai'] ) ) {
			// A pre-filled wrong product (Medium vs XL, red vs blue) is easy to approve by accident.
			return in_array( $m['confidence'], array( 'high', 'medium' ), true ) && ! array_intersect( (array) $m['warn'], self::HARD ) ? (int) $m['suggest'] : 0;
		}
		$gap = isset( $m['second'] ) ? (int) $m['score'] - (int) $m['second'] : 0;
		return (int) $m['score'] >= 80 && $gap >= 5 && ! array_intersect( (array) ( isset( $m['warn'] ) ? $m['warn'] : array() ), self::HARD ) ? (int) $m['suggest'] : 0;
	}
}
