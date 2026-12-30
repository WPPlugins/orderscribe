<?php
defined( 'ABSPATH' ) || exit;

/**
 * A WooCommerce session kept only in memory for one price request (see Potoorder_Storefront): it starts empty, is never
 * saved and sets no cookie. Loaded only after WooCommerce, whose WC_Session it extends.
 */
class Potoorder_Memory_Session extends WC_Session {
	public function init() {
		$this->_customer_id = (string) get_current_user_id();
	}

	public function init_session_cookie() {}

	public function set_customer_session_cookie( $set ) {}

	public function maybe_set_customer_session_cookie() {}

	public function has_session() {
		return false;
	}

	public function get_customer_unique_id() {
		return (string) $this->_customer_id;
	}

	public function get_session_cookie() {
		return false;
	}

	public function get_session_data() {
		return array();
	}

	public function get_session( $customer_id, $default_value = false ) {
		return $default_value;
	}

	public function save_data( $old_session_key = '' ) {}

	public function destroy_session() {}

	public function forget_session() {}

	public function delete_session( $customer_id ) {}

	public function update_session_timestamp( $customer_id, $timestamp ) {}
}
