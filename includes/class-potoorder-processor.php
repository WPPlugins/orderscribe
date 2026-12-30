<?php
defined( 'ABSPATH' ) || exit;

/**
 * One received purchase order = one private "potoorder_po" post that keeps the
 * extracted data, the line matches and the created order id.
 * Status meta: queued | reading | created | review | duplicate | not_po | failed.
 *
 * Uploads, pasted text and emails are queued first and read in the background (Action Scheduler, bundled with
 * WooCommerce): reading can take minutes, longer than a browser or a host waits for a page.
 */
class Potoorder_Processor {
	const CPT   = 'potoorder_po';
	const ASYNC = 'potoorder_read_queued';
	// A read that failed for a reason that passes (busy API, network, allowance or credit used up) is tried again.
	const TRIES = 8;

	public static function register_post_type() {
		register_post_type(
			self::CPT,
			array(
				'public'       => false,
				'show_ui'      => false,
				'rewrite'      => false,
				'query_var'    => false,
				'supports'     => array( 'title' ),
				'can_export'   => true,
				'labels'       => array( 'name' => __( 'Purchase orders', 'orderscribe' ) ),
			)
		);
	}

	// ---------- the queue ----------

	/** Private folder for files that wait to be read: no listing, no web access where the server reads .htaccess, random names. */
	public static function queue_dir() {
		$u   = wp_upload_dir( null, false );
		$dir = trailingslashit( $u['basedir'] ) . 'potoorder-queue';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	/** Saves the bytes of one attachment for reading; returns the path or '' if the disk refused. */
	public static function store_bytes( $bytes ) {
		$path = self::queue_dir() . '/' . wp_generate_password( 32, false, false ) . '.bin';
		return false === file_put_contents( $path, $bytes ) ? '' : $path; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Creates the purchase order record and reads it in the background.
	 *
	 * @param string $path  A file in queue_dir() (moved there by the caller), or '' for text only.
	 * @param string $name  Original file name.
	 * @param array  $email from, subject, body, auth, unreadable (all optional).
	 * @return int potoorder_po post id
	 */
	public static function queue( $path, $name, array $email = array(), $source = 'upload' ) {
		$post_id = self::create_record( $name, $email, $source );
		update_post_meta( $post_id, '_potoorder_status', 'queued' );
		// Slashed: post meta strips backslashes, which would break a Windows path and change the email text.
		update_post_meta( $post_id, '_potoorder_job', wp_slash( array( 'path' => (string) $path, 'name' => (string) $name, 'email' => $email, 'source' => $source ) ) );
		self::schedule( $post_id, 0 );
		return $post_id;
	}

	private static function schedule( $post_id, $delay ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( $delay ) {
				as_schedule_single_action( time() + $delay, self::ASYNC, array( (int) $post_id ), 'orderscribe' );
			} else {
				as_enqueue_async_action( self::ASYNC, array( (int) $post_id ), 'orderscribe' );
			}
			return;
		}
		wp_schedule_single_event( time() + $delay, self::ASYNC, array( (int) $post_id ) );
	}

	/** Reads one queued purchase order (Action Scheduler job). */
	public static function run_queued( $post_id ) {
		$post_id = (int) $post_id;
		$job     = get_post_meta( $post_id, '_potoorder_job', true );
		if ( ! is_array( $job ) || 'queued' !== get_post_meta( $post_id, '_potoorder_status', true ) ) {
			return;
		}
		// One read at a time: two copies of the same order read side by side would both become orders.
		if ( ! add_option( 'potoorder_reading', time(), '', false ) ) {
			if ( time() - (int) get_option( 'potoorder_reading' ) < 15 * MINUTE_IN_SECONDS ) {
				self::schedule( $post_id, MINUTE_IN_SECONDS );
				return;
			}
			update_option( 'potoorder_reading', time(), false );
		}
		self::$reading = true;
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 900 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- reading a long order can take several minutes.
		}
		$tries = (int) get_post_meta( $post_id, '_potoorder_tries', true ) + 1;
		update_post_meta( $post_id, '_potoorder_tries', $tries );
		update_post_meta( $post_id, '_potoorder_status', 'reading' );
		delete_post_meta( $post_id, '_potoorder_retry' );
		$path = (string) $job['path'];
		self::process( '' !== $path && is_readable( $path ) ? $path : null, $job['name'], (array) $job['email'], $job['source'], $post_id );

		if ( get_post_meta( $post_id, '_potoorder_retry', true ) && $tries < self::TRIES ) {
			// 2 min, 8 min, 32 min, about 2 h, 8.5 h, then 12 h between tries: a busy minute passes fast, a top-up takes longer.
			$wait = min( 12 * HOUR_IN_SECONDS, 2 * MINUTE_IN_SECONDS * 4 ** ( $tries - 1 ) );
			update_post_meta( $post_id, '_potoorder_status', 'queued' );
			/* translators: 1: error message, 2: time of the next try */
			update_post_meta( $post_id, '_potoorder_error', wp_slash( sprintf( __( '%1$s Trying again at %2$s.', 'orderscribe' ), get_post_meta( $post_id, '_potoorder_error', true ), wp_date( 'Y-m-d H:i', time() + $wait ) ) ) );
			self::schedule( $post_id, $wait );
		} else {
			if ( 'failed' !== get_post_meta( $post_id, '_potoorder_status', true ) ) {
				self::forget_job( $post_id );
			}
			// Final result (no more tries): tell the store, for purchase orders that came by email.
			Potoorder_Notify::maybe_send( $post_id );
		}
		// A failed read keeps its file for "Read again" until the daily clean-up (sweep) removes it.
		delete_option( 'potoorder_reading' );
		self::$reading = false;
	}

