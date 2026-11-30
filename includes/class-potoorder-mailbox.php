<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optional: checks a mailbox every 15 minutes and queues new purchase-order emails for reading.
 * IMAP needs the PHP imap extension (not bundled with PHP 8.4+; many hosts still offer it).
 * Microsoft 365 and Outlook.com mailboxes are read by Potoorder_Microsoft instead, without it.
 */
class Potoorder_Mailbox {
	const HOOK      = 'potoorder_check_mailbox';
	const SWEEP     = 'potoorder_sweep';
	const CURSOR    = 'potoorder_imap_cursor'; // UIDVALIDITY + the next UID to read: only mail that arrives after connecting
	const LOCK      = 'potoorder_lock';
	const MAX_EMAIL = 10;
	// Files read from one email; more is unusual for one order and each file is one paid read.
	const MAX_FILES = 5;
	const EXT       = Potoorder_File_Reader::EXT;
	// Formats customers send orders in that cannot be read: they become a purchase order that waits for a person.
	const UNREADABLE = array( 'xlsb', 'doc', 'docm', 'msg', 'zip', 'numbers', 'pages' );

	/** Apple Mail and Outlook split a forwarded body into ATT00001.htm pieces: those are the email text, not an order file. */
	public static function body_piece( $name ) {
		return (bool) preg_match( '/^ATT\d{5}\.html?$/i', (string) $name );
	}

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::SWEEP, array( 'Potoorder_Processor', 'sweep' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure' ) );
	}

	public static function schedules( $s ) {
		// WordPress can ask for the schedules before translations may load (the filter is added at plugin load).
		$label                = did_action( 'init' ) ? __( 'Every 15 minutes', 'orderscribe' ) : 'Every 15 minutes';
		$s['potoorder_15min'] = array( 'interval' => 15 * MINUTE_IN_SECONDS, 'display' => $label );
		return $s;
	}

	public static function available() {
		return function_exists( 'imap_open' );
	}

	public static function microsoft() {
		return 'microsoft' === Potoorder_Settings::get( 'mail_provider' );
	}

	public static function schedule() {
		wp_clear_scheduled_hook( self::HOOK );
		if ( 'yes' === Potoorder_Settings::get( 'imap_enabled' ) ) {
			wp_schedule_event( time() + 60, 'potoorder_15min', self::HOOK );
		}
		if ( ! wp_next_scheduled( self::SWEEP ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::SWEEP );
		}
	}

	/** Puts back a schedule that got lost (for example while WooCommerce was switched off). */
	public static function ensure() {
		$on = 'yes' === Potoorder_Settings::get( 'imap_enabled' );
		if ( ( $on && ! wp_next_scheduled( self::HOOK ) ) || ! wp_next_scheduled( self::SWEEP ) ) {
			self::schedule();
		}
	}

	private static function mailbox() {
		$s = Potoorder_Settings::all();
		// Filter: lets a site add c-client flags, e.g. /novalidate-cert for a mail server with its own certificate.
		return apply_filters( 'potoorder_imap_mailbox', sprintf( '{%s:%d/imap/ssl}%s', $s['imap_host'], (int) $s['imap_port'], $s['imap_folder'] ), $s );
	}

