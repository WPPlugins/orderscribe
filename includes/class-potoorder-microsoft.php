<?php
defined( 'ABSPATH' ) || exit;

/**
 * Microsoft 365 and Outlook.com mailboxes. Microsoft turned off password sign-in over IMAP and blocks forwarding to
 * outside addresses by default, so these mailboxes are read through Microsoft Graph after the store owner signs in
 * once. No password is stored, only Microsoft's renewable sign-in token, and only mail is read (Mail.Read, plus
 * Mail.Read.Shared for a shared mailbox such as orders@): nothing is changed, moved or sent. Works without the PHP
 * imap extension.
 */
class Potoorder_Microsoft {
	// The OrderScribe app in Microsoft Entra (public client: no secret, so it can ship inside the plugin).
	const CLIENT_ID = '';
	const SCOPE     = 'offline_access User.Read Mail.Read';
	// Added only when a shared mailbox (orders@) is set: reading another mailbox the account has rights to.
	const SHARED    = 'Mail.Read.Shared';
	const TOKEN     = 'potoorder_ms_token';  // refresh token + signed-in account, never autoloaded
	const CURSOR    = 'potoorder_ms_cursor'; // received time of the last read email + ids read at that same second
	const NATIVE    = 'https://login.microsoftonline.com/common/oauth2/nativeclient';

	public static function client_id() {
		$own = trim( (string) Potoorder_Settings::get( 'ms_client_id' ) );
		return apply_filters( 'potoorder_ms_client_id', '' !== $own ? $own : self::CLIENT_ID );
	}

	/** Filter: lets a test point the plugin at a local copy of the Microsoft endpoints. */
	private static function url( $which, $path = '' ) {
		$base = apply_filters(
			'potoorder_ms_endpoints',
			array(
				'login' => 'https://login.microsoftonline.com/common/oauth2/v2.0/',
				'graph' => 'https://graph.microsoft.com/v1.0/',
			)
		);
		return $base[ $which ] . $path;
	}

	public static function scope() {
		return '' !== self::shared() ? self::SCOPE . ' ' . self::SHARED : self::SCOPE;
	}

	/** The shared mailbox to read, or '' for the signed-in account's own. */
	public static function shared() {
		return (string) Potoorder_Settings::get( 'ms_mailbox' );
	}

	/** Graph path of the mailbox that is read. */
	private static function box() {
		return '' !== self::shared() ? 'users/' . rawurlencode( self::shared() ) : 'me';
	}

	public static function available() {
		return '' !== self::client_id();
	}

	public static function connected() {
		$t = get_option( self::TOKEN );
		return is_array( $t ) && ! empty( $t['refresh'] );
	}

	public static function account() {
		$t = get_option( self::TOKEN );
		return is_array( $t ) && isset( $t['account'] ) ? (string) $t['account'] : '';
	}

	public static function disconnect() {
		delete_option( self::TOKEN );
		delete_option( self::CURSOR );
		delete_transient( 'potoorder_ms_access' );
		delete_transient( 'potoorder_ms_device' );
		delete_transient( 'potoorder_ms_pkce' );
	}