	/** "Read again" for a purchase order that failed. */
	public static function retry( $post_id ) {
		$job = get_post_meta( $post_id, '_potoorder_job', true );
		if ( ! is_array( $job ) || 'failed' !== get_post_meta( $post_id, '_potoorder_status', true ) ) {
			return false;
		}
		if ( '' !== (string) $job['path'] && ! is_readable( $job['path'] ) ) {
			return false;
		}
		update_post_meta( $post_id, '_potoorder_tries', 0 );
		update_post_meta( $post_id, '_potoorder_status', 'queued' );
		delete_post_meta( $post_id, '_potoorder_error' );
		self::schedule( $post_id, 0 );
		return true;
	}

	public static function can_retry( $post_id ) {
		$job = get_post_meta( $post_id, '_potoorder_job', true );
		return is_array( $job ) && empty( $job['email']['unreadable'] ) && ( '' === (string) $job['path'] || is_readable( $job['path'] ) );
	}

	private static function forget_job( $post_id ) {
		$job = get_post_meta( $post_id, '_potoorder_job', true );
		if ( is_array( $job ) && '' !== (string) $job['path'] ) {
			wp_delete_file( $job['path'] );
		}
		delete_post_meta( $post_id, '_potoorder_job' );
	}

	// ---------- the original next to the lines ----------

	/** Days the original stays for a purchase order nobody has approved yet. */
	const ORIGINAL_DAYS = 30;

