<?php

use TADL\WPHistory\InsightsData;
use TADL\WPHistory\Store;

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

if ( $argc !== 2 || getenv( 'WP_HISTORY_RUN_INTEGRATION' ) !== '1' ) {
	fwrite( STDERR, "Usage: WP_HISTORY_RUN_INTEGRATION=1 php tests/insights.php /path/to/disposable/wordpress\n" );
	exit( 2 );
}

$wordpress = realpath( $argv[1] );
if ( $wordpress === false || ! is_file( $wordpress . '/wp-load.php' ) ) {
	fwrite( STDERR, "Supply a disposable WordPress installation directory.\n" );
	exit( 2 );
}

require $wordpress . '/wp-load.php';

if ( wp_get_environment_type() !== 'local' || ! class_exists( InsightsData::class ) || wp_using_ext_object_cache() ) {
	fwrite( STDERR, "Use a disposable local WordPress site with current TADL History active and no external object cache.\n" );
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

function verify_insights( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function seed_insights_event( string $utc_date, string $event, string $level, int $actor_id, array $details = [] ): void {
	global $wpdb;
	verify_insights(
		$wpdb->insert(
			$wpdb->prefix . 'wp_history_events',
			[
				'occurred_at' => $utc_date,
				'event' => $event,
				'level' => $level,
				'actor_id' => $actor_id,
				'actor_label' => $actor_id > 0 ? "Synthetic operator {$actor_id}" : '',
				'message' => 'Synthetic Insights event',
				'details' => wp_json_encode( $details ),
				'legacy_id' => $details['legacy_id'] ?? null,
			],
			[ '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d' ]
		) === 1,
		'Unable to seed a synthetic Insights event.'
	);
}

$exit_status = 0;

try {
	wp_set_current_user( (int) $administrators[0] );
	$timezone = 'America/Detroit';
	add_filter( 'pre_option_timezone_string', static function () use ( &$timezone ): string {
		return $timezone;
	} );

	seed_insights_event( '2026-03-02 04:59:59', 'login_failed', 'warning', 0 );
	seed_insights_event( '2026-03-02 05:00:00', 'post_updated', 'info', 101 );
	seed_insights_event( '2026-03-08 04:59:59', 'plugin_updated', 'notice', 102 );
	seed_insights_event( '2026-03-08 05:00:00', 'post_deleted', 'warning', 101 );
	seed_insights_event( '2026-03-08 07:30:00', 'login_failed', 'warning', 0 );
	seed_insights_event( '2026-03-09 03:59:59', 'simple_history', 'info', 101, [
		'legacy_id' => 12000,
		'legacy_logger' => 'SimpleMediaLogger',
	] );
	seed_insights_event( '2026-03-09 04:00:00', 'login_failed', 'warning', 103 );

	$reference = new DateTimeImmutable( '2026-03-09T03:59:59Z' );
	$week = InsightsData::report( 7, $reference );
	verify_insights( $week['from'] === '2026-03-02' && $week['to'] === '2026-03-08', 'The seven-day range should end on the site-local date.' );
	verify_insights( $week['total'] === 5 && $week['warnings'] === 2 && $week['accounts'] === 2, 'Totals should include guest rows and count only distinct WordPress actors as accounts.' );
	verify_insights( array_column( $week['daily'], 'count', 'date' ) === [
		'2026-03-02' => 1,
		'2026-03-03' => 0,
		'2026-03-04' => 0,
		'2026-03-05' => 0,
		'2026-03-06' => 0,
		'2026-03-07' => 1,
		'2026-03-08' => 3,
	], 'The trend should include empty days and place midnight boundary rows on the correct local date.' );
	verify_insights( array_column( $week['daily'], 'warnings', 'date' )['2026-03-08'] === 2, 'Warnings should fall on their local day across the daylight-saving change.' );
	verify_insights( $week['categories']['content'] === 2 && $week['categories']['plugins'] === 1 && $week['categories']['accounts'] === 1 && $week['categories']['media'] === 1, 'Categories should include both native events and known migrated Simple History loggers.' );
	verify_insights( array_column( $week['actors'], 'count', 'id' ) === [ 101 => 3, 102 => 1 ], 'Actor counts should rank accounts and never include guests.' );
	verify_insights( $week['weekdays'][1] === 1 && $week['weekdays'][6] === 1 && $week['weekdays'][7] === 3, 'Monday, Saturday, and Sunday should count site-local activity correctly.' );
	verify_insights( $week['hours'][0] === 2 && $week['hours'][2] === 0 && $week['hours'][3] === 1 && $week['hours'][23] === 2, 'Hourly buckets should follow the site clock across a skipped DST hour.' );

	$month = InsightsData::report( 30, $reference );
	verify_insights( count( $month['daily'] ) === 30 && $month['total'] === 6 && $month['warnings'] === 3, 'The wider preset should include earlier retained activity through the same closing day.' );

	$timezone = 'Asia/Kolkata';
	seed_insights_event( '2026-08-02 18:29:59', 'login_failed', 'warning', 0 );
	seed_insights_event( '2026-08-02 18:30:00', 'media_added', 'info', 0 );
	seed_insights_event( '2026-08-09 00:29:59', 'history_settings', 'notice', 105 );
	seed_insights_event( '2026-08-09 00:30:00', 'theme_switched', 'notice', 104 );
	seed_insights_event( '2026-08-09 18:30:00', 'login_failed', 'warning', 0 );

	$half_hour = InsightsData::report( 7, new DateTimeImmutable( '2026-08-09T18:29:59Z' ) );
	verify_insights( $half_hour['from'] === '2026-08-03' && $half_hour['to'] === '2026-08-09', 'The half-hour timezone should use the full site-local date range.' );
	verify_insights( $half_hour['total'] === 3 && $half_hour['warnings'] === 0, 'Both half-hour UTC boundaries should exclude rows exactly outside the range.' );
	verify_insights( $half_hour['hours'][0] === 1 && $half_hour['hours'][5] === 1 && $half_hour['hours'][6] === 1, 'Half-hour offsets should move events into the correct adjacent local hours.' );
	verify_insights( array_column( $half_hour['actors'], 'count', 'id' ) === [ 104 => 1, 105 => 1 ], 'Actors tied on activity should be ordered deterministically by account ID.' );

	$empty = InsightsData::report( 7, new DateTimeImmutable( '2026-10-01T12:00:00Z' ) );
	verify_insights( $empty['total'] === 0 && $empty['warnings'] === 0 && $empty['accounts'] === 0 && $empty['actors'] === [], 'An empty period should have zero totals and no actors.' );
	verify_insights( array_column( $empty['daily'], 'count' ) === array_fill( 0, 7, 0 ), 'An empty period should still report every calendar day.' );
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
	fwrite( STDOUT, "TADL History Insights integration checks passed.\n" );
}
exit( $exit_status );
