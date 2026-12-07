<?php

namespace TADL\WPHistory;

defined( 'ABSPATH' ) || exit;

final class Importer {
	private const OPTION = 'wp_history_simple_history_import';
	private const REFRESH_OPTION = 'wp_history_simple_history_refresh';
	private const BATCH_SIZE = 150;
	private const LOGIN_FIELDS = [
		'user_unknown_login_failed' => 'failed_username',
		'user_login_failed' => 'login',
		'user_two_factor_login_failed' => 'login',
		'user_application_password_unknown_login_failed' => 'failed_username',
		'user_application_password_login_failed' => 'login',
	];
	private const MESSAGE_FIELDS = [
		'post_id', 'post_type', 'post_title', 'old_post_title', 'comment_id', 'comment_post_type',
		'comment_post_title', 'attachment_title', 'attachment_parent_title', 'attachment_parent_post_type',
		'plugin_name', 'plugin_slug', 'plugin_version', 'plugin_prev_version', 'theme_name', 'prev_theme_name',
		'theme_version', 'theme_prev_version', 'term_id', 'term_name', 'to_term_name', 'term_taxonomy',
		'to_term_taxonomy', 'termTaxonomySlugOrName', 'toTermTaxonomySlugOrName', 'option', 'option_translated',
		'option_page', 'option_page_translated', 'setting_id', 'widget_id_base', 'sidebar_id',
	];
	private const CONTEXT_FIELDS = [
		'_user_id', '_user_login', '_user_display_name', '_server_remote_addr', '_message_key', '_sticky',
		'failed_username', 'login',
	];

	public static function status(): array {
		if ( ! self::can_import() ) {
			return self::result( 'unavailable' );
		}

		$progress = self::read_progress();
		if ( $progress === false ) {
			return self::result( 'error' );
		}
		if ( $progress !== null ) {
			return self::result( $progress['complete'] ? 'complete' : 'running', $progress );
		}

		$source = self::source_info();
		return self::result( empty( $source['source_count'] ) ? 'unavailable' : 'ready', $source );
	}

	public static function step(): array {
		if ( ! self::can_import() ) {
			return self::result( 'unavailable' );
		}

		$progress = self::read_progress();
		if ( $progress === null ) {
			$source = self::source_info();
			if ( empty( $source['source_count'] ) ) {
				return self::result( 'unavailable', $source );
			}
			$progress = self::start( $source );
		}
		if ( $progress === false ) {
			return self::result( 'error' );
		}
		if ( $progress['complete'] ) {
			return self::result( 'complete', $progress );
		}

		$rows = self::read_rows( $progress['cursor'], $progress['last_id'] );
		if ( $rows === false ) {
			return self::result( 'error', $progress );
		}
		$contexts = $rows ? self::read_contexts( array_column( $rows, 'id' ) ) : [];
		if ( $contexts === false ) {
			return self::result( 'error', $progress );
		}

		$next = $progress;
		$failed = false;
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			if ( ! self::valid_date( $row['event_date'] ) ) {
				++$next['skipped'];
			} elseif ( Store::import_event( self::event( $row, $contexts[ $id ] ?? [] ) ) ) {
				++$next['count'];
			} else {
				$failed = true;
				break;
			}
			$next['cursor'] = $id;
		}

		if ( ! $failed && ( count( $rows ) < self::BATCH_SIZE || $next['cursor'] >= $next['last_id'] ) ) {
			// Source cleanup may have removed rows since the snapshot was taken.
			$next['skipped'] = max( $next['skipped'], $next['source_count'] - $next['count'] );
			$next['complete'] = true;
		}
		if ( $next !== $progress ) {
			$saved = self::save_progress( $progress, $next );
			if ( $saved === false ) {
				return self::result( 'error', $progress );
			}
			if ( $saved === 0 ) {
				// Another request advanced the same snapshot. Its checkpoint is authoritative.
				return self::status();
			}
		}

