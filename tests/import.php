<?php

use TADL\WPHistory\Importer;
use TADL\WPHistory\Store;

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

if ( $argc !== 2 || getenv( 'WP_HISTORY_RUN_INTEGRATION' ) !== '1' ) {
	fwrite( STDERR, "Usage: WP_HISTORY_RUN_INTEGRATION=1 php tests/import.php /path/to/disposable/wordpress\n" );
	exit( 2 );
}

$wordpress = realpath( $argv[1] );
if ( $wordpress === false || ! is_file( $wordpress . '/wp-load.php' ) ) {
	fwrite( STDERR, "Supply a disposable WordPress installation directory.\n" );
	exit( 2 );
}

require $wordpress . '/wp-load.php';

if ( wp_get_environment_type() !== 'local' || ! class_exists( Importer::class ) || wp_using_ext_object_cache() ) {
	fwrite( STDERR, "Use a disposable local WordPress site with current WP History active and no external object cache.\n" );
	exit( 2 );
}

function verify_import( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

$events = $wpdb->prefix . 'simple_history';
$contexts = $wpdb->prefix . 'simple_history_contexts';
foreach ( [ $events, $contexts ] as $source_table ) {
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $source_table ) ) ) !== null || $wpdb->last_error !== '' ) {
		fwrite( STDERR, "Use a disposable fixture without any Simple History tables.\n" );
		exit( 2 );
	}
}

$administrators = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
if ( ! $administrators || Store::query()['total'] !== 0 || $wpdb->last_error !== '' ) {
	fwrite( STDERR, "The disposable fixture must have an administrator and an empty WP History log.\n" );
	exit( 2 );
}

$actor_id = (int) $administrators[0];
wp_set_current_user( $actor_id );
$created = [];
$transaction = false;
$failed = false;

