<?php
defined( 'ABSPATH' ) || exit;

/** Explicit administrator recovery; initially unavailable without server-owned cutover approval. */
final class YOGB_BM_Reconnect {
 const OPTION = 'yogb_bm_reconnect_v1';
 private const FREE_MODE = 'free_reconnect';
 private const FREE_VERSION = 1;
 public static function init(): void {
  add_action( 'yogb_bm_reconnect_inventory', [ __CLASS__, 'inventory' ] );
  add_action( 'admin_post_yogb_reconnect_free', [ __CLASS__, 'handle_free' ] );
  add_action( 'admin_post_yogb_reconnect', [ __CLASS__, 'handle' ] );
  add_action( 'admin_post_yogb_owner_binding', [ __CLASS__, 'handle_owner' ] );
 }
 private static function raw( string $name ): ?string {
  global $wpdb;
  $v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name ) );
  return is_string( $v ) ? $v : null;
 }
 private static function cache_clear(): void {
  YOGB_BM_Recovery_Store::refresh();
  $names = [ self::OPTION, YOGB_BM_Registrar::OPT_API_KEY, YOGB_BM_Registrar::OPT_API_SECRET, YOGB_BM_Registrar::OPT_REPORTER_ID, YOGB_BM_Registrar::OPT_AUTH_RECOVERY, 'alloptions', 'notoptions', 'cron', 'wc_blacklist_enable_global_blacklist', 'yogb_bm_server_capabilities', 'yogb_bm_subscription_activation_status' ];
  foreach ( [ 'YOGB_BM_Tier_Webhook', 'YOGB_BM_Report_V2' ] as $class ) {
   if ( ! class_exists( $class ) ) { continue; }
   foreach ( ( new ReflectionClass( $class ) )->getConstants() as $key => $value ) {
    if ( false !== strpos( $key, 'OPTION' ) && is_string( $value ) ) { $names[] = $value; }
   }
  }
  $names = array_merge( $names, array_map( [ 'YOGB_BM_Recovery_Store', 'option_name' ], $names ) );
  foreach ( array_unique( $names ) as $name ) {
   wp_cache_delete( $name, 'options' );
  }
 }
 public static function state(): array {
  $raw = self::raw( self::OPTION );
  $s = null !== $raw ? maybe_unserialize( $raw ) : [];
  return is_array( $s ) ? $s : [];
 }
 private static function artifact(): string {
  $root = dirname( __DIR__, 4 );
  $files = [];
  foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/inc', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
   if ( $file->isLink() ) { return ''; }
   if ( $file->isFile() && in_array( $file->getExtension(), [ 'php', 'js', 'css' ], true ) ) {
    $files[ substr( $file->getPathname(), strlen( $root ) + 1 ) ] = hash_file( 'sha256', $file->getPathname() );
   }
  }
  foreach ( glob( $root . '/*.php' ) as $file ) { if ( is_link( $file ) ) { return ''; } $files[ basename( $file ) ] = hash_file( 'sha256', $file ); }
  if ( in_array( false, $files, true ) ) { return ''; }
  ksort( $files, SORT_STRING );
  return hash( 'sha256', wp_json_encode( $files, JSON_UNESCAPED_SLASHES ) );
 }
 private static function base(): string {
  $root = defined( 'YOGB_BM_SERVER_BASE' ) ? rtrim( (string) YOGB_BM_SERVER_BASE, '/' ) : YOGB_BM_Registrar::SERVER_BASE;
  if ( false === strpos( $root, '/wp-json/' ) ) { $root .= '/wp-json/yoohw-gbl'; }
  return $root;
 }
 private static function request( string $route, array $payload, array $headers = [] ): array {
  $url = self::base() . $route;
  if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) { return [ 'error' => 'https_required' ]; }
  $res = wp_safe_remote_post( $url, [ 'timeout' => 8, 'limit_response_size' => 32768, 'redirection' => 0, 'sslverify' => true, 'reject_unsafe_urls' => true,
   'headers' => $headers + [ 'Content-Type' => 'application/json', 'Cache-Control' => 'no-store' ], 'body' => wp_json_encode( $payload ) ] );
  if ( is_wp_error( $res ) ) { return [ 'error' => 'reconnect_transport_failed' ]; }
  $body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
  if ( self::FREE_MODE === ( $payload['mode'] ?? '' ) ) {
   if ( is_array( $body ) && self::FREE_MODE === ( $body['mode'] ?? '' ) && self::FREE_VERSION === ( $body['reconnect_version'] ?? 0 ) ) {
    $body['http_code'] = (int) wp_remote_retrieve_response_code( $res );
    return $body;
   }
   $error = is_array( $body ) ? ( $body['error'] ?? '' ) : '';
   $code = (int) wp_remote_retrieve_response_code( $res );
   return [
    'error' => in_array( $error, [ 'rate_limited', 'non_production_domain', 'domain_mismatch', 'https_required' ], true ) ? $error : 'free_reconnect_unsupported',
    // The exact legacy response rejects the mode before any verification.
    'unsupported_mode' => 422 === $code && 'unsupported_registration_mode' === $error,
   ];
  }
  if ( ! is_array( $body ) || 'existing_only' !== ( $body['mode'] ?? '' ) || 2 !== ( $body['reconnect_version'] ?? 0 ) || YOGB_BM_Recovery_Store::CONTRACT !== ( $body['recovery_contract'] ?? '' ) ) {
   return [ 'error' => 'reconnect_mode_not_acknowledged' ];
  }
  $body['http_code'] = (int) wp_remote_retrieve_response_code( $res );
  return $body;
 }
 private static function credential_base(): array {
  $result = [];
  foreach ( [ YOGB_BM_Registrar::OPT_API_KEY, YOGB_BM_Registrar::OPT_API_SECRET, YOGB_BM_Registrar::OPT_REPORTER_ID, 'home', 'siteurl' ] as $name ) {
   $raw = self::raw( YOGB_BM_Recovery_Store::option_name( $name ) );
   $result[ $name ] = hash( 'sha256', ( null === $raw ? 'missing' : 'present:' . $raw ) );
  }
  return $result;
 }
 private static function begin( string $activation, bool $owner_recovery = false ): array {
  $s = self::state();
  if ( self::free_registration_pending() ) { return [ 'error' => 'reconnect_already_pending' ]; }
  if ( isset( $s['expires_at'] ) && (int) $s['expires_at'] > time() && in_array( $s['status'] ?? '', [ 'pending', 'owner_required' ], true ) ) {
   return [ 'error' => 'reconnect_already_pending' ];
  }
  $ready = YOGB_BM_Reconnect_Guard::run( null, static function() {
   global $wpdb;
   $engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $wpdb->options ) );
   return 'InnoDB' === $engine && YOGB_BM_Recovery_Store::prepare_schema();
  } );
  if ( true !== $ready ) { return [ 'error' => 'reconnect_schema_not_ready' ]; }
  $nonce = bin2hex( random_bytes( 32 ) );
  $private = YOGB_BM_Secret_Store::encrypt_strict( $nonce );
  $artifact = self::artifact();
  if ( '' === $private || '' === $artifact ) { return [ 'error' => 'reconnect_encryption_unavailable' ]; }
  $site_url = rtrim( home_url(), '/' );
  $before = self::credential_base();
  $auth = YOGB_BM_Registrar::auth_recovery_state();
  if ( ! empty( $auth['credential_commit'] ) && (int) ( $auth['credential_commit']['expires_at'] ?? 0 ) > time() ) { return [ 'error' => 'credential_commit_in_progress' ]; }
  $manual=''===$activation && !$owner_recovery;
  $payload = [
   'mode' => 'existing_only', 'reconnect_version' => 2, 'recovery_contract' => YOGB_BM_Recovery_Store::CONTRACT, 'requester_nonce' => $nonce, 'core_artifact' => $artifact,
   'site_url' => $site_url, 'site_domain' => strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
   'owner_email' => (string) get_option( 'admin_email', '' ), 'activation_key' => $activation,
   'owner_recovery_version' => $owner_recovery ? 1 : 0,
   'legacy_owner_bootstrap_version' => $owner_recovery ? 1 : 0,
  ];
  if ($manual) $payload['support_recovery_version']=1;
  $reply = self::request('/public/v1/register/start',$payload);
  unset($payload);
  unset( $activation, $nonce );
  // Local receipt time bounds local storage; Global independently enforces its original server clock horizon.
  $issued=time();
  if ( 201 !== ( $reply['http_code'] ?? 0 ) || ! preg_match( '/^[a-f0-9-]{36}$/D', (string) ( $reply['challenge_id'] ?? '' ) )
   || ! preg_match( '/^[a-f0-9]{64}$/D', (string) ( $reply['challenge_token'] ?? '' ) )
   || (int) ( $reply['reporter_id'] ?? 0 ) <= 0 || (int) ( $reply['expires_at'] ?? 0 ) <= time()
   || !is_int($reply['expires_at']) || (int) $reply['expires_at'] > $issued + ($manual && 1===($reply['support_recovery_version']??0)?3600:600) ) {
   return [ 'error' => sanitize_key( (string) ( $reply['error'] ?? 'reconnect_start_failed' ) ) ];
  }
  foreach (['owner_recovery_version','legacy_owner_bootstrap_version','support_recovery_version'] as $marker) if (array_key_exists($marker,$reply) && !in_array($reply[$marker],[0,1],true)) return ['error'=>'reconnect_mode_not_acknowledged'];
  if (!in_array($reply['owner_recovery_version']??0,[0,1],true)) return ['error'=>'owner_recovery_not_acknowledged'];
  if (!in_array($reply['support_recovery_version']??0,[0,1],true) || (!$manual && 1===($reply['support_recovery_version']??0)) || ($manual && (1===($reply['owner_recovery_version']??0) || 1===($reply['legacy_owner_bootstrap_version']??0) || ''!==(string)($reply['confirmation_url']??'')))) return ['error'=>'support_recovery_not_acknowledged'];
  if (!$owner_recovery && 1===($reply['owner_recovery_version']??0)) return ['error'=>'owner_recovery_not_acknowledged'];
  if ($owner_recovery && (1 !== ($reply['owner_recovery_version'] ?? 0) || !self::safe_shop_url((string)($reply['confirmation_url'] ?? ''),(string)$reply['challenge_id']))) return ['error'=>'owner_recovery_not_acknowledged'];
  if (!in_array($reply['legacy_owner_bootstrap_version']??0,[0,1],true) || (!$owner_recovery && 1===($reply['legacy_owner_bootstrap_version']??0))) return ['error'=>'owner_recovery_not_acknowledged'];
  $result = YOGB_BM_Reconnect_Guard::run( null, static function() use ( $reply, $private, $artifact, $before, $auth, $site_url, $issued, $manual ) {
   $current = YOGB_BM_Registrar::auth_recovery_state();
   if ( self::free_registration_pending() || $before !== self::credential_base() || $auth['authority_token'] !== $current['authority_token'] ) {
    return [ 'error' => 'reconnect_authority_changed' ];
   }
   $local_id = (int) self::raw( YOGB_BM_Recovery_Store::option_name( YOGB_BM_Registrar::OPT_REPORTER_ID ) );
   if ( $local_id > 0 && $local_id !== (int) $reply['reporter_id'] ) { return [ 'error' => 'reporter_mismatch' ]; }
   foreach ( [ (int) ( $current['expected_reporter_id'] ?? 0 ), (int) ( $current['credential_commit']['candidate_reporter_id'] ?? 0 ) ] as $expected ) {
    if ( $expected > 0 && $expected !== (int) $reply['reporter_id'] ) { return [ 'error' => 'reporter_mismatch' ]; }
   }
   if ( ! empty( $current['credential_commit'] ) ) {
    $lease = json_decode( (string) self::raw( YOGB_BM_Registrar::OPT_AUTH_RECOVERY_LOCK ), true );
    if ( (int) $current['credential_commit']['expires_at'] > time() || (int) ( $lease['expires_at'] ?? 0 ) > time() ) { return [ 'error' => 'credential_commit_in_progress' ]; }
    // Only after server-acknowledged cutover; raw credentials remain untouched.
    // New credential component writers use this same short native guard.
    unset( $current['credential_commit'] );
   }
   $current['state'] = 'manual_intervention'; $current['source'] = 'reconnect_pending';
   $current['expected_reporter_id'] = (int) $reply['reporter_id']; $current['next_attempt_at'] = 0;
   if ( ! YOGB_BM_Registrar::reconnect_write_state( $current ) ) { return [ 'error' => 'reconnect_state_conflict' ]; }
   $fresh = YOGB_BM_Registrar::auth_recovery_state();
   $state = [
    'status' => ! empty( $reply['owner_verification_required'] ) ? 'owner_required' : 'pending',
    'attempt' => wp_generate_uuid4(), 'challenge' => $reply['challenge_id'], 'reporter' => (int) $reply['reporter_id'],
    'private' => $private, 'artifact' => $artifact, 'base' => $before, 'authority_token' => $fresh['authority_token'],
    'site_url' => $site_url, 'expires_at' => (int) $reply['expires_at'],
    'issued_at'=>$issued,'original_deadline'=>(int)$reply['expires_at'],'branch'=>$manual?'manual_support':($reply['owner_recovery_version']??0?'account':'bound_key'),'support_recovery_version'=>(int)($reply['support_recovery_version']??0),
    'owner_recovery_version'=>(int)($reply['owner_recovery_version']??0), 'legacy_owner_bootstrap_version'=>(int)($reply['legacy_owner_bootstrap_version']??0), 'confirmation_url'=>(string)($reply['confirmation_url']??''),
   ];
   update_option( self::OPTION, $state, false );
   self::cache_clear();
   if ( self::state() !== $state ) { return [ 'error' => 'reconnect_state_readback_failed' ]; }
   set_transient( YOGB_BM_Registrar::TRANSIENT_PREFIX . $reply['challenge_id'], $reply['challenge_token'], max( 1, $state['expires_at'] - time() ) );
   YOGB_BM_Outbox::pause_for_auth();
   return [ 'status' => $state['status'] ];
  } );
  return is_array( $result ) ? $result : [ 'error' => 'reconnect_storage_unavailable' ];
 }
 private static function tier_proof( array $candidate ): array {
  $key = (string) $candidate['api_key']; $secret = (string) $candidate['api_secret']; $ts = (string) time(); $epoch = (string) $candidate['recovery_epoch'];
  $res = wp_safe_remote_get( self::base() . '/v1/client/tier', [
   'timeout' => 8, 'limit_response_size' => 32768, 'redirection' => 0, 'sslverify' => true, 'reject_unsafe_urls' => true,
   'headers' => [ 'X-API-Key' => $key, 'X-Request-Timestamp' => $ts, 'X-YOGB-Recovery-Epoch' => $epoch, 'X-Signature' => base64_encode( hash_hmac( 'sha256', $key . "\n" . $ts . ( '' !== $epoch ? "\n" . $epoch : '' ), $secret, true ) ) ],
  ] );
  if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) { return []; }
  $raw = (string) wp_remote_retrieve_body( $res ); $stamp = (string) wp_remote_retrieve_header( $res, 'x-yogb-timestamp' );
  $signature = (string) wp_remote_retrieve_header( $res, 'x-yogb-signature' );
  $body = json_decode( $raw, true );
  if ( ! ctype_digit( $stamp ) || abs( time() - (int) $stamp ) > 300 || ! is_array( $body )
   || (int) ( $body['ts'] ?? 0 ) !== (int) $stamp || (int) ( $body['reporter_id'] ?? 0 ) !== (int) $candidate['reporter_id']
   || 'active' !== ( $body['reporter_status'] ?? '' )
   || strtolower( (string) ( $body['site_domain'] ?? '' ) ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) )
   || ! hash_equals( base64_encode( hash_hmac( 'sha256', $raw . "\n" . $stamp, $secret, true ) ), $signature ) ) { return []; }
  return $body;
 }
 /** A narrow read-only proof for this pending recovery, including manual_intervention. */
 private static function retained_snapshot(array $state): array {
  return (array) YOGB_BM_Reconnect_Guard::run(null,static function()use($state){
   global $wpdb;
   $auth=YOGB_BM_Registrar::auth_recovery_state();
   if(''!==$wpdb->last_error||!empty($auth['credential_commit'])||($auth['authority_token']??'')!==($state['authority_token']??'')||self::state()!==$state||self::credential_base()!==$state['base'])return [];
   $marker=self::raw(YOGB_BM_Recovery_Store::MARKER);
   if(''!==$wpdb->last_error||(null!==$marker&&!YOGB_BM_Recovery_Store::valid()))return [];
   $raw=[];
   foreach([YOGB_BM_Registrar::OPT_API_KEY,YOGB_BM_Registrar::OPT_API_SECRET,YOGB_BM_Registrar::OPT_REPORTER_ID] as $name){
    $raw[]=self::raw(YOGB_BM_Recovery_Store::option_name($name));if(''!==$wpdb->last_error)return [];
   }
   $secret=YOGB_BM_Secret_Store::decrypt_from_storage((string)$raw[1]);
   $fingerprint=hash('sha256',(string)$raw[0]."\0".$secret);
   if(''===(string)$raw[0]||''===$secret||(int)$raw[2]!== (int)$state['reporter']||(!empty($auth['expected_reporter_id'])&&(int)$auth['expected_reporter_id']!==(int)$raw[2])||(!empty($auth['credential_fingerprint'])&&!hash_equals($auth['credential_fingerprint'],$fingerprint)))return [];
   $after=YOGB_BM_Registrar::auth_recovery_state();
   if(''!==$wpdb->last_error||$after!==$auth||self::raw(YOGB_BM_Recovery_Store::MARKER)!==$marker||self::credential_base()!==$state['base'])return [];
   return ['api_key'=>(string)$raw[0],'secret'=>$secret,'epoch'=>null!==$marker?YOGB_BM_Recovery_Store::epoch():''];
  });
 }
 private static function retained_verify(array $state,array $payload): array {
  $snapshot=self::retained_snapshot($state);
  if(empty($snapshot['secret']))return ['error'=>'current_reporter_credentials_required'];
  if ( self::FREE_MODE !== ( $payload['mode'] ?? '' ) ) $payload['legacy_owner_bootstrap_version']=1;
  $ts=(string)time();$nonce=wp_generate_uuid4();$epoch=$snapshot['epoch'];
  $canon=implode("\n",['POST','/yoohw-gbl/public/v1/register/verify',$ts,$nonce,hash('sha256',wp_json_encode($payload))]);
  if(''!==$epoch)$canon.="\n".$epoch;
  $headers=['X-API-Key'=>$snapshot['api_key'],'X-Request-Timestamp'=>$ts,'X-Request-Nonce'=>$nonce,'X-YOGB-Recovery-Epoch'=>$epoch,'X-Signature'=>base64_encode(hash_hmac('sha256',$canon,$snapshot['secret'],true))];
  if($snapshot!==self::retained_snapshot($state))return ['error'=>'reconnect_authority_changed'];
  $reply=self::request('/public/v1/register/verify',$payload,$headers);
  if($snapshot!==self::retained_snapshot($state))return ['error'=>'reconnect_authority_changed'];
  return $reply;
 }
 /** Local pending authority must retain the acknowledged branch and original finite horizon. */
 private static function pending_valid(array $state): bool {
  if (!is_int($state['expires_at']??null) || $state['expires_at']<=time()) return false;
  foreach (['owner_recovery_version','legacy_owner_bootstrap_version','support_recovery_version'] as $marker) if (array_key_exists($marker,$state) && !in_array($state[$marker],[0,1],true)) return false;
  if (1===($state['legacy_owner_bootstrap_version']??0) && 1!==($state['owner_recovery_version']??0)) return false;
  $support=1===($state['support_recovery_version']??0);
  if ($support && ('manual_support'!==($state['branch']??'') || 0!==($state['owner_recovery_version']??0) || 0!==($state['legacy_owner_bootstrap_version']??0) || ''!==($state['confirmation_url']??''))) return false;
  if (array_key_exists('issued_at',$state) || array_key_exists('original_deadline',$state) || array_key_exists('branch',$state)) {
   if (!is_int($state['issued_at']??null) || $state['issued_at']<=0 || $state['issued_at']>time() || !is_int($state['original_deadline']??null)
    || $state['expires_at']>$state['original_deadline'] || $state['original_deadline']<=$state['issued_at'] || $state['original_deadline']>$state['issued_at']+($support?3600:600)) return false;
   $branch=1===($state['owner_recovery_version']??0)?'account':($state['branch']??'');
   if (!in_array($branch,['manual_support','account','bound_key'],true) || $branch!==$state['branch'] || ('account'===$branch && 1!==($state['owner_recovery_version']??0))) return false;
  } elseif ($support || $state['expires_at']>time()+600) return false;
  $token=get_transient(YOGB_BM_Registrar::TRANSIENT_PREFIX.($state['challenge']??''));
  if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)) return false;
  if (isset($state['issued_at'])) return true;
  // Legacy attempts retain the live proof and <=600 remaining bound; Global owns the original deadline.
  return !$support && $state['expires_at']<=time()+600;
 }
 private static function verify(): array {
  $state = self::state();
  if ( ! isset( $state['expires_at'], $state['private'], $state['artifact'] ) || !self::pending_valid($state)
   || ( $state['site_url'] ?? '' ) !== rtrim( home_url(), '/' ) || ! hash_equals( $state['artifact'], self::artifact() ) ) { return [ 'error' => 'reconnect_attempt_expired' ]; }
  $nonce = YOGB_BM_Secret_Store::decrypt_from_storage( $state['private'] );
  if ( ! preg_match( '/^[a-f0-9]{64}$/D', $nonce ) ) { return [ 'error' => 'reconnect_attempt_unreadable' ]; }
  $payload = [
   'mode' => 'existing_only', 'reconnect_version' => 2, 'recovery_contract' => YOGB_BM_Recovery_Store::CONTRACT, 'challenge_id' => $state['challenge'], 'requester_nonce' => $nonce,
  ];
  if (1===($state['support_recovery_version']??0)) $payload['support_recovery_version']=1;
  $candidate = 1===($state['legacy_owner_bootstrap_version']??0) ? self::retained_verify($state,$payload) : self::request('/public/v1/register/verify',$payload);
  unset( $nonce, $payload );
  if ( 200 !== ( $candidate['http_code'] ?? 0 ) || (int) ( $candidate['reporter_id'] ?? 0 ) !== (int) $state['reporter']
   || ( $candidate['site_url'] ?? '' ) !== $state['site_url'] || ( $candidate['core_artifact'] ?? '' ) !== $state['artifact']
   || ! preg_match( '/^[a-f0-9]{64}$/D', (string) ( $candidate['global_artifact'] ?? '' ) )
   || (int) ( $candidate['eligibility_expires_at'] ?? 0 ) <= time()
   || ! preg_match( '/^[a-f0-9-]{36}$/D', (string) ( $candidate['recovery_epoch'] ?? '' ) )
   || '' === (string) ( $candidate['api_key'] ?? '' ) || '' === (string) ( $candidate['api_secret'] ?? '' ) ) {
   return [ 'error' => sanitize_key( (string) ( $candidate['error'] ?? 'reconnect_verification_failed' ) ) ];
  }
  $candidate['eligibility_expires_at']=min((int)$candidate['eligibility_expires_at'],$state['expires_at']);
  return self::persist( $state, $candidate );
 }
 private static function persist( array $state, array $candidate ): array {
  $free = self::FREE_MODE === ( $state['mode'] ?? '' );
  $new_reporter = $free && 'new' === $candidate['outcome'];
  $fresh_identity = $free && ( $new_reporter || $state['reporter'] !== $candidate['reporter_id'] );
  $cipher = YOGB_BM_Secret_Store::encrypt_strict( (string) $candidate['api_secret'] );
  $tier = self::tier_proof( $candidate );
  // A retried receipt authenticates the same new ID even if its plan changed
  // after issuance. Apply that ID's current signed projection.
  if ( '' === $cipher || ! $tier ) { return [ 'error' => 'reconnect_authenticated_proof_failed' ]; }
  $result = YOGB_BM_Reconnect_Guard::run( null, static function() use ( $state, $candidate, $cipher, $tier, $free, $fresh_identity ) {
   global $wpdb;
   $auth = YOGB_BM_Registrar::auth_recovery_state();
   if (! ( $free ? self::free_state_valid( $state ) : self::pending_valid( $state ) ) || (int)$candidate['eligibility_expires_at']<=time() || ( ! $free && ! hash_equals( $state['artifact'], self::artifact() ) ) || $auth['authority_token'] !== $state['authority_token'] || self::state() !== $state || self::credential_base() !== $state['base'] ) { return [ 'error' => 'reconnect_authority_changed' ]; }
   // The options table must support rollback, and reconnect never starts a nested transaction.
   $engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $wpdb->options ) );
   if ( 'InnoDB' !== $engine || ! YOGB_BM_Outbox::reconnect_schema_ready() ) { return [ 'error' => 'reconnect_schema_not_ready' ]; }
   if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ) || false === $wpdb->query( 'START TRANSACTION' ) ) { return [ 'error' => 'reconnect_storage_unavailable' ]; }
   try {
    $names = [ YOGB_BM_Registrar::OPT_API_KEY, YOGB_BM_Registrar::OPT_API_SECRET, YOGB_BM_Registrar::OPT_REPORTER_ID, YOGB_BM_Registrar::OPT_AUTH_RECOVERY, self::OPTION, 'home', 'siteurl' ];
    foreach ( $names as $name ) { $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", $name ) ); }
    if (! ( $free ? self::free_state_valid( $state ) : self::pending_valid( $state ) ) || (int)$candidate['eligibility_expires_at']<=time() || ( ! $free && ! hash_equals( $state['artifact'], self::artifact() ) ) || self::credential_base() !== $state['base'] || self::state() !== $state ) { throw new RuntimeException(); }
    $archive = YOGB_BM_Recovery_Store::snapshot();
    if ( $fresh_identity ) {
     // These values belong to the previous reporter generation. The verified
     // projection below starts at the new reporter's control version.
     $keep = [ YOGB_BM_Registrar::OPT_API_KEY, YOGB_BM_Registrar::OPT_API_SECRET, YOGB_BM_Registrar::OPT_REPORTER_ID, YOGB_BM_Registrar::OPT_AUTH_RECOVERY ];
     foreach ( array_diff( YOGB_BM_Recovery_Store::names(), $keep ) as $name ) {
      if ( false === $wpdb->delete( $wpdb->options, [ 'option_name' => 'yogb_successor_v2_' . $name ] ) ) { throw new RuntimeException(); }
     }
     foreach ( [ 'yogb_bm_subscription_key_last4', 'yogb_bm_subscription_id' ] as $name ) {
      if ( false === $wpdb->delete( $wpdb->options, [ 'option_name' => $name ] ) ) { throw new RuntimeException(); }
      wp_cache_delete( $name, 'options' );
     }
    }
    foreach ( [ YOGB_BM_Registrar::OPT_API_KEY => $candidate['api_key'], YOGB_BM_Registrar::OPT_API_SECRET => $cipher, YOGB_BM_Registrar::OPT_REPORTER_ID => (string) $candidate['reporter_id'] ] as $name => $value ) {
     $name = 'yogb_successor_v2_' . $name;
     $ok = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options}(option_name,option_value,autoload) VALUES(%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='no'", $name, $value ) );
     if ( false === $ok || self::raw( $name ) !== (string) $value ) { throw new RuntimeException(); }
    }
    $marker = [ 'version' => 2, 'contract' => YOGB_BM_Recovery_Store::CONTRACT, 'reporter' => (int) $candidate['reporter_id'], 'server_epoch' => $candidate['recovery_epoch'], 'attempt' => $state['attempt'], 'verified_at' => time(), 'archive' => $archive ?? ( maybe_unserialize( YOGB_BM_Recovery_Store::raw( YOGB_BM_Recovery_Store::MARKER ) )['archive'] ?? [] ) ];
    $raw_marker = maybe_serialize( $marker );
    if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options}(option_name,option_value,autoload) VALUES(%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)", YOGB_BM_Recovery_Store::MARKER, $raw_marker ) ) || $raw_marker !== YOGB_BM_Recovery_Store::raw( YOGB_BM_Recovery_Store::MARKER ) ) { throw new RuntimeException(); }
    self::cache_clear();
    $auth = YOGB_BM_Registrar::auth_recovery_state();
    if ( ! hash_equals( (string) $candidate['api_secret'], YOGB_BM_Secret_Store::decrypt_from_storage( (string) self::raw( YOGB_BM_Recovery_Store::option_name( YOGB_BM_Registrar::OPT_API_SECRET ) ) ) ) ) { throw new RuntimeException(); }
    $auth['state'] = 'recovering'; $auth['source'] = 'reconnect_authenticated'; $auth['expected_reporter_id'] = (int) $candidate['reporter_id'];
    $auth['credential_fingerprint'] = YOGB_BM_Registrar::credential_fingerprint( $candidate['api_key'], $candidate['api_secret'] );
    if ( ! YOGB_BM_Registrar::reconnect_write_state( $auth ) ) { throw new RuntimeException(); }
    $snapshot = YOGB_BM_Registrar::committed_credential_snapshot( true );
    $applied = YOGB_BM_Tier_Webhook::apply_tier_payload( $tier, [ 'source' => 'pull', 'bind_verified_auth_control' => true, 'credential_snapshot' => $snapshot, 'credential_fingerprint' => $snapshot['credential_fingerprint'] ?? '' ] );
    if ( empty( $applied['ok'] ) || 'stale_version_ignored' === ( $applied['status'] ?? '' ) || 'healthy' !== YOGB_BM_Registrar::auth_recovery_state()['state'] ) { throw new RuntimeException(); }
    $connected = [ 'status' => 'connected', 'reporter' => (int) $candidate['reporter_id'], 'verified_at' => time(), 'inventory_cursor' => 0, 'inventory_limit' => YOGB_BM_Outbox::inventory_limit(), 'eligibility_expires_at' => (int) $candidate['eligibility_expires_at'] ];
    if ( $free ) {
     $connected['mode'] = self::FREE_MODE;
     $connected['outcome'] = $candidate['outcome'];
    }
    update_option( self::OPTION, $connected, false ); self::cache_clear();
    if ( self::state() !== $connected || false === $wpdb->query( 'COMMIT' ) ) { throw new RuntimeException(); }
    delete_transient( YOGB_BM_Registrar::TRANSIENT_PREFIX . $state['challenge'] );
    self::inventory();
    YOGB_BM_Outbox::resume_after_auth();
    return [ 'status' => $free ? 'free_' . $candidate['outcome'] : 'connected' ];
   } catch ( Throwable $error ) {
    try { $wpdb->query( 'ROLLBACK' ); } catch ( Throwable $ignored ) {}
    self::cache_clear();
    return [ 'error' => 'reconnect_commit_failed' ];
   }
  } );
  unset( $candidate );
  return is_array( $result ) ? $result : [ 'error' => 'reconnect_storage_unavailable' ];
 }
 public static function inventory(): void {
  YOGB_BM_Reconnect_Guard::run( null, static function() {
   $state = self::state();
   if ( 'connected' !== ( $state['status'] ?? '' ) ) { return; }
   $cursor = (int) ( $state['inventory_cursor'] ?? 0 ); $limit = (int) ( $state['inventory_limit'] ?? 0 );
   if ( $cursor >= $limit ) { return; }
   $next = YOGB_BM_Outbox::inventory_batch( $cursor, $limit );
   $state['inventory_cursor'] = $next;
   update_option( self::OPTION, $state, false ); self::cache_clear();
   if ( $next < $limit && ! wp_next_scheduled( 'yogb_bm_reconnect_inventory' ) ) {
    wp_schedule_single_event( time() + 10, 'yogb_bm_reconnect_inventory' );
   }
  } );
 }

 public static function safe_shop_url(string $url,string $id): bool {
  return (bool)preg_match('/^[a-f0-9-]{36}$/D',$id) && $url==='https://yoohw.com/my-account/?yogb_owner_challenge='.$id;
 }
 private static function owner_capable(): bool {
  $s=YOGB_BM_Report_V2::capability_state();
  return !empty($s['fresh']) && in_array('verified_owner_recovery_v1',$s['capabilities'],true);
 }
 public static function handle_owner(): void {
  if ('POST'!==($_SERVER['REQUEST_METHOD']??'') || !current_user_can('manage_options')) wp_die(esc_html__('Not authorized.','wc-blacklist-manager'), '', ['response'=>403]);
  check_admin_referer('yogb_owner_binding','yogb_owner_binding_nonce');
  if (!self::owner_capable() || !YOGB_BM_Registrar::authenticated_requests_allowed() || '1'!==(string)($_POST['yogb_owner_confirm']??'')) wp_die(esc_html__('A healthy supported connection and explicit confirmation are required.','wc-blacklist-manager'), '', ['response'=>409]);
  $op='revoke'===(string)($_POST['yogb_owner_operation']??'')?'revoke':'start';
  $payload='start'===$op?['activation_key'=>sanitize_text_field(wp_unslash($_POST['yogb_owner_key']??''))]:[];
  $reply=YOGB_BM_Report::post_json_signed(YOGB_BM_Report::REST_ROUTE.'/client/owner-binding/'.$op,$payload);
  $body=json_decode((string)($reply['body']??''),true);
  $feedback=['status'=>'failed'];
  if (!empty($reply['ok']) && is_array($body) && 1===($body['owner_recovery_version']??0)) {
   if ('start'===$op && self::safe_shop_url((string)($body['confirmation_url']??''),(string)($body['challenge_id']??'')) && (int)($body['expires_at']??0)>time() && (int)$body['expires_at']<=time()+600) $feedback=['status'=>'pending','challenge'=>$body['challenge_id'],'url'=>$body['confirmation_url'],'expires_at'=>$body['expires_at']];
   elseif ('revoke'===$op && 'revoked'===($body['status']??'')) $feedback=['status'=>'revoked'];
  }
  set_transient('yogb_owner_feedback_'.get_current_user_id(),$feedback,600);
  if (class_exists('YOGB_BM_Tier_Sync')) YOGB_BM_Tier_Sync::request_refresh();
  wp_safe_redirect(admin_url('admin.php?page=wc-blacklist-manager-settings#global_blacklist'));exit;
 }
 private static function render_owner(): void {
  if (!self::owner_capable()) return;
  echo '<details class="yogb-gbl-activation"><summary>'.esc_html__('Verified account recovery','wc-blacklist-manager').'</summary><p>'.esc_html__('Link this healthy connection to the YoOhw account owning the exact subscription key. Revocation prevents account recovery; ownership cannot be transferred here.','wc-blacklist-manager').'</p>';
  $status=get_option('yogb_bm_owner_binding',[]);
  echo '<p>'.esc_html__('Owner binding status:','wc-blacklist-manager').' '.esc_html((string)($status['status']??'unknown')).'</p>';
  $feedback=get_transient('yogb_owner_feedback_'.get_current_user_id());
  if (is_array($feedback)) {
   if ('pending'===($feedback['status']??'') && (int)$feedback['expires_at']>time() && self::safe_shop_url($feedback['url'],$feedback['challenge'])) echo '<p><a class="button" target="_blank" rel="noopener noreferrer" href="'.esc_url($feedback['url']).'">'.esc_html__('Confirm this site in your YoOhw account','wc-blacklist-manager').'</a></p>';
   else echo '<p role="status">'.esc_html('revoked'===($feedback['status']??'')?__('Account recovery revoked.','wc-blacklist-manager'):__('The request could not be completed. Refresh the signed connection status and try again.','wc-blacklist-manager')).'</p>';
  }
  wp_nonce_field('yogb_owner_binding','yogb_owner_binding_nonce');
  echo '<p><label>'.esc_html__('Exact Global subscription activation key','wc-blacklist-manager').' <input type="password" name="yogb_owner_key" autocomplete="off"></label></p><p><label class="yogb-gbl-reconnect__confirm"><input type="checkbox" name="yogb_owner_confirm" value="1"><span> '.esc_html__('I explicitly authorize the selected owner binding action for this site.','wc-blacklist-manager').'</span></label></p><select name="yogb_owner_operation"><option value="start">'.esc_html__('Link owner account','wc-blacklist-manager').'</option><option value="revoke">'.esc_html__('Revoke account recovery','wc-blacklist-manager').'</option></select> <button type="submit" class="button" name="action" value="yogb_owner_binding" formmethod="post" formaction="'.esc_url(admin_url('admin-post.php')).'">'.esc_html__('Continue','wc-blacklist-manager').'</button></details>';
 }
 private static function can_reconnect_free(): bool {
  $state = self::state();
  if ( self::FREE_MODE === ( $state['mode'] ?? '' ) && 'free_pending' === ( $state['status'] ?? '' ) && self::free_state_valid( $state ) ) {
   return true;
  }
  return ! self::local_paid_plan() && ! in_array( self::presentation_state(), [ 'waiting', 'pending' ], true );
 }
 private static function local_paid_plan(): bool {
  $plan = YOGB_BM_Tier_Webhook::plan_summary();
  $paid = [ 'basic', 'pro', 'enterprise' ];
  return in_array( strtolower( (string) get_option( 'yogb_bm_tier', 'free' ) ), $paid, true )
   || ( ! empty( $plan['active_entitlements'] ) && in_array( $plan['tier'] ?? '', $paid, true ) );
 }
 private static function advanced_paid_recovery( array $state ): bool {
  return self::local_paid_plan() || in_array( $state['branch'] ?? '', [ 'account', 'manual_support' ], true )
   || 1 === ( $state['owner_recovery_version'] ?? 0 ) || 'owner_required' === ( $state['status'] ?? '' );
 }
 /** Ordinary registration cannot retire the authority of a live private receipt. */
 public static function free_registration_pending(): bool {
  $state = self::state();
  return 'free_pending' === ( $state['status'] ?? '' ) && self::free_state_valid( $state );
 }
 private static function free_state_valid( array $state ): bool {
  return self::FREE_MODE === ( $state['mode'] ?? '' )
   && in_array( $state['status'] ?? '', [ 'free_starting', 'free_pending' ], true )
   && (int) ( $state['expires_at'] ?? 0 ) > time()
   && (int) $state['expires_at'] <= time() + ( 'free_pending' === $state['status'] ? 4200 : 600 )
   && ( $state['site_url'] ?? '' ) === rtrim( home_url(), '/' )
   && ! empty( $state['private'] ) && ! empty( $state['base'] ) && ! empty( $state['authority_token'] )
   && ( 'free_starting' === $state['status'] || preg_match( '/^[a-f0-9-]{36}$/D', $state['challenge'] ?? '' ) );
 }
 private static function begin_free(): array {
  return (array) YOGB_BM_Reconnect_Guard::run( null, static function () {
   global $wpdb;
   $state = self::state();
   if ( self::free_state_valid( $state ) ) { return $state; }
   if ( ! self::can_reconnect_free() ) { return [ 'error' => 'free_reconnect_unavailable' ]; }
   if ( ! YOGB_BM_Recovery_Store::prepare_schema() ) { return [ 'error' => 'reconnect_schema_not_ready' ]; }
   if ( ! YOGB_BM_Recovery_Store::can_snapshot() ) { return [ 'error' => 'free_reconnect_queue_limit' ]; }
   $auth = YOGB_BM_Registrar::auth_recovery_state();
   if ( ! empty( $auth['credential_commit'] ) && (int) $auth['credential_commit']['expires_at'] > time() ) {
    return [ 'error' => 'credential_commit_in_progress' ];
   }
   $site_url = rtrim( home_url(), '/' );
   if ( 'https' !== wp_parse_url( $site_url, PHP_URL_SCHEME ) ) { return [ 'error' => 'https_required' ]; }
   $private = YOGB_BM_Secret_Store::encrypt_strict( bin2hex( random_bytes( 32 ) ) );
   if ( '' === $private ) { return [ 'error' => 'reconnect_encryption_unavailable' ]; }
   $state = [
    'mode' => self::FREE_MODE, 'status' => 'free_starting', 'attempt' => wp_generate_uuid4(),
    'site_url' => $site_url, 'private' => $private, 'expires_at' => time() + 600,
    'reporter' => (int) self::raw( YOGB_BM_Recovery_Store::option_name( YOGB_BM_Registrar::OPT_REPORTER_ID ) ),
    'base' => self::credential_base(), 'authority_token' => $auth['authority_token'],
   ];
   update_option( self::OPTION, $state, false );
   return self::state() === $state ? $state : [ 'error' => 'reconnect_state_readback_failed' ];
  } );
 }
 private static function store_free_challenge( array $state, array $reply ): array {
  return (array) YOGB_BM_Reconnect_Guard::run( null, static function () use ( $state, $reply ) {
   global $wpdb;
   $auth = YOGB_BM_Registrar::auth_recovery_state();
   if ( self::state() !== $state || self::credential_base() !== $state['base'] || $auth['authority_token'] !== $state['authority_token']
    || ! self::free_state_valid( $state ) ) {
    return [ 'error' => 'reconnect_authority_changed' ];
   }
   // Avoid a remote switch when the existing bounded history snapshot
   // cannot be retained. Review it again atomically before local publication.
   if ( ! YOGB_BM_Recovery_Store::can_snapshot() ) { return [ 'error' => 'free_reconnect_queue_limit' ]; }
   $state['status'] = 'free_pending';
   $state['challenge'] = $reply['challenge_id'];
   $state['verify_count'] = 202 === $reply['http_code'] ? 1 : 0;
   $state['expires_at'] = min( $state['expires_at'] + 3600, $reply['expires_at'] + ( 201 === $reply['http_code'] ? 3600 : 0 ) );
   $state['prior_auth_state'] = $auth['state'];
   $state['prior_healthy'] = YOGB_BM_Registrar::authenticated_requests_allowed();
   $auth['state'] = 'manual_intervention';
   $auth['source'] = 'free_reconnect_pending';
   $auth['next_attempt_at'] = 0;
   unset( $auth['credential_commit'] );
   if ( false === $wpdb->query( 'START TRANSACTION' ) ) { return [ 'error' => 'reconnect_storage_unavailable' ]; }
   try {
    if ( ! YOGB_BM_Registrar::reconnect_write_state( $auth ) ) { throw new RuntimeException(); }
    $state['authority_token'] = YOGB_BM_Registrar::auth_recovery_state()['authority_token'];
    update_option( self::OPTION, $state, false );
    if ( self::state() !== $state || false === $wpdb->query( 'COMMIT' ) ) { throw new RuntimeException(); }
   } catch ( Throwable $error ) {
    $wpdb->query( 'ROLLBACK' );
    self::cache_clear();
    return [ 'error' => 'reconnect_state_conflict' ];
   }
   YOGB_BM_Outbox::pause_for_auth();
   return $state;
  } );
 }
 private static function reconnect_free(): array {
  $state = self::begin_free();
  if ( ! empty( $state['error'] ) ) { return $state; }
  $nonce = YOGB_BM_Secret_Store::decrypt_from_storage( $state['private'] );
  if ( ! preg_match( '/^[a-f0-9]{64}$/D', $nonce ) ) { return [ 'error' => 'reconnect_attempt_unreadable' ]; }
  $payload = [ 'mode' => self::FREE_MODE, 'reconnect_version' => self::FREE_VERSION, 'requester_nonce' => $nonce ];
  // Repeating start with this requester recovers the pending challenge.
  // A pending local verification must instead redeem its exact receipt.
  if ( 'free_starting' === $state['status'] ) {
   $reply = self::request( '/public/v1/register/start', $payload + [
    'site_url' => $state['site_url'],
    'site_domain' => strtolower( (string) wp_parse_url( $state['site_url'], PHP_URL_HOST ) ),
   ] );
   if ( ! in_array( $reply['http_code'] ?? 0, [ 201, 202 ], true ) || ! preg_match( '/^[a-f0-9-]{36}$/D', (string) ( $reply['challenge_id'] ?? '' ) )
    || ( 201 === $reply['http_code'] && ! preg_match( '/^[a-f0-9]{64}$/D', (string) ( $reply['challenge_token'] ?? '' ) ) )
    || ! is_int( $reply['expires_at'] ?? null ) || $reply['expires_at'] <= time()
    || $reply['expires_at'] > time() + ( 201 === $reply['http_code'] ? 630 : 3630 ) ) {
    return [ 'error' => sanitize_key( $reply['error'] ?? 'reconnect_start_failed' ) ];
   }
   if ( 201 === $reply['http_code'] ) {
    set_transient( YOGB_BM_Registrar::TRANSIENT_PREFIX . $reply['challenge_id'], $reply['challenge_token'], $reply['expires_at'] - time() );
   }
   $state = self::store_free_challenge( $state, $reply );
   if ( ! empty( $state['error'] ) ) { return $state; }
  }
  $state = self::claim_free_verify( $state );
  if ( ! empty( $state['error'] ) ) { return $state; }
  try {
   return self::verify_free( $state, $payload );
  } finally {
   YOGB_BM_Reconnect_Guard::run( null, static function () use ( $state ) {
    $current = self::state();
    if ( 'free_pending' === ( $current['status'] ?? '' ) && ( $current['verify_lease'] ?? '' ) === $state['verify_lease'] ) {
     $current['verify_until'] = 0;
     update_option( self::OPTION, $current, false );
    }
   } );
  }
 }
 private static function claim_free_verify( array $state ): array {
  return (array) YOGB_BM_Reconnect_Guard::run( null, static function () use ( $state ) {
   $auth = YOGB_BM_Registrar::auth_recovery_state();
   if ( ! self::free_state_valid( $state ) || self::state() !== $state || self::credential_base() !== $state['base']
    || $auth['authority_token'] !== $state['authority_token']
    || ( ! isset( $state['confirmed_denial'] ) && ! YOGB_BM_Recovery_Store::can_snapshot() ) ) {
    return [ 'error' => 'free_reconnect_local_state_changed' ];
   }
   if ( (int) ( $state['verify_until'] ?? 0 ) > time() ) { return [ 'error' => 'reconnect_busy' ]; }
   // Record the send before HTTP. Without a terminal acknowledgment only
   // a first, exclusive attempt can establish that no other verify was sent.
   $state['verify_count'] = min( 2, 1 + (int) ( $state['verify_count'] ?? 0 ) );
   $state['verify_until'] = time() + 60;
   $state['verify_lease'] = wp_generate_uuid4();
   update_option( self::OPTION, $state, false );
   return self::state() === $state ? $state : [ 'error' => 'reconnect_state_conflict' ];
  } );
 }
 private static function verify_free( array $state, array $payload ): array {
  if ( isset( $state['confirmed_denial'] ) ) {
   self::restore_after_free_denial( $state );
   return [ 'error' => $state['confirmed_denial'] ];
  }
  $payload['challenge_id'] = $state['challenge'];
  $payload['terminal_denials'] = true;
  $candidate = self::retained_snapshot( $state ) ? self::retained_verify( $state, $payload ) : self::request( '/public/v1/register/verify', $payload );
  $pre_write_response = true === ( $candidate['unsupported_mode'] ?? false )
   || ( 503 === ( $candidate['http_code'] ?? 0 ) && 'free_reconnect_paused' === ( $candidate['error'] ?? '' ) );
  $closed = true === ( $candidate['attempt_closed'] ?? false );
  if ( 'paid_recovery_required' === ( $candidate['error'] ?? '' ) && ( ! $closed || 409 !== ( $candidate['http_code'] ?? 0 ) ) ) {
   return [ 'error' => 'reconnect_verification_failed' ];
  }
  if ( $closed || ( 1 === $state['verify_count'] && $pre_write_response ) ) {
   $error = sanitize_key( $candidate['error'] ?? 'reconnect_verification_failed' );
   // Preserve the denial before any network or local commit retry.
   $denied = YOGB_BM_Reconnect_Guard::run( null, static function () use ( $state, $error ) {
    if ( self::state() !== $state || $state['verify_until'] <= time() ) { return []; }
    $state['confirmed_denial'] = $error;
    update_option( self::OPTION, $state, false );
    return self::state() === $state ? $state : [];
   } );
   if ( isset( $denied['confirmed_denial'] ) ) { self::restore_after_free_denial( $denied ); }
   return [ 'error' => $error ];
  }
  if ( 200 !== ( $candidate['http_code'] ?? 0 ) || ! in_array( $candidate['outcome'] ?? '', [ 'retained', 'new' ], true )
   || ! is_int( $candidate['reporter_id'] ?? null ) || $candidate['reporter_id'] <= 0
   || $state['challenge'] !== ( $candidate['recovery_epoch'] ?? '' ) || $state['site_url'] !== ( $candidate['site_url'] ?? '' )
   || ! is_int( $candidate['expires_at'] ?? null ) || $candidate['expires_at'] <= time()
   || ! is_string( $candidate['api_key'] ?? null ) || '' === $candidate['api_key'] || ! is_string( $candidate['api_secret'] ?? null ) || '' === $candidate['api_secret'] ) {
   return [ 'error' => sanitize_key( $candidate['error'] ?? 'reconnect_verification_failed' ) ];
  }
  $candidate['eligibility_expires_at'] = min( $state['expires_at'], $candidate['expires_at'] );
  return self::persist( $state, $candidate );
 }
 private static function restore_after_free_denial( array $state ): void {
  $was_healthy = true === ( $state['prior_healthy'] ?? false );
  $old = [];
  if ( $was_healthy ) {
   $old = self::retained_snapshot( $state );
   if ( empty( $old['secret'] ) || ! self::tier_proof( [
    'api_key' => $old['api_key'], 'api_secret' => $old['secret'], 'recovery_epoch' => $old['epoch'], 'reporter_id' => $state['reporter'],
   ] ) ) {
    if ( 'paid_recovery_required' !== $state['confirmed_denial'] ) { return; }
    // The server closed this attempt before changing the reporter. An old
    // tuple that cannot authenticate must stay paused while the key is used.
    $was_healthy = false;
   }
  }
  YOGB_BM_Reconnect_Guard::run( null, static function () use ( $state, $was_healthy, $old ) {
   global $wpdb;
   $auth = YOGB_BM_Registrar::auth_recovery_state();
   if ( self::state() !== $state || self::credential_base() !== $state['base'] || $auth['authority_token'] !== $state['authority_token']
    || $state['verify_until'] <= time() || ! empty( $auth['credential_commit'] ) || 'free_reconnect_pending' !== $auth['source']
    || ( $was_healthy && $old !== self::retained_snapshot( $state ) ) ) {
    return;
   }
   $auth['state'] = $was_healthy ? 'healthy' : ( 'suspended' === ( $state['prior_auth_state'] ?? '' ) ? 'suspended' : 'manual_intervention' );
   $auth['source'] = $was_healthy ? 'free_reconnect_baseline_verified' : 'free_reconnect_denied';
   if ( $was_healthy ) {
    $auth['expected_reporter_id'] = $state['reporter'];
    $auth['credential_fingerprint'] = YOGB_BM_Registrar::credential_fingerprint( $old['api_key'], $old['secret'] );
    $auth['failures'] = 0;
   }
   if ( false === $wpdb->query( 'START TRANSACTION' ) ) { return; }
   try {
    if ( ! YOGB_BM_Registrar::reconnect_write_state( $auth ) ) { throw new RuntimeException(); }
    $closed = [ 'status' => 'free_rejected', 'reporter' => $state['reporter'] ];
    if ( 'paid_recovery_required' === $state['confirmed_denial'] ) {
     $closed['paid_recovery_required'] = true;
    }
    update_option( self::OPTION, $closed, false );
    if ( self::state() !== $closed || false === $wpdb->query( 'COMMIT' ) ) { throw new RuntimeException(); }
   } catch ( Throwable $error ) {
    $wpdb->query( 'ROLLBACK' );
    self::cache_clear();
    return;
   }
   delete_transient( YOGB_BM_Registrar::TRANSIENT_PREFIX . $state['challenge'] );
   if ( $was_healthy ) {
    YOGB_BM_Outbox::resume_after_auth();
   }
  } );
 }
 public static function handle_free(): void {
  if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ) {
   wp_die( esc_html__( 'Not authorized.', 'wc-blacklist-manager' ), '', [ 'response' => 403 ] );
  }
  check_admin_referer( 'yogb_reconnect_free', 'yogb_reconnect_free_nonce' );
  $result = self::can_reconnect_free() ? self::reconnect_free() : [ 'error' => 'free_reconnect_unavailable' ];
  set_transient( 'yogb_free_reconnect_feedback_' . get_current_user_id(), $result['error'] ?? $result['status'] ?? 'free_reconnect_unavailable', 120 );
  wp_safe_redirect( admin_url( 'admin.php?page=wc-blacklist-manager-settings#global_blacklist' ) );
  exit;
 }
 private static function render_free_feedback(): void {
  $state = self::state();
  $feedback = get_transient( 'yogb_free_reconnect_feedback_' . get_current_user_id() );
  if ( $feedback ) { delete_transient( 'yogb_free_reconnect_feedback_' . get_current_user_id() ); }
  if ( 'connected' === ( $state['status'] ?? '' ) && self::FREE_MODE === ( $state['mode'] ?? '' ) && YOGB_BM_Registrar::authenticated_requests_allowed() ) {
   if ( ! $feedback || in_array( $feedback, [ 'free_retained', 'free_new' ], true ) ) {
    $message = 'retained' === $state['outcome']
     ? __( 'Connected using the existing Global Site ID %d.', 'wc-blacklist-manager' )
     : __( 'Connected with a new Global Site ID %d. Earlier queued work is retained separately.', 'wc-blacklist-manager' );
    echo '<p class="yogb-gbl-reconnect-feedback" role="status">' . esc_html( sprintf( $message, $state['reporter'] ) ) . '</p>';
    return;
   }
  }
  if ( ! $feedback && ! empty( $state['paid_recovery_required'] ) ) { $feedback = 'paid_recovery_required'; }
  if ( ! $feedback ) { return; }
  $messages = [
   'connection_blocked' => __( 'Global Blacklist has blocked this domain from connecting. Try again later.', 'wc-blacklist-manager' ),
   'domain_mapping_conflict' => __( 'Global Blacklist could not verify the connection for this domain. Check the WordPress site URL and try again.', 'wc-blacklist-manager' ),
   'challenge_expired' => __( 'HTTPS verification expired. Select Connect Global Blacklist to start again.', 'wc-blacklist-manager' ),
   'reconnect_authority_changed' => __( 'The Global Blacklist connection changed during verification. Wait for this attempt to expire before starting another.', 'wc-blacklist-manager' ),
   'proof_fetch_failed' => __( 'Global Blacklist could not reach the HTTPS verification endpoint. Make sure this site’s WordPress REST API is publicly reachable over HTTPS, then try again.', 'wc-blacklist-manager' ),
   'proof_mismatch' => __( 'This site returned a different HTTPS verification token. Exclude the verification endpoint from caching, then try again.', 'wc-blacklist-manager' ),
   'domain_mismatch' => __( 'The site URL does not match the domain to reconnect. Check your WordPress site URL, then try again.', 'wc-blacklist-manager' ),
   'https_required' => __( 'Set your WordPress site URL to HTTPS, then try connecting again.', 'wc-blacklist-manager' ),
   'non_production_domain' => __( 'Use your live WordPress site’s public HTTPS URL, then try again.', 'wc-blacklist-manager' ),
   'paid_recovery_required' => __( 'This site has a paid Global Blacklist connection. Use an active subscription key already linked to the site to reconnect.', 'wc-blacklist-manager' ),
   'free_reconnect_unsupported' => __( 'This server does not support the current Global Blacklist connection method yet. Try again later.', 'wc-blacklist-manager' ),
   'free_reconnect_queue_limit' => __( 'This site cannot safely retain its earlier delivery queue while connecting.', 'wc-blacklist-manager' ),
   'free_reconnect_paused' => __( 'The Global Blacklist server has temporarily paused connections. Try again later.', 'wc-blacklist-manager' ),
   'reconnect_busy' => __( 'Another connection request is in progress. Try again shortly.', 'wc-blacklist-manager' ),
   'reconnect_transport_failed' => __( 'This site could not reach the Global Blacklist server. Try again.', 'wc-blacklist-manager' ),
   'reconnect_commit_failed' => __( 'The connection could not be saved. Try again to finish the same attempt.', 'wc-blacklist-manager' ),
   'reconnect_admission_denied' => __( 'Global Blacklist has limited reconnect attempts for this domain. Try again later.', 'wc-blacklist-manager' ),
   'rate_limited' => __( 'Global Blacklist has limited reconnect attempts. Try again later.', 'wc-blacklist-manager' ),
  ];
  echo '<p class="yogb-gbl-reconnect-feedback" role="status">' . esc_html( $messages[ $feedback ] ?? __( 'Could not connect to Global Blacklist. Try again.', 'wc-blacklist-manager' ) ) . '</p>';
 }
 private static function render_connection_action( bool $pending ): void {
  $label = $pending ? __( 'Continue connecting', 'wc-blacklist-manager' ) : __( 'Connect Global Blacklist', 'wc-blacklist-manager' );
  wp_nonce_field( 'yogb_reconnect_free', 'yogb_reconnect_free_nonce' );
  echo '<div class="yogb-gbl-actions"><button type="submit" class="button button-primary" name="action" value="yogb_reconnect_free" formmethod="post" formaction="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . esc_html( $label ) . '</button></div>';
 }
 public static function handle(): void {
  if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Not authorized.', 'wc-blacklist-manager' ), '', [ 'response' => 403 ] ); }
  check_admin_referer( 'yogb_reconnect', 'yogb_reconnect_nonce' );
  if ( '1' !== (string) ( $_POST['yogb_reconnect_confirm'] ?? '' ) ) { wp_die( esc_html__( 'Please confirm reconnect.', 'wc-blacklist-manager' ), '', [ 'response' => 422 ] ); }
  $state = self::state();
  if ( 'free_pending' === ( $state['status'] ?? '' ) && self::free_state_valid( $state ) ) {
   wp_die( esc_html__( 'A Global Blacklist connection attempt is already pending.', 'wc-blacklist-manager' ), '', [ 'response' => 409 ] );
  }
  if ( YOGB_BM_Registrar::authenticated_requests_allowed() && ! in_array( $state['status'] ?? '', [ 'pending', 'owner_required' ], true ) ) { wp_die( esc_html__( 'This connection is already active.', 'wc-blacklist-manager' ), '', [ 'response' => 409 ] ); }
  $pending = in_array( $state['status'] ?? '', [ 'pending', 'owner_required' ], true ) && (int) ( $state['expires_at'] ?? 0 ) > time();
  $activation = sanitize_text_field( wp_unslash( $_POST['yogb_reconnect_activation_key'] ?? '' ) );
  $advanced = self::advanced_paid_recovery( $state );
  if ( $pending ) {
   $result = self::verify();
  } elseif ( ! $advanced && '' === $activation ) {
   $result = [ 'error' => 'subscription_key_required' ];
  } else {
   $result = self::begin( $activation, $advanced && '1' === (string) ( $_POST['yogb_owner_recovery'] ?? '' ) );
  }
  set_transient( 'yogb_reconnect_feedback_' . get_current_user_id(), isset( $result['error'] ) ? $result['error'] : ( $result['status'] ?? 'reconnect_failed' ), 60 );
  wp_safe_redirect( admin_url( 'admin.php?page=wc-blacklist-manager-settings#global_blacklist' ) ); exit;
 }
 /** Read-only presentation classification; never grants transport or recovery authority. */
 public static function presentation_state(): string {
  $state = self::state();
  if ( in_array( $state['status'] ?? '', [ 'pending', 'owner_required' ], true ) && (int) ( $state['expires_at'] ?? 0 ) > time() ) return 'pending';
  if ( YOGB_BM_Registrar::authenticated_requests_allowed() ) return 'connected';
  $auth = YOGB_BM_Registrar::auth_recovery_state();
  if ( in_array( $auth['state'] ?? '', [ 'recovering', 're_registering' ], true ) || (int) ( $auth['credential_commit']['expires_at'] ?? 0 ) > time() ) return 'waiting';
  $historical = (int) ( $auth['expected_reporter_id'] ?? 0 ) > 0 || (int) ( $state['reporter'] ?? 0 ) > 0 || YOGB_BM_Recovery_Store::valid();
  // Read retained storage so an unreadable encrypted secret does not erase reporter history.
  $retained = [];
  foreach ( [ 'yogb_bm_reporter_id', 'yogb_bm_api_key', 'yogb_bm_api_secret' ] as $name ) $retained[] = self::raw( YOGB_BM_Recovery_Store::option_name( $name ) );
  $historical = $historical || ( (int) $retained[0] > 0 && '' !== (string) $retained[1] && '' !== (string) $retained[2] );
  return $historical ? 'reconnect' : 'registration';
 }
 /** Display must not initialize or repair the delivery schema. */
 private static function retained_queue_count_for_display(): int {
  global $wpdb;
  $table = YOGB_BM_Recovery_Store::active() ? YOGB_BM_Recovery_Store::queue() : YOGB_BM_Recovery_Store::legacy_table();
  $has_status = $wpdb->get_var( $wpdb->prepare(
   "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME='status'", $table
  ) );
  if ( '' !== $wpdb->last_error || 1 !== (int) $has_status ) return 0;
  $count = $wpdb->get_var( "SELECT COUNT(*) FROM `" . str_replace( '`', '``', $table ) . "` WHERE status='quarantined'" );
  return '' === $wpdb->last_error ? max( 0, (int) $count ) : 0;
 }
 public static function render(): void {
  if ( ! current_user_can( 'manage_options' ) ) { return; }
  $state = self::state();
  $view = self::presentation_state();
  $feedback = get_transient( 'yogb_reconnect_feedback_' . get_current_user_id() );
  self::render_free_feedback();
  $free_pending = self::free_registration_pending();
  $show_connection_action = $free_pending || ( 'connected' !== $view && self::can_reconnect_free() );
  if ( $show_connection_action ) { self::render_connection_action( $free_pending ); }
  if ( $free_pending ) { return; }
  if ( 'connected' === $view ) {
   self::render_owner();
   if ( 'connected' === $feedback ) echo '<p role="status">'.esc_html__('The existing connection has been authenticated. Activate your subscription separately using Activate a subscription above.','wc-blacklist-manager').'</p>';
   elseif ( is_string( $feedback ) && '' !== $feedback ) echo '<p role="status">'.esc_html__('The last recovery request could not be completed; the current connection is authenticated. Review Diagnostics if needed.','wc-blacklist-manager').'</p>';
   if ( ( 'connected' === ( $state['status'] ?? '' ) && (int) ( $state['inventory_cursor'] ?? 0 ) < (int) ( $state['inventory_limit'] ?? 0 ) ) || self::retained_queue_count_for_display() > 0 ) {
    echo '<div class="yogb-gbl-inline-warning" role="status"><strong>'.esc_html__('Connected — historical queue needs attention','wc-blacklist-manager').'</strong><p>'.esc_html__('Older in-flight workers may still change orders after recovery. Review affected order status, notes and payment history; retained historical queue bytes are kept separately and unreadable records require support.','wc-blacklist-manager').'</p></div>';
   }
   return;
  }
  // A prior success notice is not proof that the current connection is usable.
  if ( 'connected' === $feedback ) $feedback = false;
  if ( 'waiting' === $view ) {
   if ( is_string( $feedback ) && '' !== $feedback ) echo '<p role="status">'.esc_html__('The last recovery request could not be completed. Review the current connection status before trying again; retained connection and queue data have not been discarded.','wc-blacklist-manager').'</p>';
   return;
  }
  $advanced = self::advanced_paid_recovery( $state );
  $labels = [
   'pending' => __( 'Reconnect pending', 'wc-blacklist-manager' ),
   'owner_required' => __( 'Manual Support verification required', 'wc-blacklist-manager' ),
   'connected' => __( 'Connection recovery required', 'wc-blacklist-manager' ),
   'expired' => __( 'Recovery attempt expired — start a new attempt', 'wc-blacklist-manager' ),
  ];
  if ( in_array( $state['status'] ?? '', [ 'pending', 'owner_required' ], true ) && (int) ( $state['expires_at'] ?? 0 ) <= time() ) { $state['status'] = 'expired'; }
  if (1===($state['owner_recovery_version']??0) && 'owner_required'===($state['status']??'')) $labels['owner_required']=__('YoOhw account confirmation required','wc-blacklist-manager');
  $status = $labels[ $state['status'] ?? '' ] ?? __( 'Connection recovery required', 'wc-blacklist-manager' );
  $pending = 'pending' === $view;
  $open = $pending || ! empty( $state['paid_recovery_required'] ) || 'expired' === ( $state['status'] ?? '' ) || ( is_string( $feedback ) && '' !== $feedback );
  echo '<details class="yogb-gbl-activation yogb-gbl-reconnect"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html( $advanced ? __( 'Subscription or Support recovery', 'wc-blacklist-manager' ) : __( 'Reconnect a paid subscription', 'wc-blacklist-manager' ) ) . '</summary><div class="yogb-gbl-activation__body">';
  if ( $advanced || $pending || 'expired' === ( $state['status'] ?? '' ) ) {
   echo '<div class="yogb-gbl-inline-warning" role="status"><strong>' . esc_html( $status ) . '</strong></div>';
  }
  if (1===($state['owner_recovery_version']??0) && (int)($state['expires_at']??0)>time() && self::safe_shop_url((string)($state['confirmation_url']??''),(string)($state['challenge']??''))) echo '<p><a class="button" target="_blank" rel="noopener noreferrer" href="'.esc_url($state['confirmation_url']).'">'.esc_html__('Confirm ownership in your YoOhw account','wc-blacklist-manager').'</a></p>';
  if ( ! empty( $state['reporter'] ) ) { echo '<p>' . esc_html__( 'Expected existing reporter ID:', 'wc-blacklist-manager' ) . ' <code>' . (int) $state['reporter'] . '</code></p>'; }
  if ( $advanced ) {
   echo '<p>' . esc_html__( 'Recovery requires verified upgrade eligibility and historical reporter ownership. Old encrypted queue data is retained and may need support.', 'wc-blacklist-manager' ) . '</p>';
  }
  if ( isset( $state['challenge'] ) ) { echo '<p>' . esc_html__( 'Recovery challenge reference:', 'wc-blacklist-manager' ) . ' ' . esc_html( $state['challenge'] ) . '</p>'; }
  if (isset($state['expires_at'])) echo '<p>'.esc_html__('This attempt expires at (UTC):','wc-blacklist-manager').' <strong>'.esc_html(gmdate('Y-m-d H:i:s',(int)$state['expires_at'])).'</strong></p>';
  if ($pending && 1===($state['legacy_owner_bootstrap_version']??0)) echo '<p>'.esc_html__('Initial account binding requires readable, currently valid retained reporter credentials. Support cannot replace this credential signature on the same attempt. If credentials are missing or unreadable, wait until the expiry shown above, then start a NEW manual Support attempt: leave the new unbound subscription key blank and leave verified account recovery unchecked. Keep all credentials and queue data. Give Support the NEW challenge reference and its actual expiry.','wc-blacklist-manager').'</p>';
  elseif ($pending && 0===($state['owner_recovery_version']??0) && 'owner_required'===($state['status']??'')) echo '<p>'.esc_html__('Give Support this manual challenge reference and the actual expiry shown above. A Support grant cannot extend this deadline.','wc-blacklist-manager').'</p>';
  if ( $pending && 0 === ( $state['owner_recovery_version'] ?? 0 ) && 'pending' === ( $state['status'] ?? '' ) ) echo '<p>'.esc_html__('This attempt uses the submitted bound subscription key. Complete the existing domain verification, then verify this connection.','wc-blacklist-manager').'</p>';
  wp_nonce_field( 'yogb_reconnect', 'yogb_reconnect_nonce' );
  if ( ! $pending ) {
   echo '<p id="yogb_reconnect_activation_help">' . sprintf(
    /* translators: %s: link to the YoOhw subscriptions page. */
    esc_html__( 'If you have a Global Blacklist subscription for this site, open it in %s. If it shows “Reconnect your site”, copy the activation key. You can use any active subscription key already linked to this site.', 'wc-blacklist-manager' ),
    '<a href="' . esc_url( 'https://yoohw.com/my-account/subscriptions/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'YoOhw My Account → Subscriptions', 'wc-blacklist-manager' ) . '</a>'
   ) . '</p>';
   echo '<p>' . esc_html( $advanced
    ? __( 'Paste that key, leave “Use verified account recovery” unchecked, and confirm recovery below. Select “Reconnect Global Blacklist”, then “Verify existing connection” when it appears. If you have no key for this site, leave the field blank for manual Support verification.', 'wc-blacklist-manager' )
    : __( 'Paste the key and confirm recovery. Select “Reconnect Global Blacklist”, then “Verify existing connection” when it appears.', 'wc-blacklist-manager' ) ) . '</p>';
   $key_label = $advanced ? __( 'Subscription activation key (optional for manual support recovery)', 'wc-blacklist-manager' ) : __( 'Subscription activation key', 'wc-blacklist-manager' );
   echo '<label class="yogb-gbl-reconnect__key" for="yogb_reconnect_activation_key">' . esc_html( $key_label ) . '</label>';
   echo '<input type="password" id="yogb_reconnect_activation_key" name="yogb_reconnect_activation_key" aria-describedby="yogb_reconnect_activation_help" autocomplete="off" placeholder="' . esc_attr( $key_label ) . '">';
   if ( $advanced ) {
    echo '<label class="yogb-gbl-reconnect__confirm"><input type="checkbox" name="yogb_owner_recovery" value="1"><span> '.esc_html__('Use verified account recovery with this exact subscription key. Initial owner binding also requires retained valid reporter credentials and HTTPS site control.','wc-blacklist-manager').'</span></label>';
   }
  }
  echo '<label class="yogb-gbl-reconnect__confirm"><input type="checkbox" name="yogb_reconnect_confirm" value="1"> <span>' . esc_html__( 'Confirm recovery of the existing reporter without deleting retained credentials or queue data.', 'wc-blacklist-manager' ) . '</span></label>';
  echo '<div class="yogb-gbl-actions"><button type="submit" class="button ' . ( $show_connection_action ? 'button-secondary' : 'button-primary' ) . '" name="action" value="yogb_reconnect" formmethod="post" formaction="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . esc_html( $pending ? __( 'Verify existing connection', 'wc-blacklist-manager' ) : __( 'Reconnect Global Blacklist', 'wc-blacklist-manager' ) ) . '</button></div>';
  if ( $advanced && YOGB_BM_Recovery_Store::active() ) {
   echo '<p>' . esc_html__( 'Older in-flight workers may still change orders after recovery. Review affected order status, notes and payment history; retained historical queue bytes are kept separately and unreadable records require support.', 'wc-blacklist-manager' ) . '</p>';
  }
  if ( is_string( $feedback ) && '' !== $feedback ) {
   $messages = [
    'upgrade_verification_required' => $advanced ? __( 'Needs support: the host upgrade must be independently verified before recovery is available.', 'wc-blacklist-manager' ) : __( 'Paid recovery is temporarily unavailable for this site. Try again later.', 'wc-blacklist-manager' ),
    'owner_verification_required' => $advanced ? __( 'Owner verification required: use an active subscription key for this reporter or ask support to verify historical ownership.', 'wc-blacklist-manager' ) : __( 'Use an active subscription key already linked to this site and try again.', 'wc-blacklist-manager' ),
    'subscription_key_required' => __( 'Enter the active subscription key already linked to this site.', 'wc-blacklist-manager' ),
    'pending' => __( 'Reconnect pending. Continue to verify the existing connection.', 'wc-blacklist-manager' ),
    'owner_required' => 1===($state['owner_recovery_version']??0) ? __('Confirm this exact attempt in your YoOhw account. Initial binding also requires retained current credentials.','wc-blacklist-manager') : __('Manual owner verification required. Give Support the NEW challenge reference and actual expiry shown above.','wc-blacklist-manager'),
    'reconnect_attempt_expired' => __( 'The recovery attempt expired. Start a new attempt.', 'wc-blacklist-manager' ),
    'current_reporter_credentials_required' => __('This bootstrap needs readable current reporter credentials. Support cannot replace its signature. Wait for the displayed expiry, then start a NEW manual Support attempt with verified account recovery unchecked and the new unbound key blank. Retain credentials and queue data; send Support the NEW reference and actual expiry.','wc-blacklist-manager'),
    'reconnect_already_pending' => __( 'A recovery attempt is already pending.', 'wc-blacklist-manager' ),
   ];
   echo '<p role="status">' . esc_html( $messages[ $feedback ] ?? ( $advanced ? __( 'Needs support: recovery could not be completed. Retained connection and queue data have not been discarded.', 'wc-blacklist-manager' ) : __( 'The last recovery request could not be completed. Check the subscription key and try again.', 'wc-blacklist-manager' ) ) ) . '</p>';
  }
  echo '</div></details>';
 }
}
YOGB_BM_Reconnect::init();
