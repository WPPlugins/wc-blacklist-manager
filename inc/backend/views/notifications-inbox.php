<?php
defined( 'ABSPATH' ) || exit;
$severity = isset( $_GET['severity'] ) && is_string( $_GET['severity'] ) ? sanitize_key( $_GET['severity'] ) : 'all';
$category = isset( $_GET['category'] ) && is_string( $_GET['category'] ) ? sanitize_key( $_GET['category'] ) : 'all';
$status = isset( $_GET['status'] ) && is_string( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'active';
$severities = array( 'all' => __( 'All severities', 'wc-blacklist-manager' ), 'error' => __( 'Error', 'wc-blacklist-manager' ), 'warning' => __( 'Warning', 'wc-blacklist-manager' ), 'info' => __( 'Information', 'wc-blacklist-manager' ) );
$categories = array( 'all' => __( 'All categories', 'wc-blacklist-manager' ), 'I01' => 'Database', 'I02' => 'Global connection', 'I03' => 'Global usage', 'I04' => 'Plugins', 'I05' => 'License', 'I06' => 'Setup', 'I07' => 'Integrations', 'I08' => 'Security', 'I09' => 'Checkout technical', 'I10' => 'Checkout browser', 'I11' => 'Checkout monitoring', 'I12' => 'Email', 'I13' => 'Verification' );
$statuses = array( 'active' => __( 'Active', 'wc-blacklist-manager' ), 'deferred' => __( 'Deferred', 'wc-blacklist-manager' ), 'all' => __( 'Active and deferred', 'wc-blacklist-manager' ) );
$severity = isset( $severities[ $severity ] ) ? $severity : 'all';
$category = strtoupper( $category );
$category = isset( $categories[ $category ] ) ? $category : 'all';
$status = isset( $statuses[ $status ] ) ? $status : 'active';
$rows = array_filter( $items, static function( $r ) use ( $severity, $category, $status ) {
	return ( 'all' === $severity || $r['severity'] === $severity ) && ( 'all' === $category || $r['family'] === $category )
		&& ( 'all' === $status || ( 'deferred' === $status ? null !== $r['deferred_until'] : null === $r['deferred_until'] ) );
} );
$actions = WC_Blacklist_Manager_Inbox::actions();
?>
<section class="yobm-inbox" aria-label="<?php esc_attr_e( 'Administrator Inbox', 'wc-blacklist-manager' ); ?>">
<p class="description"><?php esc_html_e( 'Review operational notifications for this site.', 'wc-blacklist-manager' ); ?></p>
<?php if ( $source_unavailable ) : ?><p class="yobm-inbox-result" role="status"><?php esc_html_e( 'Some Inbox sources could not be verified or are unavailable in the installed plugin version. Existing contextual notices remain available. Review the current sources before concluding that no issues remain.', 'wc-blacklist-manager' ); ?></p><?php endif; ?>
<form method="get" class="yobm-inbox-filters">
<input type="hidden" name="page" value="wc-blacklist-manager-notifications"><input type="hidden" name="tab" value="inbox">
<?php foreach ( array( 'severity' => $severities, 'category' => $categories, 'status' => $statuses ) as $name => $choices ) : ?>
<label for="yobm-inbox-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( ucfirst( $name ) ); ?>
<select id="yobm-inbox-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>">
<?php foreach ( $choices as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $$name, $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
</select></label>
<?php endforeach; ?>
<button class="button" type="submit"><?php esc_html_e( 'Filter', 'wc-blacklist-manager' ); ?></button>
<?php if ( 'all' !== $severity || 'all' !== $category || 'active' !== $status ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-blacklist-manager-notifications&tab=inbox' ) ); ?>"><?php esc_html_e( 'Clear filters', 'wc-blacklist-manager' ); ?></a><?php endif; ?>
</form>
<p class="yobm-inbox-meta" role="status"><?php echo esc_html( sprintf( _n( '%d notification', '%d notifications', count( $rows ), 'wc-blacklist-manager' ), count( $rows ) ) ); ?> · <?php echo esc_html( $statuses[ $status ] ); ?></p>
<?php if ( isset( $_GET['inbox_result'] ) && in_array( $_GET['inbox_result'], array( 'saved', 'not_saved' ), true ) ) : ?>
<p class="yobm-inbox-result" role="status"><?php echo 'saved' === $_GET['inbox_result'] ? esc_html__( 'Reminder preference saved. Source settings are unchanged.', 'wc-blacklist-manager' ) : esc_html__( 'The reminder was not changed. Its source may have changed or storage may be unavailable. Reload and review the current item.', 'wc-blacklist-manager' ); ?></p>
<?php endif; ?>
<?php if ( $rows ) : ?>
<table class="widefat yobm-inbox-table"><thead><tr>
<th scope="col"><?php esc_html_e( 'Severity', 'wc-blacklist-manager' ); ?></th><th scope="col"><?php esc_html_e( 'Notification', 'wc-blacklist-manager' ); ?></th><th scope="col"><?php esc_html_e( 'Source updated', 'wc-blacklist-manager' ); ?></th><th scope="col"><?php esc_html_e( 'Action', 'wc-blacklist-manager' ); ?></th>
</tr></thead><tbody>
<?php foreach ( $rows as $r ) : ?>
<tr><td><span class="yobm-inbox-severity is-<?php echo esc_attr( $r['severity'] ); ?>"><?php echo esc_html( $severities[ $r['severity'] ] ); ?></span></td>
<td><h2><?php echo esc_html( $r['title'] ); ?></h2><p><?php echo esc_html( $r['impact'] ); ?></p><span class="description"><?php echo esc_html( $categories[ $r['family'] ] ); ?></span>
<?php if ( $r['deferred_until'] ) : ?><p class="description"><?php echo esc_html( sprintf( __( 'Deferred until %s', 'wc-blacklist-manager' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $r['deferred_until'] ) ) ); ?></p><?php endif; ?>
</td><td class="yobm-inbox-source"><span class="yobm-inbox-mobile-label"><?php esc_html_e( 'Source updated:', 'wc-blacklist-manager' ); ?> </span><?php echo $r['at'] ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $r['at'] ) ) : esc_html__( 'Not available', 'wc-blacklist-manager' ); ?></td>
<td><?php if ( WC_Blacklist_Global_Enable_Reminder::ROOT === $r['root'] ) : WC_Blacklist_Global_Enable_Reminder::controls( $r ); else : ?><div class="yobm-inbox-actions"><a class="button" href="<?php echo esc_url( admin_url( $actions[ $r['action'] ][1] ) ); ?>"><?php echo esc_html( $actions[ $r['action'] ][0] ); ?></a>
<?php
$operations = array();
if ( 'none' !== $r['defer'] ) {
	$operations[ $r['deferred_until'] ? 'resume' : 'defer' ] = $r['deferred_until'] ? __( 'Show in active Inbox', 'wc-blacklist-manager' )
		: ( 'browser' === $r['defer'] ? __( 'Remind me in 15 minutes', 'wc-blacklist-manager' ) : ( 'setup' === $r['defer'] ? __( 'Remind me in 30 days', 'wc-blacklist-manager' ) : __( 'Remind me tomorrow', 'wc-blacklist-manager' ) ) );
}
if ( isset( WC_Blacklist_Manager_Inbox::REASONS[ $r['reason'] ] ) ) { $operations['keep_disabled'] = __( 'Keep disabled', 'wc-blacklist-manager' ); }
foreach ( $operations as $operation => $label ) :
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"<?php if ( 'keep_disabled' === $operation ) : ?> data-inbox-confirm="<?php echo esc_attr( $r['title'] . '. ' . __( 'This acknowledges only the current reminder. The feature will remain disabled. A new system-disable episode will require review again.', 'wc-blacklist-manager' ) ); ?>"<?php endif; ?>>
<input type="hidden" name="action" value="<?php echo esc_attr( WC_Blacklist_Manager_Inbox::ACTION ); ?>"><input type="hidden" name="root" value="<?php echo esc_attr( $r['root'] ); ?>"><input type="hidden" name="episode" value="<?php echo esc_attr( $r['episode'] ); ?>"><input type="hidden" name="operation" value="<?php echo esc_attr( $operation ); ?>">
<?php wp_nonce_field( WC_Blacklist_Manager_Inbox::ACTION ); ?><button type="submit" class="button-link"><?php echo esc_html( $label ); ?></button>
</form>
<?php endforeach; ?></div><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php else : ?>
<div class="yobm-inbox-empty"><h2><?php
echo $source_unavailable ? esc_html__( 'Some notifications could not be verified.', 'wc-blacklist-manager' ) : ( 'deferred' === $status ? esc_html__( 'No deferred notifications.', 'wc-blacklist-manager' ) : ( 'all' !== $severity || 'all' !== $category ? esc_html__( 'No notifications match these filters.', 'wc-blacklist-manager' ) : esc_html__( 'No notifications need your attention.', 'wc-blacklist-manager' ) ) );
?></h2><p><?php esc_html_e( 'Notifications appear here when an applicable feature needs review. Deferred reminders remain available in the Deferred view.', 'wc-blacklist-manager' ); ?></p></div>
<?php endif; ?>
<p class="description"><?php esc_html_e( 'Deferring a notification changes only your reminders. It does not change protection or resolve the underlying issue.', 'wc-blacklist-manager' ); ?></p>
<dialog class="yobm-inbox-dialog" aria-labelledby="yobm-inbox-dialog-title"><h2 id="yobm-inbox-dialog-title"><?php esc_html_e( 'Keep this feature disabled?', 'wc-blacklist-manager' ); ?></h2><p></p><div><button type="button" class="button" data-inbox-cancel><?php esc_html_e( 'Cancel', 'wc-blacklist-manager' ); ?></button> <button type="button" class="button button-primary" data-inbox-confirm-submit><?php esc_html_e( 'Keep disabled', 'wc-blacklist-manager' ); ?></button></div></dialog>
</section>
