<?php
defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > OrderScribe: received orders, upload/paste, review of unmatched lines, settings.
 */
class Potoorder_Admin {
	const SLUG = 'orderscribe';
	const CAP  = 'manage_woocommerce';
	// Mailbox password, API key and service: only administrators. A shop manager could otherwise point the saved
	// mailbox password at a server of their own.
	const SETTINGS_CAP = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		foreach ( array( 'upload', 'paste', 'review', 'retry', 'original', 'settings', 'test_imap', 'connect', 'license', 'buy', 'ms_device', 'ms_poll', 'ms_link', 'ms_paste', 'ms_disconnect' ) as $a ) {
			add_action( 'admin_post_potoorder_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( POTOORDER_FILE ), array( __CLASS__, 'links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'account_notice' ) );
	}

	/** On every admin page: reading has stopped (wrong key, no credit, allowance used up) and only a person can fix it. */
	public static function account_notice() {
		$p = Potoorder_Extractor::problem();
		if ( '' === $p || ! current_user_can( self::CAP ) ) {
			return;
		}
		// Only where orders are handled: WooCommerce screens and this plugin's own page.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$sid    = $screen ? (string) $screen->id : '';
		$own    = false !== strpos( $sid, self::SLUG );
		if ( ! $own && false === strpos( $sid, 'woocommerce' ) && ( ! $screen || 'shop_order' !== $screen->post_type ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error is-dismissible"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__( 'OrderScribe cannot read purchase orders:', 'orderscribe' ),
			esc_html( $own ? $p : __( 'the API key was refused, the credit ran out or the free orders are used up. Fix it in', 'orderscribe' ) ),
			esc_url( self::url( array( 'tab' => 'settings' ) ) ),
			esc_html__( 'Settings', 'orderscribe' )
		);
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'orderscribe' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'OrderScribe', 'orderscribe' ), __( 'OrderScribe', 'orderscribe' ), self::CAP, self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private static function guard( $cap = self::CAP ) {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'orderscribe' ) );
		}
	}

	/** Form parts the settings rows and Microsoft forms may contain; everything else is stripped at output. */
	private static function form_html() {
		$common = array( 'class' => true, 'id' => true, 'style' => true );
		return array(
			'a'      => array( 'href' => true, 'target' => true, 'rel' => true ),
			'br'     => array(),
			'p'      => $common,
			'small'  => array(),
			'strong' => array( 'style' => true ),
			'label'  => array( 'for' => true ),
			'select' => $common + array( 'name' => true ),
			'option' => array( 'value' => true, 'selected' => true ),
			'input'  => $common + array( 'type' => true, 'name' => true, 'value' => true, 'checked' => true, 'placeholder' => true, 'autocomplete' => true, 'required' => true, 'min' => true, 'max' => true, 'step' => true ),
		);
	}

	/** Tags the review table cells may contain; everything else is stripped. */
	private static function cell_html() {
		return array(
			'br'     => array(),
			'small'  => array(),
			'strong' => array(),
			'input'  => array( 'type' => true, 'step' => true, 'min' => true, 'style' => true, 'name' => true, 'value' => true, 'placeholder' => true, 'aria-label' => true ),
		);
	}

	private static function back( array $args ) {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	// ---------- handlers ----------

	public static function handle_upload() {
		self::guard();
		check_admin_referer( 'potoorder_upload' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- file array checked with is_uploaded_file below.
		$f = isset( $_FILES['potoorder_file'] ) ? $_FILES['potoorder_file'] : null;
		if ( ! $f || UPLOAD_ERR_OK !== $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) ) {
			self::back( array( 'msg' => 'nofile' ) );
		}
		if ( ! in_array( strtolower( pathinfo( (string) $f['name'], PATHINFO_EXTENSION ) ), Potoorder_File_Reader::EXT, true ) ) {
			self::back( array( 'msg' => 'badtype' ) );
		}
		// Kept in the private queue folder and read in the background: reading can take longer than a host waits for a page.
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$dir  = Potoorder_Processor::queue_dir();
		$here = function ( $u ) use ( $dir ) {
			return array_merge( $u, array( 'path' => $dir, 'url' => '', 'subdir' => '', 'basedir' => $dir, 'baseurl' => '', 'error' => false ) );
		};
		add_filter( 'upload_dir', $here );
		// The type is checked by its extension when it is read; the stored name is random so nobody can guess it.
		$r = wp_handle_upload(
			$f,
			array(
				'test_form'                => false,
				'test_type'                => false,
				'unique_filename_callback' => function () {
					return wp_generate_password( 32, false, false ) . '.bin';
				},
			)
		);
		remove_filter( 'upload_dir', $here );
		if ( empty( $r['file'] ) ) {
			set_transient( 'potoorder_err_' . get_current_user_id(), isset( $r['error'] ) ? (string) $r['error'] : '', 60 );
			self::back( array( 'msg' => 'err' ) );
		}
		$id = Potoorder_Processor::queue( $r['file'], sanitize_file_name( $f['name'] ), array(), 'upload' );
		self::back( array( 'po' => $id ) );
	}

	public static function handle_paste() {
		self::guard();
		check_admin_referer( 'potoorder_paste' );
		$text  = isset( $_POST['potoorder_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['potoorder_text'] ) ) : '';
		$from  = isset( $_POST['potoorder_from'] ) ? sanitize_email( wp_unslash( $_POST['potoorder_from'] ) ) : '';
		$id    = Potoorder_Processor::queue( '', '', array( 'from' => $from, 'body' => $text ), 'paste' );
		self::back( array( 'po' => $id ) );
	}

	public static function handle_review() {
		self::guard();
		check_admin_referer( 'potoorder_review' );
		$post_id   = isset( $_POST['po'] ) ? absint( $_POST['po'] ) : 0;
		$raw       = isset( $_POST['potoorder_line'] ) ? (array) wp_unslash( $_POST['potoorder_line'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each value sanitized below.
		$overrides = array();
		foreach ( $raw as $i => $v ) {
			$v = sanitize_text_field( $v );
			if ( '' === $v ) {
				continue;
			}
			$pid = ctype_digit( $v ) && wc_get_product( (int) $v ) ? (int) $v : (int) wc_get_product_id_by_sku( $v );
			if ( ! $pid ) {
				self::back( array( 'po' => $post_id, 'msg' => 'badsku', 'sku' => rawurlencode( $v ) ) );
			}
			$overrides[ absint( $i ) ] = $pid;
		}
		$qtys = array();
		foreach ( isset( $_POST['potoorder_qty'] ) ? (array) wp_unslash( $_POST['potoorder_qty'] ) : array() as $i => $v ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- numbers only below.
			$v = (float) str_replace( ',', '.', sanitize_text_field( $v ) );
			if ( $v > 0 ) {
				$qtys[ absint( $i ) ] = $v;
			}
		}
		$res = Potoorder_Processor::create_order( $post_id, $overrides, $qtys );
		if ( is_wp_error( $res ) ) {
			// Keep what the person already chose so they do not type it again.
			$matches = (array) get_post_meta( $post_id, '_potoorder_matches', true );
			foreach ( $overrides as $i => $pid ) {
				$matches[ $i ] = array( 'product_id' => $pid, 'score' => 100, 'how' => 'person' );
			}
			update_post_meta( $post_id, '_potoorder_matches', $matches );
			set_transient( 'potoorder_err_' . get_current_user_id(), $res->get_error_message(), 60 );
			self::back( array( 'po' => $post_id, 'msg' => 'err' ) );
		}
		self::back( array( 'po' => $post_id, 'msg' => 'created' ) );
	}

	/** The original document of a purchase order in review, only for people who may review it. */
	public static function handle_original() {
		self::guard();
		$post_id = isset( $_GET['po'] ) ? absint( $_GET['po'] ) : 0;
		check_admin_referer( 'potoorder_original_' . $post_id );
		$o = Potoorder_Processor::CPT === get_post_type( $post_id ) ? Potoorder_Processor::original( $post_id ) : null;
		if ( ! $o ) {
			wp_die( esc_html__( 'The original is no longer kept.', 'orderscribe' ), '', array( 'response' => 404 ) );
		}
		// Only pictures and PDF open in the page; anything else (an Excel or HTML file a stranger sent) is a download.
		$inline = in_array( $o['type'], array( 'application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true );
		nocache_headers();
		header( 'Content-Type: ' . ( $inline ? $o['type'] : 'application/octet-stream' ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . filesize( $o['path'] ) );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment; filename="' . ( '' !== $o['name'] ? $o['name'] : 'purchase-order' ) . '"' ) );
		readfile( $o['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- a private file sent to the browser.
		exit;
	}

	/** The original next to the lines: a picture, a PDF, or a link to download it. */
	private static function original_html( $post_id ) {
		$o = Potoorder_Processor::original( $post_id );
		if ( ! $o ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=potoorder_original&po=' . (int) $post_id ), 'potoorder_original_' . (int) $post_id );
		echo '<div style="flex:2 1 300px;min-width:0;position:sticky;top:40px"><h3 style="margin-top:0">' . esc_html__( 'Original', 'orderscribe' ) . '</h3>';
		if ( 0 === strpos( $o['type'], 'image/' ) ) {
			printf( '<div style="max-height:calc(100vh - 140px);overflow:auto;border:1px solid #c3c4c7"><a href="%1$s" target="_blank" rel="noopener"><img src="%1$s" alt="%2$s" style="display:block;width:100%%;height:auto"></a></div>', esc_url( $url ), esc_attr__( 'Original purchase order', 'orderscribe' ) );
		} elseif ( 'application/pdf' === $o['type'] ) {
			printf( '<iframe src="%s" title="%s" style="width:100%%;height:80vh;border:1px solid #c3c4c7"></iframe>', esc_url( $url ), esc_attr__( 'Original purchase order', 'orderscribe' ) );
		} else {
			printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( $url ), esc_html__( 'Download the original file', 'orderscribe' ) );
		}
		echo '<p class="description">' . esc_html__( 'Kept in your store until the order is created, at most 30 days.', 'orderscribe' ) . '</p></div>';
	}

	public static function handle_retry() {
		self::guard();
		check_admin_referer( 'potoorder_retry' );
		$post_id = isset( $_POST['po'] ) ? absint( $_POST['po'] ) : 0;
		$ok      = Potoorder_Processor::CPT === get_post_type( $post_id ) && Potoorder_Processor::retry( $post_id );
		self::back( array( 'po' => $post_id, 'msg' => $ok ? 'requeued' : 'gone' ) );
	}

	public static function handle_settings() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_settings' );
		$refused = Potoorder_Settings::save( isset( $_POST['potoorder'] ) ? (array) wp_unslash( $_POST['potoorder'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized per field in save().
		self::back( array( 'tab' => 'settings', 'msg' => $refused ? $refused[0] : 'saved' ) );
	}

	public static function handle_test_imap() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_test_imap' );
		$r = Potoorder_Mailbox::test_connection();
		if ( is_wp_error( $r ) ) {
			set_transient( 'potoorder_err_' . get_current_user_id(), $r->get_error_message(), 60 );
			self::back( array( 'tab' => 'settings', 'msg' => 'err' ) );
		}
		self::back( array( 'tab' => 'settings', 'msg' => 'imapok' ) );
	}

	private static function ms_result( $r ) {
		if ( is_wp_error( $r ) ) {
			set_transient( 'potoorder_err_' . get_current_user_id(), $r->get_error_message(), 60 );
			self::back( array( 'tab' => 'settings', 'msg' => 'err' ) );
		}
		self::back( array( 'tab' => 'settings', 'msg' => true === $r ? 'msok' : 'mswait' ) );
	}

	public static function handle_ms_device() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_ms' );
		$r = Potoorder_Microsoft::start_device();
		self::ms_result( is_wp_error( $r ) ? $r : false );
	}

	public static function handle_ms_poll() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_ms' );
		self::ms_result( Potoorder_Microsoft::poll_device() );
	}

	public static function handle_ms_link() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_ms' );
		Potoorder_Microsoft::start_paste();
		self::back( array( 'tab' => 'settings' ) );
	}

	public static function handle_ms_paste() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_ms' );
		self::ms_result( Potoorder_Microsoft::finish_paste( isset( $_POST['potoorder_ms_url'] ) ? esc_url_raw( wp_unslash( $_POST['potoorder_ms_url'] ) ) : '' ) );
	}

	public static function handle_ms_disconnect() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_ms' );
		Potoorder_Microsoft::disconnect();
		self::back( array( 'tab' => 'settings', 'msg' => 'saved' ) );
	}

	public static function handle_connect() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_connect' );
		$r = Potoorder_Service::connect();
		if ( is_wp_error( $r ) ) {
			set_transient( 'potoorder_err_' . get_current_user_id(), $r->get_error_message(), 60 );
			self::back( array( 'tab' => 'settings', 'msg' => 'err' ) );
		}
		self::back( array( 'tab' => 'settings', 'msg' => 'connected' ) );
	}

	public static function handle_license() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_license' );
		$key = isset( $_POST['potoorder_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['potoorder_license_key'] ) ) : '';
		$r   = Potoorder_Service::license( $key );
		if ( is_wp_error( $r ) ) {
			set_transient( 'potoorder_err_' . get_current_user_id(), $r->get_error_message(), 60 );
			self::back( array( 'tab' => 'settings', 'msg' => 'err' ) );
		}
		Potoorder_Extractor::clear_problem();
		self::back( array( 'tab' => 'settings', 'msg' => 'licensed' ) );
	}

	/** A plan's button: the service opens a card payment page for this store, or changes the plan it already pays for. */
	public static function handle_buy() {
		self::guard( self::SETTINGS_CAP );
		check_admin_referer( 'potoorder_buy' );
		$url = Potoorder_Service::checkout( isset( $_POST['potoorder_plan'] ) ? sanitize_key( wp_unslash( $_POST['potoorder_plan'] ) ) : '' );
		if ( is_wp_error( $url ) ) {
			set_transient( 'potoorder_err_' . get_current_user_id(), $url->get_error_message(), 60 );
			self::back( array( 'tab' => 'settings', 'msg' => 'err' ) );
		}
		if ( is_array( $url ) ) {
			Potoorder_Extractor::clear_problem();
			self::back( array( 'tab' => 'settings', 'msg' => isset( $url['from'] ) && 'now' === $url['from'] ? 'plan_now' : 'plan_next' ) );
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- payment page on checkout.stripe.com or polar.sh, host checked in Potoorder_Service::checkout().
		exit;
	}

	/** "3 of 5 free orders used", from the service. */
	private static function usage_text() {
		$u = Potoorder_Service::usage();
		if ( Potoorder_Service::needs_reconnect( $u ) ) {
			return __( 'The OrderScribe service no longer knows this store. Press Connect again in Settings.', 'orderscribe' );
		}
		if ( is_wp_error( $u ) ) {
			return __( 'OrderScribe service: ', 'orderscribe' ) . $u->get_error_message();
		}
		if ( isset( $u['period'] ) && 'once' === $u['period'] ) {
			/* translators: 1: free orders used, 2: free orders in total */
			return sprintf( __( 'Free purchase orders used: %1$d of %2$d (OrderScribe service)', 'orderscribe' ), (int) $u['used'], (int) $u['limit'] );
		}
		/* translators: 1: orders read this month, 2: monthly allowance */
		$text = sprintf( __( 'Purchase orders read this month: %1$d of %2$d (OrderScribe service)', 'orderscribe' ), (int) $u['used'], (int) $u['limit'] );
		if ( (int) $u['limit'] > 0 && (int) $u['used'] >= 0.8 * (int) $u['limit'] ) {
			$text .= '. ' . __( 'Your plan is almost used up: see the bigger plans in Settings.', 'orderscribe' );
		}
		return $text;
	}

	// ---------- pages ----------

	public static function page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$po  = isset( $_GET['po'] ) ? absint( $_GET['po'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap"><h1>' . esc_html__( 'OrderScribe', 'orderscribe' ) . '</h1>';
		self::notices();
		$admin = current_user_can( self::SETTINGS_CAP );
		$tab   = $admin ? $tab : '';
		echo '<nav class="nav-tab-wrapper">';
		printf( '<a class="nav-tab %s" href="%s">%s</a>', 'settings' !== $tab ? 'nav-tab-active' : '', esc_url( self::url() ), esc_html__( 'Purchase orders', 'orderscribe' ) );
		if ( $admin ) {
			printf( '<a class="nav-tab %s" href="%s">%s</a>', 'settings' === $tab ? 'nav-tab-active' : '', esc_url( self::url( array( 'tab' => 'settings' ) ) ), esc_html__( 'Settings', 'orderscribe' ) );
		}
		echo '</nav>';
		if ( 'settings' === $tab ) {
			self::settings_page();
		} elseif ( $po && Potoorder_Processor::CPT === get_post_type( $po ) ) {
			self::po_page( $po );
		} else {
			self::list_page();
		}
		echo '</div>';
	}

	private static function notices() {
		$msg = isset( $_GET['msg'] ) ? sanitize_key( $_GET['msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$map = array(
			'saved'   => array( 'success', __( 'Settings saved.', 'orderscribe' ) ),
			'created' => array( 'success', __( 'Order created.', 'orderscribe' ) ),
			'imapok'  => array( 'success', __( 'Mailbox connection works.', 'orderscribe' ) ),
			'msok'    => array( 'success', __( 'Microsoft mailbox connected. Purchase orders that arrive from now on are read every 15 minutes.', 'orderscribe' ) ),
			'mswait'  => array( 'warning', __( 'Microsoft has not seen the sign-in yet. Enter the code at microsoft.com/devicelogin, sign in, then press the button again.', 'orderscribe' ) ),
			'connected' => array( 'success', __( 'Connected to the OrderScribe service. You can read purchase orders now.', 'orderscribe' ) ),
			'licensed'  => array( 'success', __( 'Licence key accepted.', 'orderscribe' ) ),
			'plan_now'  => array( 'success', __( 'Your new plan is on.', 'orderscribe' ) ),
			'plan_next' => array( 'success', __( 'Done. The new plan starts with your next payment; until then everything stays as it is.', 'orderscribe' ) ),
			'requeued'  => array( 'success', __( 'The purchase order will be read again in a moment.', 'orderscribe' ) ),
			'gone'      => array( 'error', __( 'This purchase order cannot be read again: its file is no longer kept. Upload it again.', 'orderscribe' ) ),
			'bad_host'  => array( 'error', __( 'Not saved: the IMAP server must be a plain name such as imap.example.com.', 'orderscribe' ) ),
			'bad_port'  => array( 'error', __( 'Not saved: the IMAP port must be a number from 1 to 65535.', 'orderscribe' ) ),
			'bad_mailbox' => array( 'error', __( 'Not saved: the shared mailbox must be an email address.', 'orderscribe' ) ),
			'bad_notify'  => array( 'error', __( 'Not saved: "Send the emails to" must be email addresses separated by commas.', 'orderscribe' ) ),
			'nofile'  => array( 'error', __( 'Choose a file first.', 'orderscribe' ) ),
			'badtype' => array( 'error', __( 'This file type cannot be read. Use PDF, PNG, JPG, CSV, TXT, EML, XLSX or DOCX.', 'orderscribe' ) ),
			'badsku'  => array( 'error', __( 'No product has this SKU or ID: ', 'orderscribe' ) . ( isset( $_GET['sku'] ) ? sanitize_text_field( wp_unslash( $_GET['sku'] ) ) : '' ) ), // phpcs:ignore WordPress.Security.NonceVerification
		);
		if ( 'err' === $msg ) {
			$map['err'] = array( 'error', (string) get_transient( 'potoorder_err_' . get_current_user_id() ) );
		}
		if ( isset( $map[ $msg ] ) ) {
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $map[ $msg ][0] ), esc_html( $map[ $msg ][1] ) );
		}
		if ( ! Potoorder_Settings::ready() && ! has_filter( 'potoorder_pre_extract' ) && current_user_can( self::SETTINGS_CAP ) ) {
			printf( '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>', esc_html__( 'Connect the OrderScribe service to read purchase orders: the first 5 are free, no account needed.', 'orderscribe' ), esc_url( self::url( array( 'tab' => 'settings' ) ) ), esc_html__( 'Settings', 'orderscribe' ) );
		}
		$imap_err = get_option( 'potoorder_imap_error' );
		if ( $imap_err ) {
			printf( '<div class="notice notice-error"><p>%s %s</p></div>', esc_html__( 'Mailbox check failed:', 'orderscribe' ), esc_html( $imap_err ) );
		}
	}

	private static function status_label( $s ) {
		$labels = array(
			'queued'    => __( 'Waiting to be read', 'orderscribe' ),
			'reading'   => __( 'Being read', 'orderscribe' ),
			'created'   => __( 'Order created', 'orderscribe' ),
			'review'    => __( 'Needs review', 'orderscribe' ),
			'duplicate' => __( 'Duplicate (same PO already received)', 'orderscribe' ),
			'not_po'    => __( 'Not a purchase order', 'orderscribe' ),
			'failed'    => __( 'Failed', 'orderscribe' ),
		);
		return isset( $labels[ $s ] ) ? $labels[ $s ] : $s;
	}

	private static function list_page() {
		printf( '<p>%s</p>', esc_html( self::usage_text() ) );
		echo '<div style="display:flex;gap:24px;flex-wrap:wrap">';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="card" style="max-width:420px">';
		wp_nonce_field( 'potoorder_upload' );
		echo '<input type="hidden" name="action" value="potoorder_upload"><h2>' . esc_html__( 'Upload a purchase order', 'orderscribe' ) . '</h2>';
		echo '<p><input type="file" name="potoorder_file" accept="' . esc_attr( '.' . implode( ',.', Potoorder_File_Reader::EXT ) ) . '" required></p>';
		submit_button( __( 'Read and create order', 'orderscribe' ), 'primary', 'submit', false );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="card" style="max-width:520px">';
		wp_nonce_field( 'potoorder_paste' );
		echo '<input type="hidden" name="action" value="potoorder_paste"><h2>' . esc_html__( 'Paste an order email', 'orderscribe' ) . '</h2>';
		echo '<p><input type="email" name="potoorder_from" class="regular-text" placeholder="' . esc_attr__( 'Sender email (finds the customer)', 'orderscribe' ) . '"></p>';
		echo '<p><textarea name="potoorder_text" rows="6" class="large-text" required></textarea></p>';
		submit_button( __( 'Read and create order', 'orderscribe' ), 'secondary', 'submit', false );
		echo '</form></div>';

		$posts = get_posts( array( 'post_type' => Potoorder_Processor::CPT, 'post_status' => 'private', 'numberposts' => 50 ) );
		echo '<h2>' . esc_html__( 'Received purchase orders', 'orderscribe' ) . '</h2>';
		if ( ! $posts ) {
			echo '<p>' . esc_html__( 'Nothing yet.', 'orderscribe' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Received', 'orderscribe' ) . '</th><th>' . esc_html__( 'Source', 'orderscribe' ) . '</th><th>' . esc_html__( 'PO number', 'orderscribe' ) . '</th><th>' . esc_html__( 'Lines', 'orderscribe' ) . '</th><th>' . esc_html__( 'Status', 'orderscribe' ) . '</th><th>' . esc_html__( 'Order', 'orderscribe' ) . '</th></tr></thead><tbody>';
		foreach ( $posts as $p ) {
			$po     = Potoorder_Processor::data( $p->ID );
			$status = get_post_meta( $p->ID, '_potoorder_status', true );
			$order  = (int) get_post_meta( $p->ID, '_potoorder_order_id', true );
			$o      = $order ? wc_get_order( $order ) : null;
			printf(
				'<tr><td><a href="%s">%s</a><br><small>%s</small></td><td>%s</td><td>%s</td><td>%d</td><td>%s</td><td>%s</td></tr>',
				esc_url( self::url( array( 'po' => $p->ID ) ) ),
				esc_html( get_the_date( 'Y-m-d H:i', $p ) ),
				esc_html( $p->post_title ),
				esc_html( get_post_meta( $p->ID, '_potoorder_source', true ) . ' ' . get_post_meta( $p->ID, '_potoorder_from', true ) ),
				esc_html( isset( $po['po_number'] ) ? (string) $po['po_number'] : '' ),
				isset( $po['lines'] ) ? count( $po['lines'] ) : 0,
				esc_html( self::status_label( $status ) ),
				$o ? '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a>' : ''
			);
		}
		echo '</tbody></table>';
	}

	private static function po_page( $post_id ) {
		$po      = Potoorder_Processor::data( $post_id );
		$status  = get_post_meta( $post_id, '_potoorder_status', true );
		$matches = (array) get_post_meta( $post_id, '_potoorder_matches', true );
		$order   = (int) get_post_meta( $post_id, '_potoorder_order_id', true );
		$o       = $order ? wc_get_order( $order ) : null;
		$cust    = (int) get_post_meta( $post_id, '_potoorder_customer', true );

		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( self::url() ), esc_html__( 'All purchase orders', 'orderscribe' ) );
		printf( '<h2>%s</h2>', esc_html( get_the_title( $post_id ) ) );
		printf( '<p><strong>%s</strong> %s', esc_html__( 'Status:', 'orderscribe' ), esc_html( self::status_label( $status ) ) );
		if ( $o ) {
			printf( ' &middot; <a href="%s">%s #%s</a>', esc_url( $o->get_edit_order_url() ), esc_html__( 'Order', 'orderscribe' ), esc_html( $o->get_order_number() ) );
		}
		echo '</p>';
		$err = get_post_meta( $post_id, '_potoorder_error', true );
		if ( $err ) {
			printf( '<div class="notice notice-%s inline"><p>%s</p></div>', 'failed' === $status ? 'error' : 'warning', esc_html( $err ) );
		}
		$scan = (string) get_post_meta( $post_id, '_potoorder_scan', true );
		if ( '' !== $scan ) { // what was done to a scan or photo before reading: straightened, flattened, turned
			printf( '<p class="description">%s</p>', esc_html( $scan ) );
		}
		if ( in_array( $status, array( 'queued', 'reading' ), true ) ) {
			// Reading runs in the background; the page looks again by itself.
			echo '<p>' . esc_html__( 'Reading usually takes under a minute. This page refreshes by itself.', 'orderscribe' ) . '</p>';
			wp_print_inline_script_tag( 'setTimeout(function(){location.reload();},15000);' );
			return;
		}
		if ( 'failed' === $status && Potoorder_Processor::can_retry( $post_id ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'potoorder_retry' );
			echo '<input type="hidden" name="action" value="potoorder_retry"><input type="hidden" name="po" value="' . (int) $post_id . '">';
			submit_button( __( 'Read again', 'orderscribe' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		if ( ! $po ) {
			return;
		}
		$buyer = isset( $po['buyer'] ) ? array_filter( (array) $po['buyer'] ) : array();
		printf(
			'<p>%s %s &middot; %s %s &middot; %s %s</p>',
			esc_html__( 'PO:', 'orderscribe' ),
			esc_html( (string) $po['po_number'] ),
			esc_html__( 'Buyer:', 'orderscribe' ),
			esc_html( implode( ', ', $buyer ) ),
			esc_html__( 'Customer account:', 'orderscribe' ),
			$cust ? '<a href="' . esc_url( get_edit_user_link( $cust ) ) . '">#' . (int) $cust . '</a>' : esc_html__( 'guest (no account found)', 'orderscribe' )
		);
		if ( empty( $po['lines'] ) ) {
			return;
		}
		$editable = 'review' === $status;
		echo '<div style="display:flex;gap:24px;flex-wrap:wrap-reverse;align-items:flex-end"><div style="flex:3 1 460px;min-width:0">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'potoorder_review' );
		echo '<input type="hidden" name="action" value="potoorder_review"><input type="hidden" name="po" value="' . (int) $post_id . '">';
		Potoorder_Prices::prefetch( Potoorder_Processor::price_pairs( $po, $matches ), $cust );
		if ( '' !== Potoorder_Prices::problem() ) {
			echo '<p class="notice notice-warning inline">' . esc_html( Potoorder_Prices::problem() ) . '</p>';
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Their code', 'orderscribe' ) . '</th><th>' . esc_html__( 'Description', 'orderscribe' ) . '</th><th>' . esc_html__( 'Qty', 'orderscribe' ) . '</th><th>' . esc_html__( 'Their price', 'orderscribe' ) . '</th><th>' . esc_html__( 'Your product', 'orderscribe' ) . '</th></tr></thead><tbody>';
		foreach ( $po['lines'] as $i => $line ) {
			$m    = isset( $matches[ $i ] ) ? (array) $matches[ $i ] : array();
			$pid  = ! empty( $m['product_id'] ) ? (int) $m['product_id'] : 0;
			$prod = $pid ? wc_get_product( $pid ) : null;
			$sug  = $editable && ! $prod ? Potoorder_Matcher::prefill( $m ) : 0;
			$sug  = $sug ? wc_get_product( $sug ) : null;
			$shown = $prod ? $prod : $sug;
			if ( $prod ) {
				$cell = esc_html( $prod->get_name() . ( $prod->get_sku() ? ' (' . $prod->get_sku() . ')' : '' ) ) . ' <small>' . esc_html( $m['how'] ) . '</small>';
			} elseif ( $editable ) {
				// Only a guess without a size or colour conflict is pre-filled: a pre-filled wrong product is easy to approve by accident.
				$cell = '<input type="text" name="potoorder_line[' . (int) $i . ']" placeholder="' . esc_attr__( 'SKU or product ID', 'orderscribe' ) . '"' . ( $sug ? ' value="' . esc_attr( $sug->get_sku() ? $sug->get_sku() : $sug->get_id() ) . '"' : '' ) . '>';
				if ( $sug ) {
					/* translators: %s: product name */
					$cell .= '<br><small>' . esc_html( sprintf( __( 'Suggested: %s - check it', 'orderscribe' ), $sug->get_name() ) ) . '</small>';
				} elseif ( ! empty( $m['suggest'] ) && ( $near = wc_get_product( (int) $m['suggest'] ) ) ) {
					/* translators: %s: product name */
					$cell .= '<br><small>' . esc_html( sprintf( __( 'Not sure. Nearest: %s', 'orderscribe' ), $near->get_name() ) ) . '</small>';
				}
			} else {
				$cell = '&mdash;';
			}
			if ( $editable || $prod ) {
				foreach ( self::warnings( $m, $line, $shown ) as $w ) {
					$cell .= '<br><strong>' . esc_html( $w ) . '</strong>';
				}
				if ( ! empty( $m['reason'] ) && 'person' !== $m['how'] ) {
					$cell .= '<br><small>' . esc_html( $m['reason'] ) . '</small>';
				}
			}
			$qty = esc_html( (string) $line['quantity'] . ' ' . (string) $line['unit'] );
			$to  = isset( $m['qty'] ) && $shown && ( $prod || $sug ) ? (float) $m['qty'] : (float) $line['quantity'];
			if ( $editable ) {
				$qty .= '<br><input type="number" step="any" min="0" style="width:6em" name="potoorder_qty[' . (int) $i . ']" value="' . esc_attr( (string) $to ) . '" aria-label="' . esc_attr__( 'Quantity to send', 'orderscribe' ) . '">';
			}
			if ( $editable && isset( $line['second'] ) ) {
				/* translators: %s: how the second reading of a photo gives this line */
				$qty .= '<br><strong>' . esc_html( '' !== (string) $line['second'] ? sprintf( __( 'Check: second reading says %s', 'orderscribe' ), $line['second'] ) : __( 'Check: only one of two readings has this line', 'orderscribe' ) ) . '</strong>';
			}
			if ( abs( $to - (float) $line['quantity'] ) > 0.0001 && $shown ) {
				/* translators: 1: quantity in shop units, 2: product name */
				$qty .= '<br><small>' . esc_html( sprintf( __( '= %1$s x %2$s', 'orderscribe' ), $to, $shown->get_name() ) ) . '</small>';
			}
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( trim( (string) $line['customer_sku'] . ' ' . (string) $line['sku'] ) ),
				esc_html( (string) $line['description'] ),
				wp_kses( $qty, self::cell_html() ),
				wp_kses( self::price_cell( $line, $shown, $to, $cust ), self::cell_html() ),
				wp_kses( $cell, self::cell_html() )
			);
		}
		echo '</tbody></table>';
		if ( $editable ) {
			echo '<p>' . esc_html__( 'Your choice is remembered: next time this customer sends the same code, it matches by itself.', 'orderscribe' ) . '</p>';
			submit_button( __( 'Create order', 'orderscribe' ) );
		}
		echo '</form></div>';
		self::original_html( $post_id );
		echo '</div>';
	}

	/** The buyer's price, and the customer's own price or the price it differs from. */
	private static function price_cell( array $line, $product, $qty, $customer_id ) {
		$out = esc_html( null === $line['unit_price'] ? '' : (string) $line['unit_price'] );
		if ( ! $product ) {
			return $out;
		}
		$dec = wc_get_price_decimals();
		$d   = Potoorder_Prices::dispute( $line, $product, $qty, $customer_id );
		$own = Potoorder_Prices::for_customer( $product, $customer_id, $qty );
		if ( $d ) {
			/* translators: %s: the price this customer pays, per the buyer's unit */
			$out .= '<br><strong>' . esc_html( sprintf( __( 'Yours: %s', 'orderscribe' ), wc_format_decimal( $d['ours'], $dec ) ) ) . '</strong>';
			$out .= '<br><small>' . esc_html( $d['source'] ? $d['source'] : __( 'store price', 'orderscribe' ) ) . '</small>';
		} elseif ( $own ) {
			/* translators: 1: customer price, 2: price plugin name */
			$out .= '<br><small>' . esc_html( sprintf( __( 'Customer price %1$s (%2$s)', 'orderscribe' ), wc_format_decimal( $own['price'], $dec ), $own['source'] ) ) . '</small>';
		}
		return $out;
	}

	/** Plain sentences for the check codes of one line (Potoorder_Matcher::check). */
	private static function warnings( array $m, array $line, $product ) {
		$name = $product ? $product->get_name() : '';
		$text = array(
			'size'   => __( 'Size differs from what they wrote.', 'orderscribe' ),
			'colour' => __( 'Colour differs from what they wrote.', 'orderscribe' ),
			'fit'    => __( 'Size (S/M/L/XL) differs from what they wrote.', 'orderscribe' ),
			/* translators: 1: buyer's price, 2: product name */
			'price'  => sprintf( __( 'Their price %1$s does not fit %2$s: maybe a case instead of a pack.', 'orderscribe' ), (string) $line['unit_price'], $name ),
			/* translators: %s: unit written on the purchase order */
			'unit'   => sprintf( __( 'Check the quantity: they ordered in "%s".', 'orderscribe' ), (string) $line['unit'] ),
			'qty'    => __( 'Check the quantity: they may count single pieces, the shop sells packs.', 'orderscribe' ),
		);
		$out = array();
		foreach ( isset( $m['warn'] ) ? (array) $m['warn'] : array() as $w ) {
			if ( isset( $text[ $w ] ) ) {
				$out[] = $text[ $w ];
			}
		}
		if ( ! empty( $m['ai_error'] ) ) {
			$out[] = __( 'Automatic product choice failed: ', 'orderscribe' ) . $m['ai_error'];
		}
		return $out;
	}

	private static function settings_page() {
		$s = Potoorder_Settings::all();

		// The service: connecting sends the store address to the service and gets a site key back.
		echo '<h2>' . esc_html__( 'How purchase orders are read', 'orderscribe' ) . '</h2>';
		$lost = '' !== $s['site_key'] && Potoorder_Service::active() && Potoorder_Service::needs_reconnect( Potoorder_Service::usage() );
		if ( '' === $s['site_key'] || $lost ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'potoorder_connect' );
			echo '<input type="hidden" name="action" value="potoorder_connect"><p>' . esc_html__( 'OrderScribe service: your first 5 purchase orders are free, no Anthropic account needed. Connecting sends your store address to the service; order files are then sent to it to be read (see the plugin readme).', 'orderscribe' ) . '</p>';
			if ( $lost ) {
				echo '<p class="notice notice-error inline">' . esc_html__( 'The OrderScribe service no longer knows this store. Connect again; a licence key you bought can then be entered again below.', 'orderscribe' ) . '</p>';
			}
			submit_button( $lost ? __( 'Connect again', 'orderscribe' ) : __( 'Connect to the OrderScribe service', 'orderscribe' ), 'primary', 'submit', false );
			echo '</form>';
		} else {
			echo '<p>' . esc_html( self::usage_text() );
			$plan = Potoorder_Service::usage();
			if ( is_array( $plan ) && isset( $plan['plan'] ) && 'free' === $plan['plan'] && ! empty( $plan['upgrade_url'] ) ) {
				echo ' <a href="' . esc_url( $plan['upgrade_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'See plans', 'orderscribe' ) . '</a>';
			}
			echo '</p>';
			self::plans_html( $plan );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'potoorder_license' );
			echo '<input type="hidden" name="action" value="potoorder_license"><label>' . esc_html__( 'Licence key', 'orderscribe' ) . ' <input type="text" name="potoorder_license_key" class="regular-text" autocomplete="off"></label> ';
			submit_button( __( 'Use licence key', 'orderscribe' ), 'secondary', 'submit', false );
			echo '</form>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'potoorder_settings' );
		echo '<input type="hidden" name="action" value="potoorder_settings"><table class="form-table">';
		self::row( __( 'Create orders automatically', 'orderscribe' ), '<label><input type="checkbox" name="potoorder[auto_create]" value="1"' . checked( 'yes', $s['auto_create'], false ) . '> ' . esc_html__( 'When every line matches a product. Otherwise the order waits for your review.', 'orderscribe' ) . '</label>' );
		$opts = '';
		foreach ( array( 'pending' => __( 'Pending payment', 'orderscribe' ), 'on-hold' => __( 'On hold', 'orderscribe' ), 'processing' => __( 'Processing', 'orderscribe' ) ) as $k => $v ) {
			$opts .= '<option value="' . esc_attr( $k ) . '"' . selected( $k, $s['order_status'], false ) . '>' . esc_html( $v ) . '</option>';
		}
		self::row( __( 'New order status', 'orderscribe' ), '<select name="potoorder[order_status]">' . $opts . '</select><p class="description">' . esc_html__( 'Pending payment sends the customer nothing. On hold and Processing make WooCommerce email the customer at once, before anyone has looked at the order.', 'orderscribe' ) . '</p>' );
		self::row( __( 'Prices', 'orderscribe' ), '<label><input type="radio" name="potoorder[price_source]" value="store"' . checked( 'store', $s['price_source'], false ) . '> ' . esc_html__( 'Use my store prices', 'orderscribe' ) . '</label><br><label><input type="radio" name="potoorder[price_source]" value="po"' . checked( 'po', $s['price_source'], false ) . '> ' . esc_html__( 'Use the prices written on the purchase order', 'orderscribe' ) . '</label>' );
		$found = Potoorder_Prices::sources();
		self::row(
			__( 'Customer prices', 'orderscribe' ),
			'<label><input type="checkbox" name="potoorder[customer_prices]" value="1"' . checked( 'yes', $s['customer_prices'], false ) . '> ' . esc_html__( 'Charge each customer their own price from my B2B price plugin', 'orderscribe' ) . '</label><p class="description">'
			/* translators: %s: names of the price plugins found */
			. esc_html( $found ? sprintf( __( 'Found: %s. Used with "Use my store prices".', 'orderscribe' ), implode( ', ', $found ) ) : __( 'None of the price plugins OrderScribe knows by name is active: Wholesale Prices, B2BKing, Whols, WholesaleX, Tiered Pricing Table, Role Based Pricing by Meow Crew, ELEX Role Based Pricing, Product Prices by User Roles, Wholesale for WooCommerce.', 'orderscribe' ) ) . '</p><p><label><input type="checkbox" name="potoorder[cart_prices]" value="1"' . checked( 'yes', $s['cart_prices'], false ) . '> ' . esc_html__( 'I use another price plugin: take the price the customer would see in my shop\'s cart', 'orderscribe' ) . '</label></p>'
		);
		self::row( __( 'Price check', 'orderscribe' ), '<label><input type="checkbox" name="potoorder[price_check]" value="1"' . checked( 'yes', $s['price_check'], false ) . '> ' . esc_html__( 'When their price differs from what the customer pays, the order waits for you', 'orderscribe' ) . '</label><p class="description">' . esc_html__( 'Both prices are shown side by side. Differences under 1% and prices written with or without tax do not count.', 'orderscribe' ) . '</p>' );
		$notify = '';
		foreach ( array( 'all' => __( 'Every purchase order that came by email: created, waiting for you, or not readable', 'orderscribe' ), 'problems' => __( 'Only the ones that wait for you or could not be read', 'orderscribe' ), 'off' => __( 'No emails', 'orderscribe' ) ) as $k => $v ) {
			$notify .= '<label><input type="radio" name="potoorder[notify]" value="' . esc_attr( $k ) . '"' . checked( $k, $s['notify'], false ) . '> ' . esc_html( $v ) . '</label><br>';
		}
		self::row( __( 'Email me when an order is ready', 'orderscribe' ), $notify . '<p class="description">' . esc_html__( 'One short email per purchase order with a link to it. Uploads and pasted text are not emailed: you see them on this page.', 'orderscribe' ) . '</p>' );
		self::row( __( 'Send the emails to', 'orderscribe' ), '<input type="text" name="potoorder[notify_email]" value="' . esc_attr( $s['notify_email'] ) . '" class="regular-text" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '"><p class="description">' . esc_html__( 'Empty = the site admin address. Several addresses: separate them with commas.', 'orderscribe' ) . '</p>' );
		echo '</table><h2>' . esc_html__( 'Mailbox (optional)', 'orderscribe' ) . '</h2>';
		if ( ! Potoorder_Mailbox::available() && ! Potoorder_Mailbox::microsoft() ) {
			echo '<p class="notice notice-warning inline">' . esc_html__( 'The PHP imap extension is not installed on this server, so mailbox checking is off. Upload or paste orders instead.', 'orderscribe' ) . '</p>';
		}
		echo '<table class="form-table">';
		self::row( __( 'Check mailbox every 15 minutes', 'orderscribe' ), '<label><input type="checkbox" name="potoorder[imap_enabled]" value="1"' . checked( 'yes', $s['imap_enabled'], false ) . '> ' . esc_html__( 'Use a separate address such as orders@yourshop.com and forward purchase orders to it.', 'orderscribe' ) . '</label>' );
		self::row( __( 'Mailbox type', 'orderscribe' ), '<label><input type="radio" name="potoorder[mail_provider]" value="imap"' . checked( 'imap', $s['mail_provider'], false ) . '> ' . esc_html__( 'IMAP: your host\'s mail, Gmail with an app password', 'orderscribe' ) . '</label><br><label><input type="radio" name="potoorder[mail_provider]" value="microsoft"' . checked( 'microsoft', $s['mail_provider'], false ) . '> ' . esc_html__( 'Microsoft 365 or Outlook.com (sign in with Microsoft below, no password stored)', 'orderscribe' ) . '</label>' );
		self::row( __( 'IMAP server', 'orderscribe' ), '<input type="text" name="potoorder[imap_host]" value="' . esc_attr( $s['imap_host'] ) . '" class="regular-text" placeholder="imap.example.com"> : <input type="number" name="potoorder[imap_port]" value="' . esc_attr( $s['imap_port'] ) . '" style="width:80px">' );
		self::row( __( 'Username', 'orderscribe' ), '<input type="text" name="potoorder[imap_user]" value="' . esc_attr( $s['imap_user'] ) . '" class="regular-text">' );
		self::row( __( 'Password', 'orderscribe' ), '<input type="password" name="potoorder[imap_pass]" class="regular-text" autocomplete="off" placeholder="' . esc_attr( $s['imap_pass'] ? __( 'Saved. Type to replace.', 'orderscribe' ) : '' ) . '"><p class="description">' . esc_html__( 'A changed server, port or username needs the password typed again.', 'orderscribe' ) . '</p>' );
		self::row( __( 'Folder', 'orderscribe' ), '<input type="text" name="potoorder[imap_folder]" value="' . esc_attr( $s['imap_folder'] ) . '"><p class="description">' . esc_html__( 'IMAP only. A Microsoft mailbox is read in its Inbox. Only email that arrives after the mailbox is connected is read.', 'orderscribe' ) . '</p>' );
		self::row( __( 'Microsoft shared mailbox', 'orderscribe' ), '<input type="email" name="potoorder[ms_mailbox]" value="' . esc_attr( $s['ms_mailbox'] ) . '" class="regular-text" placeholder="orders@yourshop.com"><p class="description">' . esc_html__( 'Optional. A shared mailbox the signed-in account may read. Empty = the signed-in account\'s own Inbox. Changing it asks you to sign in again.', 'orderscribe' ) . '</p>' );
		self::row( __( 'Own Microsoft app ID', 'orderscribe' ), '<input type="text" name="potoorder[ms_client_id]" value="' . esc_attr( $s['ms_client_id'] ) . '" class="regular-text"><p class="description">' . esc_html__( 'Needed for a Microsoft mailbox: the Application (client) ID of an app you registered in Microsoft Entra with the Mail.Read permission.', 'orderscribe' ) . '</p>' );
		self::row( __( 'Only accept from', 'orderscribe' ), '<input type="text" name="potoorder[allowed_sender]" value="' . esc_attr( $s['allowed_sender'] ) . '" class="regular-text" placeholder="@customer.com, buyer@other.com"><p class="description">' . esc_html__( 'Empty = every sender. Orders from senders without a customer account, or from mail that fails the sender check (SPF/DKIM/DMARC), always wait for your review.', 'orderscribe' ) . '</p>' );
		echo '</table>';
		submit_button();
		echo '</form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'potoorder_test_imap' );
		echo '<input type="hidden" name="action" value="potoorder_test_imap">';
		submit_button( __( 'Test mailbox connection', 'orderscribe' ), 'secondary' );
		echo '</form>';
		if ( Potoorder_Mailbox::microsoft() ) {
			self::microsoft_box();
		}
	}

	/** The paid plans side by side; prices and counts come from the service, so they are always today's. */
	private static function plans_html( $usage ) {
		$plans = Potoorder_Service::plans( $usage );
		if ( ! array_filter( wp_list_pluck( $plans, 'can_buy' ) ) ) {
			return;
		}
		$paid  = isset( $usage['plan'] ) && 'free' !== $usage['plan'];
		$limit = $paid ? (int) $usage['limit'] : 0;
		echo '<div style="display:flex;gap:12px;flex-wrap:wrap;max-width:760px;margin:12px 0">';
		foreach ( $plans as $p ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="flex:1 1 200px;box-sizing:border-box;padding:14px 16px;background:#fff;border:' . ( $p['current'] ? '2px solid #2271b1' : '1px solid #c3c4c7' ) . ';border-radius:4px">';
			wp_nonce_field( 'potoorder_buy' );
			echo '<input type="hidden" name="action" value="potoorder_buy"><input type="hidden" name="potoorder_plan" value="' . esc_attr( $p['id'] ) . '">';
			echo '<strong>' . esc_html( $p['name'] ) . '</strong><br><span style="font-size:22px;line-height:1.6">$' . (int) $p['usd'] . '</span> ' . esc_html__( 'a month', 'orderscribe' ) . '<br>';
			/* translators: %s: number of purchase orders */
			echo esc_html( sprintf( __( 'up to %s purchase orders a month', 'orderscribe' ), number_format_i18n( $p['orders'] ) ) ) . '<p style="margin-bottom:0">';
			if ( $p['current'] ) {
				esc_html_e( 'Your plan', 'orderscribe' );
			} elseif ( $p['can_buy'] ) {
				/* translators: %s: plan name */
				submit_button( sprintf( $paid ? __( 'Change to %s', 'orderscribe' ) : __( 'Buy %s', 'orderscribe' ), $p['name'] ), 'standard' === $p['id'] && ! $paid ? 'primary' : 'secondary', 'submit', false, array( 'id' => 'potoorder-plan-' . $p['id'] ) );
				if ( $paid ) {
					echo '<br><small>' . esc_html( $p['orders'] > $limit ? __( 'Starts now. Your card is charged the difference for the rest of this month.', 'orderscribe' ) : __( 'Starts with your next payment. Nothing is charged now.', 'orderscribe' ) ) . '</small>';
				}
			}
			echo '</p></form>';
		}
		echo '</div>';
		if ( ! $paid ) {
			echo '<p class="description">' . esc_html__( 'Every plan does the same; only the number of orders differs. You pay by card on a secure payment page and the plan switches on in this store by itself; no key to copy. Cancel at any time.', 'orderscribe' ) . '</p>';
		}
	}

	private static function ms_form( $action, $html ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'potoorder_ms' );
		echo '<input type="hidden" name="action" value="potoorder_' . esc_attr( $action ) . '">' . wp_kses( $html, self::form_html() ) . '</form>';
	}

	/** Connecting a Microsoft 365 / Outlook.com mailbox: a sign-in code, or (where codes are blocked) sign in and paste the address. */
	private static function microsoft_box() {
		echo '<h2>' . esc_html__( 'Microsoft mailbox', 'orderscribe' ) . '</h2>';
		if ( ! Potoorder_Microsoft::available() ) {
			echo '<p>' . esc_html__( 'Microsoft sign-in is not set up in this copy of the plugin. Enter your own Microsoft app ID above.', 'orderscribe' ) . '</p>';
			return;
		}
		if ( Potoorder_Microsoft::connected() ) {
			/* translators: %s: email address of the connected mailbox */
			self::ms_form( 'ms_disconnect', '<p>' . esc_html( sprintf( __( 'Connected: %s', 'orderscribe' ), Potoorder_Microsoft::account() ) ) . '</p>' . get_submit_button( __( 'Disconnect', 'orderscribe' ), 'secondary', 'submit', false ) );
			return;
		}
		$d = Potoorder_Microsoft::device();
		if ( $d ) {
			/* translators: 1: web address, 2: one-time sign-in code */
			echo '<p>' . wp_kses( sprintf( __( 'Open %1$s, enter the code %2$s and sign in with the mailbox that receives the orders.', 'orderscribe' ), '<a href="' . esc_url( $d['verification_uri'] ) . '" target="_blank" rel="noopener">' . esc_html( $d['verification_uri'] ) . '</a>', '<strong style="font-size:1.4em;letter-spacing:.1em">' . esc_html( $d['user_code'] ) . '</strong>' ), array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ), 'strong' => array( 'style' => true ) ) ) . '</p>';
			self::ms_form( 'ms_poll', get_submit_button( __( 'I have signed in', 'orderscribe' ), 'primary', 'submit', false ) );
		} else {
			self::ms_form( 'ms_device', '<p>' . esc_html__( 'Microsoft shows a code page; you sign in once with the mailbox that receives the orders. Only mail is read, nothing is changed or sent.', 'orderscribe' ) . '</p>' . get_submit_button( __( 'Connect Microsoft mailbox', 'orderscribe' ), 'primary', 'submit', false ) );
		}
		echo '<h3>' . esc_html__( 'If the code is blocked in your organisation', 'orderscribe' ) . '</h3>';
		$p = get_transient( 'potoorder_ms_pkce' );
		if ( ! $p ) {
			self::ms_form( 'ms_link', get_submit_button( __( 'Sign in another way', 'orderscribe' ), 'secondary', 'submit', false ) );
			return;
		}
		echo '<p>' . wp_kses( sprintf( '1. <a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $p['url'] ), esc_html__( 'Sign in with Microsoft', 'orderscribe' ) ), array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) ) ) . '<br>' . esc_html__( '2. You land on an empty page. Copy its whole address from the address bar and paste it here:', 'orderscribe' ) . '</p>';
		self::ms_form( 'ms_paste', '<input type="url" name="potoorder_ms_url" class="large-text" placeholder="https://login.microsoftonline.com/common/oauth2/nativeclient?code=..." required> ' . get_submit_button( __( 'Connect', 'orderscribe' ), 'primary', 'submit', false ) );
	}

	private static function row( $label, $html ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . wp_kses( $html, self::form_html() ) . '</td></tr>';
	}
}
