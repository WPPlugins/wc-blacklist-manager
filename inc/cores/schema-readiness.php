<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Private site-local readiness and repair controller for Core-owned outcome indexes.
 */
final class WC_Blacklist_Manager_Schema_Readiness {
	const CONTRACT_VERSION = 1;
	const VERSION_OPTION   = 'wc_blacklist_manager_schema_contract_version';
	const STATE_OPTION     = 'wc_blacklist_manager_schema_state_v1';
	const LOCK_OPTION      = 'wc_blacklist_manager_schema_migration_lock_v1';
	const CRON_HOOK        = 'wc_blacklist_manager_schema_migration_v1';
	const ADMIN_ACTION     = 'wc_blacklist_manager_schedule_schema_repair_v1';
	const DISMISS_ACTION   = 'wc_blacklist_manager_dismiss_schema_notice';
	const DISMISS_META     = 'wc_blacklist_manager_schema_notice_dismissed';
	const STATE_FORMAT     = 1;
	const LOCK_TTL         = 5 * MINUTE_IN_SECONDS;

	private static $instance = null;
	private static $test_prefix = '';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_init', array( $this, 'refresh_readiness' ), 5 );
		add_action( 'admin_post_' . self::ADMIN_ACTION, array( $this, 'handle_schedule_request' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss_request' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( self::CRON_HOOK, array( $this, 'run_scheduled_worker' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
		add_action( 'network_admin_notices', array( $this, 'render_admin_notice' ) );
	}

	/** Return the finite site-local contract declaration. */
	public static function contracts() {
		return array(
			'blacklist_outcome' => array(
				'table_suffix' => 'wc_blacklist',
				'index'        => 'outcome_date_status',
				'columns'      => array( 'date_added', 'is_blocked' ),
				'label'        => 'Blacklist outcome history',
			),
			'address_outcome' => array(
				'table_suffix' => 'wc_blacklist_addresses',
				'index'        => 'outcome_date_status',
				'columns'      => array( 'date_added', 'is_blocked' ),
				'label'        => 'Address outcome history',
			),
			'global_outcome' => array(
				'table_suffix' => 'wc_blacklist_detection_log',
				'index'        => 'outcome_timestamp',
				'columns'      => array( 'timestamp' ),
				'label'        => 'Global retained-decision history',
			),
		);
	}

	/** WP-CLI fixture isolation only; production callers cannot override table ownership. */
	public static function set_test_prefix( $prefix ) {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return false;
		}

		$prefix = (string) $prefix;
		if ( '' !== $prefix && ! preg_match( '/^[A-Za-z0-9_]+$/', $prefix ) ) {
			return false;
		}

		self::$test_prefix = $prefix;
		return true;
	}

	/** Cheap metadata inspection; never changes an index. */
	public function refresh_readiness() {
		$token = $this->acquire_lock();
		if ( '' === $token ) {
			return get_option( self::STATE_OPTION, array() );
		}

		try {
			return $this->refresh_locked();
		} finally {
			$this->release_lock( $token );
			$this->release_database_lock();
		}
	}

	/** Called only while holding the same lock as the worker and scheduler. */
	private function refresh_locked() {
		$this->clear_option_cache( self::VERSION_OPTION );
		$this->clear_option_cache( self::STATE_OPTION );
		$stored = (int) get_option( self::VERSION_OPTION, 0 );
		if ( $stored > self::CONTRACT_VERSION ) {
			return $this->write_state( 'newer_than_code', array(), 'newer_schema_contract', 'The stored schema contract is newer than this Core version.' );
		}

		$inspection = self::inspect_physical_contracts();
		if ( ! empty( $inspection['ready'] ) ) {
			update_option( self::VERSION_OPTION, self::CONTRACT_VERSION, false );
			return $this->write_state( 'ready', array(), '', '' );
		}

		$current = get_option( self::STATE_OPTION, array() );
		$status  = is_array( $current ) ? (string) ( $current['status'] ?? '' ) : '';
		if ( ! in_array( $status, array( 'failed', 'manual_required' ), true ) ) {
			$status = 'pending';
		}

		return $this->write_state(
			$status,
			$inspection['pending'],
			is_array( $current ) ? (string) ( $current['error_code'] ?? '' ) : '',
			is_array( $current ) ? (string) ( $current['error_message'] ?? '' ) : ''
		);
	}