		return self::result( $failed ? 'error' : ( $next['complete'] ? 'complete' : 'running' ), $next );
	}

	public static function refresh_status(): array {
		$checkpoint = self::refresh_checkpoint();
		return self::result( $checkpoint['state'], $checkpoint['progress'] );
	}

	public static function refresh_step(): array {
		$checkpoint = self::refresh_checkpoint();
		$state = $checkpoint['state'];
		$progress = $checkpoint['progress'];
		if ( $state === 'ready' ) {
			$previous = $checkpoint['previous'];
			if ( $previous === null ) {
				$progress = self::start( $progress, self::REFRESH_OPTION );
				if ( $progress === false ) {
					return self::result( 'error' );
				}
			} else {
				$updated = self::save_progress( $previous, $progress, self::REFRESH_OPTION );
				if ( $updated !== 1 ) {
					return $updated === false ? self::result( 'error', $previous ) : self::refresh_status();
				}
			}
		} elseif ( $state !== 'running' ) {
			return self::result( $state, $progress );
		}

		if ( $progress['complete'] || $progress['ip_mode'] !== Store::settings()['ip_mode'] ) {
			return self::refresh_status();
		}

		return self::refresh_batch( $progress );
	}

	private static function refresh_checkpoint(): array {
		if ( ! self::can_import() ) {
			return [ 'state' => 'unavailable', 'progress' => [] ];
		}
		$import = self::read_progress();
		if ( $import === false ) {
			return [ 'state' => 'error', 'progress' => [] ];
		}
		if ( empty( $import['complete'] ) ) {
			return [ 'state' => 'unavailable', 'progress' => [] ];
		}

		$previous = self::read_progress( self::REFRESH_OPTION );
		if ( $previous === false ) {
			return [ 'state' => 'error', 'progress' => [] ];
		}
		$mode = Store::settings()['ip_mode'];
		if ( ( $previous['ip_mode'] ?? null ) === $mode ) {
			return [ 'state' => $previous['complete'] ? 'complete' : 'running', 'progress' => $previous ];
		}

		$source = self::source_info();
		if ( empty( $source['source_count'] ) ) {
			return [ 'state' => 'unavailable', 'progress' => [] ];
		}
		$count = Store::imported_count();
		if ( $count === false || $count === 0 ) {
			return [ 'state' => $count === false ? 'error' : 'unavailable', 'progress' => [] ];
		}

		return [ 'state' => 'ready', 'previous' => $previous, 'progress' => [
			'last_id' => $import['last_id'],
			'source_count' => $count,
			'ip_mode' => $mode,
			'cursor' => 0,
			'count' => 0,
			'skipped' => 0,
			'complete' => false,
		] ];
	}

	private static function refresh_batch( array $progress ): array {
		$ids = Store::imported_ids_after( $progress['cursor'], self::BATCH_SIZE );
		if ( $ids === false ) {
			return self::result( 'error', $progress );
		}
		$ids = array_filter( $ids, static fn ( int $id ): bool => $id <= $progress['last_id'] );
		$rows = $ids ? self::read_rows_by_id( $ids ) : [];
		if ( $rows === false ) {
			return self::result( 'error', $progress );
		}
		$contexts = $rows ? self::read_contexts( array_keys( $rows ) ) : [];
		if ( $contexts === false ) {
			return self::result( 'error', $progress );
		}

		$next = $progress;
		$failed = false;
		foreach ( $ids as $id ) {
			if ( ! isset( $rows[ $id ] ) || ! self::valid_date( $rows[ $id ]['event_date'] ) ) {
				++$next['skipped'];
			} elseif ( Store::refresh_imported_event( self::event( $rows[ $id ], $contexts[ $id ] ?? [] ) ) ) {
				++$next['count'];
			} else {
				$failed = true;
				break;
			}
			$next['cursor'] = $id;
		}
		$next['complete'] = ! $failed && ( count( $ids ) < self::BATCH_SIZE || $next['cursor'] >= $next['last_id'] );
		if ( $next !== $progress ) {
			$saved = self::save_progress( $progress, $next, self::REFRESH_OPTION );
			if ( $saved === false ) {
				return self::result( 'error', $progress );
			}
			if ( $saved === 0 ) {
				return self::refresh_status();
			}
		}

		return self::result( $failed ? 'error' : ( $next['complete'] ? 'complete' : 'running' ), $next );
	}

	private static function can_import(): bool {
		return current_user_can( 'manage_options' ) && ! ( is_multisite() && ms_is_switched() );
	}

	private static function result( string $state, array $progress = [] ): array {
		return [
			'state' => $state,
			'count' => $progress['count'] ?? 0,
			'skipped' => $progress['skipped'] ?? 0,
			'source_count' => $progress['source_count'] ?? null,
			'oldest_at' => $progress['oldest_at'] ?? null,
		];
	}

	private static function source_info(): array {
		global $wpdb;

		// Missing legacy tables are expected on sites that never used Simple History.
		$suppress = $wpdb->suppress_errors();
		try {
			$wpdb->get_var( $wpdb->prepare( 'SELECT context_id FROM %i LIMIT 1', self::contexts_table() ) );
			if ( $wpdb->last_error !== '' ) {
				return [];
			}
			$info = $wpdb->get_row( $wpdb->prepare(
				'SELECT COUNT(*) AS row_count, MAX(id) AS last_id, MIN(CASE WHEN date >= %s THEN date ELSE NULL END) AS oldest_at FROM %i WHERE id > 0',
				'1000-01-01 00:00:00',
				self::events_table()
			), ARRAY_A );
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		if ( ! $info ) {
			return [];
		}

		return [
			'last_id' => (int) $info['last_id'],
			'source_count' => (int) $info['row_count'],
			'oldest_at' => self::valid_date( $info['oldest_at'] ) ? $info['oldest_at'] : null,
		];
	}

	private static function read_rows( int $cursor, int $last_id ): array|false {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		try {
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT id, date AS event_date, logger, level, message, initiator FROM %i WHERE id > %d AND id <= %d ORDER BY id ASC LIMIT %d',
				self::events_table(),
				$cursor,
				$last_id,
				self::BATCH_SIZE
			), ARRAY_A );
			return $wpdb->last_error === '' ? $rows : false;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	private static function read_rows_by_id( array $ids ): array|false {
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$suppress = $wpdb->suppress_errors();
		try {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, date AS event_date, logger, level, message, initiator FROM %i WHERE id IN ({$placeholders})",
				[ self::events_table(), ...$ids ]
			), ARRAY_A );
			return $wpdb->last_error === '' ? array_column( $rows, null, 'id' ) : false;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	private static function read_contexts( array $ids ): array|false {
		global $wpdb;
		$keys = array_merge( self::CONTEXT_FIELDS, self::MESSAGE_FIELDS );
		$id_placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$key_placeholders = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );

		// Only load the allowed fields and bound each value before it leaves the database.
		$suppress = $wpdb->suppress_errors();
		try {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT history_id, `key`, MAX(SUBSTR(value, 1, 512)) AS context_value
				 FROM %i WHERE history_id IN ({$id_placeholders}) AND `key` IN ({$key_placeholders})
				 GROUP BY history_id, `key`",
				[ self::contexts_table(), ...$ids, ...$keys ]
			), ARRAY_A );
			if ( $wpdb->last_error !== '' ) {
				return false;
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		$contexts = [];
		foreach ( $rows as $row ) {
			$contexts[ (int) $row['history_id'] ][ $row['key'] ] = (string) $row['context_value'];
		}
		return $contexts;
	}

	private static function event( array $row, array $context ): array {
		$id = (int) $row['id'];
		$level = strtolower( (string) $row['level'] );
		$initiator = (string) $row['initiator'];
		$actor_id = in_array( $initiator, [ 'wp', 'web_user' ], true ) ? 0 : max( 0, (int) ( $context['_user_id'] ?? 0 ) );
		$details = [ 'legacy_id' => $id ];
		foreach ( [ 'legacy_logger' => $row['logger'], 'legacy_level' => $level, 'legacy_message_key' => $context['_message_key'] ?? '' ] as $key => $value ) {
			if ( $value !== null && preg_match( '/^[a-zA-Z0-9_.-]{1,128}$/D', $value ) ) {
				$details[ $key ] = $value;
			}
		}
		foreach ( [ 'post_id', 'comment_id', 'term_id' ] as $key ) {
			$value = (int) ( $context[ $key ] ?? 0 );
			if ( $value > 0 ) {
				$details[ $key ] = $value;
			}
		}
		if ( isset( $context['post_type'] ) && preg_match( '/^[a-z0-9_-]{1,20}$/D', $context['post_type'] ) ) {
			$details['post_type'] = $context['post_type'];
		}
		$login_field = $row['logger'] === 'SimpleUserLogger' ? ( self::LOGIN_FIELDS[ $details['legacy_message_key'] ?? '' ] ?? null ) : null;
		$message_fields = [];
		if ( $login_field !== null ) {
			$decoded = html_entity_decode( $context[ $login_field ] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$username = wp_html_excerpt( sanitize_text_field( $decoded ), 191, '' );
			// Remaining entities could be decoded later and bypass the stored text's email redaction.
			if ( $username !== '' && $username === html_entity_decode( $username, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) {
				$details['attempted_username'] = $username;
				$message_fields[ $login_field ] = $username;
			}
		}
		// Simple History stores a masked IPv4 prefix with an x in the last octet.
		$address = preg_replace( '/^([0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3})\.x$/iD', '$1.0', $context['_server_remote_addr'] ?? '' );

		return [
			'legacy_id' => $id,
			'occurred_at' => $row['event_date'],
			'actor_id' => $actor_id,
			'actor_label' => self::actor_label( $actor_id, $initiator, $context ),
			'message' => self::message( (string) $row['message'], $context, $id, $message_fields ),
			'level' => match ( $level ) {
				'emergency', 'alert', 'critical', 'error', 'warning' => 'warning',
				'notice' => 'notice',
				default => 'info',
			},
			'details' => $details,
			'ip_address' => $address,
			'pinned' => isset( $context['_sticky'] ),
		];
	}

	private static function actor_label( int $actor_id, string $initiator, array $context ): string {
		if ( $actor_id > 0 ) {
			return ( $context['_user_display_name'] ?? '' ) ?: ( $context['_user_login'] ?? '' );
		}

		return match ( $initiator ) {
			'wp' => 'WordPress',
			'wp_cli' => 'WP-CLI',
			'web_user' => __( 'Visitor', 'wp-history' ),
			'wp_user' => __( 'WordPress user', 'wp-history' ),
			default => '',
		};
	}

	private static function message( string $template, array $context, int $id, array $message_fields ): string {
		$values = $message_fields + array_intersect_key( $context, array_flip( self::MESSAGE_FIELDS ) );
		$message = preg_replace_callback( '/\{([a-zA-Z0-9_.-]+)\}/', static function ( array $field ) use ( $values ): string {
			$value = $values[ $field[1] ] ?? '';
			return $value === '' ? __( '[omitted]', 'wp-history' ) : $value;
		}, $template );
		$message = trim( wp_strip_all_tags( html_entity_decode( $message ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		if ( $message !== '' ) {
			return $message;
		}
		/* translators: %d: Simple History event ID. */
		return sprintf( __( 'Simple History event #%d', 'wp-history' ), $id );
	}

	private static function valid_date( ?string $date ): bool {
		if ( $date === null || ! preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2}) (?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D', $date, $parts ) ) {
			return false;
		}
		return (int) $parts[1] >= 1000 && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	private static function read_progress( string $option = self::OPTION ): array|false|null {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		try {
			$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
			if ( $wpdb->last_error !== '' ) {
				return false;
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		if ( $stored === null ) {
			return null;
		}
		$progress = json_decode( $stored, true );
		if ( ! isset( $progress['last_id'], $progress['cursor'], $progress['count'], $progress['skipped'], $progress['source_count'], $progress['complete'] ) ) {
			return false;
		}
		return $progress;
	}

	private static function start( array $source, string $option = self::OPTION ): array|false {
		global $wpdb;
		$progress = $source + [ 'cursor' => 0, 'count' => 0, 'skipped' => 0, 'complete' => false ];

		// The unique option name lets simultaneous starts agree on a single snapshot.
		$suppress = $wpdb->suppress_errors();
		try {
			$created = $wpdb->insert( $wpdb->options, [
				'option_name' => $option,
				'option_value' => wp_json_encode( $progress ),
				'autoload' => 'no',
			], [ '%s', '%s', '%s' ] );
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		if ( ! $created ) {
			return self::read_progress( $option ) ?? false;
		}
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( $option, 'options' );
		return $progress;
	}

	private static function save_progress( array $previous, array $next, string $option = self::OPTION ): int|false {
		global $wpdb;

		// Compare and swap to keep a stale import request from rewinding progress.
		// Import checkpoints are read directly, independent of WordPress's option cache.
		$suppress = $wpdb->suppress_errors();
		try {
			$saved = $wpdb->query( $wpdb->prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
				$wpdb->options,
				wp_json_encode( $next ),
				$option,
				wp_json_encode( $previous )
			) );
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		if ( $saved ) {
			wp_cache_delete( $option, 'options' );
		}
		return $saved;
	}

	private static function events_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'simple_history';
	}

	private static function contexts_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'simple_history_contexts';
	}
}