	private static function login( $path, array $body ) {
		$r = wp_remote_post( self::url( 'login', $path ), array( 'timeout' => 30, 'body' => $body + array( 'client_id' => self::client_id() ) ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$data = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( ! is_array( $data ) ) {
			/* translators: %d: HTTP status code */
			return new WP_Error( 'potoorder_ms', sprintf( __( 'Microsoft sign-in did not answer (HTTP %d).', 'orderscribe' ), wp_remote_retrieve_response_code( $r ) ) );
		}
		if ( isset( $data['error'] ) ) {
			$desc = isset( $data['error_description'] ) ? strtok( (string) $data['error_description'], "\r\n" ) : '';
			return new WP_Error( 'potoorder_ms_' . $data['error'], self::explain( (string) $data['error'], $desc ) );
		}
		return $data;
	}

	/** Microsoft's sign-in errors in words a store owner can act on; the original text stays for support. */
	private static function explain( $code, $desc ) {
		if ( false !== strpos( $desc, 'AADSTS53003' ) || false !== strpos( $desc, 'AADSTS50199' ) ) {
			return __( 'Your organisation blocks sign-in with a code. Use the second way below (sign in, then paste the address).', 'orderscribe' ) . ' (' . $desc . ')';
		}
		if ( false !== strpos( $desc, 'AADSTS65001' ) || false !== strpos( $desc, 'AADSTS90094' ) || 'consent_required' === $code ) {
			return __( 'Your organisation needs an administrator to allow OrderScribe to read mail. Ask the Microsoft 365 administrator to sign in here once.', 'orderscribe' ) . ' (' . $desc . ')';
		}
		if ( 'invalid_grant' === $code ) {
			return __( 'The Microsoft sign-in has expired or was withdrawn. Connect the mailbox again.', 'orderscribe' ) . ' (' . $desc . ')';
		}
		return trim( $code . ': ' . $desc );
	}

	// ---------- way 1: a code typed at microsoft.com/devicelogin ----------

	/** @return array|WP_Error user_code, verification_uri, expires */
	public static function start_device() {
		$d = self::login( 'devicecode', array( 'scope' => self::scope() ) );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$d['expires'] = time() + (int) $d['expires_in'];
		set_transient( 'potoorder_ms_device', $d, (int) $d['expires_in'] );
		return $d;
	}

	public static function device() {
		return get_transient( 'potoorder_ms_device' );
	}

	/** @return true|false|WP_Error true = connected, false = not signed in yet */
	public static function poll_device() {
		$d = self::device();
		if ( ! $d ) {
			return new WP_Error( 'potoorder_ms', __( 'The sign-in code has expired. Start again.', 'orderscribe' ) );
		}
		$t = self::login(
			'token',
			array(
				'grant_type'  => 'urn:ietf:params:oauth:grant-type:device_code',
				'device_code' => $d['device_code'],
			)
		);
		if ( is_wp_error( $t ) ) {
			if ( in_array( $t->get_error_code(), array( 'potoorder_ms_authorization_pending', 'potoorder_ms_slow_down' ), true ) ) {
				return false;
			}
			delete_transient( 'potoorder_ms_device' );
			return $t;
		}
		delete_transient( 'potoorder_ms_device' );
		return self::store( $t );
	}

	// ---------- way 2: sign in in the browser, paste the address of the blank page ----------

	/** For organisations that block sign-in codes. PKCE: the code in the pasted address is useless without this site's secret. */
	public static function start_paste() {
		$verifier = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE.
		$state    = wp_generate_password( 24, false );
		// add_query_arg() does not encode values; the scope has spaces and redirect_uri is itself an address.
		$url      = self::url( 'login', 'authorize' ) . '?' . http_build_query(
			array(
				'client_id'             => self::client_id(),
				'response_type'         => 'code',
				'redirect_uri'          => self::NATIVE,
				'response_mode'         => 'query',
				'scope'                 => self::scope(),
				'state'                 => $state,
				'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE.
				'code_challenge_method' => 'S256',
				'prompt'                => 'select_account',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		set_transient( 'potoorder_ms_pkce', array( 'verifier' => $verifier, 'state' => $state, 'url' => $url ), HOUR_IN_SECONDS );
		return $url;
	}

	/** @return true|WP_Error */
	public static function finish_paste( $pasted ) {
		$p = get_transient( 'potoorder_ms_pkce' );
		$q = array();
		wp_parse_str( (string) wp_parse_url( trim( (string) $pasted ), PHP_URL_QUERY ), $q );
		if ( ! $p ) {
			return new WP_Error( 'potoorder_ms', __( 'This sign-in has expired. Open the sign-in link again.', 'orderscribe' ) );
		}
		if ( isset( $q['error'] ) ) {
			return new WP_Error( 'potoorder_ms', self::explain( (string) $q['error'], isset( $q['error_description'] ) ? (string) $q['error_description'] : '' ) );
		}
		if ( empty( $q['code'] ) || ! isset( $q['state'] ) || ! hash_equals( $p['state'], (string) $q['state'] ) ) {
			return new WP_Error( 'potoorder_ms', __( 'This is not the address from the sign-in started here. Open the sign-in link again and copy the whole address of the blank page.', 'orderscribe' ) );
		}
		$t = self::login(
			'token',
			array(
				'grant_type'    => 'authorization_code',
				'code'          => (string) $q['code'],
				'redirect_uri'  => self::NATIVE,
				'code_verifier' => $p['verifier'],
				'scope'         => self::scope(),
			)
		);
		delete_transient( 'potoorder_ms_pkce' );
		return is_wp_error( $t ) ? $t : self::store( $t );
	}

	// ---------- tokens ----------

	private static function store( array $t ) {
		set_transient( 'potoorder_ms_access', $t['access_token'], max( 60, (int) $t['expires_in'] - 120 ) );
		$me      = self::graph( 'me?$select=mail,userPrincipalName' );
		$account = is_array( $me ) ? ( ! empty( $me['mail'] ) ? $me['mail'] : (string) $me['userPrincipalName'] ) : '';
		update_option( self::TOKEN, array( 'refresh' => $t['refresh_token'], 'account' => $account ), false );
		// Only email that arrives from now on is read, as with a new orders@ address; the inbox's history is left alone.
		update_option( self::CURSOR, array( 'time' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'ids' => array() ), false );
		delete_option( 'potoorder_imap_error' );
		return true;
	}

	/** @return string|WP_Error */
	private static function access_token() {
		$a = get_transient( 'potoorder_ms_access' );
		if ( $a ) {
			return $a;
		}
		$t = get_option( self::TOKEN );
		if ( ! is_array( $t ) || empty( $t['refresh'] ) ) {
			return new WP_Error( 'potoorder_ms', __( 'The Microsoft mailbox is not connected.', 'orderscribe' ) );
		}
		$n = self::login( 'token', array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh'], 'scope' => self::scope() ) );
		if ( is_wp_error( $n ) ) {
			if ( 'potoorder_ms_invalid_grant' === $n->get_error_code() ) {
				delete_option( self::TOKEN ); // dead for good: the settings page then offers to connect again
			}
			return $n;
		}
		// Microsoft hands out a new refresh token each time; the old one stops working later.
		$t['refresh'] = ! empty( $n['refresh_token'] ) ? $n['refresh_token'] : $t['refresh'];
		update_option( self::TOKEN, $t, false );
		set_transient( 'potoorder_ms_access', $n['access_token'], max( 60, (int) $n['expires_in'] - 120 ) );
		return $n['access_token'];
	}

	/** @return array|string|WP_Error decoded JSON, or the raw bytes when $raw */
	private static function graph( $path, $raw = false, $retry = true ) {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$r = wp_remote_get(
			self::url( 'graph', $path ),
			array(
				'timeout' => 60,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					// The HTML body, turned to text by the same reader as IMAP mail, so order tables keep their rows and cells.
					'Prefer'        => 'outlook.body-content-type="html"',
				),
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$body = wp_remote_retrieve_body( $r );
		if ( 401 === $code && $retry ) {
			// Microsoft can end a session early (password changed, admin sign-out): renew once, then give up.
			delete_transient( 'potoorder_ms_access' );
			return self::graph( $path, $raw, false );
		}
		if ( $code >= 300 ) {
			$e = json_decode( $body, true );
			$m = isset( $e['error']['message'] ) ? $e['error']['message'] : '';
			/* translators: 1: HTTP status code, 2: Microsoft's message */
			return new WP_Error( 'potoorder_ms_graph', sprintf( __( 'Microsoft mailbox: HTTP %1$d %2$s', 'orderscribe' ), $code, $m ) );
		}
		return $raw ? $body : json_decode( $body, true );
	}

	/** @return true|WP_Error */
	public static function test_connection() {
		$r = self::graph( self::box() . '/mailFolders/inbox?$select=totalItemCount' );
		return is_wp_error( $r ) ? $r : true;
	}

	// ---------- reading mail ----------

	public static function run() {
		$c = get_option( self::CURSOR, array( 'time' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'ids' => array() ) );
		// Read by arrival time, not by "unread": an order the owner has already opened in Outlook is still read.
		$list = self::graph(
			self::box() . '/mailFolders/inbox/messages?' . http_build_query(
				array(
					'$filter'  => 'receivedDateTime ge ' . $c['time'],
					'$orderby' => 'receivedDateTime asc',
					'$top'     => Potoorder_Mailbox::MAX_EMAIL + count( $c['ids'] ),
					'$select'  => 'id,subject,from,receivedDateTime,body,hasAttachments,internetMessageHeaders',
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			)
		);
		if ( is_wp_error( $list ) ) {
			update_option( 'potoorder_imap_error', $list->get_error_message(), false );
			return;
		}
		delete_option( 'potoorder_imap_error' );
		$done = 0;
		foreach ( (array) $list['value'] as $m ) {
			if ( in_array( $m['id'], $c['ids'], true ) ) {
				continue;
			}
			if ( $done++ >= Potoorder_Mailbox::MAX_EMAIL ) {
				break;
			}
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 180 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- reading one emailed order can take a minute.
			}
			// Saved before queueing: if the server stops the job, this email is not queued twice.
			$c = array(
				'time' => $m['receivedDateTime'],
				'ids'  => $m['receivedDateTime'] === $c['time'] ? array_merge( $c['ids'], array( $m['id'] ) ) : array( $m['id'] ),
			);
			update_option( self::CURSOR, $c, false );
			$from = isset( $m['from']['emailAddress']['address'] ) ? (string) $m['from']['emailAddress']['address'] : '';
			if ( ! Potoorder_Mailbox::sender_allowed( $from ) ) {
				continue;
			}
			$headers = '';
			foreach ( isset( $m['internetMessageHeaders'] ) ? (array) $m['internetMessageHeaders'] : array() as $h ) {
				$headers .= $h['name'] . ': ' . $h['value'] . "\r\n";
			}
			$body  = (string) $m['body']['content'];
			$body  = isset( $m['body']['contentType'] ) && 'html' === strtolower( (string) $m['body']['contentType'] ) ? Potoorder_File_Reader::html_text( $body ) : $body;
			$parts = array( 'body' => $body, 'files' => array(), 'unreadable' => array() );
			if ( ! empty( $m['hasAttachments'] ) ) {
				self::attachments( $m['id'], $parts );
			}
			$email = array(
				'from'      => $from,
				'subject'   => (string) $m['subject'],
				'body'      => $parts['body'],
				'auth'      => Potoorder_Mailbox::auth_result( $headers, $from ),
			);
			Potoorder_Mailbox::deliver( $email, $parts );
		}
	}

	private static function attachments( $id, array &$parts ) {
		$base = self::box() . '/messages/' . rawurlencode( $id ) . '/attachments';
		$list = self::graph( $base . '?$select=id,name,contentType,size,isInline' );
		if ( is_wp_error( $list ) ) {
			// Never lost: the email becomes a purchase order that waits for a person.
			$parts['unreadable'][] = __( 'attachments', 'orderscribe' );
			return;
		}
		foreach ( (array) $list['value'] as $a ) {
			$name = sanitize_file_name( (string) $a['name'] );
			$type = isset( $a['@odata.type'] ) ? $a['@odata.type'] : '';
			if ( '#microsoft.graph.itemAttachment' === $type ) {
				self::forwarded( $base . '/' . rawurlencode( $a['id'] ), $name, $parts );
				continue;
			}
			if ( '#microsoft.graph.fileAttachment' !== $type ) {
				$parts['unreadable'][] = $name; // a OneDrive link: the file is not in the email
				continue;
			}
			$ext   = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			$image = 0 === strpos( strtolower( (string) $a['contentType'] ), 'image/' );
			// Logos in the text are not orders; a small attached picture can be a cropped screenshot of one.
			if ( ( $image && ( ! empty( $a['isInline'] ) || (int) $a['size'] < 5000 ) ) || Potoorder_Mailbox::body_piece( $name ) ) {
				continue;
			}
			if ( in_array( $ext, Potoorder_Mailbox::UNREADABLE, true ) ) {
				$parts['unreadable'][] = $name;
				continue;
			}
			if ( ! in_array( $ext, Potoorder_Mailbox::EXT, true ) ) {
				continue;
			}
			$bytes = self::graph( $base . '/' . rawurlencode( $a['id'] ) . '/$value', true );
			if ( is_wp_error( $bytes ) ) {
				$parts['unreadable'][] = $name;
				continue;
			}
			self::add_file( $bytes, $name, $parts );
		}
	}

	private static function add_file( $bytes, $name, array &$parts ) {
		$path = Potoorder_Processor::store_bytes( $bytes );
		if ( '' === $path ) {
			$parts['unreadable'][] = $name; // the disk refused: the email waits for a person instead of being lost
			return;
		}
		$parts['files'][] = array( 'path' => $path, 'name' => $name );
	}

	/** A forwarded email attached to the email: its text is read as its own file, as on the IMAP side. */
	private static function forwarded( $path, $name, array &$parts ) {
		$a = self::graph( $path . '?$expand=microsoft.graph.itemattachment/item' );
		$item = is_array( $a ) && isset( $a['item'] ) ? $a['item'] : null;
		if ( ! $item || ! isset( $item['body']['content'] ) ) {
			$parts['unreadable'][] = $name . '.eml';
			return;
		}
		$text = (string) $item['body']['content'];
		$text = 'html' === strtolower( (string) $item['body']['contentType'] ) ? wp_strip_all_tags( $text ) : $text;
		$from = isset( $item['from']['emailAddress']['address'] ) ? $item['from']['emailAddress']['address'] : '';
		$text = 'From: ' . $from . "\r\nSubject: " . ( isset( $item['subject'] ) ? $item['subject'] : '' ) . "\r\n\r\n" . $text;
		$file = sanitize_file_name( ( '' !== $name ? pathinfo( $name, PATHINFO_FILENAME ) : 'forwarded' ) . '.eml' );
		self::add_file( $text, $file, $parts );
		// Files inside the forwarded email are not fetched here: the order waits for a person instead of losing them.
		if ( ! empty( $item['hasAttachments'] ) ) {
			/* translators: %s: name of the forwarded email */
			$parts['unreadable'][] = sprintf( __( 'files inside %s', 'orderscribe' ), $file );
		}
	}
}