	/** Readiness requires both the finite marker/state and exact physical metadata. */
	public static function is_ready() {
		if ( self::CONTRACT_VERSION !== (int) get_option( self::VERSION_OPTION, 0 ) ) {
			return false;
		}

		$state = get_option( self::STATE_OPTION, array() );
		if ( ! is_array( $state ) || 'ready' !== (string) ( $state['status'] ?? '' ) ) {
			return false;
		}

		$inspection = self::inspect_physical_contracts();
		return ! empty( $inspection['ready'] );
	}

	/** Internal read-only presentation contract. Never refreshes, schedules or repairs state. */
	public static function get_status() {
		$stored = (int) get_option( self::VERSION_OPTION, 0 );
		$state  = get_option( self::STATE_OPTION, array() );
		$status = is_array( $state ) ? (string) ( $state['status'] ?? '' ) : '';
		$ready  = self::is_ready();
		if ( $stored > self::CONTRACT_VERSION ) {
			$status = 'newer_than_code';
		} elseif ( $ready ) {
			$status = 'ready';
		} elseif ( ! in_array( $status, array( 'pending', 'running', 'failed', 'manual_required' ), true ) ) {
			$status = 'pending';
		}

		$messages = array(
			'ready'           => __( 'Reporting indexes are verified and ready.', 'wc-blacklist-manager' ),
			'pending'         => __( 'Reporting indexes are pending. Open Blacklist management to check or schedule the background readiness repair.', 'wc-blacklist-manager' ),
			'running'         => __( 'Reporting index repair is in progress. Check Blacklist management again after the worker completes.', 'wc-blacklist-manager' ),
			'failed'          => __( 'Reporting index repair failed. Review the database readiness notice in Blacklist management before retrying.', 'wc-blacklist-manager' ),
			'manual_required' => __( 'Reporting indexes require a maintenance window. Ask your administrator or hosting provider to review the database indexes and use wp blacklist-manager schema repair --allow-blocking only during approved CLI maintenance.', 'wc-blacklist-manager' ),
			'newer_than_code' => __( 'The stored reporting schema is newer than this Core version. Restore a compatible Core version before attempting repair.', 'wc-blacklist-manager' ),
		);
		return array(
			'ready'   => $ready,
			'status'  => $status,
			'message' => $messages[ $status ],
		);
	}

	/** Same physical readiness authority, retaining unknown metadata and source time. */
	public static function inbox_status() {
		$s = self::get_status();
		if ( ! $s['ready'] && 'newer_than_code' !== $s['status'] && in_array( 'metadata_error', self::inspect_physical_contracts()['details'], true ) ) {
			$s['status'] = 'unknown';
			$s['message'] = __( 'Current database metadata could not be verified. Review the existing readiness controls; protection and stored records are unaffected.', 'wc-blacklist-manager' );
		}
		$state = get_option( self::STATE_OPTION, array() );
		$at = is_array( $state ) ? ( $state['last_checked_at'] ?? null ) : null;
		$s['at'] = is_int( $at ) && $at > 0 && $at <= time() ? $at : null;
		return $s;
	}

	/** Exact ordered-column validator shared by bounded P2/P3 readers. */
	public static function index_matches( $contract_id ) {
		$contracts = self::contracts();
		if ( ! isset( $contracts[ $contract_id ] ) ) {
			return false;
		}

		$result = self::inspect_contract( $contracts[ $contract_id ] );
		return 'exact' === $result['status'];
	}

	/** Validate every physical contract without trusting a stored marker. */
	public static function inspect_physical_contracts() {
		$pending = array();
		$details = array();

		foreach ( self::contracts() as $id => $contract ) {
			$result         = self::inspect_contract( $contract );
			$details[ $id ] = $result['status'];
			if ( 'exact' !== $result['status'] ) {
				$pending[] = $id;
			}
		}

		return array(
			'ready'   => empty( $pending ),
			'pending' => $pending,
			'details' => $details,
		);
	}

