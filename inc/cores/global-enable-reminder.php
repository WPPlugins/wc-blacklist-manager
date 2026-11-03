<?php
/** One Core-owned, explicit Free/OFF reminder shared by Inbox and site notices. */
defined( 'ABSPATH' ) || exit;
final class WC_Blacklist_Global_Enable_Reminder {
	const ROOT = 'global_enable';
	const DISMISSED = 'wc_blacklist_manager_global_enable_dismissed_v1_';
	const ACTION = 'wc_blacklist_manager_global_enable_v1';
	const ENABLE = 'wc_blacklist_enable_global_blacklist';
	const MODE = 'wc_blacklist_global_blacklist_decision_mode';
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}
	public static function allowed() {
		return is_admin() && current_user_can( 'manage_options' )
			&& ( ! function_exists( 'is_network_admin' ) || ! is_network_admin() ) && ( ! function_exists( 'is_user_admin' ) || ! is_user_admin() );
	}
	public static function assets() {
		if ( ! self::allowed() ) { return; }
		wp_enqueue_style( 'yobm-global-enable', plugins_url( 'css/global-enable-reminder.css', WC_BLACKLIST_MANAGER_PLUGIN_FILE ), array(), WC_BLACKLIST_MANAGER_VERSION );
		wp_enqueue_script( 'yobm-global-enable', plugins_url( 'js/global-enable-reminder.js', WC_BLACKLIST_MANAGER_PLUGIN_FILE ), array(), WC_BLACKLIST_MANAGER_VERSION, true );
	}
	/** Physical, bounded state. Missing tier/default Free never grants an offer. */
	public static function state( $db, $table, $now, $allow_on = false ) {
		$s = YOGB_BM_Usage::read( $db, $table, $now );
		if ( ! $s || 'free' !== ( $s['tier'] ?? null ) || $s['closed'] ) { return null; }
		$rows = array();
		foreach ( array( self::ENABLE, self::MODE, 'yogb_bm_tier', WC_Blacklist_Manager_DB::GLOBAL_REMINDER_COHORT ) as $key ) {
			$name = YOGB_BM_Recovery_Store::option_name( $key );
			$r = $db->row( "SELECT IF(OCTET_LENGTH(option_value)<=4096,option_value,NULL) FROM {$table} WHERE option_name=" . $db::hex( $name ) );
			if ( $r && ! is_string( $r[0] ) ) { return null; } $rows[ $key ] = $r ? $r[0] : null;
		}
		$enabled = $rows[ self::ENABLE ] ?? '0'; $mode = $rows[ self::MODE ] ?? 'light';
		if ( WC_Blacklist_Manager_DB::GLOBAL_REMINDER_EXISTING !== $rows[ WC_Blacklist_Manager_DB::GLOBAL_REMINDER_COHORT ] || 'free' !== $rows['yogb_bm_tier'] || ! in_array( $mode, array( 'light', 'moderate', 'strict' ), true )
			|| ! in_array( $enabled, $allow_on ? array( '0', '1' ) : array( '0' ), true ) ) { return null; }
		$token = YOGB_BM_Usage::digest( 'enable-reminder', json_encode( array( get_current_user_id(), $s['binding'], $s['epoch'], $s['auth'], $s['control'], $s['tier'], $mode ) ) );
		return array( 'snapshot' => $s, 'mode' => $mode, 'enabled' => $enabled, 'token' => $token, 'rows' => $rows );
	}
	public static function dismissed() {
		$r = WC_Blacklist_Manager_Inbox::raw( self::DISMISSED . get_current_user_id() );
		return $r && in_array( $r[1], array( 'no', 'off', 'auto-off' ), true ) && '{"v":1,"dismissed":true}' === $r[0];
	}
	public static function item() {
		if ( ! self::allowed() ) { return null; }
		try {
			if ( self::dismissed() ) { return null; }
			$s = self::state( new WC_Blacklist_Manager_Inbox_Read(), WC_Blacklist_Manager_Inbox_Read::table(), time() );
			if ( ! $s ) { return null; }
			$numeric = 'finite' === $s['snapshot']['usage']['mode'] && 50 === $s['snapshot']['usage']['limit'];
			return WC_Blacklist_Manager_Inbox::item( self::ROOT, 'I03', 'info',
				$numeric ? __( 'Your Free plan includes 50 Global order checks per month', 'wc-blacklist-manager' ) : __( 'Global order checking is turned off on your Free plan', 'wc-blacklist-manager' ),
				__( 'Global order checking is turned off. Enable it to check new orders against the Global Blacklist after checkout. Your existing Decision mode will be used.', 'wc-blacklist-manager' ),
				'global_enable', $s['token'], null, '', 'none' );
		} catch ( Throwable $e ) { return null; }
	}
	public static function settings_url() { return admin_url( 'admin.php?page=wc-blacklist-manager-settings#global_blacklist' ); }
	public static function controls( $row ) {
		try { $s = self::state( new WC_Blacklist_Manager_Inbox_Read(), WC_Blacklist_Manager_Inbox_Read::table(), time() ); } catch ( Throwable $e ) { $s = null; }
		if ( ! $s || ! hash_equals( $row['episode'], $s['token'] ) ) { return; }
		$effects = array(
			'light' => __( 'Light adds order notes.', 'wc-blacklist-manager' ),
			'moderate' => __( 'Moderate adds notes and order-admin advisory warnings/errors.', 'wc-blacklist-manager' ),
			'strict' => __( 'Strict holds pending/processing orders on challenge and cancels any order on block, including paid orders, without issuing a refund.', 'wc-blacklist-manager' ),
		);
		?>
		<div class="yobm-global-enable">
		<noscript><p><?php esc_html_e( 'Use Review Global settings to enable checking.', 'wc-blacklist-manager' ); ?></p></noscript>
		<button type="button" class="button button-primary" data-global-enable-open><?php esc_html_e( 'Enable Global order checks', 'wc-blacklist-manager' ); ?></button>
		<dialog class="yobm-global-confirm" aria-labelledby="yobm-global-confirm-title"><h3 id="yobm-global-confirm-title"><?php esc_html_e( 'Enable Global order checks?', 'wc-blacklist-manager' ); ?></h3>
		<p><?php echo esc_html( sprintf( __( 'Current Decision mode: %s', 'wc-blacklist-manager' ), ucfirst( $s['mode'] ) ) ); ?><br><?php echo esc_html( $effects[ $s['mode'] ] ); ?></p>
		<div class="yobm-global-confirm__actions">
		<?php self::form( 'enable', $s['token'], __( 'Enable checks', 'wc-blacklist-manager' ), 'button button-primary' ); ?>
		<button type="button" class="button" data-global-enable-cancel><?php esc_html_e( 'Cancel', 'wc-blacklist-manager' ); ?></button>
		<a href="<?php echo esc_url( self::settings_url() ); ?>"><?php esc_html_e( 'Review Global settings', 'wc-blacklist-manager' ); ?></a></div></dialog>
		<a href="<?php echo esc_url( self::settings_url() ); ?>"><?php esc_html_e( 'Review Global settings', 'wc-blacklist-manager' ); ?></a>
		<?php self::form( 'dismiss', $s['token'], __( 'Don’t show again', 'wc-blacklist-manager' ), 'button-link' ); ?>
		</div>
		<?php
	}
	private static function form( $operation, $token, $label, $class ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>"><input type="hidden" name="operation" value="<?php echo esc_attr( $operation ); ?>"><input type="hidden" name="binding" value="<?php echo esc_attr( $token ); ?>">
		<?php wp_nonce_field( self::ACTION ); ?><button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button></form>
		<?php
	}
	public static function notice() {
		if ( ! self::allowed() ) { return; }
		$messages = array(
			'enabled' => __( 'Global order checking is enabled.', 'wc-blacklist-manager' ),
			'dismissed' => __( 'This notification won’t be shown again for your account on this site. Global order checking remains off.', 'wc-blacklist-manager' ),
			'failed' => __( 'Global order checking could not be enabled. Please try again or review Global settings.', 'wc-blacklist-manager' ),
			'dismiss_failed' => __( 'Dismissal was not saved. Please try again or review Global settings.', 'wc-blacklist-manager' ),
		);
		$result = isset( $_GET['global_enable_result'] ) && is_string( $_GET['global_enable_result'] ) ? $_GET['global_enable_result'] : '';
		if ( in_array( $result, array( 'enabled', 'dismissed' ), true ) ) {
			try {
				$enabled = WC_Blacklist_Manager_Inbox::raw( self::ENABLE )[0] ?? '0';
				if ( 'enabled' === $result && '1' !== $enabled ) { unset( $messages['enabled'] ); }
				if ( 'dismissed' === $result ) {
					if ( ! self::dismissed() ) { unset( $messages['dismissed'] ); }
					elseif ( '0' !== $enabled ) { $messages['dismissed'] = __( 'This notification won’t be shown again for your account on this site.', 'wc-blacklist-manager' ); }
				}
			} catch ( Throwable $e ) { unset( $messages['enabled'], $messages['dismissed'] ); }
		}
		if ( isset( $messages[ $result ] ) ) { echo '<div class="notice notice-info"><p role="status">' . esc_html( $messages[ $result ] ) . '</p></div>'; }
		if ( WC_Blacklist_Manager_Inbox::screen() ) { return; }
		foreach ( WC_Blacklist_Manager_Inbox::collect() as $r ) {
			if ( self::ROOT !== $r['root'] ) { continue; }
			echo '<div class="notice notice-info"><h2>' . esc_html( $r['title'] ) . '</h2><p>' . esc_html( $r['impact'] ) . '</p>';
			self::controls( $r ); echo '</div>';
		}
	}
	/** Explicit writes only. Reconnect guard pins the credential namespace; the
	 * short row transaction also serializes ordinary settings saves. */
	public static function mutate( $operation, $token ) {
		if ( ! in_array( $operation, array( 'enable', 'dismiss' ), true ) || ! YOGB_BM_Usage::hex_id( $token ) ) { return false; }
		$r = YOGB_BM_Reconnect_Guard::run( null, static function() use ( $operation, $token ) {
			return WC_Blacklist_Notification_Provider_Store::run( static function( $db ) use ( $operation, $token ) {
				global $wpdb;
				$table = $db->table( $wpdb->options );
				$index = $db->row( "SHOW INDEX FROM {$table} WHERE Key_name='option_name'" );
				if ( ! $index || '0' !== (string) $index[1] || 1 !== (int) $index[3] || 'option_name' !== $index[4] || null !== $index[7]
					|| $db->row( "SHOW INDEX FROM {$table} WHERE Key_name='option_name' AND Seq_in_index>1" ) ) { throw new RuntimeException(); }
				$db->lock( YOGB_BM_Usage::lock_name() );
				$db->query( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' );
				$db->query( 'START TRANSACTION' );
				try {
					// Lock the finite source/settings set through validation and readback.
					// Ordinary settings writers need no new lock contract to serialize.
					$names = array( self::ENABLE, self::MODE, WC_Blacklist_Manager_DB::GLOBAL_REMINDER_COHORT, 'yogb_bm_tier', 'yogb_bm_tier_version', YOGB_BM_Usage::OPTION,
						YOGB_BM_Registrar::OPT_API_KEY, YOGB_BM_Registrar::OPT_API_SECRET, YOGB_BM_Registrar::OPT_REPORTER_ID, YOGB_BM_Registrar::OPT_AUTH_RECOVERY,
						self::DISMISSED . get_current_user_id() );
					$names = array_map( static function( $name ) use ( $db ) { return $db::hex( YOGB_BM_Recovery_Store::option_name( $name ) ); }, $names );
					$db->query( "SELECT option_name FROM {$table} WHERE option_name IN (" . implode( ',', $names ) . ') ORDER BY option_name FOR UPDATE' )->free();
					$now = (int) $db->row( 'SELECT UNIX_TIMESTAMP()' )[0];
					$s = self::state( $db, $table, $now, 'enable' === $operation );
					if ( ! $s || ! hash_equals( $s['token'], $token ) ) { throw new RuntimeException(); }
					if ( 'dismiss' === $operation ) {
						$key = self::DISMISSED . get_current_user_id();
						$row = YOGB_BM_Usage::row( $db, $table, $key );
						if ( $row && '{"v":1,"dismissed":true}' !== $row[0] ) { throw new RuntimeException(); }
						YOGB_BM_Usage::put( $db, $table, $key, $row, array( 'v' => 1, 'dismissed' => true ) );
					} elseif ( '0' === $s['enabled'] ) {
						// The finite input rows remain locked through physical readback.
						$key = $db::hex( self::ENABLE );
						if ( null === $s['rows'][ self::ENABLE ] ) {
							$db->query( "INSERT IGNORE INTO {$table}(option_name,option_value,autoload) VALUES({$key},'0','no')" );
						}
						$db->query( "UPDATE {$table} SET option_value='1' WHERE option_name={$key} AND BINARY option_value='0'" );
						if ( '1' !== (string) $db->row( 'SELECT ROW_COUNT()' )[0] ) { throw new RuntimeException(); }
					}
					$check = self::state( $db, $table, $now, true );
					if ( ! $check || ! hash_equals( $check['token'], $token ) || ( 'enable' === $operation && '1' !== $check['enabled'] ) ) { throw new RuntimeException(); }
					$db->query( 'COMMIT' );
				} catch ( Throwable $e ) { $db->query( 'ROLLBACK' ); throw $e; }
				$db->confirm(); return true;
			} );
		} );
		foreach ( array( self::ENABLE, self::DISMISSED . get_current_user_id(), 'notoptions', 'alloptions' ) as $key ) { wp_cache_delete( $key, 'options' ); }
		return true === $r;
	}
	public static function handle() {
		if ( ! self::allowed() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { wp_die( esc_html__( 'You do not have permission to update this reminder.', 'wc-blacklist-manager' ), 403 ); }
		check_admin_referer( self::ACTION );
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? wp_unslash( $_POST['operation'] ) : '';
		$token = isset( $_POST['binding'] ) && is_string( $_POST['binding'] ) ? wp_unslash( $_POST['binding'] ) : '';
		$ok = self::mutate( $operation, $token );
		$result = $ok ? ( 'enable' === $operation ? 'enabled' : 'dismissed' ) : ( 'dismiss' === $operation ? 'dismiss_failed' : 'failed' );
		wp_safe_redirect( add_query_arg( 'global_enable_result', $result, admin_url( 'admin.php?page=wc-blacklist-manager-notifications&tab=inbox' ) ) ); exit;
	}
}
WC_Blacklist_Global_Enable_Reminder::init();
