<?php
defined( 'ABSPATH' ) || exit;

/**
 * The OrderScribe service: reads orders without an Anthropic account of your own.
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

	/** Messages API address and headers for the chosen way of reading orders. */
	public static function endpoint() {
		if ( self::active() ) {
			return array( self::url( '/v1/messages' ), array( 'authorization' => 'Bearer ' . Potoorder_Settings::get( 'site_key' ) ) );
		}
		return array( Potoorder_Extractor::ENDPOINT, array( 'x-api-key' => Potoorder_Settings::get( 'api_key' ) ) );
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
	 * Works in both reading modes once the store has a site key (Connect has been pressed once).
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

	/** Called after each order read: the count shown in the plugin goes stale. */
	public static function forget_usage() {
		delete_transient( 'potoorder_service_usage' );
	}
}