	/** Execute at most one contract-changing ALTER in background mode. */
	public function run_scheduled_worker() {
		return $this->run_worker( false );
	}

	/** Internal/CLI worker. Blocking DDL is permitted only for explicit WP-CLI maintenance. */
	public function run_worker( $allow_blocking = false ) {
		$allow_blocking = (bool) $allow_blocking && defined( 'WP_CLI' ) && WP_CLI;

		$token = $this->acquire_lock();
		if ( '' === $token ) {
			return array( 'status' => 'locked', 'changed' => false );
		}

		try {
			$this->clear_option_cache( self::VERSION_OPTION );
			$this->clear_option_cache( self::STATE_OPTION );
			$stored = (int) get_option( self::VERSION_OPTION, 0 );
			if ( $stored > self::CONTRACT_VERSION ) {
				$this->write_state( 'newer_than_code', array(), 'newer_schema_contract', 'The stored schema contract is newer than this Core version.' );
				return array( 'status' => 'newer_than_code', 'changed' => false );
			}
			$inspection = self::inspect_physical_contracts();
			if ( ! empty( $inspection['ready'] ) ) {
				update_option( self::VERSION_OPTION, self::CONTRACT_VERSION, false );
				$this->write_state( 'ready', array(), '', '' );
				return array( 'status' => 'ready', 'changed' => false );
			}

			$state = get_option( self::STATE_OPTION, array() );
			if ( ! $allow_blocking && 'manual_required' === ( $state['status'] ?? '' ) ) {
				return array( 'status' => 'manual_required', 'changed' => false );
			}

			if ( in_array( 'metadata_error', $inspection['details'], true ) ) {
				$this->write_state( 'failed', $inspection['pending'], 'schema_metadata_unavailable', __( 'Database index metadata could not be read. Ask your administrator to check database permissions before repair.', 'wc-blacklist-manager' ), true );
				return array( 'status' => 'failed', 'changed' => false, 'error' => 'schema_metadata_unavailable' );
			}

			$this->write_state( 'running', $inspection['pending'], '', '' );
			$contract_id = reset( $inspection['pending'] );
			$contracts   = self::contracts();
			$result      = $this->repair_one_contract( $contracts[ $contract_id ], $allow_blocking );

			if ( ! $this->owns_lock( $token ) ) {
				return array( 'status' => 'failed', 'changed' => ! is_wp_error( $result ), 'error' => 'migration_lock_lost' );
			}
			if ( is_wp_error( $result ) ) {
				$status = 'online_ddl_unavailable' === $result->get_error_code() ? 'manual_required' : 'failed';
				$this->write_state( $status, $inspection['pending'], $result->get_error_code(), $result->get_error_message(), true );
				return array( 'status' => $status, 'changed' => false, 'error' => $result->get_error_code() );
			}

			$after = self::inspect_physical_contracts();
			if ( in_array( $contract_id, $after['pending'], true ) ) {
				$this->write_state( 'failed', $after['pending'], 'postcondition_failed', 'The index change completed without satisfying the exact contract.', true );
				return array( 'status' => 'failed', 'changed' => true, 'error' => 'postcondition_failed' );
			}

			if ( ! empty( $after['ready'] ) ) {
				update_option( self::VERSION_OPTION, self::CONTRACT_VERSION, false );
				$this->write_state( 'ready', array(), '', '', true );
				return array( 'status' => 'ready', 'changed' => true );
			}

			$this->write_state( 'pending', $after['pending'], '', '', true );
			if ( ! $this->schedule_event() ) {
				$this->write_state( 'failed', $after['pending'], 'schema_schedule_failed', __( 'The next database readiness repair could not be scheduled. Please try again.', 'wc-blacklist-manager' ), true );
				return array( 'status' => 'failed', 'changed' => true, 'error' => 'schema_schedule_failed' );
			}
			return array( 'status' => 'pending', 'changed' => true );
		} finally {
			try {
				$this->release_lock( $token );
			} finally {
				$this->release_database_lock();
			}
		}
	}

