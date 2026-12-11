<?php

use TADL\WPHistory\Admin;
use TADL\WPHistory\Store;

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

if ( $argc !== 2 || getenv( 'WP_HISTORY_RUN_INTEGRATION' ) !== '1' ) {
	fwrite( STDERR, "Usage: WP_HISTORY_RUN_INTEGRATION=1 php tests/integration.php /path/to/disposable/wordpress\n" );
	exit( 2 );
}

$wordpress = realpath( $argv[1] );
if ( $wordpress === false || ! is_file( $wordpress . '/wp-load.php' ) ) {
	fwrite( STDERR, "Supply a disposable WordPress installation directory.\n" );
	exit( 2 );
}

require $wordpress . '/wp-load.php';

if ( wp_get_environment_type() !== 'local' || ! class_exists( Store::class ) ) {
	fwrite( STDERR, "The fixture must be local with TADL History active.\n" );
	exit( 2 );
}

if ( Store::query()['total'] !== 0 || $wpdb->last_error !== '' ) {
	fwrite( STDERR, "Start with an empty, working TADL History table in a disposable fixture.\n" );
	exit( 2 );
}

$administrators = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
if ( ! $administrators || false === $wpdb->query( 'START TRANSACTION' ) ) {
	fwrite( STDERR, "The fixture needs an administrator and database transaction support.\n" );
	exit( 2 );
}

$checks = 0;

function check( bool $passed, string $message ): void {
	global $checks;
	++$checks;
	if ( ! $passed ) {
		throw new RuntimeException( $message );
	}
}

function write_event( string $name, string $message, ?int $actor = null, array $details = [] ): int {
	global $wpdb;
	check( Store::record( $name, $message, $details, $actor, $actor === 0 ? 'Synthetic visitor' : 'Synthetic operator' ), "Writes synthetic event: " . $message );
	return (int) $wpdb->insert_id;
}

function matching_ids( array $filters, int $page = 1, int $per_page = 30 ): array {
	return array_column( Store::query( $filters, $page, $per_page )['events'], 'id' );
}

function set_time( int $id, string $time ): void {
	global $wpdb;
	check(
		1 === $wpdb->update( $wpdb->prefix . 'wp_history_events', [ 'occurred_at' => $time ], [ 'id' => $id ], [ '%s' ], [ '%d' ] ),
		'Backdates a synthetic event for deterministic assertions.'
	);
}

$exit_status = 0;

