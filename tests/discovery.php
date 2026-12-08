<?php

use TADL\WPHistory\Store;
use TADL\WPHistory\UpdateDiscovery;

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

if ( $argc !== 2 || getenv( 'WP_HISTORY_RUN_INTEGRATION' ) !== '1' ) {
	fwrite( STDERR, "Usage: WP_HISTORY_RUN_INTEGRATION=1 php tests/discovery.php /path/to/disposable/wordpress\n" );
	exit( 2 );
}

$wordpress = realpath( $argv[1] );
if ( $wordpress === false || ! is_file( $wordpress . '/wp-load.php' ) ) {
	fwrite( STDERR, "Supply a disposable WordPress installation directory.\n" );
	exit( 2 );
}

require $wordpress . '/wp-load.php';

if ( wp_get_environment_type() !== 'local' || ! class_exists( UpdateDiscovery::class ) || wp_using_ext_object_cache() ) {
	fwrite( STDERR, "Use a disposable local WordPress site with current TADL History active and no external object cache.\n" );
	exit( 2 );
}

if ( Store::query()['total'] !== 0 || $wpdb->last_error !== '' || false === $wpdb->query( 'START TRANSACTION' ) ) {
	fwrite( STDERR, "Start with an empty TADL History log and transaction support in the disposable fixture.\n" );
	exit( 2 );
}

function verify_discovery( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function discovery_payloads( string $version, int $last_checked ): array {
	$plugin = 'tadl-history/tadl-history.php';
	$theme = wp_get_theme();
	$stylesheet = $theme->get_stylesheet();
	$package = 'https://packages.example.invalid/test.zip?token=synthetic-package-marker';
	$offer = [
		'new_version' => $version,
		'package' => $package,
		'url' => 'https://packages.example.invalid/fixture-info',
	];
	$core = (object) [
		'response' => 'upgrade',
		'current' => $version,
		'version' => $version,
		'download' => $package,
		'packages' => (object) [ 'full' => $package ],
	];

	return [
		'update_plugins' => (object) [
			'last_checked' => $last_checked,
			'checked' => [ $plugin => \TADL\WPHistory\VERSION ],
			'response' => [ $plugin => (object) ( [ 'plugin' => $plugin ] + $offer ) ],
			'no_update' => [],
		],
		'update_themes' => (object) [
			'last_checked' => $last_checked,
			'checked' => [ $stylesheet => $theme->get( 'Version' ) ],
			'response' => [ $stylesheet => [ 'theme' => $stylesheet ] + $offer ],
			'no_update' => [],
		],
		'update_core' => (object) [
			'last_checked' => $last_checked,
			'version_checked' => get_bloginfo( 'version' ),
			'updates' => [ $core ],
		],
	];
}

function publish_discovery_payloads( array $payloads ): void {
	foreach ( $payloads as $transient => $value ) {
		verify_discovery( set_site_transient( $transient, $value ), 'Unable to publish a synthetic WordPress update response.' );
	}
}

$exit_status = 0;

try {
	$checked = time();
	$first_version = '99.50.1';
	$next_version = '99.50.2';
	$existing = discovery_payloads( $first_version, $checked - 1 );
	foreach ( $existing as $transient => $response ) {
		// An older cache could already exist when TADL History starts observing updates.
		verify_discovery( update_site_option( '_site_transient_' . $transient, $response ), 'Unable to seed an existing update cache.' );
		$cached = get_site_transient( $transient );
		$cached->last_checked = $checked;
		verify_discovery( set_site_transient( $transient, $cached ), 'Unable to mimic the provisional refresh of an existing update cache.' );
	}
	verify_discovery( Store::query()['total'] === 0, 'Retimestamping a stale update cache before a check must not announce an update.' );

	$fresh = discovery_payloads( $first_version, $checked + 1 );
	$fresh['update_core']->updates[] = (object) [ 'response' => 'autoupdate', 'version' => '99.49.0' ];
	publish_discovery_payloads( $fresh );
	$expected = [
		'plugin_update_available' => [ 'plugin' => 'tadl-history/tadl-history.php', 'previous_version' => \TADL\WPHistory\VERSION ],
		'theme_update_available' => [ 'theme' => wp_get_theme()->get_stylesheet(), 'previous_version' => wp_get_theme()->get( 'Version' ) ],
		'core_update_available' => [ 'previous_version' => get_bloginfo( 'version' ) ],
	];
	foreach ( $expected as $event => $identity ) {
		$result = Store::query( [ 'event' => $event ] );
		verify_discovery( $result['total'] === 1 && $result['events'][0]['event'] === $event, 'Each update type should log the first freshly observed candidate.' );
		$logged = $result['events'][0];
		verify_discovery( $logged['level'] === 'notice' && ( $logged['details']['version'] ?? '' ) === $first_version, 'An available update should be a notice with the offered version.' );
		foreach ( $identity as $key => $component ) {
			verify_discovery( ( $logged['details'][ $key ] ?? '' ) === $component, 'The update should identify the affected component.' );
		}
		$serialized = (string) wp_json_encode( $logged );
		verify_discovery( ! str_contains( $serialized, 'packages.example.invalid' ) && ! str_contains( $serialized, 'synthetic-package-marker' ), 'Private package and update URLs must stay out of the activity event.' );
	}

	publish_discovery_payloads( discovery_payloads( $first_version, $checked + 2 ) );
	verify_discovery( Store::query()['total'] === 3, 'Refreshing the same results should not duplicate discoveries.' );

	$empty = discovery_payloads( '99.60.1', $checked + 3 );
	foreach ( [ 'update_plugins', 'update_themes' ] as $transient ) {
		$empty[ $transient ]->no_update = $empty[ $transient ]->response;
		$empty[ $transient ]->response = [];
	}
	$empty['update_core']->updates[0]->response = 'latest';
	publish_discovery_payloads( $empty );
	foreach ( array_keys( $empty ) as $transient ) {
		verify_discovery( delete_site_transient( $transient ), 'Unable to clear a synthetic update cache.' );
	}
	publish_discovery_payloads( discovery_payloads( $first_version, $checked + 4 ) );
	verify_discovery( Store::query()['total'] === 3, 'Empty results and clearing the transients must preserve discovery deduplication.' );

	publish_discovery_payloads( discovery_payloads( $next_version, $checked + 5 ) );
	foreach ( array_keys( $expected ) as $event ) {
		$result = Store::query( [ 'event' => $event ] );
		verify_discovery(
			$result['total'] === 2 && array_column( array_column( $result['events'], 'details' ), 'version' ) === [ $next_version, $first_version ],
			'A different target version should log one additional discovery of each update type.'
		);
	}
	publish_discovery_payloads( discovery_payloads( '0.0.1', $checked + 6 ) );
	publish_discovery_payloads( discovery_payloads( $next_version, $checked + 7 ) );
	verify_discovery( Store::query()['total'] === 6, 'Candidates below the installed version and repeated targets must not log again.' );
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
	fwrite( STDOUT, "TADL History update discovery integration checks passed.\n" );
}
exit( $exit_status );
