<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin options in one array, plus a monthly counter of read purchase orders (shown, never enforced).
 */
class Potoorder_Settings {
	const OPTION  = 'potoorder_settings';
	const ALIASES = 'potoorder_aliases';
	const USAGE   = 'potoorder_usage';
	// Models offered for an own key; the first one is the default.
	const MODELS = array( 'claude-opus-5-5', 'claude-sonnet-5-5', 'claude-fable-5-1', 'claude-haiku-5-5' );

	public static function defaults() {
		return array(
			'mode'           => 'own', // 'service' = OrderScribe service, 'own' = the store's own Anthropic key, 'wp' = WordPress AI Client.
			'site_key'       => '',
			'api_key'        => '',
			'model'          => self::MODELS[0],
			'auto_create'    => 'yes',
			// Pending payment sends the customer no email: a person can look at the order before WooCommerce writes to them.
			'order_status'   => 'pending',
			'price_source'   => 'store',
			// The customer's own price from a B2B price plugin (Wholesale Prices, B2BKing) instead of the store price.
			'customer_prices' => 'yes',
			// A buyer's price that differs from what the customer pays stops the automatic order.
			'price_check'    => 'yes',
			// An email to the store when a purchase order that came by email is read: 'all', 'problems' or 'off'.
			'notify'         => 'all',
			'notify_email'   => '', // empty = the site admin address
			'imap_enabled'   => 'no',
			'mail_provider'  => 'imap', // 'imap' or 'microsoft' (Microsoft 365 / Outlook.com through Microsoft Graph)
			'ms_client_id'   => '',     // only for a store that registers its own Microsoft app
			'ms_mailbox'     => '',     // a shared mailbox (orders@) the signed-in account may read; empty = its own
			'imap_host'      => '',
			'imap_port'      => 993,
			'imap_user'      => '',
			'imap_pass'      => '',
			'imap_folder'    => 'INBOX',
			'allowed_sender' => '',
		);
	}

