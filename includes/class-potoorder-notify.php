<?php
defined( 'ABSPATH' ) || exit;

/**
 * One email to the store when a purchase order that came in by email has been read:
 * an order was created, it waits for a person, or it could not be read.
 * Uploads and pasted text are not mailed: the person who added them sees the result on the page.
 */
class Potoorder_Notify {
	const STATUSES = array( 'created', 'review', 'failed' );
	const SENT     = '_potoorder_notified';

	/**
	 * Sends the email for this purchase order's final status, once per status.
	 *
	 * @return bool true when an email was handed to wp_mail and accepted.
	 */
	public static function maybe_send( $post_id ) {
		$post_id = (int) $post_id;
		$status  = (string) get_post_meta( $post_id, '_potoorder_status', true );
		$mode    = (string) Potoorder_Settings::get( 'notify' );
		if ( 'email' !== get_post_meta( $post_id, '_potoorder_source', true ) || ! in_array( $status, self::STATUSES, true ) ) {
			return false;
		}
		if ( 'off' === $mode || ( 'problems' === $mode && 'created' === $status ) ) {
			return false;
		}
		// "Read again" on the same purchase order must not repeat an email the store already has.
		if ( get_post_meta( $post_id, self::SENT, true ) === $status ) {
			return false;
		}
		$to = self::recipients();
		if ( ! $to ) {
			return false;
		}
		$mail = apply_filters(
			'potoorder_notify_email',
			array(
				'to'      => $to,
				'subject' => self::subject( $post_id, $status ),
				'message' => self::message( $post_id, $status ),
				'headers' => array( 'Content-Type: text/plain; charset=UTF-8' ),
			),
			$post_id,
			$status
		);
		if ( ! is_array( $mail ) || empty( $mail['to'] ) ) {
			return false; // a filter chose not to send
		}
		$sent = wp_mail( $mail['to'], $mail['subject'], $mail['message'], isset( $mail['headers'] ) ? $mail['headers'] : array() );
		if ( $sent ) {
			update_post_meta( $post_id, self::SENT, $status );
		}
		return (bool) $sent;
	}

	/** @return string[] the addresses from the settings, or the site admin address when none is set. */
	public static function recipients() {
		$list = Potoorder_Settings::parse_emails( (string) Potoorder_Settings::get( 'notify_email' ) );
		if ( ! $list ) {
			$admin = (string) get_option( 'admin_email' );
			$list  = is_email( $admin ) ? array( $admin ) : array();
		}
		return $list;
	}

	private static function subject( $post_id, $status ) {
		$shop = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$po   = (string) get_post_meta( $post_id, '_potoorder_po_number', true );
		$what = '' !== $po ? $po : (string) get_post_field( 'post_title', $post_id, 'raw' );
		if ( 'created' === $status ) {
			/* translators: 1: purchase order number or file name, 2: order number */
			$line = sprintf( __( 'Order #%2$s created from %1$s, please check it', 'orderscribe' ), $what, self::order_number( $post_id ) );
		} elseif ( 'review' === $status ) {
			/* translators: %s: purchase order number or file name */
			$line = sprintf( __( 'Purchase order %s waits for you', 'orderscribe' ), $what );
		} else {
			/* translators: %s: purchase order number or file name */
			$line = sprintf( __( 'Purchase order %s could not be read', 'orderscribe' ), $what );
		}
		// One line only: a subject with a line break could add mail headers.
		return trim( preg_replace( '/[\r\n\t]+/', ' ', '[' . $shop . '] ' . wp_specialchars_decode( $line, ENT_QUOTES ) ) );
	}

	private static function message( $post_id, $status ) {
		$lines = array();
		$note  = trim( (string) get_post_meta( $post_id, '_potoorder_error', true ) );
		if ( 'created' === $status ) {
			$order = wc_get_order( (int) get_post_meta( $post_id, '_potoorder_order_id', true ) );
			$lines[] = $order
				/* translators: 1: order number, 2: order status name */
				? sprintf( __( 'A purchase order that came by email was read and order #%1$s was created with the status %2$s. Check it before the customer is asked to pay or the goods are sent.', 'orderscribe' ), $order->get_order_number(), wc_get_order_status_name( $order->get_status() ) )
				: __( 'A purchase order that came by email was read and an order was created.', 'orderscribe' );
			if ( $order ) {
				$lines[] = __( 'Order:', 'orderscribe' ) . ' ' . $order->get_edit_order_url();
			}
		} elseif ( 'review' === $status ) {
			$lines[] = __( 'A purchase order that came by email was read, but no order was created: it waits for you to check it.', 'orderscribe' );
		} else {
			$lines[] = __( 'A purchase order that came by email could not be read. Open it to read it again, or enter the order by hand.', 'orderscribe' );
		}
		if ( '' !== $note ) {
			$lines[] = '';
			$lines[] = __( 'Why:', 'orderscribe' ) . ' ' . $note;
		}
		$lines[] = '';
		$from = (string) get_post_meta( $post_id, '_potoorder_from', true );
		if ( '' !== $from ) {
			$lines[] = __( 'From:', 'orderscribe' ) . ' ' . $from;
		}
		$po = (string) get_post_meta( $post_id, '_potoorder_po_number', true );
		if ( '' !== $po ) {
			$lines[] = __( 'PO number:', 'orderscribe' ) . ' ' . $po;
		}
		$lines[] = __( 'File or subject:', 'orderscribe' ) . ' ' . (string) get_post_field( 'post_title', $post_id, 'raw' );
		$lines[] = __( 'Purchase order:', 'orderscribe' ) . ' ' . Potoorder_Admin::url( array( 'po' => $post_id ) );
		$lines[] = '';
		$lines[] = '-- ';
		/* translators: %s: link to the plugin settings */
		$lines[] = sprintf( __( 'Sent by OrderScribe. Change who gets these emails, or turn them off: %s', 'orderscribe' ), Potoorder_Admin::url( array( 'tab' => 'settings' ) ) );
		return implode( "\n", $lines );
	}

	private static function order_number( $post_id ) {
		$order = wc_get_order( (int) get_post_meta( $post_id, '_potoorder_order_id', true ) );
		return $order ? $order->get_order_number() : '';
	}
}
