<?php
/**
 * Plugin Name:       OrderScribe - Purchase Order Reader for WooCommerce
 * Description:       Turns purchase orders your B2B customers email you (PDF, Excel, CSV, Word or plain text) into WooCommerce orders. AI reads every line, matches it to your products and creates the order for you.
 * Version:           0.8.5
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Maksims Burcenko
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       orderscribe
 * WC requires at least: 8.0
 * WC tested up to:   11.2
 */

defined( 'ABSPATH' ) || exit;

define( 'POTOORDER_VERSION', '0.8.5' );
define( 'POTOORDER_FILE', __FILE__ );
define( 'POTOORDER_DIR', plugin_dir_path( __FILE__ ) );

require_once POTOORDER_DIR . 'includes/class-potoorder-settings.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-scan.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-file-reader.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-service.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-extractor.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-storefront.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-prices.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-matcher.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-processor.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-notify.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-mailbox.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-microsoft.php';
require_once POTOORDER_DIR . 'includes/class-potoorder-admin.php';

// HPOS compatibility: we only use the WC order CRUD API.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', POTOORDER_FILE, true );
		}
	}
);

// A signed price question from this store to itself is answered before anything else decides who the visitor is.
Potoorder_Storefront::listen();

// The 15-minute schedule is known even while WooCommerce is off: WordPress drops an event whose schedule it does not know.
Potoorder_Mailbox::init();

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'init', array( 'Potoorder_Processor', 'register_post_type' ) );
		add_action( Potoorder_Processor::ASYNC, array( 'Potoorder_Processor', 'run_queued' ) );
		if ( is_admin() ) {
			Potoorder_Admin::init();
		}
	}
);

// Settings > Privacy: suggested text for the site's privacy policy.
add_action(
	'admin_init',
	function () {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				__( 'OrderScribe', 'orderscribe' ),
				wp_kses_post( wpautop( __( 'When we receive a purchase order by email or upload, its contents are sent to the OrderScribe service (https://orderscribe.burcenko.com/privacy), which has them read by Anthropic (https://www.anthropic.com/legal/privacy). This can include the name, email address, phone number and delivery address of the person who placed the order. If a Microsoft 365 or Outlook.com mailbox is connected, the order emails are fetched from Microsoft (https://privacy.microsoft.com/privacystatement). The extracted order is stored in this site\'s database together with the order it created. The original document is kept on this site only while the order waits for a person, at most 30 days.', 'orderscribe' ) ) )
			);
		}
	}
);

register_activation_hook(
	__FILE__,
	function () {
		Potoorder_Mailbox::schedule();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( Potoorder_Mailbox::HOOK );
		wp_clear_scheduled_hook( Potoorder_Mailbox::SWEEP );
	}
);
