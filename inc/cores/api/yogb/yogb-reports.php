<?php
if ( ! defined( 'ABSPATH' ) ) exit;

final class YOGB_BM_Report {
	// Server REST prefix (keep route part without /wp-json in the signature path)
	const SERVER_BASE  = 'https://globalblacklist.org';
	const REST_ROUTE   = '/yoohw-gbl/v1';
	const OPT_KEY      = 'yogb_bm_api_key';
	const OPT_SECRET   = 'yogb_bm_api_secret';

	// Async hook
	const CRON_HOOK    = 'yogb_bm_send_report';

	// Order meta key
	const META_EVIDENCE_SNAPSHOT = '_yogb_evidence_snapshot_v1';
	const META_EVIDENCE_HASH     = '_yogb_evidence_hash_v1';

	/** Production default with an explicit override for staging/local gates. */
	public static function server_base() : string {
		$base = defined( 'YOGB_BM_SERVER_BASE' ) ? (string) YOGB_BM_SERVER_BASE : self::SERVER_BASE;
		return rtrim( (string) apply_filters( 'yogb_bm_server_base', $base ), '/' );
	}

	// ---- Public API --------------------------------------------------------

	/**
	 * Excluded WC statuses for reporting (hard-coded).
	 */
	private static function is_excluded_order_status( WC_Order $order ) : bool {
		$status   = (string) $order->get_status(); // without "wc-"
		$excluded = [ 'pending', 'failed', 'cancelled', 'on-hold' ];

		return in_array( $status, $excluded, true );
	}

	/** Retired legacy producer; retained as a callable void compatibility no-op. */
	public static function queue_report_from_order( WC_Order $order, string $reason_code, string $description = '' ) : void {

		// Compatibility no-op: legacy reasons cannot establish truthful v2 evidence.
		// Existing transient/outbox workers below still continue historical jobs.
	}

	/** Worker: send one payload (one identity). */
	public static function cron_send_report( string $key ) : void {
		$job = YOGB_BM_Reconnect_Guard::run( null, static function() use ( $key ) {
   if ( YOGB_BM_Recovery_Store::active() ) { return null; }
   $args = get_transient( 'yogb_bm_payload_' . $key );
   if ( ! is_array( $args ) ) { return null; }
   $snapshot = YOGB_BM_Registrar::committed_credential_snapshot();
   if ( empty( $snapshot['ok'] ) ) { return null; }
   delete_transient( 'yogb_bm_payload_' . $key );
   return [ 'args' => $args, 'snapshot' => $snapshot ];
  } );
  if ( ! is_array( $job ) || ! isset( $job['args'], $job['snapshot'] ) ) { return; }
  $args = $job['args'];

		$payload = $args['payload'] ?? null;
		$idemp   = $args['idempotency'] ?? '';
		$order_id = isset( $args['order_id'] ) ? (int) $args['order_id'] : 0;

		if ( ! $payload || ! $idemp ) return;

		$res = self::post_json_signed(
			self::REST_ROUTE . '/reports',
			$payload,
			[ 'Idempotency-Key' => $idemp ],
   $job['snapshot']
		);

  YOGB_BM_Reconnect_Guard::run( $res['authority_context'] ?? [], static function() use ( $res, $order_id, $payload, $idemp ) {

		// If success, try to store report_id on the order.
		if ( ! empty( $res['ok'] ) && $order_id > 0 ) {
			$body = json_decode( $res['body'] ?? '', true );

			if ( is_array( $body ) && ! empty( $body['report_id'] ) ) {
				$report_id = class_exists( 'YOGB_BM_Report_V2' )
					? YOGB_BM_Report_V2::normalize_report_reference( $body['report_id'] )
					: (string) $body['report_id']; // e.g. "rpt_123"

				$order = wc_get_order( $order_id );
				if ( $order && '' !== $report_id ) {
					$existing = $order->get_meta( '_yogb_gbl_report_ids', true );
					if ( ! is_array( $existing ) ) {
						$existing = $existing ? [ (string) $existing ] : [];
					}

					$existing[] = $report_id;
					$existing   = array_values( array_unique( array_filter( $existing ) ) );

					$order->update_meta_data( '_yogb_gbl_report_ids', $existing );
					$order->save();
				}
			}
		}

		// Move failed legacy transient jobs into the durable outbox, including
		// transport failures where WordPress reports HTTP code zero.
		if ( empty( $res['ok'] ) && class_exists( 'YOGB_BM_Outbox' ) ) {
			YOGB_BM_Outbox::enqueue_report( (array) $payload, (string) $idemp, $order_id );
		}

		// Optional: log for visibility in debug.log
		//if ( defined('WP_DEBUG') && WP_DEBUG ) {
		//	error_log( '[YOGB] report sent code=' . ($res['code'] ?? 0) . ' ok=' . (!empty($res['ok']) ? '1':'0') );
		//}

  } );
}

	/** True if we have credentials. */
	public static function is_ready() : bool {
		if ( class_exists( 'YOGB_BM_Registrar' ) ) {
			$snapshot = YOGB_BM_Registrar::committed_credential_snapshot( false );
			return ! empty( $snapshot['ok'] );
		}
		return (bool) get_option( self::OPT_KEY ) && (bool) get_option( self::OPT_SECRET );
	}

