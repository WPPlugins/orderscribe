<?php
defined( 'ABSPATH' ) || exit;

/**
 * The price a customer really pays, read from the store's B2B price plugin, and the check of the buyer's price against it.
 *
 * Supported: WooCommerce Wholesale Prices (role prices; the premium add-on's category, general and quantity discounts
 * through the plugin's own price filters) and B2BKing (prices per customer and per customer group, tiered prices, and
 * discount rules shown as the product price). Other plugins can answer the 'potoorder_customer_price' filter.
 * Prices come back as the store enters them (with or without tax, as the store is set up), like WC_Product::get_price().
 * The price plugins read "the current user" for their rules, so every lookup runs as the customer of the order.
 */
class Potoorder_Prices {
	/** The buyer's line total may differ from ours by this share (rounding, a cent per piece) before it counts as a different price. */
	const TOLERANCE = 0.01;

	/** @var array cache: customer id|product id|quantity => price row or null */
	private static $cache = array();

	public static function reset_cache() {
		self::$cache = array();
	}

	/** Names of the supported price plugins that are active, for the settings page. */
	public static function sources() {
		$out = array();
		if ( self::has_wwp() ) {
			$out[] = 'WooCommerce Wholesale Prices';
		}
		if ( self::has_b2bking() ) {
			$out[] = 'B2BKing';
		}
		return $out;
	}

	private static function has_wwp() {
		return class_exists( 'WWP_Wholesale_Roles' ) && class_exists( 'WWP_Wholesale_Prices' ) && method_exists( 'WWP_Wholesale_Prices', 'get_product_wholesale_price_on_shop_v3' );
	}

	private static function has_b2bking() {
		return defined( 'B2BKINGCORE_DIR' ) && 'disabled' !== get_option( 'b2bking_plugin_status_setting', 'b2b' );
	}

	/**
	 * @param WC_Product|int $product
	 * @param float          $qty quantity in shop units; tiered and quantity prices depend on it
	 * @return array|null array( 'price' => float for this quantity, 'base' => float for one piece, 'source' => string )
	 *                    or null when the customer has no own price for it.
	 */
	public static function for_customer( $product, $customer_id, $qty = 1 ) {
		$customer_id = (int) $customer_id;
		$qty         = max( 1, (float) $qty );
		$product     = is_a( $product, 'WC_Product' ) ? $product : wc_get_product( $product );
		if ( ! $customer_id || ! $product || 'yes' !== Potoorder_Settings::get( 'customer_prices' ) ) {
			return null;
		}
		$key = $customer_id . '|' . $product->get_id() . '|' . $qty;
		if ( ! array_key_exists( $key, self::$cache ) ) {
			try {
				self::$cache[ $key ] = self::as_customer(
					$customer_id,
					function () use ( $product, $customer_id, $qty ) {
						return self::lookup( $product, $customer_id, $qty );
					}
				);
			} catch ( \Throwable $e ) {
				// A price plugin that breaks outside its own pages must not stop the order: the store price is used.
				self::$cache[ $key ] = null;
			}
		}
		return self::$cache[ $key ];
	}

	/** Runs $fn with the customer as the current user and puts the real current user back, also after an error. */
	private static function as_customer( $customer_id, callable $fn ) {
		$prev = get_current_user_id();
		if ( $prev === $customer_id ) {
			return $fn();
		}
		wp_set_current_user( $customer_id );
		try {
			return $fn();
		} finally {
			wp_set_current_user( $prev );
		}
	}

	private static function row( $price, $base, $source ) {
		return array( 'price' => (float) $price, 'base' => (float) $base, 'source' => $source );
	}

