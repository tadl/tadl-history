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
	fwrite( STDERR, "Use a disposable local WordPress site with current TADL History active and no external object cache.\n" );
	exit( 2 );
}

function verify_import( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

function finish_refresh( array $progress ): array {
	for ( $batches = 0; $progress['state'] === 'running' && $batches < 6; $batches++ ) {
		$progress = Importer::refresh_step();
	}
	return $progress;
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
	fwrite( STDERR, "The disposable fixture must have an administrator and an empty TADL History log.\n" );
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
	$unknown_login_id = $first_id + 6;
	$known_login_id = $first_id + 8;
	$unrelated_logger_id = $first_id + 10;
	$mismatched_id = $first_id + 12;
	$email_login_id = $first_id + 14;
	$nested_email_login_id = $first_id + 16;
	$last_id = $first_id + 2 * ( $source_count - 1 );
	$unknown_login_template = 'Failed to login with username "{failed_username}" (username does not exist)';
	$known_login_template = 'Failed to login with username "{login}" (incorrect password entered)';
	for ( $id = $first_id; $id <= $last_id; $id += 2 ) {
		$first = $id === $first_id;
		$is_login = in_array( $id, [ $unknown_login_id, $known_login_id, $email_login_id, $nested_email_login_id ], true );
		$date = match ( $id ) {
			$first_id, $pinned_id => $old_date,
			$malformed_id => '0000-00-00 00:00:00',
			default => $recent_date,
		};
		$message = match ( $id ) {
			$first_id => 'Updated {post_type} "{post_title}"',
			$unknown_login_id, $email_login_id, $nested_email_login_id => $unknown_login_template,
			$known_login_id => $known_login_template,
			$unrelated_logger_id => 'Synthetic unrelated event "{failed_username}"',
			$mismatched_id => 'Synthetic mismatched event',
			$last_id => 'Synthetic final snapshot event',
			default => 'Synthetic historical update',
		};
		verify_import(
			$wpdb->insert( $events, [
				'id' => $id,
				'date' => $date,
				'logger' => $is_login ? 'SimpleUserLogger' : 'SimplePostLogger',
				'level' => $is_login ? 'warning' : ( $first ? 'critical' : 'info' ),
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
		$unknown_login_id => [
			'_message_key' => 'user_unknown_login_failed',
			'failed_username' => 'synthetic-unknown',
			'password' => 'Synthetic context outside the import allowlist',
			'_server_remote_addr' => '203.0.113.x',
		],
		$known_login_id => [
			'_message_key' => 'user_login_failed',
			'login' => 'synthetic-known',
			'login_email' => 'synthetic-known@example.com',
			'_server_remote_addr' => '192.0.2.90',
		],
		$unrelated_logger_id => [
			'_message_key' => 'user_unknown_login_failed',
			'failed_username' => 'synthetic-unrelated',
		],
		$mismatched_id => [
			'_server_remote_addr' => '198.51.100.87',
		],
		$email_login_id => [
			'_message_key' => 'user_unknown_login_failed',
			'failed_username' => 'synthetic-email&#64;example.com',
		],
		$nested_email_login_id => [
			'_message_key' => 'user_unknown_login_failed',
			'failed_username' => 'synthetic-email&amp;#64;example.com',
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
	verify_import( Importer::refresh_step()['state'] === 'unavailable', 'A detail refresh should require a completed import.' );

	wp_set_current_user( 0 );
	Importer::step();
	wp_set_current_user( $actor_id );
	verify_import( Importer::status()['state'] === 'ready', 'An unauthorized request must leave the import unstarted.' );
	verify_import( Store::query( [ 'event' => 'simple_history' ] )['total'] === 0, 'An unauthorized request must not insert events.' );

	$settings = Store::settings();
	$settings['retention_days'] = 365;
	$settings['ip_mode'] = 'masked';
	verify_import( Store::save_settings( $settings ), 'The fixture must be able to set retention and IP mode.' );
	verify_import( Store::record( 'post_updated', 'Synthetic pre-import TADL History event' ), 'The pre-existing native event must be written.' );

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
	verify_import( $first['level'] === 'warning' && $first['details']['legacy_level'] === 'critical', 'The original level should survive mapping to the TADL History level.' );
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
	verify_import( (int) ( $pinned['details']['legacy_id'] ?? 0 ) === $pinned_id, 'Sticky source events should become pinned TADL History events.' );
	$last = Store::query( [ 'event' => 'simple_history', 'search' => 'Synthetic final snapshot event' ] )['events'][0] ?? [];
	verify_import( (int) $last['details']['legacy_id'] === $last_id && $last['actor_id'] === 0, 'Guest attribution and sparse IDs should be preserved through the final batch.' );
	verify_import( $last['ip_address'] === '', 'The import must omit a recorded legacy IP when the destination mode is off.' );
	verify_import( Importer::step() === $complete, 'A repeated request after completion should leave the snapshot unchanged.' );
	verify_import( Store::query( [ 'search' => 'Synthetic pre-import TADL History event' ] )['total'] === 1, 'Native events should remain after import.' );

	$unknown_login = Store::query( [ 'event' => 'simple_history', 'search' => 'synthetic-unknown' ] )['events'][0] ?? [];
	verify_import( ( $unknown_login['message'] ?? '' ) === str_replace( '{failed_username}', 'synthetic-unknown', $unknown_login_template ), 'The legacy failed-login message should show the attempted username.' );
	verify_import( ( $unknown_login['details']['attempted_username'] ?? '' ) === 'synthetic-unknown', 'An unknown username belongs in event details.' );
	verify_import( ! isset( $unknown_login['details']['password'] ), 'Only an approved username field should come from failed-login context.' );
	verify_import( $unknown_login['ip_address'] === '203.0.113.0', 'A Simple History IPv4 address ending in .x should keep its masked network.' );
	$known_login = Store::query( [ 'event' => 'simple_history', 'search' => 'synthetic-known' ] )['events'][0] ?? [];
	verify_import( ( $known_login['message'] ?? '' ) === str_replace( '{login}', 'synthetic-known', $known_login_template ), 'The legacy login field should preserve the username on an incorrect-password event.' );
	verify_import( ( $known_login['details']['attempted_username'] ?? '' ) === 'synthetic-known' && ! isset( $known_login['details']['login_email'] ), 'Login email context should stay in the source.' );
	$unrelated = Store::query( [ 'event' => 'simple_history', 'search' => 'Synthetic unrelated event' ] )['events'][0] ?? [];
	verify_import( ( $unrelated['message'] ?? '' ) === 'Synthetic unrelated event "[omitted]"' && ! isset( $unrelated['details']['attempted_username'] ), 'An unrelated logger should never interpolate the attempted-username field.' );
	$email_attempts = $wpdb->get_results( $wpdb->prepare( 'SELECT message, details FROM %i WHERE legacy_id IN (%d, %d)', $destination, $email_login_id, $nested_email_login_id ), ARRAY_A );
	verify_import( count( $email_attempts ) === 2 && ! str_contains( (string) wp_json_encode( $email_attempts ), 'example.com' ), 'An attempted username that encodes an email address should stay redacted in the message and details.' );

	do_action( Store::PURGE_HOOK );
	$retained = $source_count - 2;
	verify_import( Store::query( [ 'event' => 'simple_history' ] )['total'] === $retained, 'Retention should use imported events’ original dates.' );
	verify_import( Store::query( [ 'event' => 'simple_history', 'pinned' => true ] )['total'] === 1, 'Pinning should protect old imported events from expiry.' );
	verify_import( Importer::step() === $complete, 'Expiry should not reset the recorded completion or replay expired rows.' );

	$old_details = $unknown_login['details'];
	unset( $old_details['attempted_username'] );
	verify_import(
		$wpdb->update( $destination, [
			'message' => str_replace( '{failed_username}', '[omitted]', $unknown_login_template ),
			'details' => wp_json_encode( $old_details ),
			'ip_address' => '',
		], [ 'id' => $unknown_login['id'] ], [ '%s', '%s', '%s' ], [ '%d' ] ) === 1,
		'Unable to simulate a TADL History row imported before the detail refresh was available.'
	);
	verify_import(
		$wpdb->update( $destination, [
			'occurred_at' => gmdate( 'Y-m-d H:i:s', time() - 62 * DAY_IN_SECONDS ),
			'ip_address' => '',
		], [ 'legacy_id' => $mismatched_id ], [ '%s', '%s' ], [ '%d' ] ) === 1,
		'Unable to simulate a previously imported event whose source ID was reused.'
	);
	verify_import( Importer::refresh_status()['state'] === 'ready', 'A detail refresh should be ready after the import.' );
	wp_set_current_user( 0 );
	verify_import( Importer::refresh_step()['state'] === 'unavailable', 'A guest must be denied access to the detail refresh.' );
	wp_set_current_user( $actor_id );
	verify_import( Importer::refresh_status()['state'] === 'ready', 'A denied request must leave the detail refresh unstarted.' );
	verify_import( Store::query( [ 'event' => 'simple_history', 'search' => 'synthetic-unknown' ] )['total'] === 0, 'Only an explicit refresh should change details on an existing imported event.' );
	$running_refresh = Importer::refresh_step();
	verify_import( $running_refresh['state'] === 'running' && $running_refresh['count'] < $retained, 'The detail refresh should advance in bounded batches.' );
	verify_import( Importer::refresh_status()['count'] === $running_refresh['count'], 'A later request should see the saved detail refresh cursor.' );
	$off_refresh = finish_refresh( $running_refresh );
	verify_import( $off_refresh['state'] === 'complete' && $off_refresh['count'] === $retained, 'The detail refresh should finish checking the retained events.' );
	$restored = Store::query( [ 'event' => 'simple_history', 'search' => 'synthetic-unknown' ] )['events'][0] ?? [];
	verify_import( ( $restored['id'] ?? 0 ) === $unknown_login['id'] && $restored['message'] === $unknown_login['message'], 'Refresh should restore the attempted username on the existing event.' );
	verify_import( $restored['details'] == $unknown_login['details'] && $restored['ip_address'] === '', 'Refresh should restore the identifier and honor the current Off IP setting.' );

	$settings['ip_mode'] = 'full';
	verify_import( Store::save_settings( $settings ), 'The fixture must be able to enable full IP recording.' );
	verify_import( Importer::refresh_status()['state'] === 'ready', 'Changing IP mode should allow a new detail refresh.' );
	$full_refresh = finish_refresh( Importer::refresh_step() );
	verify_import( $full_refresh['state'] === 'complete' && $full_refresh['count'] === $retained, 'The second refresh should check the same retained events.' );
	$restored = Store::query( [ 'event' => 'simple_history', 'search' => 'synthetic-unknown' ] )['events'][0] ?? [];
	$known_after = Store::query( [ 'event' => 'simple_history', 'search' => 'synthetic-known' ] )['events'][0] ?? [];
	$last_after = Store::query( [ 'event' => 'simple_history', 'search' => 'Synthetic final snapshot event' ] )['events'][0] ?? [];
	$mismatched = Store::query( [ 'event' => 'simple_history', 'search' => 'Synthetic mismatched event' ] )['events'][0] ?? [];
	verify_import( ( $restored['ip_address'] ?? '' ) === '203.0.113.0', 'Full mode should preserve the source mask when only a masked network is available.' );
	verify_import( ( $last_after['ip_address'] ?? '' ) === '198.51.100.8', 'Full mode should fill an available full address on the existing event.' );
	verify_import( $known_after === $known_login, 'Refresh should leave a previously stored masked address and the rest of the row intact.' );
	verify_import( isset( $mismatched['ip_address'] ) && $mismatched['ip_address'] === '', 'Refresh should leave an event whose original date does not match the source untouched.' );
	verify_import( Importer::refresh_step() === $full_refresh && Importer::step() === $complete, 'Replaying completed operations should preserve progress and existing events.' );
	verify_import( Store::query( [ 'event' => 'simple_history' ] )['total'] === $retained, 'Detail refresh should never duplicate or restore expired imported events.' );

	$source_after = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id <= %d ORDER BY id', $events, $last_id ), ARRAY_A );
	$context_after = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY context_id', $contexts ), ARRAY_A );
	verify_import( $source_after === $source_before && $context_after === $context_before, 'Source rows and context should remain byte-for-byte unchanged.' );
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