	/**
	 * Build identity list (email, phone, ip, billing + shipping address, domain) from an order.
	 * Used both for reporting and for /check calls.
	 */
	public static function build_identities_from_order( WC_Order $order ) : array {
		$billing_country = sanitize_text_field( $order->get_billing_country() );

		$email_raw = (string) $order->get_billing_email();
		$email     = function_exists( 'yobm_gbl_normalize_email' )
			? yobm_gbl_normalize_email( $email_raw )
			: sanitize_email( $email_raw );

		$phone_raw = sanitize_text_field( $order->get_billing_phone() );
		$ip_raw    = sanitize_text_field( $order->get_customer_ip_address() );

		$ip = function_exists( 'yobm_gbl_normalize_ip' )
			? yobm_gbl_normalize_ip( $ip_raw )
			: trim( (string) $ip_raw );

		$billing_address = yobm_normalize_address_parts(
			array(
				'address_1' => sanitize_text_field( $order->get_billing_address_1() ),
				'address_2' => sanitize_text_field( $order->get_billing_address_2() ),
				'city'      => sanitize_text_field( $order->get_billing_city() ),
				'state'     => sanitize_text_field( $order->get_billing_state() ),
				'postcode'  => sanitize_text_field( $order->get_billing_postcode() ),
				'country'   => $billing_country,
			)
		);

		$shipping_address = yobm_normalize_address_parts(
			array(
				'address_1' => sanitize_text_field( $order->get_shipping_address_1() ),
				'address_2' => sanitize_text_field( $order->get_shipping_address_2() ),
				'city'      => sanitize_text_field( $order->get_shipping_city() ),
				'state'     => sanitize_text_field( $order->get_shipping_state() ),
				'postcode'  => sanitize_text_field( $order->get_shipping_postcode() ),
				'country'   => sanitize_text_field( $order->get_shipping_country() ),
			)
		);

		$bill_addr = isset( $billing_address['address_core_norm'] ) ? (string) $billing_address['address_core_norm'] : '';
		$ship_addr = isset( $shipping_address['address_core_norm'] ) ? (string) $shipping_address['address_core_norm'] : '';

		$phone = '';
		if ( '' !== $phone_raw ) {
			$dial_code        = yobm_get_country_dial_code( $billing_country );
			$normalized_phone = function_exists( 'yobm_gbl_normalize_phone' )
				? yobm_gbl_normalize_phone( $phone_raw, $dial_code )
				: yobm_normalize_phone( $phone_raw, $dial_code );

			if ( '' !== $normalized_phone ) {
				$phone = '+' . $normalized_phone;
			}
		}

		$idents = array();

		if ( '' !== $email ) {
			$idents[] = array(
				'type'  => 'email',
				'value' => $email,
			);

			$at = strrpos( $email, '@' );
			if ( false !== $at ) {
				$domain = substr( $email, $at + 1 );
				$domain = function_exists( 'yobm_gbl_normalize_domain' )
					? yobm_gbl_normalize_domain( $domain )
					: strtolower( trim( (string) $domain ) );

				if ( '' !== $domain ) {
					$idents[] = array(
						'type'  => 'domain',
						'value' => $domain,
					);
				}
			}
		}

		if ( '' !== $phone ) {
			$idents[] = array(
				'type'  => 'phone',
				'value' => $phone,
			);
		}

		if ( '' !== $ip ) {
			$idents[] = array(
				'type'  => 'ip',
				'value' => $ip,
			);
		}

		if ( '' !== $bill_addr ) {
			$idents[] = array(
				'type'  => 'address',
				'value' => $bill_addr,
			);
		}

		if ( '' !== $ship_addr && $ship_addr !== $bill_addr ) {
			$idents[] = array(
				'type'  => 'address',
				'value' => $ship_addr,
			);
		}

		return self::dedupe_identities( $idents );
	}

	private static function dedupe_identities( array $idents ) : array {
		$out = array();

		foreach ( $idents as $ident ) {
			if ( ! is_array( $ident ) ) {
				continue;
			}

			$type  = isset( $ident['type'] ) ? strtolower( trim( (string) $ident['type'] ) ) : '';
			$value = isset( $ident['value'] ) ? trim( (string) $ident['value'] ) : '';

			if ( '' === $type || '' === $value ) {
				continue;
			}

			$key = $type . '|' . $value;

			$out[ $key ] = array(
				'type'  => $type,
				'value' => $value,
			);
		}

		return array_values( $out );
	}

	private static function dedupe_related_identities( array $related ) : array {
		$out = array();

		foreach ( $related as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$type  = isset( $row['type'] ) ? strtolower( trim( (string) $row['type'] ) ) : '';
			$value = isset( $row['value'] ) ? trim( (string) $row['value'] ) : '';

			if ( '' === $type || '' === $value ) {
				continue;
			}

			$key = $type . '|' . $value;

			$out[ $key ] = array(
				'type'        => $type,
				'value'       => $value,
				'role'        => isset( $row['role'] ) ? (string) $row['role'] : 'secondary',
				'link_source' => isset( $row['link_source'] ) ? (string) $row['link_source'] : 'report',
			);
		}

		return array_values( $out );
	}