	private static function lookup( WC_Product $product, $customer_id, $qty ) {
		/**
		 * Lets any other price plugin give the customer's price for a product.
		 *
		 * @param float|null $price       null = no own price.
		 * @param WC_Product $product
		 * @param int        $customer_id
		 * @param float      $qty         quantity in shop units
		 */
		$own = apply_filters( 'potoorder_customer_price', null, $product, $customer_id, $qty );
		if ( is_numeric( $own ) && (float) $own > 0 ) {
			return self::row( $own, $own, __( 'price plugin', 'orderscribe' ) );
		}
		if ( self::has_wwp() ) {
			$row = self::wwp( $product, $customer_id, $qty );
			if ( $row ) {
				return $row;
			}
		}
		if ( self::has_b2bking() ) {
			$row = self::b2bking( $product, $customer_id, $qty );
			if ( $row ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * WooCommerce Wholesale Prices: the customer's wholesale role and that role's price, through the plugin's own
	 * functions. The shop price carries the premium add-on's category and general discounts; the cart price carries
	 * its quantity discounts, so it is asked with a cart line of this quantity when something answers that filter.
	 */
	private static function wwp( WC_Product $product, $customer_id, $qty ) {
		$user = get_userdata( $customer_id );
		if ( ! $user ) {
			return null;
		}
		$roles = WWP_Wholesale_Roles::getInstance()->getUserWholesaleRole( $user );
		if ( empty( $roles ) ) {
			return null;
		}
		// Free plugin code reads the customer through this filter; premium code reads the current user, set above.
		$as_customer = function () use ( $customer_id ) {
			return $customer_id;
		};
		add_filter( 'wwp_wholesale_price_current_user_id', $as_customer, 99 );
		try {
			$arr = WWP_Wholesale_Prices::get_product_wholesale_price_on_shop_v3( $product->get_id(), $roles );
		} finally {
			remove_filter( 'wwp_wholesale_price_current_user_id', $as_customer, 99 );
		}
		$raw  = isset( $arr['wholesale_price_raw'] ) ? $arr['wholesale_price_raw'] : '';
		$base = is_numeric( $raw ) && (float) $raw > 0 ? (float) $raw : 0.0;
		$cart = self::wwp_cart_price( $product, $roles, $qty );
		if ( $cart > 0 ) {
			return self::row( $cart, $base > 0 ? $base : $cart, 'Wholesale Prices' );
		}
		return $base > 0 ? self::row( $base, $base, 'Wholesale Prices' ) : null;
	}

	/** The wholesale price for a cart line of $qty, or 0 when nothing but the free plugin answers or the answer fails. */
	private static function wwp_cart_price( WC_Product $product, array $roles, $qty ) {
		if ( ! has_filter( 'wwp_filter_wholesale_price_cart' ) || ! method_exists( 'WWP_Wholesale_Prices', 'get_product_wholesale_price_on_cart' ) ) {
			return 0.0;
		}
		$parent = (int) $product->get_parent_id();
		$item   = array(
			'key'          => 'potoorder_' . $product->get_id(),
			'data'         => $product,
			'quantity'     => $qty,
			'product_id'   => $parent ? $parent : $product->get_id(),
			'variation_id' => $parent ? $product->get_id() : 0,
		);
		$cart   = function_exists( 'WC' ) && WC()->cart ? WC()->cart : null;
		try {
			$p = WWP_Wholesale_Prices::get_product_wholesale_price_on_cart( $product->get_id(), $roles, $item, $cart );
		} catch ( \Throwable $e ) {
			return 0.0; // premium code that needs a real cart: the shop price stays
		}
		return is_numeric( $p ) && (float) $p > 0 ? (float) $p : 0.0;
	}

	/**
	 * B2BKing: the customer's own price first, then the group price; a sale price wins over the regular one, as in
	 * B2BKing. Then a tiered price for this quantity, and a discount rule that B2BKing shows as the product price.
	 */
	private static function b2bking( WC_Product $product, $customer_id, $qty ) {
		if ( 'subaccount' === get_user_meta( $customer_id, 'b2bking_account_type', true ) ) {
			$parent      = (int) get_user_meta( $customer_id, 'b2bking_account_parent', true );
			$customer_id = $parent ? $parent : $customer_id;
		}
		if ( 'yes' !== get_user_meta( $customer_id, 'b2bking_b2buser', true ) ) {
			return null;
		}
		$pid  = $product->get_id();
		$user = get_userdata( $customer_id );
		// B2BKing's own lookup, so a store that moved the group to another meta key is still read right.
		$helper = function_exists( 'b2bking' ) ? b2bking() : null;
		$group  = $helper && method_exists( $helper, 'get_user_group' ) ? $helper->get_user_group( $customer_id ) : get_user_meta( $customer_id, 'b2bking_customergroup', true );
		$group  = (string) $group;

		$sets = array( array( 'b2bking_sale_price_user_' . $customer_id, 'b2bking_regular_price_user_' . $customer_id ) );
		if ( $user ) {
			$sets[] = array( 'b2bking_sale_price_user_' . $user->user_login, 'b2bking_regular_price_user_' . $user->user_login );
		}
		if ( '' !== $group ) {
			$sets[] = array( 'b2bking_sale_product_price_group_' . $group, 'b2bking_regular_product_price_group_' . $group );
		}
		$base    = 0.0;
		$regular = 0.0;
		foreach ( $sets as $set ) {
			$sale = get_post_meta( $pid, $set[0], true );
			$reg  = get_post_meta( $pid, $set[1], true );
			if ( is_numeric( $sale ) && (float) $sale > 0 ) {
				$base    = (float) $sale;
				$regular = is_numeric( $reg ) && (float) $reg > 0 ? (float) $reg : 0.0;
				break;
			}
			if ( is_numeric( $reg ) && (float) $reg > 0 ) {
				$base = $regular = (float) $reg;
				break;
			}
		}
		$own_base = $base > 0;

		$rule = self::b2bking_rule_price( $product, $regular, $base, $qty );
		if ( $rule > 0 ) {
			$base = $rule;
		}
		$price = $base;
		$tier  = self::b2bking_tier_price( $product, $customer_id, $group, $qty );
		if ( $tier > 0 ) {
			$price = $tier;
		}
		if ( $price <= 0 || ( ! $own_base && $rule <= 0 && $tier <= 0 ) ) {
			return null;
		}
		// One piece without an own or rule price costs the store price; the tier covers only bigger quantities.
		$one = $base > 0 ? $base : ( '' === $product->get_price() ? $price : (float) $product->get_price() );
		return self::row( $price, $one, 'B2BKing' );
	}

	/**
	 * The price a B2BKing discount rule shown as the product price ("discount everywhere") gives, worked out by
	 * B2BKing's own function. Its price hooks run only on shop pages, so it is called directly. 0 = no rule applies.
	 */
	private static function b2bking_rule_price( WC_Product $product, $regular, $base, $qty ) {
		if ( 'yes' !== get_option( 'b2bking_have_discount_everywhere_rules', 'no' ) || ! class_exists( 'B2bkingcore_Dynamic_Rules' ) || ! method_exists( 'B2bkingcore_Dynamic_Rules', 'b2bking_dynamic_rule_discount_sale_price' ) ) {
			return 0.0;
		}
		if ( intval( get_option( 'b2bking_disable_dynamic_rule_discount_setting', 0 ) ) !== 0 ) {
			return 0.0;
		}
		$ids = array_filter( array_map( 'intval', explode( ',', (string) get_option( 'b2bking_have_discount_everywhere_rules_list_ids', '' ) ) ) );
		if ( ! $ids ) {
			return 0.0;
		}
		// B2BKing discounts the regular price its own price hooks would show this customer: theirs, else the store's.
		$p = clone $product;
		if ( $regular > 0 ) {
			$p->set_regular_price( $regular );
		} elseif ( $base <= 0 && '' === (string) $p->get_regular_price( 'edit' ) ) {
			return 0.0;
		}
		$sale = $base > 0 && $base !== $regular ? $base : $p->get_sale_price( 'edit' );
		$unit = $base > 0 ? $base : (float) $p->get_regular_price( 'edit' );
		// Rule conditions read the cart. The order is not a cart, and a cart that exists belongs to whoever runs this,
		// so B2BKing sees a cart holding only this line: quantity conditions count right, cart totals count this line.
		$real = WC()->cart;
		WC()->cart = self::one_line_cart( $product, $qty, $unit );
		try {
			$r = B2bkingcore_Dynamic_Rules::b2bking_dynamic_rule_discount_sale_price( $sale, $p );
		} catch ( \Throwable $e ) {
			$r = $sale;
		} finally {
			WC()->cart = $real;
		}
		return is_numeric( $r ) && (float) $r > 0 && (string) $r !== (string) $sale ? (float) $r : 0.0;
	}

	/** A stand-in cart with one line, with what B2BKing rule conditions read from a cart. */
	private static function one_line_cart( WC_Product $product, $qty, $unit ) {
		$parent = (int) $product->get_parent_id();
		$item   = array(
			'key'          => 'potoorder_' . $product->get_id(),
			'data'         => $product,
			'quantity'     => $qty,
			'product_id'   => $parent ? $parent : $product->get_id(),
			'variation_id' => $parent ? $product->get_id() : 0,
		);
		return new class( $item, $qty, $unit * $qty ) {
			public $cart_contents;
			public $cart_contents_count;
			public $cart_contents_total;
			public function __construct( $item, $count, $total ) {
				$this->cart_contents       = array( $item['key'] => $item );
				$this->cart_contents_count = $count;
				$this->cart_contents_total = $total;
			}
			public function get_cart() {
				return $this->cart_contents;
			}
			public function get_cart_contents() {
				return $this->cart_contents;
			}
		};
	}

	/**
	 * B2BKing tiered price for $qty: the customer's own table, else the group's, else a tiered price rule, through
	 * B2BKing's own converter (percentage tables, rules). The row with the largest minimum at or below $qty wins.
	 */
	private static function b2bking_tier_price( WC_Product $product, $customer_id, $group, $qty ) {
		$pid   = $product->get_id();
		$tiers = method_exists( 'B2bking_Globalhelpercore', 'get_user_product_tiers' ) ? B2bking_Globalhelpercore::get_user_product_tiers( $pid, $customer_id ) : get_post_meta( $pid, 'b2bking_product_pricetiers_user_' . $customer_id, true );
		if ( '' === trim( (string) $tiers ) && '' !== $group ) {
			$tiers = get_post_meta( $pid, 'b2bking_product_pricetiers_group_' . $group, true );
		}
		if ( method_exists( 'B2bking_Globalhelpercore', 'convert_price_tiers' ) ) {
			$tiers = B2bking_Globalhelpercore::convert_price_tiers( (string) $tiers, $product );
		}
		$best_min = 0.0;
		$best     = 0.0;
		foreach ( array_filter( explode( ';', (string) $tiers ) ) as $tier ) {
			$v = explode( ':', $tier );
			if ( count( $v ) < 2 ) {
				continue;
			}
			$min   = (float) str_replace( ',', '.', trim( $v[0] ) );
			$price = (float) str_replace( ',', '.', trim( $v[1] ) );
			if ( $min > 0 && $price > 0 && $min <= $qty && $min > $best_min ) {
				$best_min = $min;
				$best     = $price;
			}
		}
		return $best;
	}

	/** The price this customer pays per shop unit for $qty: their own price, else the store price; null when the product has none. */
	public static function unit_price( WC_Product $product, $customer_id, $qty = 1 ) {
		$own = self::for_customer( $product, $customer_id, $qty );
		if ( $own ) {
			return $own['price'];
		}
		return '' === $product->get_price() ? null : (float) $product->get_price();
	}

	/** Order line total without tax for a price as the store enters it (WooCommerce does the same for its own price). */
	public static function line_total( WC_Product $product, $qty, $price ) {
		return (float) wc_get_price_excluding_tax( $product, array( 'qty' => $qty, 'price' => $price ) );
	}

	/**
	 * Does the buyer's price on the line differ from what this customer pays? Line totals are compared, so a price
	 * per piece still compares after pieces became packs. Our total counts with and without tax, so a buyer who writes
	 * net prices into a store with gross prices (or the other way) is not stopped for that. The price for this
	 * quantity and the price for one piece both count, so a buyer who writes the price before or after a tier or
	 * quantity discount is not stopped either.
	 *
	 * @param float $qty quantity in shop units
	 * @return array|null array( 'theirs' => unit price on the PO, 'ours' => our unit price, 'source' => '' or plugin name ) or null
	 */
	public static function dispute( array $line, WC_Product $product, $qty, $customer_id ) {
		if ( 'yes' !== Potoorder_Settings::get( 'price_check' ) ) {
			return null;
		}
		$theirs = isset( $line['unit_price'] ) && is_numeric( $line['unit_price'] ) ? (float) $line['unit_price'] : 0.0;
		$lqty   = isset( $line['quantity'] ) ? (float) $line['quantity'] : 0.0;
		$own    = $qty > 0 ? self::for_customer( $product, $customer_id, $qty ) : null;
		$ours   = $qty > 0 ? self::unit_price( $product, $customer_id, $qty ) : null;
		if ( $theirs <= 0 || $lqty <= 0 || $qty <= 0 || ! $ours || $ours <= 0 ) {
			return null;
		}
		$their_total = $theirs * $lqty;
		$prices      = array_unique( array_filter( array( $ours, $own ? $own['base'] : 0 ) ) );
		foreach ( $prices as $unit ) {
			foreach ( array( $unit * $qty, (float) wc_get_price_excluding_tax( $product, array( 'qty' => $qty, 'price' => $unit ) ), (float) wc_get_price_including_tax( $product, array( 'qty' => $qty, 'price' => $unit ) ) ) as $total ) {
				if ( abs( $their_total - $total ) <= max( 0.01, self::TOLERANCE * $total ) ) {
					return null;
				}
			}
		}
		return array(
			'theirs' => $theirs,
			'ours'   => $ours * $qty / $lqty, // per the buyer's unit, so both numbers mean the same thing
			'source' => $own ? $own['source'] : '',
		);
	}
}
