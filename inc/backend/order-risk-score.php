<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

class WC_Blacklist_Manager_Order_Risk_Score {

	public function __construct() {
		if ( '1' !== get_option( 'wc_blacklist_enable_global_blacklist', '0' ) ) {
			return;
		}
		add_action( 'add_meta_boxes', [ $this, 'add_order_risk_score_meta_box' ], 1, 2 );
	}

	public function add_order_risk_score_meta_box( $post_type = '', $object = null ) {
		if ( function_exists( 'get_current_screen' ) ) {
			$current = get_current_screen();
			if ( $current ) {
				if ( 'shop_order' === ( $current->post_type ?? '' ) && 'add' === ( $current->action ?? '' ) ) {
					return;
				}
				if ( 'woocommerce_page_wc-orders' === $current->id && isset( $_GET['action'] ) && 'new' === $_GET['action'] ) {
					return;
				}
			}
		}

		$order = $this->resolve_admin_order( $object );
		if ( ! self::current_user_can_moderate_order( $order ) ) {
			return;
		}

		if ( self::is_premium_active() && self::current_user_has_dashboard_access() ) {
			return;
		}

		$screen = class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' )
			&& wc_get_container()->get( CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
				? wc_get_page_screen_id( 'shop-order' )
				: 'shop_order';

		add_meta_box(
			'wc_blacklist_manager_order_risk_score',
			__( 'Global blacklist check', 'wc-blacklist-manager' ),
			[ $this, 'display_order_risk_score_meta_box' ],
			$screen,
			'side',
			'high'
		);

		global $wp_meta_boxes;
		if ( isset( $wp_meta_boxes[ $screen ]['side']['high'] ) ) {
			$high = $wp_meta_boxes[ $screen ]['side']['high'];
			if ( isset( $high['wc_blacklist_manager_order_risk_score'], $high['woocommerce-order-actions'] ) ) {
				$our_box = $high['wc_blacklist_manager_order_risk_score'];
				unset( $high['wc_blacklist_manager_order_risk_score'] );
				$sorted = [];
				foreach ( $high as $id => $box ) {
					if ( 'woocommerce-order-actions' === $id ) {
						$sorted['wc_blacklist_manager_order_risk_score'] = $our_box;
					}
					$sorted[ $id ] = $box;
				}
				$wp_meta_boxes[ $screen ]['side']['high'] = $sorted;
			}
		}
	}

	public function display_order_risk_score_meta_box( $object ) {
		$order = is_a( $object, 'WP_Post' ) ? wc_get_order( $object->ID ) : $object;
		self::render_global_blacklist_panel( $order );
	}

	private function resolve_admin_order( $object ) {
		if ( $object instanceof WC_Order ) {
			return $object;
		}

		if ( is_a( $object, 'WP_Post' ) ) {
			return wc_get_order( $object->ID );
		}

		$order_id = 0;
		if ( isset( $_GET['post'], $_GET['action'] ) && 'edit' === sanitize_key( wp_unslash( $_GET['action'] ) ) ) {
			$order_id = absint( $_GET['post'] );
		} elseif (
			isset( $_GET['page'], $_GET['id'], $_GET['action'] )
			&& 'wc-orders' === sanitize_key( wp_unslash( $_GET['page'] ) )
			&& 'edit' === sanitize_key( wp_unslash( $_GET['action'] ) )
		) {
			$order_id = absint( $_GET['id'] );
		}

		return $order_id > 0 ? wc_get_order( $order_id ) : false;
	}

	/**
	 * Shared compact renderer used by both Core and Premium metabox containers.
	 *
	 * @param WC_Order|false $order WooCommerce order.
	 */
	public static function render_global_blacklist_panel( $order ) {
		if ( ! self::current_user_can_moderate_order( $order ) ) {
			return;
		}

		if ( ! self::is_connected() ) {
			self::render_disconnected();
			return;
		}

		$order_id = (int) $order->get_id();
		$source_context = apply_filters(
			'wc_blacklist_manager_global_source_context',
			[
				'is_demo'     => false,
				'demo_notice' => '',
			]
		);
		$source_context = is_array( $source_context ) ? $source_context : [];
		$is_demo        = ! empty( $source_context['is_demo'] );
		$demo_notice    = isset( $source_context['demo_notice'] )
			? sanitize_text_field( (string) $source_context['demo_notice'] )
			: '';
		$decision = sanitize_key( (string) $order->get_meta( '_yogb_gbl_decision', true ) );
		if ( '' === $decision ) {
			self::render_pending( $order );
			return;
		}

		$view            = self::decision_view( $decision );
		$summary         = self::summary_for_order( $order, $decision );
		$tier            = sanitize_key( (string) $order->get_meta( '_yogb_gbl_tier', true ) );
		$tier            = in_array( $tier, [ 'free', 'basic', 'pro', 'enterprise' ], true ) ? $tier : 'free';
		$decision_at     = max( 0, (int) $order->get_meta( '_yogb_gbl_decision_at', true ) );
		$checked_at      = self::site_datetime( $decision_at );
		$decision_ref    = (string) $order->get_meta( '_yogb_gbl_decision_ref', true );
		$has_ref         = (bool) preg_match( '/^gbl_dec_[a-f0-9]{32}$/', $decision_ref );
		$current_context = class_exists( 'YOGB_BM_Decision_Actions' )
			? YOGB_BM_Decision_Actions::current_decision_context( $order )
			: [];
		$outcome_protocol = class_exists( 'YOGB_BM_Decision_Actions' )
			? YOGB_BM_Decision_Actions::outcome_protocol()
			: '';
		$detail_url      = class_exists( 'YOGB_BM_Decision_Actions' )
			? YOGB_BM_Decision_Actions::detail_url( $order )
			: '';
		$notice          = isset( $_GET['yogb_gbl_notice'] ) ? sanitize_key( wp_unslash( $_GET['yogb_gbl_notice'] ) ) : '';
		$can_recheck     = in_array( $decision, [ 'skipped_rate_limit', 'check_failed' ], true )
			&& $order->has_status( [ 'pending', 'processing', 'on-hold', 'failed' ] );
		$recheck_url     = $can_recheck ? self::recheck_url( $order_id ) : '';
		$show_outcomes   = ! empty( $current_context )
			&& '' !== $outcome_protocol
			&& class_exists( 'YOGB_BM_Outcomes' )
			&& class_exists( 'YOGB_BM_Decision_Actions' )
			&& YOGB_BM_Decision_Actions::can_manage_order( $order );
		$match_rows = json_decode( (string) $order->get_meta( '_yogb_gbl_match_summary_v2', true ), true );
		$match_rows = is_array( $match_rows ) ? $match_rows : [];
		$probable_match = null;
		foreach ( $match_rows as $match_row ) {
			if ( ! is_array( $match_row ) || empty( $match_row['requires_corroboration'] ) ) {
				continue;
			}
			$probable_match = $match_row;
			break;
		}
		?>
		<div class="bm-order-risk-meta bm-gbl-compact-panel">
			<div class="bm-gbl-source<?php echo $is_demo ? ' bm-gbl-source--demo' : ''; ?>">
				<span class="bm-gbl-source__icon dashicons dashicons-networking" aria-hidden="true"></span>
				<div class="bm-gbl-source__content">
					<div class="bm-gbl-source__title">
						<span class="bm-gbl-source__badge"><?php esc_html_e( 'Global', 'wc-blacklist-manager' ); ?></span>
						<h4><?php esc_html_e( 'Blacklist check', 'wc-blacklist-manager' ); ?></h4>
					</div>
					<p><?php esc_html_e( 'Shared network risk result', 'wc-blacklist-manager' ); ?></p>
				</div>
			</div>
			<?php if ( '' !== $demo_notice ) : ?>
				<p class="bm-gbl-source__notice"><?php echo esc_html( $demo_notice ); ?></p>
			<?php endif; ?>
			<?php self::render_notice( $notice ); ?>

			<div class="bm-gbl-result bm-gbl-result--<?php echo esc_attr( $view['slug'] ); ?>">
				<div class="bm-gbl-result__header">
					<span class="bm-gbl-result__icon" aria-hidden="true"></span>
					<div>
						<span class="bm-gbl-result__eyebrow"><?php esc_html_e( 'Global Blacklist result', 'wc-blacklist-manager' ); ?></span>
						<strong class="bm-gbl-result__title"><?php echo esc_html( $view['label'] ); ?></strong>
					</div>
				</div>
				<p class="bm-gbl-result__summary"><?php echo esc_html( $summary ); ?></p>
				<?php if ( is_array( $probable_match ) ) : ?>
					<p class="bm-gbl-result__summary">
						<?php
						printf(
							esc_html__( 'Probable %1$s match (%2$s%% confidence). This signal requires another confirming identity and cannot block by itself.', 'wc-blacklist-manager' ),
							esc_html( sanitize_key( (string) ( $probable_match['type'] ?? 'identity' ) ) ),
							esc_html( number_format_i18n( max( 0, min( 1, (float) ( $probable_match['confidence'] ?? 0 ) ) ) * 100, 0 ) )
						);
						?>
					</p>
				<?php endif; ?>
				<p class="bm-gbl-result__action">
					<strong><?php esc_html_e( 'Recommended:', 'wc-blacklist-manager' ); ?></strong>
					<?php echo esc_html( $view['action'] ); ?>
				</p>
				<?php if ( '' !== $recheck_url || '' !== $detail_url ) : ?>
					<div class="bm-gbl-result__footer">
						<?php if ( '' !== $recheck_url ) : ?>
							<a class="button button-secondary bm-gbl-result__button bm-gbl-result__recheck" href="<?php echo esc_url( $recheck_url ); ?>">
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="bm-gbl-result__button-label"><?php esc_html_e( 'Recheck now', 'wc-blacklist-manager' ); ?></span>
							</a>
						<?php endif; ?>
						<?php if ( '' !== $detail_url ) : ?>
							<a class="button button-secondary bm-gbl-result__button bm-gbl-result__analysis" href="<?php echo esc_url( $detail_url ); ?>" target="_blank" rel="noopener noreferrer">
								<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
								<span class="bm-gbl-result__button-label"><?php esc_html_e( 'View full analysis', 'wc-blacklist-manager' ); ?></span>
							</a>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>

			<div class="bm-gbl-compact-meta">
				<span class="bm-gbl-compact-meta__item bm-gbl-compact-meta__plan">
					<span class="yogb-tier-badge yogb-tier-<?php echo esc_attr( $tier ); ?>">
						<span class="yogb-tier-dot" aria-hidden="true"></span>
						<span class="yogb-tier-text"><?php echo esc_html( self::tier_label( $tier ) ); ?></span>
					</span>
				</span>
				<?php if ( '' !== $checked_at['display'] ) : ?>
					<span class="bm-gbl-compact-meta__item bm-gbl-compact-meta__checked">
						<span class="bm-gbl-compact-meta__label"><?php esc_html_e( 'Checked:', 'wc-blacklist-manager' ); ?></span>
						<time datetime="<?php echo esc_attr( $checked_at['datetime'] ); ?>"><?php echo esc_html( $checked_at['display'] ); ?></time>
					</span>
				<?php endif; ?>
			</div>

			<?php if ( '' === $detail_url && ! empty( $current_context ) ) : ?>
				<p class="bm-gbl-compact-hint"><?php esc_html_e( 'Full analysis will be available after the server capability refresh.', 'wc-blacklist-manager' ); ?></p>
			<?php endif; ?>

			<?php if ( $show_outcomes ) : ?>
				<?php self::render_feedback_control( $order, $current_context, $outcome_protocol ); ?>
			<?php elseif ( ! $has_ref && in_array( $decision, [ 'allow', 'challenge', 'block' ], true ) ) : ?>
				<p class="bm-gbl-compact-hint">
					<?php esc_html_e( 'This result was recorded by an older client and has no decision reference, so server details and result feedback are unavailable for this order.', 'wc-blacklist-manager' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function is_connected() : bool {
		$key      = trim( (string) get_option( 'yogb_bm_api_key', '' ) );
		$secret   = trim( (string) get_option( 'yogb_bm_api_secret', '' ) );
		$reporter = trim( (string) get_option( 'yogb_bm_reporter_id', '' ) );
		return '' !== $key && '' !== $secret && '' !== $reporter;
	}

	private static function current_user_can_moderate_order( $order ) : bool {
		return function_exists( 'wc_blacklist_manager_user_can_moderate_order' )
			&& wc_blacklist_manager_user_can_moderate_order( $order );
	}

	private static function is_premium_active() : bool {
		if ( ! class_exists( 'WC_Blacklist_Manager_Settings' ) ) {
			return false;
		}

		$settings = new WC_Blacklist_Manager_Settings();
		return $settings->is_premium_active();
	}

	private static function current_user_has_dashboard_access() : bool {
		return function_exists( 'wc_blacklist_manager_user_can_manage_area' )
			? wc_blacklist_manager_user_can_manage_area( 'wc_blacklist_dashboard_permission', true )
			: current_user_can( 'manage_options' );
	}

	private static function current_user_can_access_settings() : bool {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return self::is_premium_active()
			&& function_exists( 'wc_blacklist_manager_user_can_manage_area' )
			&& wc_blacklist_manager_user_can_manage_area( 'wc_blacklist_settings_permission', true );
	}

	private static function render_disconnected() : void {
		?>
		<div class="bm-order-risk-meta bm-gbl-empty-state">
			<strong><?php esc_html_e( 'Connection required', 'wc-blacklist-manager' ); ?></strong>
			<p><?php esc_html_e( 'Connect this site before Global Blacklist can check orders.', 'wc-blacklist-manager' ); ?></p>
			<?php if ( self::current_user_can_access_settings() ) : ?>
				<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-blacklist-manager-settings#global_blacklist' ) ); ?>"><?php esc_html_e( 'Open settings', 'wc-blacklist-manager' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_pending( WC_Order $order ) : void {
		$started = (int) $order->get_meta( '_yogb_gbl_check_started_at', true );
		$active = 'pending' === $order->get_meta( '_yogb_gbl_check_status', true ) && $started > time() - 5 * MINUTE_IN_SECONDS;
		$queued = function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( 'yogb_gbl_run_check_async', [ 'order_id' => (int) $order->get_id() ], 'yogb-global-blacklist' );
		$queued = $queued || wp_next_scheduled( 'yogb_gbl_run_check_async', [ (int) $order->get_id() ] );
		$unavailable = 'unavailable' === $order->get_meta( '_yogb_gbl_check_status', true );
		$title = $unavailable ? __( 'Check unavailable', 'wc-blacklist-manager' ) : ( $active || $queued ? __( 'Checking order', 'wc-blacklist-manager' ) : __( 'Check unavailable', 'wc-blacklist-manager' ) );
		$summary = $unavailable && $queued ? __( 'The check could not complete. A fresh retry is scheduled.', 'wc-blacklist-manager' ) : ( $active || $queued ? __( 'The background check has not completed yet.', 'wc-blacklist-manager' ) : __( 'No completed result or scheduled check is available. Review the connection and background actions before rechecking.', 'wc-blacklist-manager' ) );
		$created          = $order->get_date_created();
		$can_show_recheck = ! $created || time() - $created->getTimestamp() >= 2 * MINUTE_IN_SECONDS;
		?>
		<div class="bm-order-risk-meta bm-gbl-compact-panel">
			<div class="bm-gbl-result bm-gbl-result--pending">
				<div class="bm-gbl-result__header">
					<span class="bm-gbl-result__icon" aria-hidden="true"></span>
					<div>
						<span class="bm-gbl-result__eyebrow"><?php esc_html_e( 'Global Blacklist result', 'wc-blacklist-manager' ); ?></span>
						<strong class="bm-gbl-result__title"><?php echo esc_html( $title ); ?></strong>
					</div>
				</div>
				<p class="bm-gbl-result__summary"><?php echo esc_html( $summary ); ?></p>
				<?php if ( $can_show_recheck ) : ?>
					<div class="bm-gbl-result__footer">
						<a class="button button-secondary bm-gbl-result__button bm-gbl-result__recheck" href="<?php echo esc_url( self::recheck_url( (int) $order->get_id() ) ); ?>">
							<span class="dashicons dashicons-update" aria-hidden="true"></span>
							<span class="bm-gbl-result__button-label"><?php esc_html_e( 'Recheck now', 'wc-blacklist-manager' ); ?></span>
						</a>
					</div>
				<?php else : ?>
					<p class="bm-gbl-result__hint"><?php esc_html_e( 'This usually completes within a moment.', 'wc-blacklist-manager' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private static function decision_view( string $decision ) : array {
		switch ( $decision ) {
			case 'block':
				return [
					'slug'   => 'block',
					'label'  => __( 'High risk', 'wc-blacklist-manager' ),
					'action' => __( 'Do not fulfill until the order is manually verified.', 'wc-blacklist-manager' ),
				];
			case 'challenge':
				return [
					'slug'   => 'challenge',
					'label'  => __( 'Needs review', 'wc-blacklist-manager' ),
					'action' => __( 'Review the customer and payment details before fulfillment.', 'wc-blacklist-manager' ),
				];
			case 'allow':
				return [
					'slug'   => 'allow',
					'label'  => __( 'Clear', 'wc-blacklist-manager' ),
					'action' => __( 'Proceed with the normal order workflow.', 'wc-blacklist-manager' ),
				];
			case 'skipped_rate_limit':
				return [
					'slug'   => 'pending',
					'label'  => __( 'Check skipped', 'wc-blacklist-manager' ),
					'action' => __( 'Recheck after quota becomes available or update the plan.', 'wc-blacklist-manager' ),
				];
			case 'check_failed':
				return [
					'slug'   => 'error',
					'label'  => __( 'Check unavailable', 'wc-blacklist-manager' ),
					'action' => __( 'Keep the order under review and retry the check.', 'wc-blacklist-manager' ),
				];
			default:
				return [
					'slug'   => 'pending',
					'label'  => __( 'No result', 'wc-blacklist-manager' ),
					'action' => __( 'Run the check again if this order still requires review.', 'wc-blacklist-manager' ),
				];
		}
	}

	private static function summary_for_order( WC_Order $order, string $decision ) : string {
		$summary = sanitize_text_field( (string) $order->get_meta( '_yogb_gbl_decision_summary', true ) );
		if ( '' === $summary ) {
			// Smooth upgrade path: use one existing human-readable line without
			// continuing to render the old verbose diagnostic panel.
			foreach ( [ '_yogb_gbl_reason_summaries', '_yogb_gbl_signal_summaries' ] as $meta_key ) {
				$legacy = $order->get_meta( $meta_key, true );
				$line   = is_array( $legacy ) ? reset( $legacy ) : $legacy;
				if ( is_scalar( $line ) && '' !== trim( (string) $line ) ) {
					$summary = sanitize_text_field( (string) $line );
					break;
				}
			}
		}
		if ( '' !== $summary ) {
			return $summary;
		}

		$fallback = [
			'block'              => __( 'Strong risk signals were found in the Global Blacklist network.', 'wc-blacklist-manager' ),
			'challenge'          => __( 'Some order details matched previous risk reports.', 'wc-blacklist-manager' ),
			'allow'              => __( 'No blocking decision was returned for this order.', 'wc-blacklist-manager' ),
			'skipped_rate_limit' => __( 'The monthly Global Blacklist check limit was reached.', 'wc-blacklist-manager' ),
			'check_failed'       => __( 'The server could not complete this order check.', 'wc-blacklist-manager' ),
		];
		return $fallback[ $decision ] ?? __( 'No additional result summary is available.', 'wc-blacklist-manager' );
	}

	private static function render_feedback_control( WC_Order $order, array $context, string $protocol ) : void {
		$resolved_context  = YOGB_BM_Decision_Actions::current_decision_context( $order );
		$resolved_protocol = YOGB_BM_Decision_Actions::outcome_protocol();
		$resolved_ref      = (string) ( $resolved_context['decision_ref'] ?? '' );
		$provided_ref      = (string) ( $context['decision_ref'] ?? '' );
		if ( '' === $resolved_ref
			|| ! hash_equals( $resolved_ref, $provided_ref )
			|| '' === $resolved_protocol
			|| ! hash_equals( $resolved_protocol, $protocol ) ) {
			return;
		}
		$context      = $resolved_context;
		$decision     = sanitize_key( (string) ( $context['decision'] ?? '' ) );
		$decision_ref = (string) ( $context['decision_ref'] ?? '' );
		$use_v2       = 'v2' === $protocol;
		$saved_ref    = (string) $order->get_meta( YOGB_BM_Decision_Actions::META_OUTCOME_DECISION_REF, true );
		$saved_uuid   = (string) $order->get_meta( YOGB_BM_Decision_Actions::META_OUTCOME_UUID, true );
		$saved_schema = max( 0, (int) $order->get_meta( YOGB_BM_Decision_Actions::META_OUTCOME_SCHEMA, true ) );
		$has_current_saved = preg_match( '/^gbl_dec_[a-f0-9]{32}$/', $decision_ref )
			&& hash_equals( $decision_ref, $saved_ref )
			&& ( $use_v2 ? 2 : 1 ) === $saved_schema
			&& wp_is_uuid( $saved_uuid, 4 );
		$current_type = $has_current_saved
			? (string) $order->get_meta( YOGB_BM_Decision_Actions::META_OUTCOME_TYPE, true )
			: '';
		$current_at = $has_current_saved
			? (string) $order->get_meta( YOGB_BM_Decision_Actions::META_OUTCOME_AT, true )
			: '';
		$current_conclusion = $has_current_saved
			? sanitize_key( (string) $order->get_meta( YOGB_BM_Decision_Actions::META_OUTCOME_CONCLUSION, true ) )
			: '';
		$current_evidence = $has_current_saved
			? sanitize_key( (string) $order->get_meta( YOGB_BM_Decision_Actions::META_OUTCOME_EVIDENCE, true ) )
			: '';
		$delivery_state = $has_current_saved
			? YOGB_BM_Decision_Actions::outcome_delivery_state( $order, $decision_ref, $saved_uuid )
			: [];
		$delivery = sanitize_key( (string) ( $delivery_state['status'] ?? '' ) );
		$updated_at   = self::site_datetime( $current_at );
		$all_labels   = YOGB_BM_Decision_Actions::outcome_labels();
		$labels       = YOGB_BM_Decision_Actions::feedback_labels();
		$form_id      = 'yogb-gbl-outcome-form-' . (int) $order->get_id();
		$retry_form_id = 'yogb-gbl-outcome-retry-' . (int) $order->get_id();
		$conclusion_labels = $use_v2 ? YOGB_BM_Decision_Actions::actual_outcome_labels( $decision ) : [];
		$evidence_labels = $use_v2 ? YOGB_BM_Decision_Actions::evidence_labels() : [];
		$detected_references = $use_v2 && class_exists( 'YOGB_BM_Evidence_Reference_Resolver' )
			? YOGB_BM_Evidence_Reference_Resolver::for_order( $order )
			: [];
		$retry_available = $has_current_saved && in_array( $delivery, [ 'auth_failed', 'failed' ], true );
		self::register_outcome_form( $order, $form_id, $retry_form_id, $protocol, $decision_ref, $saved_uuid );
		?>
		<details class="bm-gbl-feedback">
			<summary>
				<span class="bm-gbl-feedback__summary-label">
					<span class="dashicons dashicons-flag" aria-hidden="true"></span>
					<?php $use_v2 ? esc_html_e( 'Record actual outcome', 'wc-blacklist-manager' ) : esc_html_e( 'Record result feedback', 'wc-blacklist-manager' ); ?>
				</span>
				<?php if ( ( $use_v2 && isset( $conclusion_labels[ $current_conclusion ] ) ) || ( ! $use_v2 && isset( $all_labels[ $current_type ] ) ) ) : ?>
					<span class="bm-gbl-feedback__saved"><?php esc_html_e( 'Recorded', 'wc-blacklist-manager' ); ?></span>
				<?php endif; ?>
			</summary>
			<div class="bm-gbl-feedback__body">
				<?php if ( $use_v2 ) : ?>
					<p><?php esc_html_e( 'Record what was established after reviewing this Global Blacklist decision. This is feedback about the reviewed result, not a direct blacklist action.', 'wc-blacklist-manager' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Record what was established after reviewing this Global Blacklist decision. Feedback may confirm or correct the original result.', 'wc-blacklist-manager' ); ?></p>
				<?php endif; ?>
				<?php if ( $use_v2 ) : ?>
					<fieldset class="bm-gbl-feedback__choices">
						<legend><?php esc_html_e( 'Actual outcome', 'wc-blacklist-manager' ); ?></legend>
						<?php foreach ( $conclusion_labels as $value => $label ) : ?>
							<label>
								<input form="<?php echo esc_attr( $form_id ); ?>" type="radio" name="conclusion" value="<?php echo esc_attr( $value ); ?>" <?php checked( $current_conclusion, $value ); ?> required>
								<span><?php echo esc_html( $label ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<p class="bm-gbl-feedback__reason">
						<label for="<?php echo esc_attr( $form_id . '-evidence' ); ?>"><strong><?php esc_html_e( 'Review reason', 'wc-blacklist-manager' ); ?></strong></label>
						<select form="<?php echo esc_attr( $form_id ); ?>" id="<?php echo esc_attr( $form_id . '-evidence' ); ?>" name="evidence_type">
							<option value=""><?php esc_html_e( 'Select a documented reason', 'wc-blacklist-manager' ); ?></option>
							<?php foreach ( $evidence_labels as $value => $label ) : ?>
								<?php
								$conclusions = [];
								foreach ( [ 'risk', 'safe' ] as $possible_conclusion ) {
									if ( isset( YOGB_BM_Decision_Actions::evidence_labels( $possible_conclusion )[ $value ] ) ) {
										$conclusions[] = $possible_conclusion;
									}
								}
								?>
								<option
									value="<?php echo esc_attr( $value ); ?>"
									data-conclusions="<?php echo esc_attr( implode( ' ', $conclusions ) ); ?>"
									data-reference-required="<?php echo YOGB_BM_Decision_Actions::reference_required( $value ) ? '1' : '0'; ?>"
									data-reference-placeholder="<?php echo esc_attr( YOGB_BM_Decision_Actions::evidence_reference_placeholder( $value ) ); ?>"
									data-detected-reference="<?php echo esc_attr( $detected_references[ $value ]['reference'] ?? '' ); ?>"
									data-detected-source="<?php echo esc_attr( $detected_references[ $value ]['source_label'] ?? '' ); ?>"
									<?php selected( $current_evidence, $value ); ?>
								><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p class="bm-gbl-feedback__reference" <?php echo '' === $current_evidence ? 'hidden' : ''; ?>>
						<label for="<?php echo esc_attr( $form_id . '-reference' ); ?>">
							<strong><?php esc_html_e( 'Case or evidence ID', 'wc-blacklist-manager' ); ?></strong>
							<span class="bm-gbl-feedback__reference-requirement" aria-live="polite"></span>
						</label>
						<input form="<?php echo esc_attr( $form_id ); ?>" id="<?php echo esc_attr( $form_id . '-reference' ); ?>" type="text" name="evidence_reference" maxlength="128" autocomplete="off">
						<small class="bm-gbl-feedback__reference-help"></small>
						<small class="bm-gbl-feedback__reference-detected" hidden></small>
					</p>
				<?php else : ?>
					<fieldset class="bm-gbl-feedback__choices">
						<legend class="screen-reader-text"><?php esc_html_e( 'Result feedback', 'wc-blacklist-manager' ); ?></legend>
						<?php foreach ( $labels as $value => $label ) : ?>
							<label>
								<input form="<?php echo esc_attr( $form_id ); ?>" type="radio" name="outcome_type" value="<?php echo esc_attr( $value ); ?>" <?php checked( $current_type, $value ); ?> required>
								<span><?php echo esc_html( $label ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				<?php endif; ?>
				<p class="bm-gbl-feedback__safety">
					<span class="dashicons dashicons-lock" aria-hidden="true"></span>
					<?php esc_html_e( 'This feedback does not directly add or remove a customer from Global Blacklist, or change the local order, customer, payment, or automation state.', 'wc-blacklist-manager' ); ?>
				</p>
				<div class="bm-gbl-feedback__actions">
					<button form="<?php echo esc_attr( $form_id ); ?>" type="submit" class="button button-secondary">
						<?php $use_v2 ? esc_html_e( 'Record outcome', 'wc-blacklist-manager' ) : esc_html_e( 'Record feedback', 'wc-blacklist-manager' ); ?>
					</button>
					<?php if ( $retry_available ) : ?>
						<button form="<?php echo esc_attr( $retry_form_id ); ?>" type="submit" class="button button-secondary"><?php esc_html_e( 'Retry delivery', 'wc-blacklist-manager' ); ?></button>
					<?php endif; ?>
				</div>
				<div class="bm-gbl-feedback__record-summary">
					<div class="bm-gbl-feedback__record-meta">
						<?php if ( $use_v2 && isset( $conclusion_labels[ $current_conclusion ] ) ) : ?>
							<small class="bm-gbl-feedback__status">
								<?php
								printf(
									/* translators: %s: saved actual outcome. */
									esc_html__( 'Recorded: %s', 'wc-blacklist-manager' ),
									esc_html( $conclusion_labels[ $current_conclusion ] )
								);
								?>
							</small>
						<?php elseif ( ! $use_v2 && isset( $all_labels[ $current_type ] ) ) : ?>
							<small class="bm-gbl-feedback__status">
								<?php
								printf(
									/* translators: %s: previously reported result feedback. */
									esc_html__( 'Recorded: %s', 'wc-blacklist-manager' ),
									esc_html( $all_labels[ $current_type ] )
								);
								?>
							</small>
						<?php endif; ?>
						<?php if ( '' !== $updated_at['display'] ) : ?>
							<small class="bm-gbl-feedback__updated">
								<time datetime="<?php echo esc_attr( $updated_at['datetime'] ); ?>"><?php echo esc_html( $updated_at['display'] ); ?></time>
							</small>
						<?php endif; ?>
					</div>
					<?php self::render_outcome_delivery( $delivery_state ); ?>
				</div>
			</div>
		</details>
		<?php
	}

	private static function render_outcome_delivery( array $state ) : void {
		$delivery = sanitize_key( (string) ( $state['status'] ?? '' ) );
		if ( '' === $delivery ) {
			return;
		}
		$states = [
			'queueing'    => [ 'pending', __( 'Preparing delivery', 'wc-blacklist-manager' ) ],
			'queued'      => [ 'pending', __( 'Queued for delivery', 'wc-blacklist-manager' ) ],
			'sending'     => [ 'pending', __( 'Sending to server', 'wc-blacklist-manager' ) ],
			'retrying'    => [ 'warning', __( 'Delivery will retry automatically', 'wc-blacklist-manager' ) ],
			'delivered'   => [ 'success', __( 'Delivered to server', 'wc-blacklist-manager' ) ],
			'auth_failed' => [ 'error', __( 'Authentication failed—reconnect the site, then retry', 'wc-blacklist-manager' ) ],
			'rejected'    => [ 'error', __( 'Server rejected this outcome—review the selected reason', 'wc-blacklist-manager' ) ],
			'failed'      => [ 'error', __( 'Delivery failed', 'wc-blacklist-manager' ) ],
			'queue_failed'=> [ 'error', __( 'Could not create the delivery queue item', 'wc-blacklist-manager' ) ],
		];
		if ( ! isset( $states[ $delivery ] ) ) {
			return;
		}
		$http_code = max( 0, (int) ( $state['http_code'] ?? 0 ) );
		$error = sanitize_key( (string) ( $state['error'] ?? '' ) );
		$attempts = max( 0, (int) ( $state['attempts'] ?? 0 ) );
		$next_at = self::site_datetime( (string) ( $state['next_at'] ?? '' ) );
		if ( 'queue_failed' === $delivery && 'payload_decode_failed' === $error ) {
			$states['queue_failed'][1] = __( 'Delivery data could not be read—record the feedback again.', 'wc-blacklist-manager' );
		}
		?>
		<p class="bm-gbl-feedback__delivery bm-gbl-feedback__delivery--<?php echo esc_attr( $states[ $delivery ][0] ); ?>">
			<strong><?php esc_html_e( 'Delivery:', 'wc-blacklist-manager' ); ?></strong>
			<?php echo esc_html( $states[ $delivery ][1] ); ?>.
			<?php if ( 'error' === $states[ $delivery ][0] && $http_code > 0 ) : ?>
				<?php printf( esc_html__( 'HTTP %d.', 'wc-blacklist-manager' ), $http_code ); ?>
			<?php endif; ?>
			<?php if ( '' !== $error ) : ?>
				<?php printf( esc_html__( 'Code: %s.', 'wc-blacklist-manager' ), esc_html( $error ) ); ?>
			<?php endif; ?>
			<?php if ( $attempts > 0 ) : ?>
				<?php printf( esc_html__( 'Attempts: %d.', 'wc-blacklist-manager' ), $attempts ); ?>
			<?php endif; ?>
			<?php if ( '' !== $next_at['display'] ) : ?>
				<?php esc_html_e( 'Next retry:', 'wc-blacklist-manager' ); ?>
				<time datetime="<?php echo esc_attr( $next_at['datetime'] ); ?>"><?php echo esc_html( $next_at['display'] ); ?></time>.
			<?php endif; ?>
		</p>
		<?php if ( 'auth_failed' === $delivery && self::current_user_can_access_settings() ) : ?>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-blacklist-manager-settings#global_blacklist' ) ); ?>"><?php esc_html_e( 'Open connection settings', 'wc-blacklist-manager' ); ?></a></p>
		<?php endif; ?>
		<?php
	}

	private static function register_outcome_form( WC_Order $order, string $form_id, string $retry_form_id, string $protocol, string $decision_ref, string $event_uuid ) : void {
		$order_id = (int) $order->get_id();
		$use_v2   = 'v2' === $protocol;
		$decision = (string) ( YOGB_BM_Decision_Actions::current_decision_context( $order )['decision'] ?? '' );
		add_action(
			'admin_footer',
			static function() use ( $order_id, $form_id, $retry_form_id, $use_v2, $protocol, $decision_ref, $event_uuid, $decision ) {
				?>
				<form id="<?php echo esc_attr( $form_id ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
					<input type="hidden" name="action" value="yogb_gbl_record_outcome">
					<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order_id ); ?>">
					<input type="hidden" name="decision_ref" value="<?php echo esc_attr( $decision_ref ); ?>">
					<input type="hidden" name="outcome_protocol" value="<?php echo esc_attr( $protocol ); ?>">
					<?php wp_nonce_field( 'yogb_gbl_record_outcome_' . $order_id ); ?>
				</form>
				<form id="<?php echo esc_attr( $retry_form_id ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
					<input type="hidden" name="action" value="yogb_gbl_retry_outcome">
					<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order_id ); ?>">
					<input type="hidden" name="decision_ref" value="<?php echo esc_attr( $decision_ref ); ?>">
					<input type="hidden" name="outcome_protocol" value="<?php echo esc_attr( $protocol ); ?>">
					<input type="hidden" name="event_uuid" value="<?php echo esc_attr( $event_uuid ); ?>">
					<?php wp_nonce_field( 'yogb_gbl_retry_outcome_' . $order_id ); ?>
				</form>
				<?php if ( $use_v2 ) : ?>
					<script>
					(function() {
						var formId = <?php echo wp_json_encode( $form_id ); ?>;
						var originalDecision = <?php echo wp_json_encode( $decision ); ?>;
						var conclusions = document.querySelectorAll('input[form="' + formId + '"][name="conclusion"]');
						var evidence = document.querySelector('select[form="' + formId + '"][name="evidence_type"]');
						var reference = document.querySelector('input[form="' + formId + '"][name="evidence_reference"]');
						var referenceRow = reference ? reference.closest('.bm-gbl-feedback__reference') : null;
						var referenceRequirement = referenceRow ? referenceRow.querySelector('.bm-gbl-feedback__reference-requirement') : null;
						var referenceHelp = referenceRow ? referenceRow.querySelector('.bm-gbl-feedback__reference-help') : null;
						var referenceDetected = referenceRow ? referenceRow.querySelector('.bm-gbl-feedback__reference-detected') : null;
						var requiredLabel = <?php echo wp_json_encode( __( '(required)', 'wc-blacklist-manager' ) ); ?>;
						var optionalLabel = <?php echo wp_json_encode( __( '(optional)', 'wc-blacklist-manager' ) ); ?>;
						var requiredHelp = <?php echo wp_json_encode( __( 'Enter only the provider, verification, or internal case ID. Never enter customer, card, or identity data.', 'wc-blacklist-manager' ) ); ?>;
						var optionalHelp = <?php echo wp_json_encode( __( 'Enter an internal case or ticket ID if one exists. Never enter customer, card, or identity data.', 'wc-blacklist-manager' ) ); ?>;
						var byteLimitMessage = <?php echo wp_json_encode( __( 'Enter a case or evidence ID using 1–128 UTF-8 bytes.', 'wc-blacklist-manager' ) ); ?>;
						var detectedPrefix = <?php echo wp_json_encode( __( 'Automatically detected from', 'wc-blacklist-manager' ) ); ?>;
						if (!evidence || !reference || !referenceRow || !conclusions.length) {
							return;
						}
						var validateReference = function() {
							var selected = document.querySelector('input[form="' + formId + '"][name="conclusion"]:checked');
							var safeAfterAllow = originalDecision === 'allow' && selected && selected.value === 'safe';
							var bytes = safeAfterAllow ? new TextEncoder().encode(reference.value.trim()).length : 0;
							reference.setCustomValidity(safeAfterAllow && (bytes < 1 || bytes > 128) ? byteLimitMessage : '');
						};
						var sync = function() {
							var selected = document.querySelector('input[form="' + formId + '"][name="conclusion"]:checked');
							var conclusion = selected ? selected.value : '';
							var resolved = conclusion === 'risk' || conclusion === 'safe';
							evidence.disabled = !resolved;
							evidence.required = resolved;
							Array.prototype.forEach.call(evidence.options, function(option) {
								if (!option.value) {
									option.disabled = false;
									return;
								}
								option.disabled = !resolved || (' ' + option.getAttribute('data-conclusions') + ' ').indexOf(' ' + conclusion + ' ') === -1;
							});
							if (resolved && evidence.selectedOptions.length && evidence.selectedOptions[0].disabled) {
								evidence.value = '';
							}
							var selectedEvidence = evidence.options[evidence.selectedIndex];
							var hasEvidence = !!(resolved && selectedEvidence && selectedEvidence.value);
							var safeAfterAllow = originalDecision === 'allow' && conclusion === 'safe';
							var referenceRequired = !!(hasEvidence && (safeAfterAllow || selectedEvidence.getAttribute('data-reference-required') === '1'));
							var detectedReference = hasEvidence ? (selectedEvidence.getAttribute('data-detected-reference') || '') : '';
							var detectedSource = hasEvidence ? (selectedEvidence.getAttribute('data-detected-source') || '') : '';
							var wasAutoFilled = reference.getAttribute('data-auto-filled') === '1';
							if (detectedReference && (!reference.value || wasAutoFilled)) {
								reference.value = detectedReference;
								reference.setAttribute('data-auto-filled', '1');
							} else if (!detectedReference && wasAutoFilled) {
								reference.value = '';
								reference.setAttribute('data-auto-filled', '0');
							}
							validateReference();
							referenceRow.hidden = !hasEvidence;
							reference.disabled = !hasEvidence;
							reference.required = referenceRequired;
							reference.placeholder = hasEvidence ? (selectedEvidence.getAttribute('data-reference-placeholder') || '') : '';
							if (referenceRequirement) {
								referenceRequirement.textContent = referenceRequired ? requiredLabel : optionalLabel;
							}
							if (referenceHelp) {
								referenceHelp.textContent = referenceRequired ? requiredHelp : optionalHelp;
							}
							if (referenceDetected) {
								var showDetected = !!(detectedReference && reference.getAttribute('data-auto-filled') === '1');
								referenceDetected.hidden = !showDetected;
								referenceDetected.textContent = showDetected ? detectedPrefix + ' ' + detectedSource + '.' : '';
							}
						};
						reference.addEventListener('input', function() {
							reference.setAttribute('data-auto-filled', '0');
							validateReference();
							if (referenceDetected) {
								referenceDetected.hidden = true;
								referenceDetected.textContent = '';
							}
						});
						Array.prototype.forEach.call(conclusions, function(input) { input.addEventListener('change', sync); });
						evidence.addEventListener('change', sync);
						sync();
					}());
					</script>
				<?php endif; ?>
				<?php
			},
			20
		);
	}

	private static function render_notice( string $notice ) : void {
		$messages = [
			'feedback_saved'        => [ 'success', __( 'Result feedback saved and queued securely. No order or customer settings were changed.', 'wc-blacklist-manager' ) ],
			'feedback_queue_failed' => [ 'error', __( 'The feedback was saved locally but could not be queued. Send it again to retry.', 'wc-blacklist-manager' ) ],
			'feedback_unsupported'  => [ 'error', __( 'The connected server does not support this feedback option yet.', 'wc-blacklist-manager' ) ],
			'feedback_invalid'      => [ 'error', __( 'Select a valid feedback option.', 'wc-blacklist-manager' ) ],
			'feedback_missing'      => [ 'error', __( 'This older result has no decision reference.', 'wc-blacklist-manager' ) ],
			'outcome_saved'         => [ 'success', __( 'Actual outcome saved and queued securely. No order or customer settings were changed.', 'wc-blacklist-manager' ) ],
			'outcome_queue_failed'  => [ 'error', __( 'The outcome was saved locally but could not be queued. Submit it again to retry.', 'wc-blacklist-manager' ) ],
			'outcome_unsupported'   => [ 'error', __( 'The connected server does not support outcome recording yet.', 'wc-blacklist-manager' ) ],
			'outcome_stale'         => [ 'error', __( 'This decision changed or is no longer current. Review the latest Global Blacklist result before recording or retrying feedback.', 'wc-blacklist-manager' ) ],
			'outcome_invalid'       => [ 'error', __( 'Select an outcome that is valid for the original decision.', 'wc-blacklist-manager' ) ],
			'outcome_reason_required' => [ 'error', __( 'Select a documented review reason for a resolved outcome.', 'wc-blacklist-manager' ) ],
			'outcome_reference_required' => [ 'error', __( 'Enter an evidence or case reference for the selected reason.', 'wc-blacklist-manager' ) ],
			'outcome_missing'       => [ 'error', __( 'This older result has no decision reference.', 'wc-blacklist-manager' ) ],
			'outcome_retry_queued'  => [ 'success', __( 'Outcome delivery was queued again.', 'wc-blacklist-manager' ) ],
			'outcome_retry_failed'  => [ 'error', __( 'The saved delivery payload is no longer available. Submit the outcome again.', 'wc-blacklist-manager' ) ],
			'detail_unsupported'   => [ 'error', __( 'The connected server does not support the detailed decision view yet.', 'wc-blacklist-manager' ) ],
			'detail_missing'       => [ 'error', __( 'This older result has no server decision reference.', 'wc-blacklist-manager' ) ],
			'detail_error'         => [ 'error', __( 'The secure analysis link could not be created. Please try again.', 'wc-blacklist-manager' ) ],
		];
		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}
		?>
		<div class="bm-gbl-inline-notice bm-gbl-inline-notice--<?php echo esc_attr( $messages[ $notice ][0] ); ?>">
			<?php echo esc_html( $messages[ $notice ][1] ); ?>
		</div>
		<?php
	}

	private static function recheck_url( int $order_id ) : string {
		return wp_nonce_url(
			add_query_arg(
				[
					'action'   => 'yogb_gbl_manual_order_check',
					'order_id' => $order_id,
				],
				admin_url( 'admin-post.php' )
			),
			'yogb_gbl_manual_order_check_' . $order_id
		);
	}

	private static function tier_label( string $tier ) : string {
		$labels = [
			'free'       => __( 'Free', 'wc-blacklist-manager' ),
			'basic'      => __( 'Basic', 'wc-blacklist-manager' ),
			'pro'        => __( 'Pro', 'wc-blacklist-manager' ),
			'enterprise' => __( 'Enterprise', 'wc-blacklist-manager' ),
		];
		return $labels[ $tier ] ?? $labels['free'];
	}

	/**
	 * Format a stored UTC timestamp using this WordPress site's date, time,
	 * locale, and configured timezone.
	 *
	 * @param int|string $value Unix timestamp or ISO-8601 date.
	 * @return array{display:string,datetime:string}
	 */
	private static function site_datetime( $value ) : array {
		$timestamp = is_numeric( $value ) ? (int) $value : strtotime( (string) $value );
		if ( $timestamp <= 0 ) {
			return [ 'display' => '', 'datetime' => '' ];
		}

		$date_format = trim( (string) get_option( 'date_format', 'F j, Y' ) );
		$time_format = trim( (string) get_option( 'time_format', 'g:i a' ) );
		$format      = trim( $date_format . ' ' . $time_format );
		if ( '' === $format ) {
			$format = 'F j, Y g:i a';
		}

		return [
			'display'  => wp_date( $format, $timestamp, wp_timezone() ),
			'datetime' => gmdate( 'c', $timestamp ),
		];
	}
}

if ( class_exists( 'WC_Blacklist_Manager_Order_Risk_Score' ) ) {
	new WC_Blacklist_Manager_Order_Risk_Score();
}
