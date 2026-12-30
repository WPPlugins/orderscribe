<?php
defined( 'ABSPATH' ) || exit;

/**
 * The price a customer would pay in the store's own cart, for price plugins that work only on shop pages.
 *
 * Most wholesale and role price plugins change prices in the cart of a logged-in customer and load that code only on
 * the storefront, never in wp-admin, where orders are reviewed. So the store asks itself: one signed request to its own
 * home page, answered as this customer, with a cart made only in memory. Nothing leaves the store. The customer's real
 * cart and session are not read or changed, no cart event fires (an abandoned-cart plugin must not write to them),
 * and the page ends right after the prices.
 *
 * The request is signed with the site's own secret key, is valid for two minutes and works once.
 */
class Potoorder_Storefront {
	const LIMIT = 500; // order lines in one request

	/** @var array|null the job of this request, once its signature is checked */
	private static $job = null;

	// ---------- the answering side ----------

	/** Called when the plugin file loads: every other plugin must already see the customer as the current user. */
	public static function listen() {
		if ( ! empty( $_SERVER['HTTP_X_ORDERSCRIBE_PRICES'] ) && isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			add_action( 'plugins_loaded', array( __CLASS__, 'begin' ), PHP_INT_MIN );
		}
	}

	public static function begin() {
		$sign = isset( $_SERVER['HTTP_X_ORDERSCRIBE_PRICES'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_ORDERSCRIBE_PRICES'] ) ) : '';
		$body = (string) file_get_contents( 'php://input', false, null, 0, 200000 );
		if ( '' === $body || ! hash_equals( self::sign( $body ), $sign ) ) {
			return; // not ours: the visitor gets the normal page
		}
		$job = json_decode( $body, true );
		if ( ! is_array( $job ) || empty( $job['customer'] ) || empty( $job['items'] ) || empty( $job['id'] ) || ! is_array( $job['items'] ) || abs( time() - (int) $job['time'] ) > 120 ) {
			return;
		}
		// The same signed request cannot be sent again.
		$once = 'potoorder_sf_' . substr( md5( (string) $job['id'] ), 0, 20 );
		if ( get_transient( $once ) ) {
			return;
		}
		set_transient( $once, 1, 5 * MINUTE_IN_SECONDS );

		self::$job = $job;
		$customer  = (int) $job['customer'];
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name cache plugins look for.
		}
		add_filter(
			'determine_current_user',
			function () use ( $customer ) {
				return $customer;
			},
			PHP_INT_MAX
		);
		add_filter( 'woocommerce_persistent_cart_enabled', '__return_false', PHP_INT_MAX );
		add_filter( 'woocommerce_session_handler', array( __CLASS__, 'session_class' ), PHP_INT_MAX );
		if ( ! defined( 'WOOCOMMERCE_CART' ) ) {
			define( 'WOOCOMMERCE_CART', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WooCommerce's own mark: some price plugins work only where is_cart() is true.
		}
		remove_action( 'wp', 'wc_current_user_is_active' ); // the customer is not here: their "last active" stays
		add_action( 'wp_loaded', array( __CLASS__, 'quiet' ), PHP_INT_MIN ); // before WooCommerce loads the (empty) cart
		add_action( 'wp_loaded', array( __CLASS__, 'quiet' ), PHP_INT_MAX );
		add_action( 'wp', array( __CLASS__, 'answer' ), PHP_INT_MAX ); // every plugin has set up its shop pages by now
	}

	/** Nobody hears about this cart: an abandoned-cart or marketing plugin would take it for the customer's own. */
	public static function quiet() {
		foreach ( array( 'woocommerce_cart_updated', 'woocommerce_add_to_cart', 'woocommerce_cart_emptied', 'woocommerce_cart_item_removed', 'woocommerce_after_cart_item_quantity_update', 'woocommerce_cart_item_set_quantity', 'woocommerce_after_calculate_totals' ) as $hook ) {
			remove_all_actions( $hook );
		}
	}

	/** A session that lives only in this request, so the customer's saved cart is neither read nor written. */
	public static function session_class() {
		if ( ! class_exists( 'Potoorder_Memory_Session', false ) ) {
			require_once POTOORDER_DIR . 'includes/class-potoorder-memory-session.php';
		}
		return 'Potoorder_Memory_Session';
	}

	public static function answer() {
		$job = self::$job;
		$out = array( 'orderscribe' => 1, 'error' => '', 'prices' => array() );
		$uid = (int) $job['customer'];
		if ( get_current_user_id() !== $uid || user_can( $uid, 'manage_woocommerce' ) || user_can( $uid, 'edit_posts' ) ) {
			$out['error'] = 'customer';
		} elseif ( ! function_exists( 'WC' ) || ! is_a( WC()->session, 'Potoorder_Memory_Session' ) ) {
			$out['error'] = 'session';
		} elseif ( get_woocommerce_currency() !== get_option( 'woocommerce_currency' ) ) {
			$out['error'] = 'currency'; // a currency switcher shows this request other money than the order is made in
		} else {
			try {
				$out['prices'] = self::cart_prices( array_slice( $job['items'], 0, self::LIMIT, true ) );
			} catch ( \Throwable $e ) {
				$out['error'] = 'plugin: ' . $e->getMessage();
			}
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		wp_send_json( $out );
	}

	/**
	 * One cart with all the lines, so rules that count the whole order work as they do in the shop.
	 *
	 * @param array $items index => array( product id, quantity in shop units )
	 * @return array index => array( 'price' => cart price as the store enters it or null when the plugin hides it, 'list' => store price )
	 */
	private static function cart_prices( array $items ) {
		if ( ! WC()->cart ) {
			wc_load_cart();
		}
		$cart     = WC()->cart;
		$contents = array();
		$list     = array();
		$sum      = 0.0;
		foreach ( $items as $i => $it ) {
			$product = wc_get_product( (int) $it[0] );
			if ( ! $product ) {
				continue;
			}
			$parent     = (int) $product->get_parent_id();
			$qty        = (float) $it[1];
			$qty        = floor( $qty ) === $qty ? (int) $qty : $qty; // some plugins take whole numbers only
			$key        = md5( 'potoorder' . $i );
			$list[ $i ] = $product->get_price( 'edit' );
			$total      = (float) $list[ $i ] * $qty;
			$sum       += $total;
			$contents[ $key ] = apply_filters(
				'woocommerce_add_cart_item', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter for a new cart line.
				array(
					'key'               => $key,
					'product_id'        => $parent ? $parent : $product->get_id(),
					'variation_id'      => $parent ? $product->get_id() : 0,
					'variation'         => $parent ? $product->get_variation_attributes() : array(),
					'quantity'          => $qty,
					'data'              => $product,
					'data_hash'         => wc_get_cart_item_data_hash( $product ),
					'line_subtotal'     => $total,
					'line_subtotal_tax' => 0,
					'line_total'        => $total,
					'line_tax'          => 0,
				),
				$key
			);
		}
		$cart->set_cart_contents( $contents );
		$cart->set_subtotal( $sum ); // what rules on the order total read
		$cart->set_cart_contents_total( $sum );
		do_action( 'woocommerce_before_calculate_totals', $cart ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- where price plugins set cart prices.
		$out   = array();
		$lines = $cart->get_cart();
		foreach ( $list as $i => $store ) {
			$key   = md5( 'potoorder' . $i );
			$price = isset( $lines[ $key ]['data'] ) && is_a( $lines[ $key ]['data'], 'WC_Product' ) ? $lines[ $key ]['data']->get_price() : null;
			$out[ $i ] = array(
				'price' => is_numeric( $price ) ? (float) $price : null,
				'list'  => is_numeric( $store ) ? (float) $store : null,
			);
		}
		return $out;
	}

	// ---------- the asking side ----------

	private static function sign( $body ) {
		return hash_hmac( 'sha256', 'orderscribe-prices|' . $body, wp_salt( 'auth' ) );
	}

	/** One signed request to the store's own home page. */
	private static function ask( array $part, $customer_id ) {
		$body = (string) wp_json_encode(
			array(
				'id'       => wp_generate_password( 24, false ),
				'time'     => time(),
				'customer' => (int) $customer_id,
				'items'    => $part,
			)
		);
		return wp_remote_post(
			/** The address the store asks itself at, for a store whose server cannot reach its own public address. */
			apply_filters( 'potoorder_storefront_url', home_url( '/' ) ),
			array(
				'timeout'     => 25,
				'redirection' => 0,
				// As WordPress does when it calls its own cron: the store's own certificate may not be known to the server.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
				// A browser's name: price plugins may show robots the plain price.
				'user-agent'  => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36',
				'headers'     => array(
					'content-type'         => 'application/json',
					'x-orderscribe-prices' => self::sign( $body ),
				),
				'body'        => $body,
			)
		);
	}

	/**
	 * @param array $items index => array( product id, quantity in shop units )
	 * @return array|WP_Error see cart_prices()
	 */
	public static function prices( array $items, $customer_id ) {
		if ( null !== self::$job ) {
			return new WP_Error( 'potoorder_storefront', 'nested' ); // never asks while answering
		}
		$out = array();
		foreach ( array_chunk( $items, self::LIMIT, true ) as $part ) {
			$res = self::ask( $part, $customer_id );
			if ( is_wp_error( $res ) ) {
				$res = self::ask( $part, $customer_id ); // a dropped connection is not a reason to stop an order
			}
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$text = (string) wp_remote_retrieve_body( $res );
			$at   = strpos( $text, '{"orderscribe":1' ); // a theme or plugin may print a notice first
			$data = false === $at ? null : json_decode( substr( $text, $at ), true );
			if ( ! is_array( $data ) || ! isset( $data['prices'] ) ) {
				return new WP_Error( 'potoorder_storefront', 'HTTP ' . (int) wp_remote_retrieve_response_code( $res ) );
			}
			if ( '' !== $data['error'] ) {
				return new WP_Error( 'potoorder_storefront', (string) $data['error'] );
			}
			$out += $data['prices'];
		}
		return $out;
	}
}