	/** Nonce/capability-protected scheduler; no DDL executes in this request. */
	public function handle_schedule_request() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to schedule this database repair.', 'wc-blacklist-manager' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( self::ADMIN_ACTION );
		$result = $this->schedule_repair();
		wp_safe_redirect( add_query_arg( 'yobm_schema_repair', $result, wp_get_referer() ?: admin_url() ) );
		exit;
	}

	/** No DDL; serialize inspection, admission and enqueue with the worker. */
	private function schedule_repair() {
		$token = $this->acquire_lock();
		if ( '' === $token ) {
			return 'busy';
		}

		try {
			$state = $this->refresh_locked();
			$inspection = self::inspect_physical_contracts();
			if ( in_array( 'metadata_error', $inspection['details'], true ) ) {
				return 'metadata_unavailable';
			}
			if ( ! in_array( $state['status'], array( 'pending', 'failed' ), true ) ) {
				return $state['status'];
			}
			if ( ! $this->schedule_event() ) {
				if ( empty( $state['error_code'] ) && empty( $state['error_message'] ) ) {
					$this->write_state( 'failed', $state['pending'], 'schema_schedule_failed', __( 'Database readiness repair could not be scheduled. Please try again.', 'wc-blacklist-manager' ) );
				}
				return 'schedule_failed';
			}
			$this->write_state( 'pending', $state['pending'], $state['error_code'], $state['error_message'] );
			return 'scheduled';
		} finally {
			$this->release_lock( $token );
			$this->release_database_lock();
		}
	}

	/** A single unversioned preference, isolated to this user and WordPress site. */
	private static function dismissal_key() {
		global $wpdb;
		return $wpdb->get_blog_prefix() . self::DISMISS_META;
	}

	public static function notice_dismissed() {
		return '1' === (string) get_user_meta( get_current_user_id(), self::dismissal_key(), true );
	}

	public function handle_dismiss_request() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to dismiss this database notice.', 'wc-blacklist-manager' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS_ACTION . self::dismissal_key() );
		update_user_meta( get_current_user_id(), self::dismissal_key(), '1' );
		if ( ! self::notice_dismissed() ) {
			wp_die( esc_html__( 'The notice preference could not be saved. Please try again.', 'wc-blacklist-manager' ), '', array( 'response' => 500 ) );
		}
		wp_safe_redirect( wp_get_referer() ?: self::readiness_url() );
		exit;
	}

	/** Match the existing menu ownership, including registered Blacklist Manager subpages. */
	public static function is_plugin_page() {
		global $submenu;
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? $_GET['page'] : '';
		if ( 'wc-blacklist-manager' === $page ) {
			return true;
		}
		foreach ( (array) ( $submenu['wc-blacklist-manager'] ?? array() ) as $item ) {
			if ( isset( $item[2] ) && $page === $item[2] ) {
				return true;
			}
		}
		return false;
	}


	public static function readiness_url() {
		return admin_url( 'admin.php?page=wc-blacklist-manager&section=database-readiness#yobm-database-readiness' );
	}

	public function enqueue_admin_assets() {
		if ( ! current_user_can( 'manage_options' ) || is_network_admin() ) {
			return;
		}
		if ( self::get_status()['ready'] || ( ! self::is_plugin_page() && self::notice_dismissed() ) ) {
			return;
		}
		$root = dirname( __DIR__, 2 );
		wp_enqueue_style( 'yobm-schema-readiness', plugins_url( 'css/schema-readiness.css', $root . '/wc-blacklist-manager.php' ), array(), WC_BLACKLIST_MANAGER_VERSION );
		if ( self::is_plugin_page() ) {
			wp_enqueue_script( 'yobm-schema-readiness', plugins_url( 'js/schema-readiness.js', $root . '/wc-blacklist-manager.php' ), array(), WC_BLACKLIST_MANAGER_VERSION, true );
		}
	}

	/** Presentation is read-only and bounded to the three known index contracts. */
	private function notice_context() {
		$view = self::get_status();
		$inspection = self::inspect_physical_contracts();
		$state = get_option( self::STATE_OPTION, array() );
		$unknown = in_array( 'metadata_error', $inspection['details'], true );
		$scheduled = wp_next_scheduled( self::CRON_HOOK );
		$status = $view['status'];
		if ( $unknown && 'newer_than_code' !== $status ) {
			$status = 'unknown';
		}
		$active = 'running' === $status || ( 'pending' === $status && false !== $scheduled );
		$titles = array(
			'pending' => __( 'Blacklist Manager reporting indexes are not ready.', 'wc-blacklist-manager' ),
			'running' => __( 'Blacklist Manager database repair is in progress.', 'wc-blacklist-manager' ),
			'failed' => __( 'Blacklist Manager database repair needs attention.', 'wc-blacklist-manager' ),
			'manual_required' => __( 'Blacklist Manager needs database maintenance.', 'wc-blacklist-manager' ),
			'newer_than_code' => __( 'Blacklist Manager database version needs review.', 'wc-blacklist-manager' ),
			'unknown' => __( 'Blacklist Manager database readiness could not be verified.', 'wc-blacklist-manager' ),
			'ready' => __( 'Reporting indexes are verified and ready.', 'wc-blacklist-manager' ),
		);
		$title = $titles[ $status ];
		if ( 'pending' === $status && false !== $scheduled ) {
			$title = __( 'Blacklist Manager database readiness repair is scheduled.', 'wc-blacklist-manager' );
		}
		return array( 'status' => $status, 'title' => $title, 'ready' => $view['ready'] && $inspection['ready'], 'state' => is_array( $state ) ? $state : array(), 'inspection' => $inspection, 'scheduled' => $scheduled, 'active' => $active, 'can_schedule' => in_array( $status, array( 'pending', 'failed' ), true ) && ! $active );
	}

	private function render_schedule_form() {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="yobm-schema-schedule">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ADMIN_ACTION ) . '">';
		wp_nonce_field( self::ADMIN_ACTION );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Schedule database readiness repair', 'wc-blacklist-manager' ) . '</button></form>';
	}

	/** Compact global notification; detailed diagnostics stay on the owning page. */
	public function render_admin_notice() {
		if ( class_exists( 'WC_Blacklist_Manager_Inbox', false ) && WC_Blacklist_Manager_Inbox::screen() ) { return; }
		if ( ! current_user_can( 'manage_options' ) || is_network_admin() || ( ! self::is_plugin_page() && self::notice_dismissed() ) ) {
			return;
		}
		$context = $this->notice_context();
		if ( $context['ready'] ) {
			return;
		}
		echo '<div class="notice yobm-schema-notice ' . esc_attr( $context['active'] ? 'notice-info' : 'notice-warning' ) . '"><div class="yobm-schema-notice-heading"><strong>' . esc_html( $context['title'] ) . '</strong>';
		if ( ! self::is_plugin_page() ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="yobm-schema-dismiss">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::DISMISS_ACTION ) . '">';
			wp_nonce_field( self::DISMISS_ACTION . self::dismissal_key(), '_wpnonce', false );
			echo '<button type="submit" class="button-link" aria-label="' . esc_attr__( 'Dismiss Database Readiness notices permanently for your account on this site', 'wc-blacklist-manager' ) . '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span>' . esc_html__( 'Dismiss permanently', 'wc-blacklist-manager' ) . '</button></form>';
		}
		echo '</div>';
		echo '<p>' . esc_html__( 'Stored blacklist records and local protection are unaffected; lists and exports remain available.', 'wc-blacklist-manager' ) . '</p>';
		echo '<div class="yobm-schema-actions">';
		if ( $context['can_schedule'] ) {
			$this->render_schedule_form();
		}
		if ( ! self::is_plugin_page() ) {
			echo '<a href="' . esc_url( self::readiness_url() ) . '">' . esc_html__( 'View remediation instructions', 'wc-blacklist-manager' ) . ' &rarr;</a>';
		}
		echo '</div>';
		$feedback = isset( $_GET['yobm_schema_repair'] ) && is_string( $_GET['yobm_schema_repair'] ) ? sanitize_key( wp_unslash( $_GET['yobm_schema_repair'] ) ) : '';
		if ( 'schedule_failed' === $feedback ) {
			echo '<p role="status">' . esc_html__( 'No database readiness repair was queued by this request. Ask your administrator to check WordPress cron.', 'wc-blacklist-manager' ) . '</p>';
		} elseif ( 'busy' === $feedback ) {
			echo '<p role="status">' . esc_html__( 'Another request holds the readiness lock. Please check again shortly.', 'wc-blacklist-manager' ) . '</p>';
		}
		if ( self::is_plugin_page() ) {
			$this->render_readiness_page( $context );
		}
		echo '</div>';
	}

	/** Bounded, privileged metadata only. Missing privilege is never a guessed engine. */
	private function diagnostic_rows( array $inspection ) {
		global $wpdb;
		$rows = array();
		foreach ( self::contracts() as $id => $contract ) {
			$table = self::table_prefix() . $contract['table_suffix'];
			$engine = '';
			if ( preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				$previous = $wpdb->suppress_errors( true );
				$value = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
				$engine = '' === (string) $wpdb->last_error && is_string( $value ) ? $value : '';
				$wpdb->suppress_errors( $previous );
			}
			$rows[] = array( 'table' => $table, 'index' => $contract['index'], 'columns' => implode( ', ', $contract['columns'] ), 'status' => $inspection['details'][ $id ], 'engine' => $engine );
		}
		return $rows;
	}

	private function render_readiness_page( array $context ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'wc-blacklist-manager' ), '', array( 'response' => 403 ) );
		}
		$rows = $this->diagnostic_rows( $context['inspection'] );
		$status_labels = array( 'exact' => __( 'Exact', 'wc-blacklist-manager' ), 'missing' => __( 'Missing', 'wc-blacklist-manager' ), 'wrong' => __( 'Wrong columns', 'wc-blacklist-manager' ), 'metadata_error' => __( 'Unknown', 'wc-blacklist-manager' ) );
		$packet = __( 'Hello Hosting Support, please help verify Blacklist Manager reporting index readiness on this WordPress site.', 'wc-blacklist-manager' ) . "\n\n";
		foreach ( $rows as $row ) {
			$packet .= $row['table'] . ' | ' . $row['index'] . ' (' . $row['columns'] . ') | ' . ( $row['engine'] ?: __( 'Engine unavailable', 'wc-blacklist-manager' ) ) . ' | ' . $status_labels[ $row['status'] ] . "\n";
		}
		$manual = 'manual_required' === $context['status'];
		$unknown = 'unknown' === $context['status'];
		if ( $unknown ) {
			$packet .= "\n" . __( 'Metadata is unavailable. Check database metadata permissions and verify physical indexes first. Do not assume indexes are missing or begin repair from an unknown result.', 'wc-blacklist-manager' );
		} else {
			$packet .= "\n" . __( 'Verify a restorable backup, database/temp capacity, required ALTER privileges and an approved low-traffic maintenance window with appropriate traffic controls. Blocking repair may interrupt purchases.', 'wc-blacklist-manager' );
			$packet .= "\n\nwp blacklist-manager schema status\n" . __( 'This command refreshes stored readiness diagnostics. Use the correct WordPress site context.', 'wc-blacklist-manager' );
			$packet .= "\n\n" . __( 'Only during explicitly authorized CLI maintenance:', 'wc-blacklist-manager' ) . "\nwp blacklist-manager schema repair --allow-blocking\n";
			$packet .= __( 'Each invocation repairs at most one index. Re-inspect status and exact physical columns after each step; authorize the next step separately only if still required. On error, timeout or uncertain completion, stop and inspect database sessions before retrying. Never run a blind retry loop.', 'wc-blacklist-manager' );
			$packet .= "\n\n" . __( 'After all required indexes are physically verified, reload Admin to confirm readiness. If WP-CLI is unavailable, arrange operator-led hosting maintenance; do not run blocking repair from a web request. Dismissed notices do not mean the database is ready.', 'wc-blacklist-manager' );
		}
		include dirname( __DIR__ ) . '/backend/views/schema-readiness.php';
	}

	private static function inspect_contract( array $contract ) {
		global $wpdb;

		$table = self::table_prefix() . $contract['table_suffix'];
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return array( 'status' => 'metadata_error', 'columns' => array() );
		}

		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results(
			$wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", $contract['index'] ),
			ARRAY_A
		);
		$error    = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		if ( '' !== $error || ! is_array( $rows ) ) {
			return array( 'status' => 'metadata_error', 'columns' => array() );
		}
		if ( empty( $rows ) ) {
			return array( 'status' => 'missing', 'columns' => array() );
		}

		usort(
			$rows,
			static function ( $left, $right ) {
				return (int) ( $left['Seq_in_index'] ?? 0 ) <=> (int) ( $right['Seq_in_index'] ?? 0 );
			}
		);
		$columns = array_map(
			static function ( $row ) {
				return (string) ( $row['Column_name'] ?? '' );
			},
			$rows
		);

		return array(
			'status'  => $columns === array_values( $contract['columns'] ) ? 'exact' : 'wrong',
			'columns' => $columns,
		);
	}

	private function repair_one_contract( array $contract, $allow_blocking ) {
		global $wpdb;

		$table = self::table_prefix() . $contract['table_suffix'];
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return new WP_Error( 'invalid_table_identifier', 'The site table prefix cannot be used safely.' );
		}

		$current = self::inspect_contract( $contract );
		if ( 'exact' === $current['status'] ) {
			return true;
		}

		$index   = $contract['index'];
		$columns = implode( ', ', array_map( static function ( $column ) { return '`' . $column . '`'; }, $contract['columns'] ) );
		$changes = 'wrong' === $current['status']
			? "DROP INDEX `{$index}`, ADD INDEX `{$index}` ({$columns})"
			: "ADD INDEX `{$index}` ({$columns})";
		$sql     = "ALTER TABLE `{$table}` {$changes}";
		if ( ! $allow_blocking ) {
			$sql .= ', ALGORITHM=INPLACE, LOCK=NONE';
		}

		$previous = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $sql );
		$error    = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		if ( false === $result ) {
			$online_error = ! $allow_blocking && preg_match( '/(?:ALGORITHM|LOCK|not supported|unsupported|inplace)/i', $error );
			return new WP_Error(
				$online_error ? 'online_ddl_unavailable' : 'schema_ddl_failed',
				$this->bounded_error_message( $error ?: 'The database rejected the index change.' )
			);
		}

		return true;
	}

	private function acquire_lock() {
		global $wpdb;

		if ( ! $this->acquire_database_lock() ) {
			return '';
		}

		$now   = time();
		$token = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : wp_generate_password( 32, false, false );
		$value = wp_json_encode( array( 'token' => $token, 'expires_at' => $now + self::LOCK_TTL ) );
		$added = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::LOCK_OPTION,
				$value
			)
		);
		$this->clear_option_cache( self::LOCK_OPTION );
		if ( 1 === (int) $added ) {
			return $token;
		}

		$current_raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		$current     = is_string( $current_raw ) ? json_decode( $current_raw, true ) : null;
		if ( is_array( $current ) && (int) ( $current['expires_at'] ?? 0 ) >= $now ) {
			$this->release_database_lock();
			return '';
		}

		$replaced = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND option_value = %s",
				$value,
				self::LOCK_OPTION,
				$current_raw
			)
		);
		$this->clear_option_cache( self::LOCK_OPTION );

		if ( 1 === (int) $replaced ) {
			return $token;
		}

		$this->release_database_lock();
		return '';
	}

	private function acquire_database_lock() {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::database_lock_name() ) );
		$wpdb->suppress_errors( $previous );

		return 1 === (int) $acquired;
	}

	private function release_database_lock() {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::database_lock_name() ) );
		$wpdb->suppress_errors( $previous );
	}

	private static function database_lock_name() {
		$database = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		return 'bm_schema_' . substr( hash( 'sha256', $database . '|' . self::table_prefix() ), 0, 40 );
	}

	private function owns_lock( $token ) {
		global $wpdb;

		$current_raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		$current     = is_string( $current_raw ) ? json_decode( $current_raw, true ) : null;
		$database_owner = $wpdb->get_var(
			$wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::database_lock_name() )
		);

		return 1 === (int) $database_owner
			&& is_array( $current )
			&& hash_equals( (string) ( $current['token'] ?? '' ), (string) $token );
	}

	private function release_lock( $token ) {
		global $wpdb;

		$current_raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		$current     = is_string( $current_raw ) ? json_decode( $current_raw, true ) : null;
		if ( is_array( $current ) && hash_equals( (string) ( $current['token'] ?? '' ), (string) $token ) ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
					self::LOCK_OPTION,
					$current_raw
				)
			);
			$this->clear_option_cache( self::LOCK_OPTION );
		}
	}

	private function schedule_event() {
		if ( false !== wp_next_scheduled( self::CRON_HOOK ) ) {
			return true;
		}
		return true === wp_schedule_single_event( time() + 5, self::CRON_HOOK );
	}

	private function write_state( $status, array $pending, $error_code = '', $error_message = '', $attempted = false ) {
		$allowed = array( 'ready', 'pending', 'running', 'failed', 'manual_required', 'newer_than_code' );
		$status  = in_array( $status, $allowed, true ) ? $status : 'failed';
		$current = get_option( self::STATE_OPTION, array() );
		$state   = array(
			'format'           => self::STATE_FORMAT,
			'target_contract'  => self::CONTRACT_VERSION,
			'status'           => $status,
			'pending'          => array_values( array_intersect( array_keys( self::contracts() ), $pending ) ),
			'last_checked_at'  => time(),
			'last_attempt_at'  => $attempted ? time() : ( is_array( $current ) ? (int) ( $current['last_attempt_at'] ?? 0 ) : 0 ),
			'last_success_at'  => 'ready' === $status ? time() : ( is_array( $current ) ? (int) ( $current['last_success_at'] ?? 0 ) : 0 ),
			'error_code'       => sanitize_key( (string) $error_code ),
			'error_message'    => $this->bounded_error_message( $error_message ),
		);

		if ( false === get_option( self::STATE_OPTION, false ) ) {
			add_option( self::STATE_OPTION, $state, '', 'no' );
		} else {
			update_option( self::STATE_OPTION, $state, false );
		}

		return $state;
	}

	private function bounded_error_message( $message ) {
		$message = sanitize_text_field( (string) $message );
		return function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 240 ) : substr( $message, 0, 240 );
	}

	private static function table_prefix() {
		global $wpdb;

		if ( defined( 'WP_CLI' ) && WP_CLI && '' !== self::$test_prefix ) {
			return self::$test_prefix;
		}

		return (string) $wpdb->prefix;
	}

	private function clear_option_cache( $option ) {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
	final class WC_Blacklist_Manager_Schema_CLI_Command {
		public function status() {
			$state = WC_Blacklist_Manager_Schema_Readiness::instance()->refresh_readiness();
			WP_CLI::line( wp_json_encode( $state ) );
		}

		public function repair( $args, $assoc_args ) {
			$allow_blocking = isset( $assoc_args['allow-blocking'] );
			$result         = WC_Blacklist_Manager_Schema_Readiness::instance()->run_worker( $allow_blocking );
			WP_CLI::line( wp_json_encode( $result ) );
			if ( ! in_array( $result['status'], array( 'ready', 'pending' ), true ) ) {
				WP_CLI::halt( 1 );
			}
		}
	}

	WP_CLI::add_command( 'blacklist-manager schema', 'WC_Blacklist_Manager_Schema_CLI_Command' );
}

WC_Blacklist_Manager_Schema_Readiness::instance();