	/** Build one payload per identity using your server's schema. */
	private static function build_payloads_from_order( WC_Order $order, string $reason_code, string $description = '', ?string $evidence_hash = null ) : array {
		$payloads = array();

		$billing_country = sanitize_text_field( $order->get_billing_country() );
		$currency        = sanitize_text_field( $order->get_currency() );
		$total           = (float) $order->get_total();

		$email_raw = (string) $order->get_billing_email();
		$email     = function_exists( 'yobm_gbl_normalize_email' )
			? yobm_gbl_normalize_email( $email_raw )
			: sanitize_email( $email_raw );

		$phone_raw = sanitize_text_field( $order->get_billing_phone() );

		$ip_raw = sanitize_text_field( $order->get_customer_ip_address() );
		$ip     = function_exists( 'yobm_gbl_normalize_ip' )
			? yobm_gbl_normalize_ip( $ip_raw )
			: trim( (string) $ip_raw );

		$phone = '';
		if ( '' !== $phone_raw ) {
			$dial_code        = yobm_get_country_dial_code( $billing_country );
			$normalized_phone = function_exists( 'yobm_gbl_normalize_phone' )
				? yobm_gbl_normalize_phone( $phone_raw, $dial_code )
				: yobm_normalize_phone( $phone_raw, $dial_code );

			if ( '' !== $normalized_phone ) {
				$phone = '+' . $normalized_phone;
			}
		}

		$billing_address = yobm_normalize_address_parts(
			array(
				'address_1' => sanitize_text_field( $order->get_billing_address_1() ),
				'address_2' => sanitize_text_field( $order->get_billing_address_2() ),
				'city'      => sanitize_text_field( $order->get_billing_city() ),
				'state'     => sanitize_text_field( $order->get_billing_state() ),
				'postcode'  => sanitize_text_field( $order->get_billing_postcode() ),
				'country'   => $billing_country,
			)
		);

		$shipping_address = yobm_normalize_address_parts(
			array(
				'address_1' => sanitize_text_field( $order->get_shipping_address_1() ),
				'address_2' => sanitize_text_field( $order->get_shipping_address_2() ),
				'city'      => sanitize_text_field( $order->get_shipping_city() ),
				'state'     => sanitize_text_field( $order->get_shipping_state() ),
				'postcode'  => sanitize_text_field( $order->get_shipping_postcode() ),
				'country'   => sanitize_text_field( $order->get_shipping_country() ),
			)
		);

		$idents = self::build_identities_from_order( $order );
		$supports_norm_v3 = class_exists( 'YOGB_BM_Check' ) && YOGB_BM_Check::supports_capability( 'normalization_v3' );

		$ttl_days = (int) get_option( 'yogb_bm_default_ttl_days', 365 );
		$ttl_days = max( 1, min( 1095, $ttl_days ) );

		// Device meta captured by the plugin-side device identity class.
		$device_id      = strtolower( trim( (string) $order->get_meta( '_wc_bm_device_id', true ) ) );
		$device_version = trim( (string) $order->get_meta( '_wc_bm_device_version', true ) );
		$browser_id     = trim( (string) $order->get_meta( '_wc_bm_device_browser_id', true ) );
		$session_id     = trim( (string) $order->get_meta( '_wc_bm_session_id', true ) );
		$fp_hash        = strtolower( trim( (string) $order->get_meta( '_wc_bm_device_fp_hash', true ) ) );
		$confidence     = sanitize_key( (string) $order->get_meta( '_wc_bm_device_confidence', true ) );
		$payload_valid  = trim( (string) $order->get_meta( '_wc_bm_device_payload_valid', true ) );

		$device_flags = $order->get_meta( '_wc_bm_device_flags', true );
		if ( ! is_array( $device_flags ) ) {
			$device_flags = $device_flags ? array( (string) $device_flags ) : array();
		}
		$device_flags = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_text_field', $device_flags )
				)
			)
		);

		$device_validation_reasons = $order->get_meta( '_wc_bm_device_validation_reasons', true );
		if ( ! is_array( $device_validation_reasons ) ) {
			$device_validation_reasons = $device_validation_reasons ? array( (string) $device_validation_reasons ) : array();
		}
		$device_validation_reasons = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_text_field', $device_validation_reasons )
				)
			)
		);

		foreach ( $idents as $ident ) {
			// Domain is a supporting graph identity. The server intentionally does
			// not accept it as a primary report identity.
			if ( 'domain' === (string) ( $ident['type'] ?? '' ) ) {
				continue;
			}
			$ctx = array(
				'identity_payload_version' => $supports_norm_v3 ? 3 : 2,
				'address_norm_version'     => 2,
				'reason_code'  => $reason_code,
				'description'  => $description,
				'order_id'     => (int) $order->get_id(),
				'order_amount' => $total,
				'currency'     => $currency,
				'country'      => $billing_country,
				'email_norm'   => $email,
				'phone_norm'   => $phone,
				'phone_country' => strtoupper( $billing_country ),
				'phone_country_calling_code' => isset( $dial_code ) ? (string) $dial_code : '',
				'ip_norm'      => $ip,

				'billing_address_norm' => array(
					'full'          => isset( $billing_address['address_full_norm'] ) ? (string) $billing_address['address_full_norm'] : '',
					'core'          => isset( $billing_address['address_core_norm'] ) ? (string) $billing_address['address_core_norm'] : '',
					'premise'       => isset( $billing_address['address_premise_norm'] ) ? (string) $billing_address['address_premise_norm'] : '',
					'postcode'      => isset( $billing_address['postcode_norm'] ) ? (string) $billing_address['postcode_norm'] : '',
					'state'         => isset( $billing_address['state_code'] ) ? (string) $billing_address['state_code'] : '',
					'country'       => isset( $billing_address['country_code'] ) ? (string) $billing_address['country_code'] : '',
					'house_number'  => isset( $billing_address['house_number_norm'] ) ? (string) $billing_address['house_number_norm'] : '',
					'street_name'   => isset( $billing_address['street_name_norm'] ) ? (string) $billing_address['street_name_norm'] : '',
					'display'       => isset( $billing_address['address_display'] ) ? (string) $billing_address['address_display'] : '',
					'hash_full'     => isset( $billing_address['address_hash'] ) ? (string) $billing_address['address_hash'] : '',
					'hash_core'     => isset( $billing_address['address_core_hash'] ) ? (string) $billing_address['address_core_hash'] : '',
					'hash_premise'  => isset( $billing_address['address_premise_hash'] ) ? (string) $billing_address['address_premise_hash'] : '',
				),

				'shipping_address_norm' => array(
					'full'          => isset( $shipping_address['address_full_norm'] ) ? (string) $shipping_address['address_full_norm'] : '',
					'core'          => isset( $shipping_address['address_core_norm'] ) ? (string) $shipping_address['address_core_norm'] : '',
					'premise'       => isset( $shipping_address['address_premise_norm'] ) ? (string) $shipping_address['address_premise_norm'] : '',
					'postcode'      => isset( $shipping_address['postcode_norm'] ) ? (string) $shipping_address['postcode_norm'] : '',
					'state'         => isset( $shipping_address['state_code'] ) ? (string) $shipping_address['state_code'] : '',
					'country'       => isset( $shipping_address['country_code'] ) ? (string) $shipping_address['country_code'] : '',
					'house_number'  => isset( $shipping_address['house_number_norm'] ) ? (string) $shipping_address['house_number_norm'] : '',
					'street_name'   => isset( $shipping_address['street_name_norm'] ) ? (string) $shipping_address['street_name_norm'] : '',
					'display'       => isset( $shipping_address['address_display'] ) ? (string) $shipping_address['address_display'] : '',
					'hash_full'     => isset( $shipping_address['address_hash'] ) ? (string) $shipping_address['address_hash'] : '',
					'hash_core'     => isset( $shipping_address['address_core_hash'] ) ? (string) $shipping_address['address_core_hash'] : '',
					'hash_premise'  => isset( $shipping_address['address_premise_hash'] ) ? (string) $shipping_address['address_premise_hash'] : '',
				),
			);

			if ( $evidence_hash ) {
				$ctx['evidence_hash'] = $evidence_hash;
			}

			// Device stays contextual except for the canonical device_id identity.
			$ctx['device'] = array(
				'version'            => $device_version !== '' ? $device_version : 'v1',
				'browser_id'         => $browser_id,
				'fingerprint_hash'   => $fp_hash,
				'session_id'         => $session_id,
				'confidence'         => $confidence,
				'flags'              => $device_flags,
				'payload_valid'      => $payload_valid,
				'validation_reasons' => $device_validation_reasons,
			);

			$related_identities = array();

			foreach ( $idents as $candidate ) {
				if (
					isset( $candidate['type'], $candidate['value'] ) &&
					$candidate['type'] === $ident['type'] &&
					$candidate['value'] === $ident['value']
				) {
					continue;
				}

				$role        = 'secondary';
				$link_source = 'report';

				if ( 'domain' === ( $candidate['type'] ?? '' ) ) {
					$role        = 'derived_domain';
					$link_source = 'derived';
				}

				$related_identities[] = array(
					'type'        => (string) $candidate['type'],
					'value'       => (string) $candidate['value'],
					'role'        => $role,
					'link_source' => $link_source,
				);
			}

			// Append the canonical device identity as a supporting identity.
			if ( '' !== $device_id && $payload_valid === 'yes' ) {
				$related_identities[] = array(
					'type'        => 'device',
					'value'       => $device_id,
					'role'        => 'secondary',
					'link_source' => 'report',
				);
			}

			$related_identities = self::dedupe_related_identities( $related_identities );

			$payloads[] = array(
				'identity'           => $ident,
				'context'            => $ctx,
				'related_identities' => $related_identities,
				'ttl_days'           => $ttl_days,
			);
		}

		return $payloads;
	}

	/**
	 * Build richer /check payload from an order.
	 *
	 * Keeps the same identities list as reporting, but also sends normalized
	 * address bags so the server can probe smarter than exact-match only.
	 */
	public static function build_check_payload_from_order( WC_Order $order ) : array {
		$billing_country = sanitize_text_field( $order->get_billing_country() );
		$email_raw = (string) $order->get_billing_email();
		$email     = function_exists( 'yobm_gbl_normalize_email' )
			? yobm_gbl_normalize_email( $email_raw )
			: sanitize_email( $email_raw );

		$phone_raw = sanitize_text_field( $order->get_billing_phone() );

		$ip_raw = sanitize_text_field( $order->get_customer_ip_address() );
		$ip     = function_exists( 'yobm_gbl_normalize_ip' )
			? yobm_gbl_normalize_ip( $ip_raw )
			: trim( (string) $ip_raw );

		$phone = '';
		if ( '' !== $phone_raw ) {
			$dial_code        = yobm_get_country_dial_code( $billing_country );
			$normalized_phone = function_exists( 'yobm_gbl_normalize_phone' )
				? yobm_gbl_normalize_phone( $phone_raw, $dial_code )
				: yobm_normalize_phone( $phone_raw, $dial_code );

			if ( '' !== $normalized_phone ) {
				$phone = '+' . $normalized_phone;
			}
		}

		$email_domain = '';
		if ( '' !== $email && false !== strpos( $email, '@' ) ) {
			$at           = strrpos( $email, '@' );
			$email_domain = function_exists( 'yobm_gbl_normalize_domain' )
				? yobm_gbl_normalize_domain( substr( $email, $at + 1 ) )
				: strtolower( trim( (string) substr( $email, $at + 1 ) ) );

			if ( '' === $email_domain || false === strpos( $email_domain, '.' ) ) {
				$email_domain = '';
			}
		}

		$billing_address = yobm_normalize_address_parts(
			array(
				'address_1' => sanitize_text_field( $order->get_billing_address_1() ),
				'address_2' => sanitize_text_field( $order->get_billing_address_2() ),
				'city'      => sanitize_text_field( $order->get_billing_city() ),
				'state'     => sanitize_text_field( $order->get_billing_state() ),
				'postcode'  => sanitize_text_field( $order->get_billing_postcode() ),
				'country'   => $billing_country,
			)
		);

		$shipping_address = yobm_normalize_address_parts(
			array(
				'address_1' => sanitize_text_field( $order->get_shipping_address_1() ),
				'address_2' => sanitize_text_field( $order->get_shipping_address_2() ),
				'city'      => sanitize_text_field( $order->get_shipping_city() ),
				'state'     => sanitize_text_field( $order->get_shipping_state() ),
				'postcode'  => sanitize_text_field( $order->get_shipping_postcode() ),
				'country'   => sanitize_text_field( $order->get_shipping_country() ),
			)
		);

		$idents = self::build_identities_from_order( $order );
		$supports_norm_v3 = class_exists( 'YOGB_BM_Check' ) && YOGB_BM_Check::supports_capability( 'normalization_v3' );

		return array(
			'identities' => $idents,
			'context'    => array(
				'identity_payload_version' => $supports_norm_v3 ? 3 : 2,
				'ip'                   => $ip,
				'email'                => $email,
				'phone'                => $phone,
				'phone_country'        => strtoupper( $billing_country ),
				'phone_country_calling_code' => isset( $dial_code ) ? (string) $dial_code : '',
				'email_domain'         => $email_domain,
				'address_norm_version' => 2,

				'billing_address_norm' => array(
					'full'         => isset( $billing_address['address_full_norm'] ) ? (string) $billing_address['address_full_norm'] : '',
					'core'         => isset( $billing_address['address_core_norm'] ) ? (string) $billing_address['address_core_norm'] : '',
					'premise'      => isset( $billing_address['address_premise_norm'] ) ? (string) $billing_address['address_premise_norm'] : '',
					'postcode'     => isset( $billing_address['postcode_norm'] ) ? (string) $billing_address['postcode_norm'] : '',
					'state'        => isset( $billing_address['state_code'] ) ? (string) $billing_address['state_code'] : '',
					'country'      => isset( $billing_address['country_code'] ) ? (string) $billing_address['country_code'] : '',
					'house_number' => isset( $billing_address['house_number_norm'] ) ? (string) $billing_address['house_number_norm'] : '',
					'street_name'  => isset( $billing_address['street_name_norm'] ) ? (string) $billing_address['street_name_norm'] : '',
					'display'      => isset( $billing_address['address_display'] ) ? (string) $billing_address['address_display'] : '',
				),

				'shipping_address_norm' => array(
					'full'         => isset( $shipping_address['address_full_norm'] ) ? (string) $shipping_address['address_full_norm'] : '',
					'core'         => isset( $shipping_address['address_core_norm'] ) ? (string) $shipping_address['address_core_norm'] : '',
					'premise'      => isset( $shipping_address['address_premise_norm'] ) ? (string) $shipping_address['address_premise_norm'] : '',
					'postcode'     => isset( $shipping_address['postcode_norm'] ) ? (string) $shipping_address['postcode_norm'] : '',
					'state'        => isset( $shipping_address['state_code'] ) ? (string) $shipping_address['state_code'] : '',
					'country'      => isset( $shipping_address['country_code'] ) ? (string) $shipping_address['country_code'] : '',
					'house_number' => isset( $shipping_address['house_number_norm'] ) ? (string) $shipping_address['house_number_norm'] : '',
					'street_name'  => isset( $shipping_address['street_name_norm'] ) ? (string) $shipping_address['street_name_norm'] : '',
					'display'      => isset( $shipping_address['address_display'] ) ? (string) $shipping_address['address_display'] : '',
				),
			),
		);
	}

	/** Idempotency per identity (meets /^[A-Za-z0-9-]{8,64}$/). */
	private static function make_idempotency_key_per_identity( WC_Order $order, string $reason_code, array $identity ) : string {
		$site = site_url();
		$raw  = implode('|', [
			$order->get_id(),
			$reason_code,
			$identity['type'] ?? '',
			$identity['value'] ?? '',
			$site,
		]);
		$hex = hash( 'sha1', $raw ); // 40 hex chars
		return 'yogb-' . substr( $hex, 0, 58 ); // 'yogb-' + 58 = 63 chars (<=64), alnum+hyphen only
	}

	/** Deterministic, privacy-safe snapshot of the order at report time. */
	private static function evidence_material_for_order( WC_Order $order, string $reason_code, string $description ) : array {
		$dec = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
		$fmt = function($n) use ($dec) { return number_format( (float) $n, $dec, '.', '' ); };
		$iso = function($dt) { return $dt ? gmdate('Y-m-d\TH:i:s\Z', $dt->getTimestamp()) : null; };

		$site_url = home_url( '/' );
		$host     = wp_parse_url( $site_url, PHP_URL_HOST );
		$site_dom = is_string($host) ? strtolower($host) : '';

		// Identity fingerprints only (no raw PII)
		$email_norm = function_exists( 'yobm_gbl_normalize_email' )
			? yobm_gbl_normalize_email( (string) $order->get_billing_email() )
			: strtolower( trim( sanitize_email( $order->get_billing_email() ) ) );

		$billing_country = sanitize_text_field( $order->get_billing_country() );
		$dial_code       = yobm_get_country_dial_code( $billing_country );
		$phone_digits    = function_exists( 'yobm_gbl_normalize_phone' )
			? yobm_gbl_normalize_phone( (string) $order->get_billing_phone(), $dial_code )
			: yobm_normalize_phone( (string) $order->get_billing_phone(), $dial_code );
		$phone_e164      = '' !== $phone_digits ? '+' . $phone_digits : '';

		$ip_raw = function_exists( 'yobm_gbl_normalize_ip' )
			? yobm_gbl_normalize_ip( (string) $order->get_customer_ip_address() )
			: sanitize_text_field( $order->get_customer_ip_address() );

		$idents = [
			'email_sha256'      => $email_norm ? hash('sha256', $email_norm) : null,
			'phone_sha256'      => $phone_e164 ? hash('sha256', $phone_e164) : null,
			'ip'                => $ip_raw ?: null, // ok to include locally; only hash is sent
		];

		// Minimal item fingerprint
		$items_min = [];
		foreach ( $order->get_items() as $it ) {
			$items_min[] = [ (int) $it->get_product_id(), (int) $it->get_variation_id(), (float) $it->get_quantity() ];
		}
		sort( $items_min );
		$items_digest = hash( 'sha256', wp_json_encode( $items_min, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

		$snapshot = [
			'v'            => 1,
			'order_id'     => (int) $order->get_id(),
			'order_key'    => (string) $order->get_order_key(),
			'status'       => (string) $order->get_status(),
			'user_id'      => (int) $order->get_user_id(),
			'created_gmt'  => $iso( $order->get_date_created() ),
			'currency'     => (string) $order->get_currency(),
			'amounts'      => [
				'total'    => $fmt( $order->get_total() ),
				'subtotal' => $fmt( $order->get_subtotal() ),
				'discount' => $fmt( $order->get_total_discount() ),
				'shipping' => $fmt( $order->get_shipping_total() ),
				'tax'      => $fmt( $order->get_total_tax() ),
			],
			'reason_code'  => sanitize_key( $reason_code ),
			'description'  => mb_substr( (string) $description, 0, 256 ),
			'line_count'   => count( $order->get_items() ),
			'items_digest' => $items_digest,
			'idents'       => array_filter( $idents, fn($v) => !is_null($v) ),
			'billing_country'  => sanitize_text_field( $order->get_billing_country() ),
			'shipping_country' => sanitize_text_field( $order->get_shipping_country() ),
			'payment'      => array_filter([
				'gateway' => (string) $order->get_payment_method(),
				'txn_id'  => (string) $order->get_transaction_id(),
			], fn($v) => $v !== '' && !is_null($v) ),
			'env'          => array_filter([
				'site_domain' => $site_dom,
				'wp_ver'      => get_bloginfo('version'),
				'wc_ver'      => defined('WC_VERSION') ? WC_VERSION : null,
				'plugin'      => 'wc-blacklist-manager',
				'plugin_ver'  => defined('WC_BLACKLIST_MANAGER_VERSION') ? WC_BLACKLIST_MANAGER_VERSION : null,
			], fn($v) => $v !== '' && !is_null($v) ),
		];

		// Strip nulls at top level for determinism
		return array_filter( $snapshot, fn($v) => !is_null($v) );
	}

	/** Compute sha256 over canonical JSON of the snapshot. */
	private static function compute_evidence_hash( array $snapshot ) : string {
		$json = wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return hash( 'sha256', $json );
	}

	/** Persist snapshot + hash into order meta and add a one-time note. */
	private static function persist_evidence_on_order( WC_Order $order, array $snapshot, string $hash ) : void {
		// Read via WC CRUD (works for CPT + HPOS)
		$already_noted = (bool) $order->get_meta( '_yogb_evidence_noted', true );
		$has_snapshot  = (bool) $order->get_meta( self::META_EVIDENCE_SNAPSHOT, true );

		// Write via WC CRUD
		$order->update_meta_data( self::META_EVIDENCE_HASH, $hash );

		if ( ! $has_snapshot ) {
			$order->update_meta_data(
				self::META_EVIDENCE_SNAPSHOT,
				wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
			);
		}

		if ( ! $already_noted ) {
			$order->add_order_note( 'GBL evidence hash: ' . $hash, false );
			$order->update_meta_data( '_yogb_evidence_noted', 1 );
		}

		// Persist to the correct datastore (posts or HPOS tables)
		$order->save();
	}

	// ---- HTTP (signed) -----------------------------------------------------

	/** Bounded single-value Retry-After; HTTP dates are always interpreted in UTC. */
	private static function parse_retry_after( $value, int $observed_at ) : int {
		if ( ! is_string( $value ) || strlen( $value ) > 128 ) {
			return 0;
		}
		$value = trim( $value, " \t" );
		if ( preg_match( '/^[0-9]+$/D', $value ) ) {
			$digits = ltrim( $value, '0' );
			// Saturate before casting, including on 32-bit PHP.
			return strlen( $digits ) > 5 || ( 5 === strlen( $digits ) && strcmp( $digits, '86400' ) > 0 )
				? 86400 : (int) $digits;
		}

		$utc = new DateTimeZone( 'UTC' );
		$input = $value;
		if ( preg_match( '/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$/D', $value ) ) {
			$format = 'D, d M Y H:i:s \\G\\M\\T';
		} elseif ( preg_match( '/^(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday), [0-9]{2}-(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)-([0-9]{2}) [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$/D', $value, $matches ) ) {
			$year = (int) gmdate( 'Y', $observed_at );
			$year = $year - $year % 100 + (int) $matches[3];
			$input = preg_replace( '/-([0-9]{2}) /', '-' . $year . ' ', $value, 1 );
			$format = 'l, d-M-Y H:i:s \\G\\M\\T';
			$date = DateTimeImmutable::createFromFormat( '!' . $format, $input, $utc );
			$limit = ( new DateTimeImmutable( '@' . $observed_at ) )->modify( '+50 years' );
			if ( $date && $date > $limit ) {
				// RFC 9110: a date over 50 years ahead denotes the preceding century.
				$input = preg_replace( '/-[0-9]{4} /', '-' . ( $year - 100 ) . ' ', $input, 1 );
			}
		} elseif ( preg_match( '/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun) (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) ( [1-9]|0[1-9]|[12][0-9]|3[01]) [0-9]{2}:[0-9]{2}:[0-9]{2} [0-9]{4}$/D', $value ) ) {
			$format = 'D M d H:i:s Y';
			$input = preg_replace( '/  ([1-9]) /', ' 0$1 ', $value, 1 );
		} else {
			return 0;
		}
		$date = DateTimeImmutable::createFromFormat( '!' . $format, $input, $utc );
		$errors = DateTimeImmutable::getLastErrors();
		if ( ! $date || ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) || $date->format( $format ) !== $input ) {
			return 0;
		}
		$observed = new DateTimeImmutable( '@' . $observed_at );
		if ( $date <= $observed ) {
			return 0;
		}
		if ( $date >= $observed->modify( '+86400 seconds' ) ) {
			return 86400;
		}
		return $date->getTimestamp() - $observed_at;
	}

	/** POST JSON with HMAC headers to the server. */
	public static function post_json_signed( string $route, array $payload, array $extra_headers = [], ?array $credential_context = null ) : array {
		if ( ! class_exists( 'YOGB_BM_Registrar' ) && ! self::is_ready() ) {
			return [
				'ok'   => false,
				'code' => 0,
				'err'  => 'not_ready',
			];
		}

		// Encode payload safely.
		$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $body ) {
			return [
				'ok'   => false,
				'code' => 0,
				'err'  => 'json_encode_failed',
			];
		}

		return self::post_raw_json_signed( $route, $body, $extra_headers, $payload, false, $credential_context );
	}

	/** POST already serialized JSON bytes without rebuilding them. */
	public static function post_raw_json_signed( string $route, string $body, array $extra_headers = [], array $filter_payload = [], bool $lock_body = false, ?array $credential_context = null ) : array {
		$credential_snapshot = [];
		if ( class_exists( 'YOGB_BM_Registrar' ) ) {
			if ( null !== $credential_context ) {
    if ( empty( $credential_context['ok'] ) || empty( $credential_context['api_key'] ) || empty( $credential_context['api_secret'] )
     || true !== YOGB_BM_Reconnect_Guard::run( $credential_context, static function() { return true; } ) ) {
     return [ 'ok' => false, 'code' => 0, 'err' => 'credential_epoch_changed', 'error_code' => 'credential_epoch_changed' ];
    }
    $credential_snapshot = $credential_context;
   } else { $credential_snapshot = YOGB_BM_Registrar::committed_credential_snapshot( false ); }
			if ( empty( $credential_snapshot['ok'] ) ) {
				$status = sanitize_key( (string) ( $credential_snapshot['status'] ?? 'auth_paused' ) );
				$paused = 'not_configured' !== $status;
				return [
					'ok'         => false,
					'code'       => 0,
					'err'        => $paused ? 'auth_paused' : 'not_ready',
					'error_code' => $paused ? 'auth_paused' : 'not_ready',
				];
			}
		} elseif ( ! self::is_ready() ) {
			return [ 'ok' => false, 'code' => 0, 'err' => 'not_ready' ];
		}
  $operation_payload = json_decode( $body, true );
  if ( ! empty( $credential_snapshot['recovery_epoch'] )
   && ( ! class_exists( 'YOGB_BM_Outbox' ) || YOGB_BM_Outbox::historical_request( $route, is_array( $operation_payload ) ? $operation_payload : [], $extra_headers, $credential_snapshot ) ) ) {
   return [ 'ok' => false, 'code' => 0, 'err' => 'historical_operation_refused', 'error_code' => 'historical_operation_refused' ];
  }
		if ( '' === $body || ! is_array( $operation_payload ) ) {
			return [
				'ok'   => false,
				'code' => 0,
				'err'  => 'invalid_json_body',
			];
		}

		$url    = trailingslashit( self::server_base() ) . 'wp-json' . $route;
		$method = 'POST';

		$ts    = (string) time();
		$nonce = wp_generate_uuid4();

		$api_key = ! empty( $credential_snapshot ) ? (string) $credential_snapshot['api_key'] : (string) get_option( self::OPT_KEY );
		$secret  = ! empty( $credential_snapshot ) ? (string) $credential_snapshot['api_secret'] : (string) get_option( self::OPT_SECRET );
		$credential_fingerprint = class_exists( 'YOGB_BM_Registrar' )
			? (string) $credential_snapshot['credential_fingerprint']
			: hash( 'sha256', $api_key . "\0" . $secret );

		$canon = implode( "\n", [
			$method,
			$route,
			$ts,
			$nonce,
			hash( 'sha256', $body ),
		] );

		$epoch = (string) ( $credential_snapshot['recovery_epoch'] ?? '' );
  if ( '' !== $epoch ) { $canon .= "\n" . $epoch; }
		$sig_raw = hash_hmac( 'sha256', $canon, $secret, true );
		$sig     = base64_encode( $sig_raw );

		$headers = array_merge( [
			'Content-Type'        => 'application/json',
			'User-Agent'          => 'YOGB-BM-Client/' . ( defined( 'WC_BLACKLIST_MANAGER_VERSION' ) ? WC_BLACKLIST_MANAGER_VERSION : 'dev' ),
			'X-API-Key'           => $api_key,
			'X-Request-Timestamp' => $ts,
			'X-Request-Nonce'     => $nonce,
			'X-Signature'         => $sig,
		], $extra_headers );
  $headers['X-YOGB-Recovery-Epoch'] = $epoch;

		/**
		 * Decide timeout based on context:
		 * - Frontend/checkout/admin: keep this small (3s), except the
		 *   administrator's one-shot decision view grant (8s)
		 * - Cron/background: can afford a bit longer (e.g. 12s)
		 */
		$default_timeout = 3;
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			$default_timeout = 12;
		} elseif ( self::REST_ROUTE . '/decision/view-grants' === $route ) {
			$default_timeout = 8;
		}

		// Allow override via filter if needed.
		$timeout = (int) apply_filters( 'yogb_bm_http_timeout', $default_timeout, $route, $filter_payload );

		$args = [
			'method'      => 'POST',
			'timeout'     => max( 1, $timeout ), // never less than 1s
			'redirection' => 3,
			'blocking'    => true,
			'headers'     => $headers,
			'body'        => $body,
			// Explicit, even though WP defaults to true.
			'sslverify'   => true,
		];
		$transport_host = wp_parse_url( $url, PHP_URL_HOST );
		$local_default = defined( 'YOGB_BM_ALLOW_NONPROD' ) && YOGB_BM_ALLOW_NONPROD && 'production' !== wp_get_environment_type() && is_string( $transport_host ) && (bool) preg_match( '/\.local$/i', $transport_host );
		$allow_unsafe_local = (bool) apply_filters( 'yogb_bm_allow_unsafe_local_url', $local_default, $url, $route );
		$args['reject_unsafe_urls'] = ! $allow_unsafe_local;

		/**
		 * Final chance to tweak args (debug proxies, etc).
		 */
		$args = apply_filters( 'yogb_bm_http_request_args', $args, $route, $filter_payload );
		if ( $lock_body && ( ! isset( $args['body'] ) || ! is_string( $args['body'] ) || ! hash_equals( $body, $args['body'] ) ) ) {
			return [
				'ok'         => false,
				'code'       => 0,
				'err'        => 'exact_body_filter_conflict',
				'error_code' => 'exact_body_filter_conflict',
			];
		}
		if ( class_exists( 'YOGB_BM_Registrar' ) && ! YOGB_BM_Registrar::credential_snapshot_is_current( $credential_snapshot ) ) {
			return [
				'ok'         => false,
				'code'       => 0,
				'err'        => 'auth_paused',
				'error_code' => 'credential_epoch_changed',
			];
		}

		$res = $allow_unsafe_local ? wp_remote_post( $url, $args ) : wp_safe_remote_post( $url, $args );
		$response_observed_at = time();
		if ( class_exists( 'YOGB_BM_Registrar' ) && ! YOGB_BM_Registrar::credential_snapshot_is_current( $credential_snapshot ) ) {
			return [
				'ok'         => false,
				'code'       => 0,
				'err'        => 'auth_paused',
				'error_code' => 'credential_epoch_changed',
			];
		}

  return YOGB_BM_Reconnect_Guard::run( $credential_snapshot, static function() use ( $res, $route, $credential_fingerprint, $response_observed_at ) {

		if ( is_wp_error( $res ) ) {
			// Timeout / DNS / SSL / connection issues.
			if ( class_exists( 'YOGB_BM_Registrar' ) ) YOGB_BM_Registrar::mark_connection_error( 'transport_error', 'signed_post' );
			do_action( 'yogb_bm_http_event', 'transport_error', [ 'route' => $route, 'error_code' => sanitize_key( $res->get_error_code() ) ] );
			return [
				'ok'   => false,
				'code' => 0,
				'err'  => 'transport_error',
				'error_code' => 'transport_error',
				'authority_context' => YOGB_BM_Reconnect_Guard::context( YOGB_BM_Registrar::committed_credential_snapshot( true ) ),
			];
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$rb   = (string) wp_remote_retrieve_body( $res );
		$decoded = json_decode( $rb, true );
		$error_code = is_array( $decoded ) && isset( $decoded['error'] )
			? sanitize_key( (string) $decoded['error'] )
			: '';
		$retry_after = self::parse_retry_after( wp_remote_retrieve_header( $res, 'retry-after' ), $response_observed_at );
		if ( 401 === $code && class_exists( 'YOGB_BM_Registrar' ) ) {
			YOGB_BM_Registrar::handle_auth_failure( 'signed_post', $credential_fingerprint );
		} elseif ( $code >= 200 && $code < 300 && class_exists( 'YOGB_BM_Registrar' ) ) {
			YOGB_BM_Registrar::mark_auth_success();
		} elseif ( ( in_array( $error_code, [ 'plan_quota_exceeded', 'rate_limited' ], true )
			|| ( self::REST_ROUTE . '/decision/view-grants' === $route
				&& ( 429 === $code
					|| ( 404 === $code && 'decision_not_found' === $error_code )
					|| ( 422 === $code && 'invalid_decision_ref' === $error_code )
					|| ( $code >= 500 && in_array( $error_code, [ 'grant_generation_failed', 'grant_store_failed' ], true ) ) ) ) )
			&& class_exists( 'YOGB_BM_Registrar' ) ) {
			// These authenticated application responses are endpoint-local, not
			// evidence that the Global connection failed.
			YOGB_BM_Registrar::mark_auth_success();
		} elseif ( class_exists( 'YOGB_BM_Registrar' ) ) {
			YOGB_BM_Registrar::mark_connection_error( $error_code ?: 'http_' . $code, 'signed_post' );
		}
		do_action( 'yogb_bm_http_event', $code >= 200 && $code < 300 ? 'success' : 'http_error', [ 'route' => $route, 'code' => $code, 'error_code' => $error_code ] );

		return [
			'ok'   => $code >= 200 && $code < 300,
			'code' => $code,
			'body' => $rb,
			'error_code' => $error_code,
			'retry_after' => $retry_after,
			'credential_fingerprint' => $credential_fingerprint,
			'authority_context' => YOGB_BM_Reconnect_Guard::context( YOGB_BM_Registrar::committed_credential_snapshot( true ) ),
		];

  } );
}
}

// Register the worker
add_action( YOGB_BM_Report::CRON_HOOK, [ 'YOGB_BM_Report', 'cron_send_report' ] );
