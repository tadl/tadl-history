<?php

namespace TADL\WPHistory;

use WeakMap;

defined( 'ABSPATH' ) || exit;

final class UpdateDiscovery {
	private const TRANSIENTS = [
		'update_plugins' => 'plugin',
		'update_themes' => 'theme',
		'update_core' => 'core',
	];

	private static ?WeakMap $cached = null;

	public static function register(): void {
		foreach ( array_keys( self::TRANSIENTS ) as $transient ) {
			add_filter( "site_transient_{$transient}", [ self::class, 'remember_cached' ], PHP_INT_MAX );
			add_action( "set_site_transient_{$transient}", [ self::class, 'observe' ], 10, 3 );
		}
	}

	public static function definitions(): array {
		return [
			'plugin_update_available' => [ 'label' => __( 'Plugin update available', 'wp-history' ), 'level' => 'notice' ],
			'theme_update_available' => [ 'label' => __( 'Theme update available', 'wp-history' ), 'level' => 'notice' ],
			'core_update_available' => [ 'label' => __( 'WordPress update available', 'wp-history' ), 'level' => 'notice' ],
		];
	}

	public static function remember_cached( $value ) {
		if ( is_object( $value ) ) {
			self::$cached ??= new WeakMap();
			self::$cached[ $value ] = true;
		}
		return $value;
	}

	public static function observe( $value, int $expiration, string $transient ): void {
		// Core re-saves the cached object with a new timestamp before contacting
		// the update service. Its successful result is a separate object.
		if ( ! is_object( $value ) || isset( self::$cached[ $value ] ) || empty( $value->last_checked ) ) {
			return;
		}
		if ( is_multisite() && ms_is_switched() ) {
			return;
		}

		$type = self::TRANSIENTS[ $transient ];
		$event = $type . '_update_available';
		if ( in_array( $event, Store::settings()['disabled_events'], true ) ) {
			return;
		}

		$offers = $type === 'core' ? self::core_offers( $value ) : self::extension_offers( $value );
		$option = 'wp_history_discovered_' . $type . '_updates';
		foreach ( $offers as $component => [ $installed, $version ] ) {
			$previous = self::claim( $option, $component, $version );
			if ( $previous === false ) {
				continue;
			}
			if ( ! self::record( $type, $event, $component, $installed, $version ) ) {
				self::release( $option, $component, $version, $previous );
			}
		}
	}

	private static function extension_offers( object $value ): array {
		if ( ! is_array( $value->checked ?? null ) || ! is_array( $value->response ?? null ) ) {
			return [];
		}

		$offers = [];
		foreach ( $value->response as $component => $offer ) {
			if ( ! is_string( $component ) || ! preg_match( '~^[a-z0-9_][a-z0-9_.-]*(?:/[a-z0-9_][a-z0-9_.-]*)?$~iD', $component ) || strlen( $component ) > 191 ) {
				continue;
			}

			$installed = self::version( $value->checked[ $component ] ?? null );
			$version = self::version( ( (array) $offer )['new_version'] ?? null );
			if ( $installed !== '' && $version !== '' && version_compare( $version, $installed, '>' ) ) {
				$offers[ $component ] = [ $installed, $version ];
			}
		}
		return $offers;
	}

	private static function core_offers( object $value ): array {
		$installed = self::version( $value->version_checked ?? null );
		if ( $installed === '' || ! is_array( $value->updates ?? null ) ) {
			return [];
		}

		$latest = $installed;
		foreach ( $value->updates as $offer ) {
			$offer = (array) $offer;
			if ( ! in_array( $offer['response'] ?? '', [ 'upgrade', 'autoupdate' ], true ) ) {
				continue;
			}
			$version = self::version( $offer['current'] ?? $offer['version'] ?? null );
			if ( $version !== '' && version_compare( $version, $latest, '>' ) ) {
				$latest = $version;
			}
		}
		return $latest === $installed ? [] : [ 'wordpress' => [ $installed, $latest ] ];
	}

	private static function version( $value ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return '';
		}
		$value = (string) $value;
		return preg_match( '/^v?[0-9][a-z0-9._+\-]{0,62}$/iD', $value ) ? $value : '';
	}

	private static function record( string $type, string $event, string $component, string $installed, string $version ): bool {
		$message = match ( $type ) {
			/* translators: 1: Plugin basename, 2: Installed version, 3: Available version. */
			'plugin' => sprintf( __( 'Found an update for plugin %1$s from %2$s to %3$s.', 'wp-history' ), $component, $installed, $version ),
			/* translators: 1: Theme slug, 2: Installed version, 3: Available version. */
			'theme' => sprintf( __( 'Found an update for theme %1$s from %2$s to %3$s.', 'wp-history' ), $component, $installed, $version ),
			/* translators: 1: Installed WordPress version, 2: Available version. */
			default => sprintf( __( 'Found a WordPress update from %1$s to %2$s.', 'wp-history' ), $installed, $version ),
		};
		$details = [ 'previous_version' => $installed, 'version' => $version ];
		if ( $type !== 'core' ) {
			$details[ $type ] = $component;
		}
		return Store::record(
			$event,
			$message,
			$details,
			wp_doing_cron() ? 0 : null,
			wp_doing_cron() || ! get_current_user_id() ? __( 'WordPress', 'wp-history' ) : null
		);
	}

	private static function claim( string $option, string $component, string $version ): string|false|null {
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$checkpoint = self::read_checkpoint( $option );
			if ( $checkpoint === false ) {
				return false;
			}
			[ $raw, $seen ] = $checkpoint;
			$previous = $seen[ $component ] ?? null;
			if ( $previous === $version ) {
				return false;
			}

			$seen[ $component ] = $version;
			if ( self::write_checkpoint( $option, $raw, $seen ) ) {
				return $previous;
			}
		}
		return false;
	}

	private static function release( string $option, string $component, string $version, ?string $previous ): void {
		// Failed audit writes can be retried on the next successful update check.
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$checkpoint = self::read_checkpoint( $option );
			if ( $checkpoint === false ) {
				return;
			}
			[ $raw, $seen ] = $checkpoint;
			if ( ( $seen[ $component ] ?? null ) !== $version ) {
				return;
			}
			if ( $previous === null ) {
				unset( $seen[ $component ] );
			} else {
				$seen[ $component ] = $previous;
			}
			if ( self::write_checkpoint( $option, $raw, $seen ) ) {
				return;
			}
		}
	}

	private static function read_checkpoint( string $option ): array|false {
		global $wpdb;

		$raw = $wpdb->get_var( $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s',
			$wpdb->options,
			$option
		) );
		if ( $wpdb->last_error !== '' ) {
			return false;
		}
		$seen = $raw === null ? [] : json_decode( $raw, true );
		return is_array( $seen ) ? [ $raw, $seen ] : false;
	}

	private static function write_checkpoint( string $option, ?string $raw, array $seen ): bool {
		global $wpdb;

		$next = wp_json_encode( $seen );
		if ( $raw !== null ) {
			return $wpdb->update( $wpdb->options, [ 'option_value' => $next ], [ 'option_name' => $option, 'option_value' => $raw ], [ '%s' ], [ '%s', '%s' ] ) === 1;
		}

		// A concurrent request may have inserted the option after our read.
		$previous = $wpdb->suppress_errors();
		try {
			return $wpdb->insert( $wpdb->options, [ 'option_name' => $option, 'option_value' => $next, 'autoload' => 'no' ], [ '%s', '%s', '%s' ] ) === 1;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}
}