try {
	verify_import( Importer::status()['state'] === 'unavailable', 'Missing Simple History source should report unavailable.' );

	// Core Simple History stores UTC event rows separately from key/value context.
	$collation = $wpdb->get_charset_collate();
	foreach ( [
		$events => "(
			id bigint(20) NOT NULL AUTO_INCREMENT,
			date datetime NOT NULL,
			logger varchar(30) DEFAULT NULL,
			level varchar(20) DEFAULT NULL,
			message varchar(255) DEFAULT NULL,
			occasionsID varchar(32) DEFAULT NULL,
			initiator varchar(16) DEFAULT NULL,
			PRIMARY KEY (id)
		)",
		$contexts => "(
			context_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			history_id bigint(20) unsigned NOT NULL,
			`key` varchar(255) DEFAULT NULL,
			value longtext,
			PRIMARY KEY (context_id),
			KEY history_id (history_id)
		)",
	] as $table => $schema ) {
		verify_import( $wpdb->query( $wpdb->prepare( "CREATE TABLE %i {$schema} {$collation}", $table ) ) !== false, 'Unable to create synthetic source table.' );
		$created[] = $table;
	}

	$transaction = $wpdb->query( 'START TRANSACTION' ) !== false;
	verify_import( $transaction, 'Database transactions are required for this test.' );

	$old_date = gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS );
	$recent_date = gmdate( 'Y-m-d H:i:s', time() - 61 * DAY_IN_SECONDS );
	$source_count = 155;
	$first_id = 20;
	$pinned_id = $first_id + 2;
	$malformed_id = $first_id + 4;
	$last_id = $first_id + 2 * ( $source_count - 1 );
	for ( $id = $first_id; $id <= $last_id; $id += 2 ) {
		$first = $id === $first_id;
		$date = match ( $id ) {
			$first_id, $pinned_id => $old_date,
			$malformed_id => '0000-00-00 00:00:00',
			default => $recent_date,
		};
		$message = match ( $id ) {
			$first_id => 'Updated {post_type} "{post_title}"',
			$last_id => 'Synthetic final snapshot event',
			default => 'Synthetic historical update',
		};
		verify_import(
			$wpdb->insert( $events, [
				'id' => $id,
				'date' => $date,
				'logger' => 'SimplePostLogger',
				'level' => $first ? 'critical' : 'info',
				'message' => $message,
				'initiator' => $first ? 'wp_user' : 'web_user',
			], [ '%d', '%s', '%s', '%s', '%s', '%s' ] ) === 1,
			'Unable to seed a synthetic source event.'
		);
	}

	foreach ( [
		$first_id => [
			'_user_id' => (string) $actor_id,
			'_user_login' => 'synthetic-audit-operator',
			'_message_key' => 'post_updated',
			'_server_remote_addr' => '192.0.2.112',
			'post_id' => '88',
			'post_type' => 'page',
			'post_title' => 'Synthetic spring exhibit',
			'post_content' => 'Synthetic context outside the import allowlist',
		],
		$pinned_id => [
			'_sticky' => '{}',
		],
		$last_id => [
			'_server_remote_addr' => '198.51.100.8',
		],
	] as $id => $context ) {
		foreach ( $context as $key => $value ) {
			verify_import(
				$wpdb->insert( $contexts, [ 'history_id' => $id, 'key' => $key, 'value' => $value ], [ '%d', '%s', '%s' ] ) === 1,
				'Unable to seed synthetic source context.'
			);
		}
	}

	$source_before = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $events ), ARRAY_A );
	$context_before = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY context_id', $contexts ), ARRAY_A );

	$preflight = Importer::status();
	verify_import( $preflight['state'] === 'ready' && $preflight['source_count'] === $source_count, 'Preflight should identify the eligible source events.' );
	verify_import( Store::query( [ 'event' => 'simple_history' ] )['total'] === 0, 'Viewing the import status should not start an import.' );

	wp_set_current_user( 0 );
	Importer::step();
	wp_set_current_user( $actor_id );
	verify_import( Importer::status()['state'] === 'ready', 'An unauthorized request must leave the import unstarted.' );
	verify_import( Store::query( [ 'event' => 'simple_history' ] )['total'] === 0, 'An unauthorized request must not insert events.' );

	$settings = Store::settings();
	$settings['retention_days'] = 365;
	$settings['ip_mode'] = 'masked';
	verify_import( Store::save_settings( $settings ), 'The fixture must be able to set retention and IP mode.' );
	verify_import( Store::record( 'post_updated', 'Synthetic pre-import WP History event' ), 'The pre-existing native event must be written.' );

	$destination = $wpdb->prefix . 'wp_history_events';
	$attempts = 0;
	$fail_one_insert = static function ( string $query ) use ( $wpdb, $destination, &$attempts ): string {
		if ( str_starts_with( $query, "INSERT INTO `{$destination}`" ) && ++$attempts === 3 ) {
			return $wpdb->prepare( 'INSERT INTO %i (missing_test_column) VALUES (1)', $destination );
		}
		return $query;
	};
	add_filter( 'query', $fail_one_insert );
	try {
		$interrupted = Importer::step();
	} finally {
		remove_filter( 'query', $fail_one_insert );
	}
	verify_import( $interrupted['state'] === 'error' && $interrupted['count'] === 2, 'A failed write should report an error and preserve the completed prefix.' );
	verify_import( Importer::status()['count'] === 2, 'An interrupted batch should leave a durable checkpoint.' );

	$partial = Importer::step();
	verify_import(
		$partial['state'] === 'running' && $partial['count'] > 0 && $partial['count'] < $source_count,
		'The first request should leave a bounded, resumable batch.'
	);
	verify_import( $partial['source_count'] === $source_count, 'The progress denominator should reflect the initial snapshot.' );
	$first = Store::query( [ 'event' => 'simple_history', 'search' => 'Synthetic spring exhibit' ] )['events'][0] ?? [];
	verify_import( ( $first['occurred_at'] ?? '' ) === $old_date, 'Imported events should keep their UTC occurrence dates.' );
	verify_import( $first['actor_id'] === $actor_id && $first['actor_label'] !== '', 'Imported events should identify the historical WordPress actor.' );
	verify_import( str_contains( $first['message'], 'Updated page' ), 'The known core template should have a readable message.' );
	verify_import( $first['level'] === 'warning' && $first['details']['legacy_level'] === 'critical', 'The original level should survive mapping to the WP History level.' );
	verify_import( $first['details']['legacy_logger'] === 'SimplePostLogger' && (int) $first['details']['legacy_id'] === $first_id, 'The original logger and ID should survive.' );
	verify_import( $first['ip_address'] === '192.0.2.0', 'Historical IP storage should obey the destination masking mode.' );
	verify_import( ! isset( $first['details']['post_content'] ), 'Arbitrary source context must stay in Simple History.' );
	$replayed = Store::import_event( [
		'legacy_id' => $first_id,
		'occurred_at' => $old_date,
		'actor_id' => $actor_id,
		'actor_label' => 'Synthetic replay',
		'message' => 'Synthetic replay changed the event',
		'level' => 'warning',
		'details' => [],
		'ip_address' => '',
		'pinned' => false,
	] );
	verify_import( $replayed && Store::query( [ 'search' => 'Synthetic replay' ] )['total'] === 0, 'Replaying a legacy ID should preserve the existing event and avoid a duplicate.' );

	$late_id = $last_id + 2;
	verify_import(
		$wpdb->insert( $events, [
			'id' => $late_id,
			'date' => $recent_date,
			'logger' => 'SimpleLogger',
			'level' => 'info',
			'message' => 'Synthetic event outside the import snapshot',
			'initiator' => 'web_user',
		], [ '%d', '%s', '%s', '%s', '%s', '%s' ] ) === 1,
		'Unable to insert a synthetic source event after the snapshot.'
	);

	$settings['ip_mode'] = 'off';
	verify_import( Store::save_settings( $settings ), 'The fixture must be able to turn off IP recording.' );
	$complete = Importer::step();
	for ( $retries = 0; $complete['state'] === 'running' && $retries < 6; $retries++ ) {
		$complete = Importer::step();
	}
	verify_import(
		$complete['state'] === 'complete' && $complete['count'] === $source_count - 1 && $complete['skipped'] === 1,
		'Resuming should complete the original snapshot and report invalid dates without duplicates.'
	);
	verify_import( Store::query( [ 'event' => 'simple_history' ] )['total'] === $source_count - 1, 'All valid source events in the snapshot should be searchable.' );
	$pinned = Store::query( [ 'event' => 'simple_history', 'pinned' => true ] )['events'][0] ?? [];
	verify_import( (int) ( $pinned['details']['legacy_id'] ?? 0 ) === $pinned_id, 'Sticky source events should become pinned WP History events.' );
	$last = Store::query( [ 'event' => 'simple_history', 'search' => 'Synthetic final snapshot event' ] )['events'][0] ?? [];
	verify_import( (int) $last['details']['legacy_id'] === $last_id && $last['actor_id'] === 0, 'Guest attribution and sparse IDs should be preserved through the final batch.' );
	verify_import( $last['ip_address'] === '', 'The import must omit a recorded legacy IP when the destination mode is off.' );
	verify_import( Importer::step() === $complete, 'A repeated request after completion should leave the snapshot unchanged.' );
	verify_import( Store::query( [ 'search' => 'Synthetic pre-import WP History event' ] )['total'] === 1, 'Native events should remain after import.' );

	$source_after = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id <= %d ORDER BY id', $events, $last_id ), ARRAY_A );
	$context_after = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY context_id', $contexts ), ARRAY_A );
	verify_import( $source_after === $source_before && $context_after === $context_before, 'Source rows and context should remain byte-for-byte unchanged.' );

	do_action( Store::PURGE_HOOK );
	verify_import( Store::query( [ 'event' => 'simple_history' ] )['total'] === $source_count - 2, 'Retention should use imported events’ original dates.' );
	verify_import( Store::query( [ 'event' => 'simple_history', 'pinned' => true ] )['total'] === 1, 'Pinning should protect old imported events from expiry.' );
	verify_import( Importer::step() === $complete, 'Expiry should not reset the recorded completion or replay expired rows.' );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
	$failed = true;
} finally {
	if ( $transaction && $wpdb->query( 'ROLLBACK' ) === false ) {
		fwrite( STDERR, "Unable to roll back writes in the disposable fixture.\n" );
		$failed = true;
	}
	foreach ( array_reverse( $created ) as $table ) {
		if ( $wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $table ) ) === false ) {
			fwrite( STDERR, "Unable to remove a synthetic source table.\n" );
			$failed = true;
		}
	}
}

if ( $failed ) {
	exit( 1 );
}

fwrite( STDOUT, "Simple History import integration checks passed.\n" );
