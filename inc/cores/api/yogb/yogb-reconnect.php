<?php
defined( 'ABSPATH' ) || exit;

/** Explicit administrator recovery; initially unavailable without server-owned cutover approval. */
final class YOGB_BM_Reconnect {
 const OPTION = 'yogb_bm_reconnect_v1';
 public static function init(): void {
  add_action( 'yogb_bm_reconnect_inventory', [ __CLASS__, 'inventory' ] );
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
   if ( $before !== self::credential_base() || $auth['authority_token'] !== $current['authority_token'] ) {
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
   'headers' => [ 'X-API-Key' => $key, 'X-Request-Timestamp' => $ts, 'X-YOGB-Recovery-Epoch' => $epoch, 'X-Signature' => base64_encode( hash_hmac( 'sha256', $key . "\n" . $ts . "\n" . $epoch, $secret, true ) ) ],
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
  $payload['legacy_owner_bootstrap_version']=1;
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
  $cipher = YOGB_BM_Secret_Store::encrypt_strict( (string) $candidate['api_secret'] );
  $tier = self::tier_proof( $candidate );
  if ( '' === $cipher || ! $tier ) { return [ 'error' => 'reconnect_authenticated_proof_failed' ]; }
  $result = YOGB_BM_Reconnect_Guard::run( null, static function() use ( $state, $candidate, $cipher, $tier ) {
   global $wpdb;
   $auth = YOGB_BM_Registrar::auth_recovery_state();
   if (!self::pending_valid($state) || (int)$candidate['eligibility_expires_at']<=time() || ! hash_equals( $state['artifact'], self::artifact() ) || $auth['authority_token'] !== $state['authority_token'] || self::state() !== $state || self::credential_base() !== $state['base'] ) { return [ 'error' => 'reconnect_authority_changed' ]; }
   // The options table must support rollback, and reconnect never starts a nested transaction.
   $engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $wpdb->options ) );
   if ( 'InnoDB' !== $engine || ! YOGB_BM_Outbox::reconnect_schema_ready() ) { return [ 'error' => 'reconnect_schema_not_ready' ]; }
   if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ) || false === $wpdb->query( 'START TRANSACTION' ) ) { return [ 'error' => 'reconnect_storage_unavailable' ]; }
   try {
    $names = [ YOGB_BM_Registrar::OPT_API_KEY, YOGB_BM_Registrar::OPT_API_SECRET, YOGB_BM_Registrar::OPT_REPORTER_ID, YOGB_BM_Registrar::OPT_AUTH_RECOVERY, self::OPTION, 'home', 'siteurl' ];
    foreach ( $names as $name ) { $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", $name ) ); }
    if (!self::pending_valid($state) || (int)$candidate['eligibility_expires_at']<=time() || ! hash_equals( $state['artifact'], self::artifact() ) || self::credential_base() !== $state['base'] || self::state() !== $state ) { throw new RuntimeException(); }
    $archive = YOGB_BM_Recovery_Store::snapshot();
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
    update_option( self::OPTION, $connected, false ); self::cache_clear();
    if ( self::state() !== $connected || false === $wpdb->query( 'COMMIT' ) ) { throw new RuntimeException(); }
    delete_transient( YOGB_BM_Registrar::TRANSIENT_PREFIX . $state['challenge'] );
    self::inventory();
    YOGB_BM_Outbox::resume_after_auth();
    return [ 'status' => 'connected' ];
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
 public static function handle(): void {
  if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Not authorized.', 'wc-blacklist-manager' ), '', [ 'response' => 403 ] ); }
  check_admin_referer( 'yogb_reconnect', 'yogb_reconnect_nonce' );
  if ( '1' !== (string) ( $_POST['yogb_reconnect_confirm'] ?? '' ) ) { wp_die( esc_html__( 'Please confirm reconnect.', 'wc-blacklist-manager' ), '', [ 'response' => 422 ] ); }
  $state = self::state();
  if ( YOGB_BM_Registrar::authenticated_requests_allowed() && ! in_array( $state['status'] ?? '', [ 'pending', 'owner_required' ], true ) ) { wp_die( esc_html__( 'This connection is already active.', 'wc-blacklist-manager' ), '', [ 'response' => 409 ] ); }
  $pending = in_array( $state['status'] ?? '', [ 'pending', 'owner_required' ], true ) && (int) ( $state['expires_at'] ?? 0 ) > time();
  $result = $pending ? self::verify() : self::begin( sanitize_text_field( wp_unslash( $_POST['yogb_reconnect_activation_key'] ?? '' ) ), '1' === (string)($_POST['yogb_owner_recovery'] ?? '') );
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
  if ( in_array( $view, [ 'registration', 'waiting' ], true ) ) {
   if ( is_string( $feedback ) && '' !== $feedback ) echo '<p role="status">'.esc_html__('The last recovery request could not be completed. Review the current connection status before trying again; retained connection and queue data have not been discarded.','wc-blacklist-manager').'</p>';
   return;
  }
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
  $open = $pending || 'expired' === ( $state['status'] ?? '' ) || ( is_string( $feedback ) && '' !== $feedback );
  echo '<details class="yogb-gbl-activation yogb-gbl-reconnect"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'Reconnect an existing site', 'wc-blacklist-manager' ) . '</summary><div class="yogb-gbl-activation__body">';
  echo '<div class="yogb-gbl-inline-warning" role="status"><strong>' . esc_html( $status ) . '</strong></div>';
  if (1===($state['owner_recovery_version']??0) && (int)($state['expires_at']??0)>time() && self::safe_shop_url((string)($state['confirmation_url']??''),(string)($state['challenge']??''))) echo '<p><a class="button" target="_blank" rel="noopener noreferrer" href="'.esc_url($state['confirmation_url']).'">'.esc_html__('Confirm ownership in your YoOhw account','wc-blacklist-manager').'</a></p>';
  if ( ! empty( $state['reporter'] ) ) { echo '<p>' . esc_html__( 'Expected existing reporter ID:', 'wc-blacklist-manager' ) . ' <code>' . (int) $state['reporter'] . '</code></p>'; }
  if ( in_array( $view, [ 'reconnect', 'pending' ], true ) ) {
   echo '<p>' . esc_html__( 'Recovery requires verified upgrade eligibility and historical reporter ownership. Old encrypted queue data is retained and may need support.', 'wc-blacklist-manager' ) . '</p>';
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
   echo '<p>' . esc_html__( 'Paste that key, leave “Use verified account recovery” unchecked, and confirm recovery below. Select “Reconnect Global Blacklist”, then “Verify existing connection” when it appears. If you have no key for this site, leave the field blank for manual Support verification.', 'wc-blacklist-manager' ) . '</p>';
   echo '<label class="yogb-gbl-reconnect__key" for="yogb_reconnect_activation_key">' . esc_html__( 'Subscription activation key (optional for manual support recovery)', 'wc-blacklist-manager' ) . '</label>';
   echo '<input type="password" id="yogb_reconnect_activation_key" name="yogb_reconnect_activation_key" aria-describedby="yogb_reconnect_activation_help" autocomplete="off" placeholder="' . esc_attr__( 'Subscription activation key (optional for manual support recovery)', 'wc-blacklist-manager' ) . '">';
   echo '<label class="yogb-gbl-reconnect__confirm"><input type="checkbox" name="yogb_owner_recovery" value="1"><span> '.esc_html__('Use verified account recovery with this exact subscription key. Initial owner binding also requires retained valid reporter credentials and HTTPS site control.','wc-blacklist-manager').'</span></label>';
   }
   echo '<label class="yogb-gbl-reconnect__confirm"><input type="checkbox" name="yogb_reconnect_confirm" value="1"> <span>' . esc_html__( 'Confirm recovery of the existing reporter without deleting retained credentials or queue data.', 'wc-blacklist-manager' ) . '</span></label>';
   echo '<div class="yogb-gbl-actions"><button type="submit" class="button button-primary" name="action" value="yogb_reconnect" formmethod="post" formaction="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . esc_html( $pending ? __( 'Verify existing connection', 'wc-blacklist-manager' ) : __( 'Reconnect Global Blacklist', 'wc-blacklist-manager' ) ) . '</button></div>';
  }
  if ( YOGB_BM_Recovery_Store::active() ) {
   echo '<p>' . esc_html__( 'Older in-flight workers may still change orders after recovery. Review affected order status, notes and payment history; retained historical queue bytes are kept separately and unreadable records require support.', 'wc-blacklist-manager' ) . '</p>';
  }
  if ( is_string( $feedback ) && '' !== $feedback ) {
   $messages = [
    'upgrade_verification_required' => __( 'Needs support: the host upgrade must be independently verified before recovery is available.', 'wc-blacklist-manager' ),
    'owner_verification_required' => __( 'Owner verification required: use an active subscription key for this reporter or ask support to verify historical ownership.', 'wc-blacklist-manager' ),
    'pending' => __( 'Reconnect pending. Continue to verify the existing connection.', 'wc-blacklist-manager' ),
    'owner_required' => 1===($state['owner_recovery_version']??0) ? __('Confirm this exact attempt in your YoOhw account. Initial binding also requires retained current credentials.','wc-blacklist-manager') : __('Manual owner verification required. Give Support the NEW challenge reference and actual expiry shown above.','wc-blacklist-manager'),
    'reconnect_attempt_expired' => __( 'The recovery attempt expired. Start a new attempt.', 'wc-blacklist-manager' ),
    'current_reporter_credentials_required' => __('This bootstrap needs readable current reporter credentials. Support cannot replace its signature. Wait for the displayed expiry, then start a NEW manual Support attempt with verified account recovery unchecked and the new unbound key blank. Retain credentials and queue data; send Support the NEW reference and actual expiry.','wc-blacklist-manager'),
    'reconnect_already_pending' => __( 'A recovery attempt is already pending.', 'wc-blacklist-manager' ),
   ];
   echo '<p role="status">' . esc_html( $messages[ $feedback ] ?? __( 'Needs support: recovery could not be completed. Retained connection and queue data have not been discarded.', 'wc-blacklist-manager' ) ) . '</p>';
  }
  echo '</div></details>';
 }
}
YOGB_BM_Reconnect::init();