try {
	$administrator = (int) $administrators[0];
	wp_set_current_user( $administrator );
	check( current_user_can( 'manage_options' ), 'The test administrator can manage settings.' );
	check( Store::dashboard_activity() === [ 'today' => 0, 'week' => 0, 'events' => [] ], 'An empty dashboard has zero counts and no events.' );
	$settings = [ 'retention_days' => 365, 'ip_mode' => 'off', 'disabled_events' => [] ];
	check( Store::save_settings( $settings ), 'An administrator can save settings.' );
	check( ! Store::save_settings( array_merge( $settings, [ 'retention_days' => -1 ] ) ), 'Negative retention is rejected.' );
	check( ! Store::save_settings( array_merge( $settings, [ 'retention_days' => 3651 ] ) ), 'Retention above the supported limit is rejected.' );
	check( ! Store::save_settings( array_merge( $settings, [ 'ip_mode' => 'invalid' ] ) ), 'Unrecognized IP modes are rejected.' );
	check( $settings === Store::settings(), 'Rejected settings leave the active settings intact.' );

	$_SERVER['REMOTE_ADDR'] = '192.0.2.213';
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.8';
	$_SERVER['HTTP_X_REAL_IP'] = '203.0.113.31';
	write_event( 'history_settings', 'Integration IP disabled', null, [ 'post_id' => 42, 'password' => 'synthetic-secret' ] );

	$settings['ip_mode'] = 'masked';
	check( Store::save_settings( $settings ), 'Masked mode can be saved.' );
	write_event( 'history_settings', 'Integration IP IPv4 masked' );
	$_SERVER['REMOTE_ADDR'] = '2001:db8:abcd:1234::42';
	write_event( 'history_settings', 'Integration IP IPv6 masked' );
	$_SERVER['REMOTE_ADDR'] = '::ffff:192.0.2.213';
	write_event( 'history_settings', 'Integration IP mapped IPv4 masked' );

	$settings['ip_mode'] = 'full';
	check( Store::save_settings( $settings ), 'Full mode can be saved.' );
	$_SERVER['REMOTE_ADDR'] = '192.0.2.213';
	write_event( 'history_settings', 'Integration IP full' );
	unset( $_SERVER['REMOTE_ADDR'] );
	write_event( 'history_settings', 'Integration IP forwarded only' );

	$settings['ip_mode'] = 'off';
	check( Store::save_settings( $settings ), 'IP recording can be turned off.' );
	$events = Store::query( [ 'search' => 'Integration IP' ] )['events'];
	check( [
		'Integration IP forwarded only' => '',
		'Integration IP full' => '192.0.2.213',
		'Integration IP mapped IPv4 masked' => '::ffff:192.0.2.0',
		'Integration IP IPv6 masked' => '2001:db8:abcd::',
		'Integration IP IPv4 masked' => '192.0.2.0',
		'Integration IP disabled' => '',
	] === array_column( $events, 'ip_address', 'message' ), 'Each IP mode affects future writes and ignores forwarded headers.' );
	check( [ 'post_id' => 42 ] === $events[5]['details'], 'Unexpected detail keys are discarded.' );

	$info_events = array_keys( array_filter( Store::definitions(), static fn ( array $event ): bool => $event['level'] === 'info' ) );
	check( $info_events !== [], 'The activity registry contains an informational event type.' );
	$info_event = $info_events[0];
	$settings['disabled_events'] = [ $info_event, 'history_settings', 'made_up_event' ];
	check( Store::save_settings( $settings ), 'Event collection settings can be saved.' );
	check( [ $info_event ] === Store::settings()['disabled_events'], 'Only supported, non-governance events can be disabled.' );
	check( ! Store::record( $info_event, 'Integration suppressed event' ), 'A disabled event is skipped.' );
	check( matching_ids( [ 'search' => 'Integration suppressed event' ] ) === [], 'The skipped event is absent from the log.' );
	$settings['disabled_events'] = [];
	check( Store::save_settings( $settings ), 'A disabled event can be re-enabled.' );

	add_filter( 'pre_option_timezone_string', static fn (): string => 'America/Detroit' );
	$before = write_event( $info_event, 'Integration calendar before', 0 );
	$start = write_event( 'history_settings', 'Integration calendar 100% start' );
	$tie = write_event( $info_event, 'Integration calendar 100 ordinary tie', 0 );
	$end = write_event( $info_event, 'Integration calendar end', 0 );
	$after = write_event( 'history_settings', 'Integration calendar after' );
	set_time( $before, '2026-03-08 04:59:59' );
	set_time( $start, '2026-03-08 05:00:00' );
	set_time( $tie, '2026-03-08 05:00:00' );
	set_time( $end, '2026-03-09 03:59:59' );
	set_time( $after, '2026-03-09 04:00:00' );

	$filters = [ 'search' => 'Integration calendar', 'from' => '2026-03-08', 'to' => '2026-03-08' ];
	check( [ $end, $tie, $start ] === matching_ids( $filters ), 'Local date boundaries follow the 23-hour spring-forward day.' );
	check( [ $start, $tie, $end ] === matching_ids( $filters + [ 'orderby' => 'date', 'order' => 'asc' ] ), 'Ascending dates use event ID to break ties.' );
	check( 3 === Store::query( $filters, 1, 2 )['total'] && [ $start ] === matching_ids( $filters, 2, 2 ) && [] === matching_ids( $filters, 3, 2 ), 'Pagination preserves the matching count and ordering.' );
	check( [ $end, $tie ] === matching_ids( $filters + [ 'actor_id' => 0 ] ), 'Actor ID zero selects non-user events.' );
	check( [ $start ] === matching_ids( $filters + [ 'actor_id' => $administrator ] ), 'A WordPress user can be selected by ID.' );
	check( [ $end, $tie ] === matching_ids( $filters + [ 'event' => $info_event, 'level' => 'info' ] ), 'Type and level filters work together.' );
	check( [ $tie, $end, $start ] === matching_ids( $filters + [ 'orderby' => 'level', 'order' => 'asc' ] ), 'Level sorting keeps a deterministic order.' );
	check( [ $start ] === matching_ids( [ 'search' => '100%' ] ), 'A percent in search is treated as literal text.' );

	$editor_login = 'synthetic-history-editor@example.org';
	$editor = wp_insert_user( [
		'user_login' => $editor_login,
		'user_pass' => wp_generate_password( 32 ),
		'user_email' => 'wp-history-editor@example.org',
		'display_name' => $editor_login,
		'role' => 'editor',
	] );
	check( is_int( $editor ) && $editor > 0, 'A synthetic WordPress editor can be created in the fixture.' );

	$contact = 'synthetic-contact@example.test';
	check( Store::record( 'post_updated', "Synthetic registered account event mentioning {$contact}", [ 'attempted_username' => $contact ], $editor ), 'A registered account event with an email login can be recorded.' );
	$account_event = Store::query( [ 'search' => 'Synthetic registered account event' ] )['events'][0] ?? [];
	check( ( $account_event['actor_label'] ?? '' ) === $editor_login && Admin::actor_label( $account_event ) === $editor_login, 'A newly recorded event displays the account’s email-shaped login.' );
	check( $account_event['message'] === 'Synthetic registered account event mentioning [email omitted]' && ( $account_event['details']['attempted_username'] ?? '' ) === '[email omitted]', 'Freeform messages and details still redact email addresses.' );
	check( Store::record( 'login_failed', 'Synthetic anonymous account event', [], 0, $contact ), 'An anonymous event can be recorded.' );
	$guest_event = Store::query( [ 'search' => 'Synthetic anonymous account event' ] )['events'][0] ?? [];
	check( ( $guest_event['actor_label'] ?? '' ) === '[email omitted]', 'An anonymous actor label does not preserve an email address.' );

	check( Store::import_event( [
		'legacy_id' => 8012,
		'occurred_at' => gmdate( 'Y-m-d H:i:s' ),
		'actor_id' => $editor,
		'actor_label' => $editor_login,
		'level' => 'info',
		'message' => 'Synthetic imported account event',
		'details' => [],
		'ip_address' => '',
	] ), 'A legacy event from a registered email-login account can be imported.' );
	$imported_account = Store::query( [ 'search' => 'Synthetic imported account event' ] )['events'][0] ?? [];
	check( ( $imported_account['actor_label'] ?? '' ) === $editor_login, 'An imported event preserves the registered account’s login.' );

	check( $wpdb->update( $wpdb->prefix . 'wp_history_events', [ 'actor_label' => '[email omitted]' ], [ 'id' => $account_event['id'] ], [ '%s' ], [ '%d' ] ) === 1, 'Simulates a previous release’s redacted account label.' );
	$legacy_label = Store::query( [ 'search' => 'Synthetic registered account event' ] )['events'][0] ?? [];
	check( ( $legacy_label['actor_label'] ?? '' ) === '[email omitted]' && Admin::actor_label( $legacy_label ) === $editor_login, 'A redacted historical label resolves to its WordPress account in the display.' );
	$removed_account = 89999;
	check( Admin::actor_label( [ 'actor_id' => $removed_account, 'actor_label' => '[email omitted]' ] ) === 'User ' . number_format_i18n( $removed_account ), 'A redacted label for an absent account falls back to its user ID.' );
	check( Store::record( 'login', 'Synthetic removed dashboard actor', [], $removed_account, '' ), 'A synthetic event can stand in for an older record with a removed user.' );
	$start_queries = $wpdb->num_queries;
	$activity = Store::dashboard_activity();
	check( $wpdb->num_queries - $start_queries === 1, 'The dashboard retrieves counts, recent events, and legacy labels in one query.' );
	check( count( $activity['events'] ) === 6 && $activity['week'] > 6, 'Dashboard counts cover the full date range independently of the recent event limit.' );
	$widget_labels = array_column( $activity['events'], 'actor_label', 'message' );
	check( ( $widget_labels[ $legacy_label['message'] ] ?? null ) === $editor_login, 'The dashboard resolves a redacted historical actor label.' );
	check( ( $widget_labels['Synthetic removed dashboard actor'] ?? null ) === '', 'The dashboard keeps an empty label for a missing historical account.' );

	$known_login = 'synthetic-history-login';
	check( is_int( wp_insert_user( [
		'user_login' => $known_login,
		'user_pass' => wp_generate_password( 32 ),
		'user_email' => 'synthetic-history-login@example.org',
		'role' => 'subscriber',
	] ) ), 'A separate synthetic account can be created for native login tests.' );
	$failed_login_filter = [ 'event' => 'login_failed' ];
	$failed_login_count = Store::query( $failed_login_filter )['total'];
	foreach ( [
		'synthetic-unknown-login' => [ 'invalid_username', 'username does not exist' ],
		$known_login => [ 'incorrect_password', 'incorrect password' ],
		'synthetic-unknown@example.net' => [ 'invalid_email', 'email address does not exist' ],
		'synthetic-history-login@example.org' => [ 'incorrect_password', 'incorrect password' ],
	] as $attempted_username => [ $failure_code, $reason ] ) {
		delete_transient( 'wp_history_recent_failed_login' );
		$authenticated = wp_authenticate( $attempted_username, wp_generate_password( 32 ) );
		check( is_wp_error( $authenticated ) && $authenticated->get_error_code() === $failure_code, 'The native authentication hook receives the expected WordPress failure.' );
		$failed_logins = Store::query( $failed_login_filter );
		check( $failed_logins['total'] === ++$failed_login_count, 'The sampled native login failure adds exactly one event.' );
		$failure = $failed_logins['events'][0];
		check( $failure['actor_id'] === 0 && ( $failure['details']['attempted_username'] ?? '' ) === $attempted_username, 'Failed login events preserve the attempted username or email without attributing the attempt to an authenticated account.' );
		check( ( $failure['details']['failure_code'] ?? '' ) === $failure_code && ( $failure['details']['failure_reason'] ?? '' ) === $reason, 'Failed login details report the error code and a human-readable reason.' );
		check( str_contains( $failure['message'], $attempted_username ) && str_contains( $failure['message'], $reason ), 'The event message shows both the login identifier and the reason.' );
	}
	wp_authenticate( 'synthetic-throttled-login', wp_generate_password( 32 ) );
	check( Store::query( $failed_login_filter )['total'] === $failed_login_count, 'The existing site-wide failed-login sample suppresses another attempt in the same interval.' );

	wp_set_current_user( $editor );
	check( ! Store::save_settings( array_merge( $settings, [ 'ip_mode' => 'full' ] ) ), 'An editor cannot change log settings.' );
	check( ! Store::set_pinned( $start, true ), 'An editor cannot pin a log event.' );
	wp_set_current_user( 0 );
	check( ! Store::set_pinned( $start, true ), 'A visitor cannot pin a log event.' );
	wp_set_current_user( $administrator );
	check( $settings === Store::settings(), 'Unauthorized changes leave settings intact.' );
	check( [] === matching_ids( $filters + [ 'pinned' => true ] ), 'Unauthorized pinning does not change the log.' );
	check( Store::set_pinned( $start, true ), 'An administrator can pin a log event.' );
	check( [ $start ] === matching_ids( $filters + [ 'pinned' => true ] ), 'The pinned filter finds the newly pinned event.' );
	check( [ $start, $end, $tie ] === matching_ids( $filters + [ 'orderby' => 'id' ] ), 'The log keeps pinned events above other sorted rows.' );

	$old = gmdate( 'Y-m-d H:i:s', time() - 366 * DAY_IN_SECONDS );
	$older_than_sixty_days = gmdate( 'Y-m-d H:i:s', time() - 61 * DAY_IN_SECONDS );
	$retain = write_event( 'history_settings', 'Integration retention pinned' );
	$expire = write_event( 'history_settings', 'Integration retention expires' );
	$older = write_event( 'history_settings', 'Integration retention older than sixty days' );
	$new = write_event( 'history_settings', 'Integration retention fresh' );
	set_time( $retain, $old );
	set_time( $expire, $old );
	set_time( $older, $older_than_sixty_days );
	check( Store::set_pinned( $retain, true ), 'An administrator can protect an expired event with a pin.' );

	wp_clear_scheduled_hook( Store::PURGE_HOOK );
	$deny_schedule = static fn ( $result, $event ) => Store::PURGE_HOOK === $event->hook ? new WP_Error( 'fixture', 'Synthetic scheduling error' ) : $result;
	add_filter( 'pre_schedule_event', $deny_schedule, 10, 2 );
	Store::ensure_cleanup();
	check( ! wp_next_scheduled( Store::PURGE_HOOK ) && 'schedule' === Store::cleanup_status()['result'], 'Record a rejected cron schedule.' );
	remove_filter( 'pre_schedule_event', $deny_schedule );
	Store::ensure_cleanup();
	check( 'daily' === wp_get_scheduled_event( Store::PURGE_HOOK )->schedule, 'Restore missing daily cleanup.' );

	$settings['retention_days'] = 0;
	check( Store::save_settings( $settings ), 'Unlimited retention can be saved.' );
	do_action( Store::PURGE_HOOK );
	check( [ $retain, $new, $older, $expire ] === matching_ids( [ 'search' => 'Integration retention' ] ), 'Unlimited retention leaves even expired events intact.' );
	$settings['retention_days'] = 365;
	check( Store::save_settings( $settings ), 'A 365-day limit can be restored.' );
	$deny_delete = static fn ( $sql ) => str_starts_with( $sql, 'DELETE FROM ' ) && str_contains( $sql, Store::table() ) ? '' : $sql;
	add_filter( 'query', $deny_delete );
	do_action( Store::PURGE_HOOK );
	remove_filter( 'query', $deny_delete );
	check( 'delete' === Store::cleanup_status()['result'] && ! Store::cleanup_status()['completed'], 'A failed delete does not mark cleanup complete.' );
	check( [ $expire ] === matching_ids( [ 'search' => 'Integration retention expires' ] ), 'Failed cleanup preserves the row for retry.' );
	do_action( Store::PURGE_HOOK );
	check( 'complete' === Store::cleanup_status()['result'] && Store::cleanup_status()['completed'] > 0, 'Successful retry records completion.' );
	check( [ $retain, $new, $older ] === matching_ids( [ 'search' => 'Integration retention' ] ), 'Scheduled cleanup keeps pinned events and rows inside the 365-day window.' );
	$completed = Store::cleanup_status()['completed'];
	$row = $wpdb->prepare( "(%s, 'history_settings', 'notice', 'Synthetic cleanup backlog', '{}')", $old );
	$insert = $wpdb->prepare( 'INSERT INTO %i (occurred_at, event, level, message, details) VALUES ', Store::table() );
	for ( $batch = 0; $batch < 26; ++$batch ) {
		check( 100 === $wpdb->query( $insert . implode( ',', array_fill( 0, 100, $row ) ) ), 'Seed cleanup backlog.' );
	}
	do_action( Store::PURGE_HOOK );
	check( 'pending' === Store::cleanup_status()['result'] && $completed === Store::cleanup_status()['completed'], 'Do not record completion until the backlog drains.' );
	check( wp_next_scheduled( Store::PURGE_CONTINUATION ) && 100 === Store::query( [ 'search' => 'Synthetic cleanup backlog' ] )['total'], 'Bound the first cleanup and queue remaining rows.' );
	do_action( Store::PURGE_CONTINUATION );
	check( 'complete' === Store::cleanup_status()['result'] && 0 === Store::query( [ 'search' => 'Synthetic cleanup backlog' ] )['total'], 'Continuation drains the remaining rows.' );
	check( [ $retain ] === matching_ids( [ 'search' => 'Integration retention pinned' ] ), 'Keep pinned events during the backlog.' );
	check( Store::set_pinned( $retain, false ), 'An administrator can unpin an event.' );
	do_action( Store::PURGE_HOOK );
	check( [ $new, $older ] === matching_ids( [ 'search' => 'Integration retention' ] ), 'An expired event is removed after it is unpinned.' );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
	$exit_status = 1;
} finally {
	if ( false === $wpdb->query( 'ROLLBACK' ) ) {
		fwrite( STDERR, "The fixture transaction could not be rolled back.\n" );
		$exit_status = 1;
	}
}

if ( $exit_status === 0 ) {
	printf( "%d TADL History integration checks passed (WordPress %s, PHP %s).\n", $checks, get_bloginfo( 'version' ), PHP_VERSION );
}
exit( $exit_status );
