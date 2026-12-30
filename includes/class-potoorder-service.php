<?php
defined( 'ABSPATH' ) || exit;

/**
 * The OrderScribe service: reads the orders, so the store needs no AI account of its own.
 * The allowance (free orders, then a paid plan) is counted on the service, not in this plugin.
 */
class Potoorder_Service {
	const URL = 'https://orderscribe.burcenko.com';

	public static function url( $path ) {
		return untrailingslashit( apply_filters( 'potoorder_service_url', self::URL ) ) . $path;
	}

	public static function active() {
		return 'service' === Potoorder_Settings::get( 'mode' );
	}

	/** Messages API address and headers: every order is read through the service. */
	public static function endpoint() {
		return array( self::url( '/v1/messages' ), array( 'authorization' => 'Bearer ' . Potoorder_Settings::get( 'site_key' ) ) );
	}

	private static function call( $method, $path, $body = null, $auth = true ) {
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array( 'content-type' => 'application/json' ),
		);
		if ( $auth ) {
			$args['headers']['authorization'] = 'Bearer ' . Potoorder_Settings::get( 'site_key' );
		}
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::url( $path ), $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'potoorder_service', __( 'Could not reach the OrderScribe service: ', 'orderscribe' ) . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'potoorder_service', $msg, array( 'status' => $code ) );
		}
		return is_array( $data ) ? $data : new WP_Error( 'potoorder_service', __( 'The service answer was empty.', 'orderscribe' ) );
	}

	/**
	 * An iPhone (HEIC), TIFF or BMP photo as JPEG bytes, converted by the service; it keeps nothing.
	 * Works once the store has a site key (Connect has been pressed once).
	 *
	 * @return string|WP_Error
	 */
	public static function jpeg( $path ) {
		$key = (string) Potoorder_Settings::get( 'site_key' );
		if ( '' === $key ) {
			return new WP_Error( 'potoorder_service', __( 'this server has no image converter and the store is not connected to the OrderScribe service.', 'orderscribe' ) );
		}
		$res = wp_remote_post(
			self::url( '/v1/image' ),
			array(
				'timeout' => 60,
				'headers' => array(
					'authorization' => 'Bearer ' . $key,
					'content-type'  => 'application/octet-stream',
				),
				'body'    => (string) file_get_contents( $path ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = (string) wp_remote_retrieve_body( $res );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || '' === $body ) {
			$data = json_decode( $body, true );
			return new WP_Error( 'potoorder_service', isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . (int) wp_remote_retrieve_response_code( $res ) );
		}
		return $body;
	}

	/** Registers this store with the service and switches reading to it. */
	public static function connect() {
		$r = self::call( 'POST', '/v1/sites', array( 'site_url' => home_url() ), false );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( empty( $r['site_key'] ) || ! preg_match( '/^[a-f0-9]{64}$/', $r['site_key'] ) ) {
			return new WP_Error( 'potoorder_service', __( 'The service did not send a site key.', 'orderscribe' ) );
		}
		Potoorder_Settings::set( array( 'mode' => 'service', 'site_key' => $r['site_key'] ) );
		delete_transient( 'potoorder_service_usage' );
		Potoorder_Extractor::clear_problem();
		return true;
	}

	/** Plan, used and limit; cached for five minutes. */
	public static function usage() {
		$u = get_transient( 'potoorder_service_usage' );
		if ( is_array( $u ) ) {
			return $u;
		}
		$u = self::call( 'GET', '/v1/usage' );
		if ( ! is_wp_error( $u ) ) {
			set_transient( 'potoorder_service_usage', $u, 5 * MINUTE_IN_SECONDS );
		}
		return $u;
	}

	/** The service no longer knows this store (its record was deleted): only connecting again helps. */
	public static function needs_reconnect( $usage ) {
		$data = is_wp_error( $usage ) ? $usage->get_error_data() : null;
		return is_array( $data ) && isset( $data['status'] ) && 401 === (int) $data['status'];
	}

	public static function license( $key ) {
		$r = self::call( 'POST', '/v1/license', array( 'license_key' => $key ) );
		delete_transient( 'potoorder_service_usage' );
		return $r;
	}

	/** The paid plans as the service sells them today: id, name, usd a month, orders a month, current, can_buy. */
	public static function plans( $usage ) {
		$out = array();
		foreach ( is_array( $usage ) && isset( $usage['plans'] ) ? (array) $usage['plans'] : array() as $p ) {
			if ( is_array( $p ) && isset( $p['id'], $p['name'], $p['usd'], $p['orders'] ) && preg_match( '/^[a-z]{2,20}$/', (string) $p['id'] ) ) {
				$out[] = array(
					'id'      => (string) $p['id'],
					'name'    => sanitize_text_field( (string) $p['name'] ),
					'usd'     => (int) $p['usd'],
					'orders'  => (int) $p['orders'],
					'current' => ! empty( $p['current'] ),
					'can_buy' => ! empty( $p['can_buy'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * Buys a plan or, when the store already pays by card, moves it to another one.
	 *
	 * @return string|array|WP_Error address of the payment page (only checkout.stripe.com or polar.sh is accepted), or the
	 *                               service's answer array( 'changed' => true, 'plan_name', 'limit', 'from' ) after a change of plan
	 */
	public static function checkout( $plan ) {
		$r = self::call( 'POST', '/v1/checkout', array( 'plan' => $plan ) );
		delete_transient( 'potoorder_service_usage' );
		if ( is_wp_error( $r ) || ! empty( $r['changed'] ) ) {
			return $r;
		}
		$url  = isset( $r['url'] ) ? (string) $r['url'] : '';
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! preg_match( '/^(checkout\.stripe\.com|(.+\.)?polar\.sh)$/', $host ) ) {
			return new WP_Error( 'potoorder_checkout', __( 'The payment page could not be opened. Try again later or write to maksims@burcenko.com.', 'orderscribe' ) );
		}
		return $url;
	}

	/** Called after each order read: the count shown in the plugin goes stale. */
	public static function forget_usage() {
		delete_transient( 'potoorder_service_usage' );
	}
}
