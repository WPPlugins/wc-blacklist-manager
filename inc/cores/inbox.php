<?php
/** Private administrator Inbox v1. No customer-path collection or delivery. */
defined( 'ABSPATH' ) || exit;

final class WC_Blacklist_Manager_Inbox_Read {
	public static function hex( $value ) { return '0x' . bin2hex( (string) $value ); }
	public function row( $sql ) {
		global $wpdb;
		if ( ! preg_match( '/^\s*(SELECT|SHOW)\b/i', $sql ) ) { throw new RuntimeException( 'inbox_read_only' ); }
		$row = $wpdb->get_row( $sql, ARRAY_N );
		if ( $wpdb->last_error ) { throw new RuntimeException( 'inbox_source_unavailable' ); }
		return $row;
	}
	public static function table() {
		global $wpdb;
		if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $wpdb->options ) ) { throw new RuntimeException( 'inbox_storage_unavailable' ); }
		return '`' . $wpdb->options . '`';
	}
}

final class WC_Blacklist_Manager_Inbox {
	const VERSION = 1;
	const PENDING = 'wc_blacklist_manager_inbox_pending_v1';
	const DEFERRED = 'wc_blacklist_manager_inbox_deferred_v1_';
	const ACTION = 'wc_blacklist_manager_inbox_v1';
	const REASONS = array(
		'zerobounce_email' => 'wc_blacklist_email_verification_real_time_validate',
		'bigdatacloud_email' => 'wc_blacklist_email_verification_disposable',
		'numcheckr_phone' => 'wc_blacklist_manager_premium_enable_numcheckr',
		'phone_migration' => 'wc_blacklist_phone_verification_enabled',
	);
	const ROOTS = array( 'database', 'global_connection', 'global_usage', 'global_enable', 'dependency', 'license', 'setup', 'integration_zerobounce', 'integration_bigdatacloud', 'integration_numcheckr', 'integration_google', 'integration_bigdatacloud_email', 'integration_bigdatacloud_ip_geolocation', 'integration_bigdatacloud_ip_hazard', 'integration_google_geocoding', 'integration_google_places', 'security', 'health_technical', 'health_browser', 'health_monitoring', 'email', 'phone_migration' );
	private static $items = null;
	private static $context = null;
	private static $source_unavailable = false;

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'updated_option', array( __CLASS__, 'source_restored' ), 100, 3 );
	}
	public static function assets() {
		if ( ! current_user_can( 'manage_options' ) || 'wc-blacklist-manager-notifications' !== ( $_GET['page'] ?? '' ) ) { return; }
		wp_enqueue_style( 'yobm-inbox', plugins_url( 'css/inbox.css', WC_BLACKLIST_MANAGER_PLUGIN_FILE ), array(), WC_BLACKLIST_MANAGER_VERSION );
		if ( self::screen() ) { wp_enqueue_script( 'yobm-inbox', plugins_url( 'js/inbox.js', WC_BLACKLIST_MANAGER_PLUGIN_FILE ), array(), WC_BLACKLIST_MANAGER_VERSION, true ); }
	}
	public static function screen() {
		return is_admin() && current_user_can( 'manage_options' )
			&& 'wc-blacklist-manager-notifications' === ( $_GET['page'] ?? '' )
			&& ( ! isset( $_GET['tab'] ) || 'inbox' === $_GET['tab'] );
	}
	/** Bounded physical reads; object cache is not persistence authority. */
	public static function raw( $key, $cap = 4096 ) {
		global $wpdb;
		$table = WC_Blacklist_Manager_Inbox_Read::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT IF(OCTET_LENGTH(option_value)<=%d,option_value,NULL),autoload FROM {$table} WHERE option_name=%s", $cap, $key ), ARRAY_N );
		if ( $wpdb->last_error || ( $row && ! is_string( $row[0] ) ) ) { throw new RuntimeException( 'inbox_storage_unavailable' ); }
		return $row;
	}
	private static function valid_map( $state, $pending ) {
		if ( ! is_array( $state ) || array_keys( $state ) !== array( 'v', 'items' ) || 1 !== $state['v'] || ! is_array( $state['items'] ) ) { return false; }
		$allowed = $pending ? array_keys( self::REASONS ) : self::ROOTS;
		if ( count( $state['items'] ) > count( $allowed ) || array_diff( array_keys( $state['items'] ), $allowed ) ) { return false; }
		foreach ( $state['items'] as $r ) {
			if ( ! is_array( $r ) || ! is_string( $r['episode'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $r['episode'] ) ) { return false; }
			if ( $pending ) {
				if ( array_keys( $r ) !== array( 'episode', 'at', 'ack' ) || ! is_bool( $r['ack'] )
					|| ( null !== $r['at'] && ( ! is_int( $r['at'] ) || $r['at'] <= 0 || $r['at'] > time() ) ) ) { return false; }
			} elseif ( array_keys( $r ) !== array( 'episode', 'signature', 'until' ) || ! is_string( $r['signature'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $r['signature'] )
				|| ! is_int( $r['until'] ) || $r['until'] < 0 || $r['until'] > time() + 31 * DAY_IN_SECONDS ) { return false; }
		}
		return true;
	}
	private static function decode_map( $row, $pending ) {
		if ( ! $row ) { return array( 'v' => 1, 'items' => array() ); }
		if ( ! in_array( $row[1], array( 'no', 'off', 'auto-off' ), true ) ) { throw new RuntimeException( 'inbox_storage_unavailable' ); }
		$s = json_decode( $row[0], true, 5 );
		if ( ! self::valid_map( $s, $pending ) ) { throw new RuntimeException( 'inbox_storage_unavailable' ); }
		return $s;
	}
	/** Unique option identity plus bounded exact-byte CAS; no lock/session/journal. */
	private static function mutate( $key, $pending, $change ) {
		if ( ! class_exists( 'WC_Blacklist_Notification_Provider_Store', false ) ) { return false; }
		// Reuse the supported native-connection/ambient-transaction guard and
		// one-second lock timeout only for explicit mutations, never projection.
		$result = WC_Blacklist_Notification_Provider_Store::run( static function( $db ) use ( $key, $pending, $change ) {
			global $wpdb;
			$db->table( $wpdb->options );
			return self::mutate_cas( $key, $pending, $change );
		} );
		return true === $result;
	}
	private static function mutate_cas( $key, $pending, $change ) {
		global $wpdb;
		try {
			$table = WC_Blacklist_Manager_Inbox_Read::table();
			$index = ( new WC_Blacklist_Manager_Inbox_Read() )->row( "SHOW INDEX FROM {$table} WHERE Key_name='option_name'" );
			if ( ! $index || '0' !== (string) $index[1] || 1 !== (int) $index[3] || 'option_name' !== $index[4] || null !== $index[7]
				|| ( new WC_Blacklist_Manager_Inbox_Read() )->row( "SHOW INDEX FROM {$table} WHERE Key_name='option_name' AND Seq_in_index>1" ) ) { return false; }
			for ( $attempt = 0; $attempt < 3; ++$attempt ) {
				$old = self::raw( $key, $pending ? 4096 : 8192 );
				$state = self::decode_map( $old, $pending );
				$next = $change( $state );
				if ( ! is_array( $next ) || ! self::valid_map( $next, $pending ) ) { return false; }
				$json = wp_json_encode( $next );
				if ( ! is_string( $json ) || strlen( $json ) > ( $pending ? 4096 : 8192 ) ) { return false; }
				if ( $next === $state ) { return true; }
				if ( $old ) {
					$sql = $wpdb->prepare( "UPDATE {$table} SET option_value=%s,autoload='no' WHERE option_name=%s AND BINARY option_value=BINARY %s AND BINARY autoload=BINARY %s", $json, $key, $old[0], $old[1] );
				} else {
					$sql = $wpdb->prepare( "INSERT IGNORE INTO {$table} (option_name,option_value,autoload) VALUES (%s,%s,'no')", $key, $json );
				}
				$n = $wpdb->query( $sql );
				if ( false === $n ) { return false; }
				wp_cache_delete( $key, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				if ( 1 === (int) $n ) {
					$check = self::raw( $key, $pending ? 4096 : 8192 );
					return $check && $json === $check[0] && 'no' === $check[1];
				}
			}
		} catch ( Throwable $e ) { return false; }
		return false;
	}
	public static function capture( $reason, $was_enabled, $changed, $legacy = false ) {
		if ( ! isset( self::REASONS[ $reason ] ) || ( ! $legacy && ( ! $was_enabled || ! $changed ) ) ) { return false; }
		try {
			$row = self::raw( self::REASONS[ $reason ] );
			if ( ! $row || '0' !== $row[0] ) { return false; }
			if ( $legacy && ( 'phone_migration' !== $reason || '1' !== ( self::raw( 'wc_blacklist_manager_phone_boundary_notice' )[0] ?? '' ) ) ) { return false; }
			$episode = $legacy ? self::episode( 'phone_legacy' ) : bin2hex( random_bytes( 32 ) );
			$saved = self::mutate( self::PENDING, true, static function( $s ) use ( $reason, $episode, $legacy ) {
				if ( '0' !== ( self::raw( self::REASONS[ $reason ] )[0] ?? '' ) ) { return false; }
				if ( $legacy && isset( $s['items'][ $reason ] ) ) { return $s; }
				$s['items'][ $reason ] = array( 'episode' => $episode, 'at' => $legacy ? null : time(), 'ack' => false );
				return $s;
			} );
			if ( $saved && ! $legacy && self::restored( $reason ) ) { self::acknowledge( $reason, $episode ); }
			return $saved;
		} catch ( Throwable $e ) { return false; }
	}
	public static function pending() {
		try { $s = self::decode_map( self::raw( self::PENDING ), true ); } catch ( Throwable $e ) { self::$source_unavailable = true; $s = array( 'items' => array() ); }
		// Still-positive legacy evidence is projected, never consumed on a read.
		if ( ! isset( $s['items']['phone_migration'] ) && '1' === ( self::raw( 'wc_blacklist_manager_phone_boundary_notice' )[0] ?? '' ) ) {
			$s['items']['phone_migration'] = array( 'episode' => self::episode( 'phone_legacy' ), 'at' => null, 'ack' => false );
		}
		return array_filter( $s['items'], static function( $r ) { return ! $r['ack']; } );
	}
	public static function restored( $reason ) {
		try { return true === apply_filters( 'wc_blacklist_manager_inbox_restored_v1', false, $reason ); } catch ( Throwable $e ) { return false; }
	}
	public static function source_restored( $option, $old, $value ) {
		$reason = array_search( $option, self::REASONS, true );
		if ( false === $reason || '1' !== (string) $value ) { return; }
		try { $pending = self::pending(); } catch ( Throwable $e ) { return; }
		if ( isset( $pending[ $reason ] ) && self::restored( $reason ) ) { self::acknowledge( $reason, $pending[ $reason ]['episode'] ); }
	}
	private static function acknowledge( $reason, $episode ) {
		return self::mutate( self::PENDING, true, static function( $s ) use ( $reason, $episode ) {
			if ( 'phone_migration' === $reason && ! isset( $s['items'][ $reason ] ) && hash_equals( self::episode( 'phone_legacy' ), $episode ) ) {
				// A bounded tombstone retains the legacy flag without a cross-record delete race.
				$s['items'][ $reason ] = array( 'episode' => $episode, 'at' => null, 'ack' => true );
			} elseif ( isset( $s['items'][ $reason ] ) && hash_equals( $s['items'][ $reason ]['episode'], $episode ) ) {
				if ( 'phone_migration' === $reason ) { $s['items'][ $reason ]['ack'] = true; }
				else { unset( $s['items'][ $reason ] ); }
			} else { return false; }
			return $s;
		} );
	}
	public static function episode( $value ) { return hash_hmac( 'sha256', 'bm-inbox-v1|' . get_current_blog_id() . '|' . $value, wp_salt( 'nonce' ) ); }
	public static function item( $root, $family, $severity, $title, $impact, $action, $episode, $at = null, $reason = '', $defer = 'day' ) {
		return compact( 'root', 'family', 'severity', 'title', 'impact', 'action', 'episode', 'at', 'reason', 'defer' );
	}
	public static function signature( $row ) { return self::episode( $row['family'] . '|' . $row['severity'] . '|' . $row['reason'] ); }
	private static function valid_item( $r ) {
		if ( ! is_array( $r ) || array_keys( $r ) !== array( 'root', 'family', 'severity', 'title', 'impact', 'action', 'episode', 'at', 'reason', 'defer' )
			|| ! is_string( $r['root'] ) || ! is_string( $r['family'] ) || ! is_string( $r['action'] )
			|| ! in_array( $r['root'], self::ROOTS, true ) || ! preg_match( '/^I(?:0[1-9]|1[0-3])$/D', $r['family'] )
			|| ! in_array( $r['severity'], array( 'error', 'warning', 'info' ), true ) || ! isset( self::actions()[ $r['action'] ] )
			|| ! is_string( $r['episode'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $r['episode'] )
			|| ! in_array( $r['defer'], array( 'day', 'browser', 'setup', 'none' ), true ) ) { return false; }
		foreach ( array( 'title' => 180, 'impact' => 800, 'reason' => 100 ) as $field => $max ) {
			if ( ! is_string( $r[ $field ] ) || strlen( $r[ $field ] ) > $max || wp_strip_all_tags( $r[ $field ] ) !== $r[ $field ] ) { return false; }
		}
		return null === $r['at'] || ( is_int( $r['at'] ) && $r['at'] > 0 && $r['at'] <= time() );
	}
	public static function actions() {
		return array(
			'global_enable' => array( 'Review Global settings', 'admin.php?page=wc-blacklist-manager-settings#global_blacklist' ),
			'database' => array( 'Review database', 'admin.php?page=wc-blacklist-manager&section=database-readiness#yobm-database-readiness' ),
			'global' => array( 'Review connection', 'admin.php?page=wc-blacklist-manager-settings' ),
			'usage' => array( 'Review usage', 'admin.php?page=wc-blacklist-manager-settings' ),
			'plugins' => array( 'Review plugins', 'plugins.php' ),
			'license' => array( 'Manage license', 'admin.php?page=wc-blacklist-manager-setup&step=license' ),
			'setup' => array( 'Continue setup', 'admin.php?page=wc-blacklist-manager-setup' ),
			'integrations' => array( 'Review integration', 'admin.php?page=wc-blacklist-manager-settings&tab=integrations' ),
			'activity' => array( 'Review activity', 'admin.php?page=wc-blacklist-manager-activity-logs' ),
			'health' => array( 'Review Checkout Health', 'admin.php?page=wc-blacklist-checkout-health' ),
			'browser' => array( 'Review browser diagnostics', 'admin.php?page=wc-blacklist-checkout-health#bmp-health-frontend' ),
			'emails' => array( 'Review email settings', 'admin.php?page=wc-blacklist-manager-notifications&tab=emails' ),
			'phone' => array( 'Configure verification', 'admin.php?page=wc-blacklist-manager-verifications' ),
		);
	}
	public static function collect() {
		if ( ! current_user_can( 'manage_options' ) ) { return array(); }
		$context = get_current_blog_id() . ':' . get_current_user_id();
		if ( $context !== self::$context ) { self::$items = null; self::$source_unavailable = false; self::$context = $context; }
		if ( null !== self::$items ) { return self::$items; }
		$items = self::core_items();
		try {
			$premium = apply_filters( 'wc_blacklist_manager_inbox_projection_v1', array( 'version' => 1, 'items' => array() ) );
			if ( is_array( $premium ) && 1 === ( $premium['version'] ?? null ) && is_array( $premium['items'] ?? null ) && count( $premium['items'] ) <= count( self::ROOTS ) ) {
				$items = array_merge( $items, $premium['items'] );
			} else { self::$source_unavailable = true; }
		} catch ( Throwable $e ) { self::$source_unavailable = true; /* Contain an unavailable optional source. */ }
		$out = array();
		foreach ( $items as $r ) { if ( ! self::valid_item( $r ) ) { self::$source_unavailable = true; continue; } if ( ! isset( $out[ $r['root'] ] ) ) { $out[ $r['root'] ] = $r; } }
		// Health snapshot/storage failure already has its owning remediation row.
		// Keep independently actionable delivery/provider faults in I12.
		if ( isset( $out['health_monitoring'], $out['email'] ) && 'health_worker' === $out['email']['reason'] ) { unset( $out['email'] ); }
		$preferences = array();
		try { $preferences = self::decode_map( self::raw( self::DEFERRED . get_current_user_id(), 8192 ), false )['items']; } catch ( Throwable $e ) { /* Unavailable preferences never hide attention. */ }
		foreach ( $out as &$r ) {
			$p = $preferences[ $r['root'] ] ?? null;
			$r['deferred_until'] = $p && $p['episode'] === $r['episode'] && $p['signature'] === self::signature( $r ) && $p['until'] > time() ? $p['until'] : null;
		}
		unset( $r );
		$rank = array( 'error' => 0, 'warning' => 1, 'info' => 2 );
		usort( $out, static function( $a, $b ) use ( $rank ) { return $rank[ $a['severity'] ] <=> $rank[ $b['severity'] ] ?: ( $b['at'] ?? 0 ) <=> ( $a['at'] ?? 0 ) ?: strcmp( $a['root'], $b['root'] ); } );
		return self::$items = $out;
	}
	public static function count() {
		return count( array_filter( self::collect(), static function( $r ) { return null === $r['deferred_until']; } ) );
	}
	public static function handle_action() {
		if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { wp_die( esc_html__( 'You do not have permission to update this reminder.', 'wc-blacklist-manager' ), 403 ); }
		check_admin_referer( self::ACTION );
		$root = isset( $_POST['root'] ) && is_string( $_POST['root'] ) ? wp_unslash( $_POST['root'] ) : '';
		$episode = isset( $_POST['episode'] ) && is_string( $_POST['episode'] ) ? wp_unslash( $_POST['episode'] ) : '';
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? wp_unslash( $_POST['operation'] ) : '';
		$row = null;
		foreach ( self::collect() as $r ) { if ( $r['root'] === $root && hash_equals( $r['episode'], $episode ) ) { $row = $r; break; } }
		$ok = false;
		if ( $row && 'keep_disabled' === $operation && isset( self::REASONS[ $row['reason'] ] ) ) {
			try {
				if ( '0' === ( self::raw( self::REASONS[ $row['reason'] ] )[0] ?? '' ) ) { $ok = self::acknowledge( $row['reason'], $episode ); }
			} catch ( Throwable $e ) { $ok = false; }
		} elseif ( $row && in_array( $operation, array( 'defer', 'resume' ), true ) && 'none' !== $row['defer'] ) {
			$current = array_column( self::collect(), null, 'root' );
			$until = time() + ( 'browser' === $row['defer'] ? 15 * MINUTE_IN_SECONDS : ( 'setup' === $row['defer'] ? 30 * DAY_IN_SECONDS : DAY_IN_SECONDS ) );
			$ok = self::mutate( self::DEFERRED . get_current_user_id(), false, static function( $s ) use ( $row, $operation, $until, $current ) {
				foreach ( $s['items'] as $k => $p ) { if ( $p['until'] <= time() || ! isset( $current[ $k ] ) || $p['episode'] !== $current[ $k ]['episode'] || $p['signature'] !== self::signature( $current[ $k ] ) ) { unset( $s['items'][ $k ] ); } }
				if ( 'resume' === $operation ) {
					if ( isset( $s['items'][ $row['root'] ] ) && $s['items'][ $row['root'] ]['episode'] === $row['episode'] ) { unset( $s['items'][ $row['root'] ] ); }
				} else { $s['items'][ $row['root'] ] = array( 'episode' => $row['episode'], 'signature' => self::signature( $row ), 'until' => $until ); }
				return $s;
			} );
		}
		$url = add_query_arg( array( 'page' => 'wc-blacklist-manager-notifications', 'tab' => 'inbox', 'inbox_result' => $ok ? 'saved' : 'not_saved' ), admin_url( 'admin.php' ) );
		wp_safe_redirect( $url ); exit;
	}
	private static function core_items() {
		$items = array();
		$reminder = WC_Blacklist_Global_Enable_Reminder::item();
		if ( $reminder ) { $items[] = $reminder; }
		try {
			$s = WC_Blacklist_Manager_Schema_Readiness::inbox_status();
			if ( ! $s['ready'] ) {
				$items[] = self::item( 'database', 'I01', in_array( $s['status'], array( 'pending', 'running' ), true ) ? 'info' : 'error',
					__( 'Database readiness needs review', 'wc-blacklist-manager' ), $s['message'], 'database', self::episode( 'database|' . $s['status'] ), $s['at'] ?? null );
			}
		} catch ( Throwable $e ) {
			$items[] = self::item( 'database', 'I01', 'warning', __( 'Database readiness is unavailable', 'wc-blacklist-manager' ), __( 'The current reporting schema could not be verified. Review the existing database readiness controls.', 'wc-blacklist-manager' ), 'database', self::episode( 'database|unknown' ) );
		}
		if ( '1' === (string) get_option( 'wc_blacklist_enable_global_blacklist', '0' ) ) {
			try {
				$db = new WC_Blacklist_Manager_Inbox_Read();
				$table = $db::table();
				$o = YOGB_BM_Registrar::notification_observation( $db, $table, time() );
				if ( 'healthy' !== $o['category'] ) {
					$copy = array(
						'unknown' => __( 'Current connection authority is not verified. This does not confirm a disconnection.', 'wc-blacklist-manager' ),
						'transient' => __( 'The existing Global connection recovery is in progress.', 'wc-blacklist-manager' ),
						'authentication_attention' => __( 'The current Global connection requires administrator recovery.', 'wc-blacklist-manager' ),
						'reporter_inactive' => __( 'The current Global reporter is suspended. Review the existing recovery controls.', 'wc-blacklist-manager' ),
					);
					$items[] = self::item( 'global_connection', 'I02', in_array( $o['category'], array( 'unknown', 'transient' ), true ) ? 'info' : 'warning',
						__( 'Review the Global connection', 'wc-blacklist-manager' ), $copy[ $o['category'] ], 'global',
						self::episode( 'connection|' . $o['category'] . '|' . substr( $o['generation'], 64 ) ), $o['at'] > 0 ? $o['at'] : null );
				}
				$snapshot = YOGB_BM_Usage::read( $db, $table, time() );
				if ( $snapshot && ! $snapshot['closed'] && YOGB_BM_Usage::threshold( $snapshot['usage'] ) ) {
					$u = $snapshot['usage'];
					$level = YOGB_BM_Usage::threshold( $u );
					$title = 100 === $level ? __( 'Global quota is exhausted', 'wc-blacklist-manager' ) : sprintf( __( 'Global usage has reached the %d%% threshold', 'wc-blacklist-manager' ), $level );
					$items[] = self::item( 'global_usage', 'I03', 100 === $level ? 'error' : 'warning', $title,
						__( 'Verified current-cycle usage needs review. Review the remaining capacity in Global settings.', 'wc-blacklist-manager' ), 'usage',
						self::episode( 'usage|' . $u['cycle_id'] . '|' . $snapshot['binding'] . '|' . $u['policy_id'] ), $u['observed_at'], 'quota_' . $level );
				}
			} catch ( Throwable $e ) {
				$items[] = self::item( 'global_connection', 'I02', 'info', __( 'Global connection evidence is unavailable', 'wc-blacklist-manager' ), __( 'Current connection authority could not be read. Review Global settings; no outage is confirmed.', 'wc-blacklist-manager' ), 'global', self::episode( 'connection|unknown' ) );
			}
		}
		$active = in_array( 'wc-blacklist-manager-premium/wc-blacklist-manager-premium.php', (array) get_option( 'active_plugins', array() ), true )
			|| array_key_exists( 'wc-blacklist-manager-premium/wc-blacklist-manager-premium.php', (array) get_site_option( 'active_sitewide_plugins', array() ) );
		$file = WP_PLUGIN_DIR . '/wc-blacklist-manager-premium/wc-blacklist-manager-premium.php';
		if ( $active && is_readable( $file ) ) {
			$header = get_file_data( $file, array( 'Version' => 'Version' ), false );
			if ( version_compare( $header['Version'], WC_Blacklist_Manager_Notices::INBOX_PREMIUM_MINIMUM, '<' ) ) {
				$items[] = self::item( 'dependency', 'I04', 'warning', __( 'Premium update is required', 'wc-blacklist-manager' ),
					__( 'The active Premium version does not meet the current Core dependency requirement.', 'wc-blacklist-manager' ), 'plugins', self::episode( 'dependency|premium_version' ) );
			}
		} elseif ( ! $active && in_array( strtolower( trim( (string) get_option( 'wc_blacklist_manager_premium_license_status', '' ) ) ), array( 'activated', 'active', 'valid' ), true ) ) {
			$items[] = self::item( 'dependency', 'I04', 'warning', __( 'Premium add-on recovery needs review', 'wc-blacklist-manager' ),
				__( 'An existing add-on recovery reminder is present, but Premium is inactive or missing. Review Plugins; this reminder does not establish a valid entitlement.', 'wc-blacklist-manager' ), 'plugins', self::episode( 'dependency|recovery' ) );
		}
		$runtime = null;
		try { $runtime = apply_filters( 'wc_blacklist_manager_inbox_runtime_v1', null ); } catch ( Throwable $e ) {}
		if ( $active && ! is_bool( $runtime ) ) { self::$source_unavailable = true; }
		if ( ( false === $runtime || ! $active ) && class_exists( 'WC_Blacklist_Manager_Alert', false ) && method_exists( 'WC_Blacklist_Manager_Alert', 'inbox_projection' ) ) {
			try {
				$s = WC_Blacklist_Manager_Alert::inbox_projection();
				if ( $s ) {
					$items[] = self::item( 'security', 'I08', 'warning', __( 'Security activity needs review', 'wc-blacklist-manager' ),
						__( 'Recent security signals meet the existing review threshold. Review the current activity and protection settings.', 'wc-blacklist-manager' ), 'activity',
						self::episode( 'security|' . $s['episode_hash'] ), $s['last_seen'], $s['family'] );
				}
			} catch ( Throwable $e ) {}
		}
		try {
			$p = self::pending()['phone_migration'] ?? null;
			if ( $p && ! self::restored( 'phone_migration' ) ) {
				$items[] = self::item( 'phone_migration', 'I13', 'warning', __( 'Phone verification was disabled by migration', 'wc-blacklist-manager' ),
					__( 'The previous SMS provider is unsupported. Configure a supported provider and restore verification, or acknowledge that it should remain disabled.', 'wc-blacklist-manager' ),
					'phone', $p['episode'], $p['at'], 'phone_migration' );
			}
		} catch ( Throwable $e ) {}
		$email = self::email_item( true === $runtime );
		if ( $email ) { $items[] = $email; }
		return $items;
	}
	private static function email_item( $runtime ) {
		$owners = array();
		$enabled = false;
		$yes = static function( $key ) { return 'yes' === get_option( $key, 'no' ); };
		if ( class_exists( 'WooCommerce', false ) ) {
			$enabled = $yes( 'wc_blacklist_email_notification' );
			if ( $yes( 'wc_blacklist_email_blocking_notification' ) ) { $owners['WC_Blacklist_Notification_Blocked_State'] = array( 'wc_blacklist_blocked_notification_v1', 'wc_blacklist_blocked_notification_poll_v1', 4096 ); }
		}
		if ( $runtime ) {
			$sample = false;
			foreach ( array( 'register', 'comment', 'form' ) as $module ) {
				if ( 'form' === $module && ! ( class_exists( 'WPCF7' ) || class_exists( 'GFCommon' ) || class_exists( 'WPForms\WPForms' ) ) ) { continue; }
				$sample = $sample || $yes( 'wc_blacklist_email_' . $module . '_suspect' ) || $yes( 'wc_blacklist_email_' . $module . '_block' );
			}
			if ( $sample ) { $owners['WC_Blacklist_Notification_Provider_Samples'] = array( 'wc_blacklist_notification_samples_v1', 'wc_blacklist_notification_samples_poll_v1', 16384 ); }
			foreach ( array( 'WC_Blacklist_Notification_Digest', 'WC_Blacklist_Notification_Audit_Digest' ) as $class ) {
				if ( $yes( $class::TOGGLE ) ) { $owners[ $class ] = array( $class::OPTION, $class::HOOK, 4096 ); }
			}
		}
		if ( '1' === (string) get_option( 'wc_blacklist_enable_global_blacklist', '0' ) ) {
			foreach ( array( 'WC_Blacklist_Notification_Operational', 'WC_Blacklist_Notification_Usage' ) as $class ) {
				if ( $yes( $class::TOGGLE ) ) { $owners[ $class ] = array( $class::OPTION, $class::HOOK, 4096 ); }
			}
		}
		$health = array();
		try { $health = apply_filters( 'wc_blacklist_manager_inbox_email_v1', array( 'applicable' => false, 'ready' => true ) ); } catch ( Throwable $e ) {}
		if ( ! $enabled && ! $owners && empty( $health['applicable'] ) ) { return null; }
		$failures = array();
		try {
			if ( $owners && ( ! class_exists( 'WC_Blacklist_Notification_Provider_Store', false ) || ! WC_Blacklist_Notification_Provider_Store::inbox_supported() ) ) { $failures[] = 'storage'; }
			if ( false === WC_Blacklist_Notification_Recipients::resolve() ) { $failures[] = 'delivery_config'; }
			if ( ! empty( $health['applicable'] ) && true !== ( $health['ready'] ?? false ) ) { $failures[] = 'health_worker'; }
			foreach ( $owners as $class => $source ) {
				if ( ! method_exists( $class, 'inbox_state' ) || ( method_exists( $class, 'ready' ) && ! $class::ready() )
					|| ( 'WC_Blacklist_Notification_Provider_Samples' === $class && ! WC_Blacklist_Notification_Provider::ready() ) ) { $failures[] = 'provider'; }
				$row = self::raw( $source[0], $source[2] );
				if ( $row && null === $class::inbox_state( $row, time() ) ) { $failures[] = 'storage'; }
				if ( ! wp_next_scheduled( $source[1] ) ) { $failures[] = 'schedule'; }
				// Only current trustworthy due work establishes an overdue worker.
				if ( $row ) {
					$state = $class::inbox_state( $row, time() );
					$due = method_exists( $class, 'inbox_overdue' ) && $class::inbox_overdue( $state, new WC_Blacklist_Manager_Inbox_Read(), WC_Blacklist_Manager_Inbox_Read::table(), time() );
					if ( $due ) { $failures[] = 'overdue'; }
				}
			}
		} catch ( Throwable $e ) { $failures[] = 'storage'; }
		if ( ! $failures ) { return null; }
		$failures = array_values( array_unique( $failures ) ); sort( $failures );
		$copy = array(
			'delivery_config' => __( 'The saved sender or complete recipient list is invalid.', 'wc-blacklist-manager' ),
			'provider' => __( 'An applicable email provider is unavailable.', 'wc-blacklist-manager' ),
			'storage' => __( 'An applicable email worker state could not be verified.', 'wc-blacklist-manager' ),
			'schedule' => __( 'An applicable recurring worker schedule is missing.', 'wc-blacklist-manager' ),
			'overdue' => __( 'Current pending email work is overdue.', 'wc-blacklist-manager' ),
			'health_worker' => __( 'The enabled Checkout Health email worker is not ready.', 'wc-blacklist-manager' ),
		);
		$impact = implode( ' ', array_intersect_key( $copy, array_fill_keys( $failures, true ) ) );
		return self::item( 'email', 'I12', 'warning', __( 'Notification email readiness needs review', 'wc-blacklist-manager' ),
			$impact, 'emails', self::episode( 'email|' . implode( '|', $failures ) ), null, implode( '|', $failures ) );
	}
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'You do not have permission to access Inbox.', 'wc-blacklist-manager' ), 403 ); }
		$items = self::collect();
		$source_unavailable = self::$source_unavailable;
		require __DIR__ . '/../backend/views/notifications-inbox.php';
	}
}
require_once __DIR__ . '/global-enable-reminder.php';
WC_Blacklist_Manager_Inbox::init();