	/** @return true|WP_Error */
	public static function test_connection() {
		if ( self::microsoft() ) {
			return Potoorder_Microsoft::test_connection();
		}
		if ( ! self::available() ) {
			return new WP_Error( 'potoorder_imap', __( 'The PHP imap extension is not installed on this server. Ask your host to enable it, or upload orders by hand.', 'orderscribe' ) );
		}
		$s = Potoorder_Settings::all();
		if ( ! Potoorder_Settings::valid_host( $s['imap_host'] ) || '' === $s['imap_pass'] ) {
			return new WP_Error( 'potoorder_imap', __( 'Enter the IMAP server, username and password first.', 'orderscribe' ) );
		}
		$mb = @imap_open( self::mailbox(), $s['imap_user'], $s['imap_pass'], OP_READONLY, 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- errors read below.
		if ( ! $mb ) {
			$e = (string) imap_last_error();
			imap_errors();
			return new WP_Error( 'potoorder_imap', $e );
		}
		imap_close( $mb );
		return true;
	}

	public static function sender_allowed( $from ) {
		$list = array_filter( array_map( 'trim', explode( ',', strtolower( (string) Potoorder_Settings::get( 'allowed_sender' ) ) ) ) );
		if ( ! $list ) {
			return true;
		}
		$from   = strtolower( $from );
		$domain = substr( strrchr( $from, '@' ), 1 );
		foreach ( $list as $item ) {
			if ( $item === $from || ltrim( $item, '@' ) === $domain ) {
				return true;
			}
		}
		return false;
	}

	public static function run() {
		if ( ! class_exists( 'WooCommerce' ) || 'yes' !== Potoorder_Settings::get( 'imap_enabled' ) ) {
			return;
		}
		// Two runs at once (wp-cron and a server cron) would queue the same email twice.
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			if ( time() - (int) get_option( self::LOCK ) < 10 * MINUTE_IN_SECONDS ) {
				return;
			}
			update_option( self::LOCK, time(), false );
		}
		try {
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 180 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- connecting and fetching new mail.
			}
			if ( self::microsoft() ) {
				Potoorder_Microsoft::run();
			} elseif ( self::available() ) {
				self::run_imap();
			}
		} finally {
			delete_option( self::LOCK );
		}
	}

	private static function run_imap() {
		$s = Potoorder_Settings::all();
		if ( ! Potoorder_Settings::valid_host( $s['imap_host'] ) ) {
			return;
		}
		$mb = @imap_open( self::mailbox(), $s['imap_user'], $s['imap_pass'], 0, 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $mb ) {
			update_option( 'potoorder_imap_error', (string) imap_last_error(), false );
			imap_errors();
			return;
		}
		delete_option( 'potoorder_imap_error' );
		$st  = imap_status( $mb, self::mailbox(), SA_UIDNEXT | SA_UIDVALIDITY );
		$cur = get_option( self::CURSOR );
		if ( ! $st ) {
			imap_close( $mb );
			imap_errors();
			return;
		}
		if ( ! is_array( $cur ) || (int) $cur['validity'] !== (int) $st->uidvalidity ) {
			// First run, or the server renumbered the folder: start from mail that arrives from now on.
			update_option( self::CURSOR, array( 'validity' => (int) $st->uidvalidity, 'next' => (int) $st->uidnext ), false );
			imap_close( $mb );
			imap_errors();
			return;
		}
		$next = (int) $cur['next'];
		$uids = array();
		if ( (int) $st->uidnext > $next ) {
			foreach ( (array) imap_fetch_overview( $mb, $next . ':*', FT_UID ) as $o ) {
				if ( isset( $o->uid ) && (int) $o->uid >= $next ) {
					$uids[] = (int) $o->uid; // "n:*" also returns the newest email when nothing is newer than n
				}
			}
		}
		sort( $uids );
		foreach ( array_slice( $uids, 0, self::MAX_EMAIL ) as $uid ) {
			$no = imap_msgno( $mb, $uid );
			if ( ! $no ) {
				continue; // the email was moved or deleted meanwhile
			}
			$header = imap_headerinfo( $mb, $no );
			$from   = isset( $header->from[0] ) ? $header->from[0]->mailbox . '@' . $header->from[0]->host : '';
			$parts  = array( 'body' => '', 'files' => array(), 'unreadable' => array() );
			if ( self::sender_allowed( $from ) ) {
				$subject = isset( $header->subject ) ? self::mime_header( $header->subject ) : '';
				self::walk( $mb, $no, imap_fetchstructure( $mb, $no ), '', $parts );
				$email = array( 'from' => $from, 'subject' => $subject, 'body' => $parts['body'], 'auth' => self::auth_result( (string) imap_fetchheader( $mb, $no ), $from ) );
				self::deliver( $email, $parts );
				imap_setflag_full( $mb, (string) $uid, '\\Seen', ST_UID );
			}
			// The email is queued (its files are saved): move on, so it is never queued twice.
			update_option( self::CURSOR, array( 'validity' => (int) $st->uidvalidity, 'next' => $uid + 1 ), false );
		}
		imap_close( $mb );
		imap_errors(); // c-client's queued warnings (e.g. a dropped connection) would otherwise land in the PHP log as notices
	}

	/** One email -> purchase orders: one per readable file, one waiting for a person per unreadable one, else the text. */
	public static function deliver( array $email, array $parts ) {
		foreach ( $parts['unreadable'] as $name ) {
			Potoorder_Notify::maybe_send( Potoorder_Processor::process( null, $name, $email + array( 'unreadable' => true ), 'email' ) );
		}
		$seen  = array();
		$files = array();
		foreach ( $parts['files'] as $f ) {
			$hash = md5_file( $f['path'] );
			if ( isset( $seen[ $hash ] ) ) {
				wp_delete_file( $f['path'] ); // the same file attached twice
				continue;
			}
			$seen[ $hash ] = true;
			$files[]       = $f;
		}
		foreach ( array_slice( $files, self::MAX_FILES ) as $f ) {
			wp_delete_file( $f['path'] );
			/* translators: %d: number of files read from one email */
			$why = sprintf( __( 'This email has more than %d files; only the first ones were read. Open the email for the rest.', 'orderscribe' ), self::MAX_FILES );
			Potoorder_Notify::maybe_send( Potoorder_Processor::process( null, $f['name'], $email + array( 'unreadable' => $why ), 'email' ) );
		}
		foreach ( array_slice( $files, 0, self::MAX_FILES ) as $f ) {
			Potoorder_Processor::queue( $f['path'], $f['name'], $email, 'email' );
		}
		if ( ! $files && ! $parts['unreadable'] ) {
			Potoorder_Processor::queue( '', '', $email, 'email' );
		}
	}

	/**
	 * The receiving server's own verdict (topmost Authentication-Results header) on the From address:
	 * 'fail' (SPF, DKIM or DMARC failed), 'pass' (DMARC passed, or SPF/DKIM passed for the From domain),
	 * 'none' (no verdict: nothing tells whether the email really comes from that address).
	 */
	public static function auth_result( $raw_header, $from ) {
		$raw_header = preg_replace( '/\r?\n[ \t]+/', ' ', (string) $raw_header );
		if ( ! preg_match_all( '/^Authentication-Results:(.*)$/mi', $raw_header, $m ) ) {
			return 'none';
		}
		// The topmost header is added by the receiving server; lower ones could be written by the sender.
		$ar = $m[1][0];
		if ( preg_match( '/\b(dmarc|spf|dkim)\s*=\s*fail\b/i', $ar ) ) {
			return 'fail';
		}
		if ( preg_match( '/\bdmarc\s*=\s*pass\b/i', $ar ) ) {
			return 'pass';
		}
		$domain = strtolower( (string) substr( (string) strrchr( (string) $from, '@' ), 1 ) );
		if ( '' !== $domain ) {
			$checks = array(
				'/\bdkim\s*=\s*pass\b[^;]*?\bheader\.[di]\s*=\s*@?([a-z0-9.-]+)/i',
				'/\bspf\s*=\s*pass\b[^;]*?\bsmtp\.mailfrom\s*=\s*(?:[^@\s;]*@)?([a-z0-9.-]+)/i',
			);
			foreach ( $checks as $re ) {
				if ( preg_match( $re, $ar, $d ) && self::aligned( strtolower( $d[1] ), $domain ) ) {
					return 'pass';
				}
			}
		}
		return 'none';
	}

	/** Same domain, or one is a subdomain of the other (DMARC's relaxed alignment). */
	private static function aligned( $a, $b ) {
		$a = rtrim( $a, '.' );
		return $a === $b || substr( $a, -strlen( '.' . $b ) ) === '.' . $b || substr( $b, -strlen( '.' . $a ) ) === '.' . $a;
	}

	private static function mime_header( $s ) {
		$out = '';
		foreach ( imap_mime_header_decode( $s ) as $p ) {
			$out .= self::to_utf8( $p->text, $p->charset );
		}
		return $out;
	}

	/**
	 * Text in any charset -> UTF-8. mbstring does not know every charset mail programs use (windows-1257 from a
	 * Latvian Outlook throws a fatal ValueError in PHP 8 and stopped the whole mailbox), so iconv is tried next.
	 */
	private static function to_utf8( $text, $charset ) {
		$cs = strtolower( trim( (string) $charset ) );
		if ( '' === $cs || 'default' === $cs || 'utf-8' === $cs || 'us-ascii' === $cs ) {
			return $text;
		}
		try {
			$out = mb_convert_encoding( $text, 'UTF-8', $charset );
			if ( false !== $out ) {
				return $out;
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- unknown to mbstring, iconv below.
		}
		if ( function_exists( 'iconv' ) ) {
			$out = @iconv( $charset, 'UTF-8//IGNORE', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- an unknown charset only returns false.
			if ( false !== $out ) {
				return $out;
			}
		}
		return $text;
	}

	private static function decode( $data, $encoding ) {
		if ( 3 === (int) $encoding ) {
			return base64_decode( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- MIME attachment.
		}
		if ( 4 === (int) $encoding ) {
			return quoted_printable_decode( $data );
		}
		return $data;
	}

	private static function param( $struct, $name ) {
		foreach ( array( 'dparameters', 'parameters' ) as $k ) {
			if ( ! empty( $struct->{'if' . $k} ) ) {
				foreach ( $struct->$k as $p ) {
					if ( strtolower( $p->attribute ) === $name ) {
						return self::mime_header( $p->value );
					}
				}
			}
		}
		return '';
	}

	private static function add_file( $bytes, $name, array &$parts ) {
		$path = Potoorder_Processor::store_bytes( $bytes );
		if ( '' === $path ) {
			$parts['unreadable'][] = $name; // the disk refused: the email waits for a person instead of being lost
			return;
		}
		$parts['files'][] = array( 'path' => $path, 'name' => $name );
	}

	private static function walk( $mb, $no, $struct, $section, array &$parts ) {
		// A forwarded email attached as .eml: its text is read as its own file, its attachments as attachments.
		if ( 2 === (int) $struct->type && 'RFC822' === strtoupper( (string) $struct->subtype ) && ! empty( $struct->parts ) ) {
			$inner = array( 'body' => '', 'files' => array(), 'unreadable' => array() );
			$sub   = $struct->parts[0];
			if ( empty( $sub->parts ) ) {
				// Plain forwarded email: the whole part is fetched (servers disagree on <section>.1 here; some return the
				// forwarded headers too, which are kept: they help to read who sent the order).
				$raw = (string) imap_fetchbody( $mb, $no, $section );
				$enc = (int) $sub->encoding;
				if ( in_array( $enc, array( 3, 4 ), true ) && preg_match( '/^[A-Za-z][A-Za-z0-9-]*:/', $raw ) && false !== strpos( $raw, "\r\n\r\n" ) ) {
					list( $head, $rest ) = explode( "\r\n\r\n", $raw, 2 );
					$raw                 = $head . "\r\n\r\n" . self::decode( $rest, $enc );
				} elseif ( in_array( $enc, array( 3, 4 ), true ) ) {
					$raw = self::decode( $raw, $enc );
				}
				$raw           = self::to_utf8( $raw, self::param( $sub, 'charset' ) );
				$inner['body'] = 'html' === strtolower( (string) $sub->subtype ) ? Potoorder_File_Reader::html_text( $raw ) : $raw;
			} else {
				self::walk( $mb, $no, $sub, $section, $inner );
			}
			$parts['files']      = array_merge( $parts['files'], $inner['files'] );
			$parts['unreadable'] = array_merge( $parts['unreadable'], $inner['unreadable'] );
			if ( '' !== trim( $inner['body'] ) ) {
				$name = self::param( $struct, 'filename' );
				$name = '' !== $name ? $name : self::param( $struct, 'name' );
				$name = sanitize_file_name( ( '' !== $name ? pathinfo( $name, PATHINFO_FILENAME ) : 'forwarded' ) . '.eml' );
				self::add_file( $inner['body'], $name, $parts );
			}
			return;
		}
		if ( ! empty( $struct->parts ) ) {
			foreach ( $struct->parts as $i => $sub ) {
				self::walk( $mb, $no, $sub, '' === $section ? (string) ( $i + 1 ) : $section . '.' . ( $i + 1 ), $parts );
			}
			return;
		}
		$sec  = '' === $section ? '1' : $section;
		$name = self::param( $struct, 'filename' );
		if ( '' === $name ) {
			$name = self::param( $struct, 'name' );
		}
		if ( '' !== $name ) {
			$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			// Logos and pictures inside the email text are not orders: skip them so they cost nothing.
			// A small attached picture can be a cropped screenshot of an order, so only icon-sized ones are skipped.
			$inline  = ! empty( $struct->ifdisposition ) && 'inline' === strtolower( (string) $struct->disposition );
			$in_text = ! empty( $struct->ifid );
			$icon    = isset( $struct->bytes ) && (int) $struct->bytes < 5000;
			if ( ( 5 === (int) $struct->type && ( $inline || $in_text || $icon ) ) || self::body_piece( $name ) ) {
				return;
			}
			if ( in_array( $ext, self::UNREADABLE, true ) ) {
				$parts['unreadable'][] = sanitize_file_name( $name );
				return;
			}
			if ( in_array( $ext, self::EXT, true ) ) {
				self::add_file( self::decode( imap_fetchbody( $mb, $no, $sec ), $struct->encoding ), sanitize_file_name( $name ), $parts );
			}
			return;
		}
		if ( 0 === (int) $struct->type && '' === $parts['body'] ) {
			$text          = self::decode( imap_fetchbody( $mb, $no, $sec ), $struct->encoding );
			$text          = self::to_utf8( $text, self::param( $struct, 'charset' ) );
			$parts['body'] = 'html' === strtolower( (string) $struct->subtype ) ? Potoorder_File_Reader::html_text( $text ) : $text;
		}
	}
}