	public static function all() {
		return wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** A mail server name: letters, digits, dots and dashes only, so no c-client flags (/novalidate-cert) can be added. */
	public static function valid_host( $host ) {
		return (bool) preg_match( '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/i', (string) $host );
	}

	/** @return string[] codes of fields that were refused (bad_host, bad_port, bad_mailbox) */
	public static function save( array $input ) {
		$old    = self::all();
		$new    = $old;
		$refuse = array();
		foreach ( array( 'imap_user', 'allowed_sender', 'ms_client_id' ) as $k ) {
			if ( isset( $input[ $k ] ) ) {
				$new[ $k ] = sanitize_text_field( $input[ $k ] );
			}
		}
		if ( isset( $input['model'] ) && in_array( $input['model'], self::MODELS, true ) ) {
			$new['model'] = $input['model'];
		}
		if ( isset( $input['imap_host'] ) ) {
			$host = strtolower( trim( sanitize_text_field( $input['imap_host'] ) ) );
			if ( '' === $host || self::valid_host( $host ) ) {
				$new['imap_host'] = $host;
			} else {
				$refuse[] = 'bad_host';
			}
		}
		if ( isset( $input['imap_port'] ) ) {
			$port = absint( $input['imap_port'] );
			if ( $port >= 1 && $port <= 65535 ) {
				$new['imap_port'] = $port;
			} else {
				$refuse[] = 'bad_port';
			}
		}
		if ( isset( $input['imap_folder'] ) ) {
			// Braces would start a new server address inside the mailbox name.
			$folder              = trim( str_replace( array( '{', '}' ), '', sanitize_text_field( $input['imap_folder'] ) ) );
			$new['imap_folder'] = '' !== $folder ? $folder : 'INBOX';
		}
		if ( isset( $input['ms_mailbox'] ) ) {
			$box = sanitize_email( $input['ms_mailbox'] );
			if ( '' === trim( (string) $input['ms_mailbox'] ) || is_email( $box ) ) {
				$new['ms_mailbox'] = $box;
			} else {
				$refuse[] = 'bad_mailbox';
			}
		}
		if ( isset( $input['notify'] ) && in_array( $input['notify'], array( 'all', 'problems', 'off' ), true ) ) {
			$new['notify'] = $input['notify'];
		}
		if ( isset( $input['notify_email'] ) ) {
			$raw  = trim( sanitize_text_field( wp_unslash( (string) $input['notify_email'] ) ) );
			$list = self::parse_emails( $raw );
			$all  = '' === $raw ? array() : array_filter( array_map( 'trim', explode( ',', $raw ) ), 'strlen' );
			if ( count( $list ) === count( $all ) ) {
				$new['notify_email'] = implode( ', ', $list );
			} else {
				$refuse[] = 'bad_notify';
			}
		}
		// Secrets: an empty field keeps the stored value so it never has to be shown again.
		foreach ( array( 'api_key', 'imap_pass' ) as $k ) {
			if ( isset( $input[ $k ] ) && '' !== trim( (string) $input[ $k ] ) ) {
				$new[ $k ] = trim( sanitize_text_field( $input[ $k ] ) );
			}
		}
		// The saved password belongs to one server and account: it is never sent to another one.
		$moved = $new['imap_host'] !== $old['imap_host'] || $new['imap_user'] !== $old['imap_user'] || (int) $new['imap_port'] !== (int) $old['imap_port'];
		if ( $moved && $new['imap_pass'] === $old['imap_pass'] ) {
			$new['imap_pass'] = '';
		}
		foreach ( array( 'auto_create', 'imap_enabled', 'customer_prices', 'price_check' ) as $k ) {
			$new[ $k ] = ! empty( $input[ $k ] ) ? 'yes' : 'no';
		}
		$statuses = array( 'pending', 'on-hold', 'processing' );
		if ( isset( $input['order_status'] ) && in_array( $input['order_status'], $statuses, true ) ) {
			$new['order_status'] = $input['order_status'];
		}
		// The service is chosen with the Connect button (it needs a site key); here only an existing choice can change.
		if ( isset( $input['mode'] ) && in_array( $input['mode'], array( 'service', 'own', 'wp' ), true ) && ( 'own' === $input['mode'] || ( 'wp' === $input['mode'] && self::wp_ai() ) || ( 'service' === $input['mode'] && '' !== $old['site_key'] ) ) ) {
			$new['mode'] = $input['mode'];
		}
		if ( isset( $input['price_source'] ) && in_array( $input['price_source'], array( 'store', 'po' ), true ) ) {
			$new['price_source'] = $input['price_source'];
		}
		if ( isset( $input['mail_provider'] ) && in_array( $input['mail_provider'], array( 'imap', 'microsoft' ), true ) ) {
			$new['mail_provider'] = $input['mail_provider'];
		}
		update_option( self::OPTION, $new, false );
		if ( $new['api_key'] !== $old['api_key'] || $new['mode'] !== $old['mode'] ) {
			Potoorder_Extractor::clear_problem();
		}
		// Another mailbox, or checking switched on again: only mail that arrives from now on is read.
		if ( $moved || $new['imap_folder'] !== $old['imap_folder'] || ( 'yes' === $new['imap_enabled'] && 'yes' !== $old['imap_enabled'] ) ) {
			delete_option( Potoorder_Mailbox::CURSOR );
		}
		if ( $new['ms_mailbox'] !== $old['ms_mailbox'] ) {
			Potoorder_Microsoft::disconnect(); // the sign-in was given for the other mailbox's permissions
		}
		if ( $new['imap_enabled'] !== $old['imap_enabled'] ) {
			Potoorder_Mailbox::schedule();
		}
		return $refuse;
	}

	/** @return string[] the valid addresses in a comma separated list */
	public static function parse_emails( $text ) {
		$out = array();
		foreach ( explode( ',', (string) $text ) as $part ) {
			$mail = sanitize_email( trim( $part ) );
			if ( '' !== $mail && is_email( $mail ) ) {
				$out[] = $mail;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Stores values the plugin sets itself (not from the settings form). */
	public static function set( array $values ) {
		update_option( self::OPTION, array_merge( self::all(), $values ), false );
	}

	/** True when orders can be read: a connected service, an own API key or the WordPress AI Client. */
	public static function ready() {
		$mode = self::get( 'mode' );
		if ( 'wp' === $mode ) {
			return self::wp_ai();
		}
		return 'service' === $mode ? '' !== self::get( 'site_key' ) : '' !== self::get( 'api_key' );
	}

	/** True on WordPress 7.0 and later, where the core AI Client exists. Its provider is set in Settings > Connectors. */
	public static function wp_ai() {
		return function_exists( 'wp_ai_client_prompt' );
	}

	// Purchase orders read this calendar month (information only, nothing is limited).
	public static function usage() {
		$u     = get_option( self::USAGE, array() );
		$month = gmdate( 'Y-m' );
		return ( isset( $u['month'] ) && $u['month'] === $month ) ? (int) $u['count'] : 0;
	}

	public static function count_one() {
		update_option( self::USAGE, array( 'month' => gmdate( 'Y-m' ), 'count' => self::usage() + 1 ), false );
	}

	// "Fix once" memory: a customer's code or description -> product id.
	public static function alias_key( $customer_id, $text ) {
		return (int) $customer_id . '|' . Potoorder_Matcher::norm( $text );
	}

	public static function find_alias( $customer_id, $text ) {
		$a = get_option( self::ALIASES, array() );
		foreach ( array( $customer_id, 0 ) as $cid ) {
			$k = self::alias_key( $cid, $text );
			if ( '' !== Potoorder_Matcher::norm( $text ) && isset( $a[ $k ] ) ) {
				return (int) $a[ $k ];
			}
		}
		return 0;
	}

	public static function remember_alias( $customer_id, $text, $product_id ) {
		if ( '' === Potoorder_Matcher::norm( $text ) ) {
			return;
		}
		$a                                           = get_option( self::ALIASES, array() );
		$a[ self::alias_key( $customer_id, $text ) ] = (int) $product_id;
		update_option( self::ALIASES, $a, false );
	}
}