	/**
	 * Keeps the document of an order for the review screen, in the private folder: the straightened picture or PDF
	 * the lines were read from, or the file as it came. Deleted as soon as the order is created (see drop_original).
	 */
	private static function keep_original( $post_id, $path, $name, $file ) {
		self::drop_original( $post_id );
		$type  = '';
		$bytes = '';
		if ( $file && ! empty( $file['data'] ) ) {
			$type  = (string) $file['media_type'];
			$bytes = (string) base64_decode( $file['data'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the file prepared for the API.
		} elseif ( $path && is_readable( $path ) ) {
			$bytes = (string) file_get_contents( $path );
		}
		$saved = '' === $bytes ? '' : self::store_bytes( $bytes );
		if ( '' !== $saved ) {
			update_post_meta( $post_id, '_potoorder_original', wp_slash( array( 'path' => $saved, 'type' => $type, 'name' => sanitize_file_name( (string) $name ) ) ) );
		}
	}

	/** @return array{path:string,type:string,name:string}|null */
	public static function original( $post_id ) {
		$o = get_post_meta( $post_id, '_potoorder_original', true );
		return is_array( $o ) && ! empty( $o['path'] ) && is_readable( $o['path'] ) ? $o : null;
	}

	public static function drop_original( $post_id ) {
		$o = get_post_meta( $post_id, '_potoorder_original', true );
		if ( is_array( $o ) && ! empty( $o['path'] ) ) {
			wp_delete_file( $o['path'] );
		}
		delete_post_meta( $post_id, '_potoorder_original' );
	}

	/** Daily: files of failed reads older than a week, and files no purchase order refers to (a job that was killed). */
	public static function sweep() {
		$keep = array();
		$ids  = get_posts( array( 'post_type' => self::CPT, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_potoorder_job' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $ids as $id ) {
			$job = get_post_meta( $id, '_potoorder_job', true );
			$old = 'failed' === get_post_meta( $id, '_potoorder_status', true ) && get_post_time( 'U', true, $id ) < time() - WEEK_IN_SECONDS;
			if ( $old ) {
				self::forget_job( $id );
			} elseif ( is_array( $job ) && '' !== (string) $job['path'] ) {
				$keep[ wp_normalize_path( $job['path'] ) ] = true;
			}
		}
		$ids = get_posts( array( 'post_type' => self::CPT, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_potoorder_original' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $ids as $id ) {
			$o = self::original( $id );
			if ( ! $o || 'review' !== get_post_meta( $id, '_potoorder_status', true ) || get_post_time( 'U', true, $id ) < time() - self::ORIGINAL_DAYS * DAY_IN_SECONDS ) {
				self::drop_original( $id );
			} else {
				$keep[ wp_normalize_path( $o['path'] ) ] = true;
			}
		}
		foreach ( (array) glob( self::queue_dir() . '/*.bin' ) as $f ) {
			if ( ! isset( $keep[ wp_normalize_path( $f ) ] ) && filemtime( $f ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $f );
			}
		}
	}

	// ---------- reading ----------

	private static function create_record( $name, array $email, $source ) {
		$subject = isset( $email['subject'] ) ? (string) $email['subject'] : '';
		$title   = $name ? $name : ( $subject ? $subject : __( 'Pasted order', 'orderscribe' ) );
		$post_id = wp_insert_post(
			array(
				'post_type'   => self::CPT,
				'post_status' => 'private',
				'post_title'  => sanitize_text_field( $title ),
			)
		);
		update_post_meta( $post_id, '_potoorder_source', $source );
		update_post_meta( $post_id, '_potoorder_from', sanitize_email( isset( $email['from'] ) ? $email['from'] : '' ) );
		return $post_id;
	}

	/**
	 * Reads one purchase order now.
	 *
	 * @param string|null $path    Uploaded or attached file, or null when the order is in the email text.
	 * @param string      $name    Original file name.
	 * @param array       $email   from, subject, body, auth ('pass' | 'fail' | 'none'), unreadable (all optional).
	 * @param string      $source  upload | email | paste
	 * @param int         $post_id An existing record (from queue()), or 0 to create one.
	 * @return int potoorder_po post id
	 */
	public static function process( $path, $name, array $email = array(), $source = 'upload', $post_id = 0 ) {
		$email   = wp_parse_args( $email, array( 'from' => '', 'subject' => '', 'body' => '', 'auth' => 'none' ) );
		$post_id = $post_id ? (int) $post_id : self::create_record( $name, $email, $source );
		// If the server stops the job half way (time limit), the purchase order must not stay without a status.
		if ( ! self::$open ) {
			register_shutdown_function( array( __CLASS__, 'unfinished' ) );
		}
		self::$open[] = $post_id;

		if ( ! empty( $email['unreadable'] ) ) {
			$why = is_string( $email['unreadable'] ) ? $email['unreadable']
				/* translators: %s: attachment file name */
				: sprintf( __( 'The attachment %s is in a format that cannot be read. Open the email and enter the order by hand, or ask the customer for PDF, Excel (.xlsx or .xls), Word (.docx), CSV or a photo.', 'orderscribe' ), $name );
			return self::fail( $post_id, $why );
		}

		$file = null;
		if ( $path ) {
			$file = Potoorder_File_Reader::read( $path, $name );
			if ( is_wp_error( $file ) ) {
				return self::fail( $post_id, $file->get_error_message() );
			}
			// Kept on the record even when the read fails, so a bad read of a photo can be traced to its preparation.
			update_post_meta( $post_id, '_potoorder_scan', empty( $file['scan'] ) ? '' : sanitize_text_field( $file['scan'] ) );
		}
		$body    = trim( wp_strip_all_tags( $email['body'] ) );
		$context = array();
		if ( $email['from'] ) {
			$context[] = 'From: ' . $email['from'];
		}
		if ( $email['subject'] ) {
			$context[] = 'Subject: ' . $email['subject'];
		}
		if ( '' !== $body ) {
			$context[] = "\n" . $body;
		}
		if ( ! $file && '' === $body ) {
			return self::fail( $post_id, __( 'Nothing to read: no file and no text.', 'orderscribe' ) );
		}

		// The same id on every try of the same purchase order: the service counts it once.
		Potoorder_Extractor::set_order( md5( home_url() . '|' . $post_id . '|' . get_post_field( 'post_date_gmt', $post_id ) ) );
		$po = Potoorder_Extractor::extract( $file, implode( "\n", $context ) );
		Potoorder_Extractor::set_order( '' );
		if ( is_wp_error( $po ) ) {
			if ( Potoorder_Extractor::retriable( $po ) ) {
				update_post_meta( $post_id, '_potoorder_retry', 1 );
			}
			return self::fail( $post_id, $po->get_error_message() );
		}
		Potoorder_Settings::count_one();
		update_post_meta( $post_id, '_potoorder_data', wp_slash( wp_json_encode( $po ) ) );

		if ( ! empty( $po['is_purchase_order'] ) && empty( $po['lines'] ) && $file && ! empty( $file['pages'] ) ) {
			// A blurred photo of an order must not end quietly as "not an order".
			return self::fail( $post_id, __( 'This looks like an order, but its lines cannot be read. Ask the customer for a sharper photo or the original file, or enter the order by hand.', 'orderscribe' ) );
		}
		if ( empty( $po['is_purchase_order'] ) || empty( $po['lines'] ) ) {
			update_post_meta( $post_id, '_potoorder_status', 'not_po' );
			return $post_id;
		}
		self::keep_original( $post_id, $path, $name, $file );

		$notes    = array();
		$sender   = self::find_customer( array( $email['from'] ) );
		$by_staff = $sender && self::is_staff( $sender );
		$doc_mail = isset( $po['buyer']['email'] ) ? (string) $po['buyer']['email'] : '';
		if ( $by_staff ) {
			// The shop's own people forward orders: the buyer is the one in the document, never the forwarding account.
			$customer_id = self::find_customer( array( $doc_mail ) );
			$guest_mail  = $doc_mail;
			$notes[]     = __( 'Forwarded by a store account: the customer was taken from the purchase order itself. Check that it is the right customer.', 'orderscribe' );
		} else {
			$customer_id = self::find_customer( array( $email['from'], $doc_mail ) );
			$guest_mail  = '' !== $email['from'] ? $email['from'] : $doc_mail;
		}
		$buyer = $customer_id ? 'c:' . $customer_id : ( is_email( $guest_mail ) ? 'e:' . strtolower( sanitize_email( $guest_mail ) ) : '' );
		update_post_meta( $post_id, '_potoorder_customer', $customer_id );
		update_post_meta( $post_id, '_potoorder_buyer', $buyer );

		if ( ! empty( $po['po_number'] ) ) {
			update_post_meta( $post_id, '_potoorder_po_number', sanitize_text_field( $po['po_number'] ) );
		}
		$dup = self::find_duplicate( $po, $buyer );
		if ( $dup ) {
			update_post_meta( $post_id, '_potoorder_status', 'duplicate' );
			update_post_meta( $post_id, '_potoorder_order_id', $dup );
			return $post_id;
		}
		// The first copy may still be waiting for a person, so no order exists yet: a resend must not become a second order.
		$dup_po = self::find_waiting_duplicate( $po, $buyer, $post_id );
		if ( $dup_po ) {
			update_post_meta( $post_id, '_potoorder_status', 'duplicate' );
			update_post_meta( $post_id, '_potoorder_duplicate_of', $dup_po );
			return $post_id;
		}

		Potoorder_Prices::reset_cache(); // prices of now, also when several orders are read in one go
		$matches = Potoorder_Matcher::match_all( $po['lines'], $customer_id );
		Potoorder_Prices::prefetch( self::price_pairs( $po, $matches ), $customer_id );
		update_post_meta( $post_id, '_potoorder_matches', wp_slash( $matches ) );

		$all_matched = ! in_array( 0, wp_list_pluck( $matches, 'product_id' ), true ) && ! array_column( $matches, 'unit_check' );
		// Anyone can send an email: an order from an unknown or unverified sender is never created without a person.
		// Trust comes from the sender address only: a buyer email written inside the document is the sender's own claim.
		$trusted = 'email' !== $source || ( $sender && ! $by_staff && 'pass' === $email['auth'] );
		if ( 'email' === $source && 'fail' === $email['auth'] ) {
			$notes[] = __( 'This email failed the sender check (SPF/DKIM/DMARC). It may not come from the address it shows. Check with the customer before creating the order.', 'orderscribe' );
		} elseif ( 'email' === $source && 'pass' !== $email['auth'] ) {
			$notes[] = __( 'The mail server recorded no sender check (SPF/DKIM/DMARC) for this email, so it is not known whether it really comes from the address it shows. Check it before creating the order.', 'orderscribe' );
		}
		$doubt = empty( $po['doubt'] ) ? '' : (string) $po['doubt'];
		if ( '' !== $doubt ) {
			array_unshift( $notes, $doubt );
		}
		$currency = self::currency_problem( $po );
		if ( $currency ) {
			$notes[] = $currency;
		}
		$short = $all_matched ? self::short_stock( $po, $matches ) : '';
		if ( $short ) {
			$notes[] = $short;
		}
		$prices = $all_matched ? self::price_disputes( $po, $matches, $customer_id ) : '';
		if ( $prices ) {
			$notes[] = $prices;
		}
		$unread = Potoorder_Prices::problem();
		if ( '' !== $unread ) {
			$notes[] = $unread;
		}
		if ( $notes ) {
			update_post_meta( $post_id, '_potoorder_error', wp_slash( implode( ' ', $notes ) ) );
		}
		if ( $all_matched && $trusted && '' === $doubt && ! $currency && ! $short && ! $prices && '' === $unread && 'yes' === Potoorder_Settings::get( 'auto_create' ) ) {
			$order_id = self::create_order( $post_id );
			if ( is_wp_error( $order_id ) ) {
				return self::fail( $post_id, $order_id->get_error_message() );
			}
		} else {
			update_post_meta( $post_id, '_potoorder_status', 'review' );
		}
		return $post_id;
	}

	/** Purchase orders started in this request (see unfinished()). */
	private static $open = array();
	private static $reading = false;

	/** Runs at the end of the request, also after a fatal time-limit error: marks what never got a status. */
	public static function unfinished() {
		foreach ( self::$open as $post_id ) {
			if ( in_array( (string) get_post_meta( $post_id, '_potoorder_status', true ), array( '', 'reading' ), true ) ) {
				self::fail( $post_id, __( 'Reading stopped before it finished (the server ended the job). Press Read again, or enter the order by hand.', 'orderscribe' ) );
				Potoorder_Notify::maybe_send( $post_id );
			}
		}
		if ( self::$reading ) {
			delete_option( 'potoorder_reading' );
		}
	}

	private static function fail( $post_id, $message ) {
		update_post_meta( $post_id, '_potoorder_status', 'failed' );
		update_post_meta( $post_id, '_potoorder_error', wp_slash( $message ) );
		return $post_id;
	}

	public static function data( $post_id ) {
		$po = json_decode( (string) get_post_meta( $post_id, '_potoorder_data', true ), true );
		return is_array( $po ) ? $po : array();
	}

	/** Store staff (shop managers, administrators) are never taken as the customer of an order. */
	private static function is_staff( $user_id ) {
		return user_can( $user_id, 'manage_woocommerce' ) || user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'edit_shop_orders' );
	}

	private static function find_customer( array $emails ) {
		foreach ( array_filter( array_map( 'sanitize_email', $emails ) ) as $e ) {
			$u = get_user_by( 'email', $e );
			if ( $u && ! self::is_staff( $u->ID ) ) {
				return (int) $u->ID;
			}
			$ids = get_users( array( 'meta_key' => 'billing_email', 'meta_value' => $e, 'fields' => 'ID', 'number' => 5 ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			foreach ( $ids as $id ) {
				if ( ! self::is_staff( $id ) ) {
					return (int) $id;
				}
			}
			if ( $u ) {
				return (int) $u->ID; // a staff account: process() sees it is staff and looks for the real buyer
			}
		}
		return 0;
	}

	/**
	 * Same PO number from the same buyer already became an order -> do not create a second one.
	 * $buyer: 'c:<customer id>', 'e:<email>' for a buyer without an account, '' when nothing tells who it is.
	 */
	private static function find_duplicate( array $po, $buyer ) {
		if ( empty( $po['po_number'] ) || '' === $buyer ) {
			return 0;
		}
		$ids = wc_get_orders(
			array(
				'limit'      => 50,
				'return'     => 'ids',
				'meta_key'   => '_potoorder_po_number', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => sanitize_text_field( $po['po_number'] ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $ids as $id ) {
			$o = wc_get_order( $id );
			if ( ! $o ) {
				continue;
			}
			$same = 0 === strpos( $buyer, 'c:' )
				? (int) substr( $buyer, 2 ) === (int) $o->get_customer_id()
				: ! $o->get_customer_id() && strtolower( (string) $o->get_billing_email() ) === substr( $buyer, 2 );
			if ( $same ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/** Same PO number from the same buyer is already waiting in review -> return that purchase order's post id. */
	private static function find_waiting_duplicate( array $po, $buyer, $post_id ) {
		if ( empty( $po['po_number'] ) || '' === $buyer ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'    => self::CPT,
				'post_status'  => 'any',
				'numberposts'  => 2,
				'fields'       => 'ids',
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array( 'key' => '_potoorder_po_number', 'value' => sanitize_text_field( $po['po_number'] ) ),
					array( 'key' => '_potoorder_buyer', 'value' => $buyer ),
					array( 'key' => '_potoorder_status', 'value' => 'review' ),
				),
			)
		);
		$ids = array_values( array_diff( array_map( 'intval', $ids ), array( (int) $post_id ) ) );
		return $ids ? $ids[0] : 0;
	}

	/** The purchase order's currency, as an ISO code, or '' when it does not say. */
	public static function currency( array $po ) {
		$c   = strtoupper( trim( isset( $po['currency'] ) ? (string) $po['currency'] : '' ) );
		$sym = array( '€' => 'EUR', '£' => 'GBP', '¥' => 'JPY', 'ZŁ' => 'PLN' );
		$c   = isset( $sym[ $c ] ) ? $sym[ $c ] : $c;
		return preg_match( '/^[A-Z]{3}$/', $c ) ? $c : '';
	}

	/** A sentence when the purchase order is in another currency than the store, else ''. */
	private static function currency_problem( array $po ) {
		$c = self::currency( $po );
		if ( '' === $c || get_woocommerce_currency() === $c ) {
			return '';
		}
		/* translators: 1: currency on the purchase order, 2: store currency */
		return sprintf( __( 'The purchase order is in %1$s, the store sells in %2$s. Check the prices before creating the order; prices from the purchase order are not used.', 'orderscribe' ), $c, get_woocommerce_currency() );
	}

	/** A sentence naming products the store cannot send in that number (stock managed, no backorders), else ''. */
	private static function short_stock( array $po, array $matches ) {
		$short = array();
		foreach ( $po['lines'] as $i => $line ) {
			$p = empty( $matches[ $i ]['product_id'] ) ? null : wc_get_product( $matches[ $i ]['product_id'] );
			if ( ! $p ) {
				continue;
			}
			$qty = isset( $matches[ $i ]['qty'] ) && $matches[ $i ]['qty'] > 0 ? (float) $matches[ $i ]['qty'] : (float) $line['quantity'];
			if ( ! $p->is_in_stock() || ( $p->managing_stock() && ! $p->backorders_allowed() && (float) $p->get_stock_quantity() < $qty ) ) {
				$short[] = $p->get_name();
			}
		}
		/* translators: %s: product names */
		return $short ? sprintf( __( 'Not enough stock for: %s.', 'orderscribe' ), implode( ', ', $short ) ) : '';
	}

	/** Product and quantity in shop units of every matched line, so their prices are asked for in one go. */
	public static function price_pairs( array $po, array $matches, array $qtys = array() ) {
		$out = array();
		foreach ( isset( $po['lines'] ) ? (array) $po['lines'] : array() as $i => $line ) {
			$m   = isset( $matches[ $i ] ) ? (array) $matches[ $i ] : array();
			$pid = ! empty( $m['product_id'] ) ? (int) $m['product_id'] : ( ! empty( $m['suggest'] ) ? (int) $m['suggest'] : 0 );
			$qty = ! empty( $qtys[ $i ] ) ? (float) $qtys[ $i ] : ( ! empty( $m['qty'] ) ? (float) $m['qty'] : max( 1, (float) $line['quantity'] ) );
			if ( $pid ) {
				$out[] = array( $pid, $qty );
			}
		}
		return $out;
	}

	/** A sentence naming the lines whose buyer's price differs from what this customer pays, else ''. */
	private static function price_disputes( array $po, array $matches, $customer_id ) {
		$diff = array();
		foreach ( $po['lines'] as $i => $line ) {
			$p = empty( $matches[ $i ]['product_id'] ) ? null : wc_get_product( $matches[ $i ]['product_id'] );
			if ( ! $p ) {
				continue;
			}
			$qty = isset( $matches[ $i ]['qty'] ) && $matches[ $i ]['qty'] > 0 ? (float) $matches[ $i ]['qty'] : (float) $line['quantity'];
			$d   = Potoorder_Prices::dispute( $line, $p, $qty, $customer_id );
			if ( $d ) {
				/* translators: 1: product name, 2: buyer's price, 3: the price this customer pays */
				$diff[] = sprintf( __( '%1$s (theirs %2$s, yours %3$s)', 'orderscribe' ), $p->get_name(), wc_format_decimal( $d['theirs'], wc_get_price_decimals() ), wc_format_decimal( $d['ours'], wc_get_price_decimals() ) );
			}
		}
		/* translators: %s: products with both prices */
		return $diff ? sprintf( __( 'Their price differs from yours for: %s. Decide which price is right before creating the order.', 'orderscribe' ), implode( ', ', $diff ) ) : '';
	}

	private static function address( $a ) {
		$a   = is_array( $a ) ? $a : array();
		$out = array();
		$map = array(
			'company'   => 'company',
			'email'     => 'email',
			'phone'     => 'phone',
			'address_1' => 'address_1',
			'address_2' => 'address_2',
			'city'      => 'city',
			'state'     => 'state',
			'postcode'  => 'postcode',
			'country'   => 'country',
		);
		foreach ( $map as $from => $to ) {
			if ( ! empty( $a[ $from ] ) ) {
				$out[ $to ] = sanitize_text_field( $a[ $from ] );
			}
		}
		if ( ! empty( $a['name'] ) ) {
			$parts             = preg_split( '/\s+/', trim( $a['name'] ), 2 );
			$out['first_name'] = sanitize_text_field( $parts[0] );
			$out['last_name']  = isset( $parts[1] ) ? sanitize_text_field( $parts[1] ) : '';
		}
		if ( isset( $out['email'] ) && ! is_email( $out['email'] ) ) {
			unset( $out['email'] );
		}
		return $out;
	}

	/**
	 * @param array $overrides line index => product id chosen by a person; remembered for next time.
	 * @param array $qtys      line index => quantity in shop units set by a person.
	 * @return int|WP_Error order id
	 */
	public static function create_order( $post_id, array $overrides = array(), array $qtys = array() ) {
		$po          = self::data( $post_id );
		$matches     = (array) get_post_meta( $post_id, '_potoorder_matches', true );
		$customer_id = (int) get_post_meta( $post_id, '_potoorder_customer', true );
		if ( ! $po || empty( $po['lines'] ) ) {
			return new WP_Error( 'potoorder_order', __( 'No order lines to create.', 'orderscribe' ) );
		}
		if ( (int) get_post_meta( $post_id, '_potoorder_order_id', true ) ) {
			return new WP_Error( 'potoorder_order', __( 'An order was already created from this purchase order.', 'orderscribe' ) );
		}

		foreach ( $overrides as $i => $pid ) {
			$pid = absint( $pid );
			if ( $pid && isset( $po['lines'][ $i ] ) ) {
				$old           = isset( $matches[ $i ] ) ? (array) $matches[ $i ] : array();
				$matches[ $i ] = array_merge( $old, array( 'product_id' => $pid, 'score' => 100, 'how' => 'person' ) );
				if ( empty( $old['suggest'] ) || (int) $old['suggest'] !== $pid ) {
					unset( $matches[ $i ]['qty'] ); // a converted quantity belongs to the suggested product's pack size
				}
				$line     = $po['lines'][ $i ];
				$key_text = ! empty( $line['customer_sku'] ) ? $line['customer_sku'] : $line['description'];
				Potoorder_Settings::remember_alias( $customer_id, $key_text, $pid );
			}
		}
		foreach ( $po['lines'] as $i => $line ) {
			if ( empty( $matches[ $i ]['product_id'] ) ) {
				/* translators: %s: line description */
				return new WP_Error( 'potoorder_order', sprintf( __( 'Line "%s" has no product yet.', 'orderscribe' ), $line['description'] ) );
			}
		}

		$order = wc_create_order( array( 'customer_id' => $customer_id, 'created_via' => 'orderscribe' ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$currency_ok  = '' === self::currency_problem( $po );
		$use_po_price = 'po' === Potoorder_Settings::get( 'price_source' ) && $currency_ok;
		$price_from  = array();
		$price_asked = false;
		if ( ! $use_po_price ) {
			Potoorder_Prices::prefetch( self::price_pairs( $po, $matches, $qtys ), $customer_id );
		}
		foreach ( $po['lines'] as $i => $line ) {
			$product = wc_get_product( $matches[ $i ]['product_id'] );
			if ( ! $product ) {
				$order->delete( true );
				return new WP_Error( 'potoorder_order', __( 'A matched product no longer exists.', 'orderscribe' ) );
			}
			// Shop units: a person's number, else the converted one (1000 cups -> 2 cases of 500), else the PO's.
			if ( isset( $qtys[ $i ] ) && $qtys[ $i ] > 0 ) {
				$qty = (float) $qtys[ $i ];
			} elseif ( isset( $matches[ $i ]['qty'] ) && $matches[ $i ]['qty'] > 0 ) {
				$qty = (float) $matches[ $i ]['qty'];
			} else {
				$qty = max( 1, (float) $line['quantity'] );
			}
			$args = array();
			if ( $use_po_price && isset( $line['unit_price'] ) && is_numeric( $line['unit_price'] ) ) {
				// The buyer's line total stays the same when pieces were turned into packs, and follows a person's number.
				$ours  = ! empty( $matches[ $i ]['qty'] ) ? (float) $matches[ $i ]['qty'] : (float) $line['quantity'];
				$price = null;
				if ( abs( $qty - $ours ) >= 0.000001 ) {
					$price       = Potoorder_Prices::unit_price( $product, $customer_id, $qty );
					$price_asked = true;
				}
				$args['subtotal'] = $args['total'] = Potoorder_Prices::po_line_total( $line, $qty, $ours, $product->get_name(), $price );
			} else {
				// WooCommerce itself would charge the list price here: a wholesale customer pays their own.
				$own = Potoorder_Prices::for_customer( $product, $customer_id, $qty );
				if ( $own ) {
					$args['subtotal'] = Potoorder_Prices::line_total( $product, $qty, $own['price'] );
					$args['total']    = $args['subtotal'];
					$price_from[ $own['source'] ] = true;
				}
			}
			$item_id = $order->add_product( $product, $qty, $args );
			if ( $item_id && ! empty( $line['customer_sku'] ) ) {
				wc_add_order_item_meta( $item_id, __( 'Customer item no.', 'orderscribe' ), sanitize_text_field( $line['customer_sku'] ) );
			}
		}

		$billing  = self::address( isset( $po['buyer'] ) ? $po['buyer'] : array() );
		$shipping = self::address( isset( $po['ship_to'] ) ? $po['ship_to'] : array() );
		if ( $customer_id ) {
			$customer = new WC_Customer( $customer_id );
			$billing  = array_merge( array_filter( $customer->get_billing() ), $billing );
		}
		$buyer = (string) get_post_meta( $post_id, '_potoorder_buyer', true );
		if ( ! $customer_id && 0 === strpos( $buyer, 'e:' ) && empty( $billing['email'] ) ) {
			$billing['email'] = substr( $buyer, 2 ); // so a resent copy from the same guest is known as a duplicate
		}
		$order->set_address( $billing, 'billing' );
		$order->set_address( $shipping ? $shipping : $billing, 'shipping' );
		if ( ! empty( $po['po_number'] ) ) {
			$order->update_meta_data( '_potoorder_po_number', sanitize_text_field( $po['po_number'] ) );
		}
		$order->update_meta_data( '_potoorder_source_post', $post_id );
		$order->calculate_totals();
		$note = __( 'Created by OrderScribe from purchase order', 'orderscribe' ) . ( ! empty( $po['po_number'] ) ? ' ' . $po['po_number'] : '' ) . '.';
		if ( $price_from ) {
			/* translators: %s: price plugin names */
			$note .= "\n" . sprintf( __( 'Customer prices from %s.', 'orderscribe' ), implode( ', ', array_keys( $price_from ) ) );
		}
		if ( ( ! $use_po_price || $price_asked ) && '' !== Potoorder_Prices::problem() ) {
			$note .= "\n" . Potoorder_Prices::problem();
		}
		if ( ! $currency_ok ) {
			$note .= "\n" . self::currency_problem( $po );
		}
		if ( ! empty( $po['notes'] ) ) {
			$note .= "\n" . __( 'Buyer notes:', 'orderscribe' ) . ' ' . sanitize_textarea_field( $po['notes'] );
		}
		$scan = (string) get_post_meta( $post_id, '_potoorder_scan', true );
		if ( '' !== $scan ) {
			$note .= "\n" . $scan;
		}
		$order->add_order_note( $note );
		$order->set_status( Potoorder_Settings::get( 'order_status' ) );
		$order->save();

		update_post_meta( $post_id, '_potoorder_matches', wp_slash( $matches ) );
		update_post_meta( $post_id, '_potoorder_order_id', $order->get_id() );
		update_post_meta( $post_id, '_potoorder_status', 'created' );
		delete_post_meta( $post_id, '_potoorder_error' );
		self::drop_original( $post_id );
		return $order->get_id();
	}
}
