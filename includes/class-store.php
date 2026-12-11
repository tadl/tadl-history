<?php

namespace TADL\WPHistory;

defined( 'ABSPATH' ) || exit;

final class Store {
	const SCHEMA = 2;
	const SCHEMA_OPTION = 'wp_history_schema';
	const SETTINGS_OPTION = 'wp_history_settings';
	const PURGE_HOOK = 'wp_history_purge';
	const PURGE_CONTINUATION = 'wp_history_continue_purge';
	private const CLEANUP_STATUS = 'tadl_history_cleanup_status';
	const IMPORT_EVENT = 'simple_history';
	private const REDACTED_EMAIL = '[email omitted]';

	public static function upgrade(): bool {
		if ( (int) get_option( self::SCHEMA_OPTION ) === self::SCHEMA ) {
			return true;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				occurred_at datetime NOT NULL,
				event varchar(64) NOT NULL,
				level varchar(12) NOT NULL,
				actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
				actor_label varchar(191) NOT NULL DEFAULT '',
				message varchar(512) NOT NULL,
				details text NOT NULL,
				ip_address varchar(45) NOT NULL DEFAULT '',
				pinned tinyint(1) unsigned NOT NULL DEFAULT 0,
				legacy_id bigint(20) unsigned DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY legacy_id (legacy_id),
				KEY recent (occurred_at,id),
				KEY pinned (pinned,occurred_at,id),
				KEY event (event,occurred_at),
				KEY actor (actor_id,occurred_at)
			) {$charset};"
		);

		// A completed upgrade must guarantee source ID uniqueness across import retries.
		$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		foreach ( $indexes as $index ) {
			if ( strtolower( $index['Key_name'] ) === 'legacy_id' && $index['Column_name'] === 'legacy_id' && (int) $index['Non_unique'] === 0 ) {
				update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
				return true;
			}
		}

		return false;
	}

	public static function activate( bool $network_wide ): void {
		if ( $network_wide ) {
			wp_die( esc_html__( 'Activate TADL History separately on each site that should keep an activity log.', 'wp-history' ) );
		}

		if ( ! self::upgrade() ) {
			wp_die( esc_html__( 'WordPress could not create the TADL History activity table.', 'wp-history' ) );
		}

		self::ensure_cleanup();
	}

	public static function ensure_cleanup(): void {
		if ( wp_next_scheduled( self::PURGE_HOOK ) ) {
			return;
		}
		if ( true !== wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK, [], true ) ) {
			self::record_cleanup( 'schedule' );
		}
	}

	public static function cleanup_status(): array {
		return (array) get_option( self::CLEANUP_STATUS, [] ) + [ 'completed' => 0, 'result' => '' ];
	}

	private static function record_cleanup( string $result ): void {
		$completed = 'complete' === $result ? time() : self::cleanup_status()['completed'];
		update_option( self::CLEANUP_STATUS, [ 'completed' => $completed, 'result' => $result ], false );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::PURGE_HOOK );
		wp_clear_scheduled_hook( self::PURGE_CONTINUATION );
	}

	public static function definitions(): array {
		return Capture::definitions() + self::governance_events() + [
			self::IMPORT_EVENT => [ 'label' => __( 'Imported from Simple History', 'wp-history' ), 'level' => 'info' ],
		];
	}

	private static function governance_events(): array {
		return [
			'history_settings' => [ 'label' => __( 'TADL History settings changed', 'wp-history' ), 'level' => 'notice' ],
			'history_pin' => [ 'label' => __( 'History event pinned', 'wp-history' ), 'level' => 'notice' ],
			'history_unpin' => [ 'label' => __( 'History event unpinned', 'wp-history' ), 'level' => 'notice' ],
		];
	}

	public static function settings(): array {
		return wp_parse_args( get_option( self::SETTINGS_OPTION, [] ), [
			'retention_days' => 365,
			'ip_mode' => 'off',
			'disabled_events' => [],
		] );
	}

	public static function save_settings( array $raw ): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$days = filter_var( $raw['retention_days'] ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0, 'max_range' => 3650 ] ] );
		$mode = $raw['ip_mode'] ?? '';
		if ( $days === false || ! in_array( $mode, [ 'off', 'masked', 'full' ], true ) ) {
			return false;
		}

		$disabled = array_filter( (array) ( $raw['disabled_events'] ?? [] ), 'is_string' );
		$disabled = array_values( array_intersect( array_keys( Capture::definitions() ), $disabled ) );
		$settings = [ 'retention_days' => $days, 'ip_mode' => $mode, 'disabled_events' => $disabled ];

		if ( $settings === self::settings() ) {
			return true;
		}
		if ( ! update_option( self::SETTINGS_OPTION, $settings, true ) ) {
			return $settings === self::settings();
		}

		self::record( 'history_settings', __( 'Changed TADL History settings.', 'wp-history' ), [
			'retention_days' => $days,
			'ip_mode' => $mode,
			'disabled_event_count' => count( $disabled ),
		] );
		return true;
	}

	public static function record( string $event, string $message, array $details = [], ?int $actor_id = null, ?string $actor_label = null ): bool {
		if ( is_multisite() && ms_is_switched() ) {
			return false;
		}

		$definition = self::definitions()[ $event ] ?? null;
		$settings = self::settings();
		if ( $definition === null || $event === self::IMPORT_EVENT || in_array( $event, $settings['disabled_events'], true ) ) {
			return false;
		}

		global $wpdb;

		$actor_id = max( 0, $actor_id ?? get_current_user_id() );
		$label = $actor_id > 0
			? ( $actor_label === null ? self::account_label( $actor_id ) : self::identity_text( $actor_label ) )
			: self::text( $actor_label ?? '', 191 );
		$login_failure = $event === 'login_failed';
		$details = self::safe_details( $details, $login_failure );
		$identifier = $login_failure ? ( $details['attempted_username'] ?? '' ) : '';
		$allowed_email = is_string( $identifier ) && is_email( $identifier ) ? $identifier : '';

		$row = [
			'occurred_at' => gmdate( 'Y-m-d H:i:s' ),
			'event' => $event,
			'level' => $definition['level'],
			'actor_id' => $actor_id,
			'actor_label' => $label,
			'message' => self::text( $message, 512, $allowed_email ),
			'details' => wp_json_encode( $details ),
			'ip_address' => self::ip_address( $_SERVER['REMOTE_ADDR'] ?? '', $settings['ip_mode'] ),
		];
		if ( false === $wpdb->insert( self::table(), $row, [ '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ] ) ) {
			return false;
		}

		self::forward( (int) $wpdb->insert_id, $row );
		return true;
	}

	public static function import_event( array $event ): bool {
		if ( ! current_user_can( 'manage_options' ) || (int) get_option( self::SCHEMA_OPTION ) !== self::SCHEMA ) {
			return false;
		}
		$legacy_id = (int) $event['legacy_id'];
		if ( $legacy_id < 1 || ! in_array( $event['level'], [ 'info', 'notice', 'warning' ], true ) ) {
			return false;
		}

		global $wpdb;
		$table = self::table();
		$actor_id = max( 0, (int) $event['actor_id'] );
		$row = [
			'legacy_id' => $legacy_id,
			'occurred_at' => $event['occurred_at'],
			'event' => self::IMPORT_EVENT,
			'level' => $event['level'],
			'actor_id' => $actor_id,
			'actor_label' => $actor_id > 0 ? self::identity_text( $event['actor_label'] ) : self::text( $event['actor_label'], 191 ),
			'message' => self::text( $event['message'], 512 ),
			'details' => wp_json_encode( self::safe_details( [ 'legacy_id' => $legacy_id ] + $event['details'] ) ),
			'ip_address' => self::ip_address( $event['ip_address'], self::settings()['ip_mode'] ),
			'pinned' => (int) (bool) ( $event['pinned'] ?? false ),
		];

		$previous = $wpdb->suppress_errors();
		try {
			$result = $wpdb->insert( $table, $row, [ '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d' ] );
		} finally {
			$wpdb->suppress_errors( $previous );
		}

		// A retried batch may encounter a row already copied before the cursor was saved.
		return $result === 1 || (bool) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE legacy_id = %d', $table, $legacy_id )
		);
	}

	public static function imported_count(): int|false {
		global $wpdb;
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE legacy_id IS NOT NULL', self::table() ) );
		return $count === null ? false : (int) $count;
	}

	public static function imported_ids_after( int $cursor, int $limit ): array|false {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			'SELECT legacy_id FROM %i WHERE legacy_id > %d ORDER BY legacy_id LIMIT %d',
			self::table(),
			$cursor,
			$limit
		) );
		return $wpdb->last_error === '' ? array_map( 'intval', $ids ) : false;
	}

	public static function refresh_imported_event( array $event ): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		global $wpdb;
		$table = self::table();
		$legacy_id = (int) $event['legacy_id'];
		$date = $event['occurred_at'];
		$source = $event['details'];
		$suppressed = $wpdb->suppress_errors();
		try {
			$existing = $wpdb->get_row( $wpdb->prepare(
				'SELECT details, ip_address FROM %i WHERE legacy_id = %d AND occurred_at = %s AND event = %s',
				$table,
				$legacy_id,
				$date,
				self::IMPORT_EVENT
			), ARRAY_A );
			if ( ! $existing ) {
				return $wpdb->last_error === '';
			}

			$details = (array) json_decode( $existing['details'], true );
			// A newly installed source may reuse IDs. Match the original date and metadata before updating a copy.
			foreach ( [ 'legacy_logger', 'legacy_level', 'legacy_message_key' ] as $field ) {
				if ( ( $details[ $field ] ?? '' ) !== ( $source[ $field ] ?? '' ) ) {
					return true;
				}
			}
			$updated = [];
			if ( ( $details['legacy_logger'] ?? '' ) === 'SimpleUserLogger' && ( $details['attempted_username'] ?? '' ) === '' && ( $source['attempted_username'] ?? '' ) !== '' ) {
				$details['attempted_username'] = $source['attempted_username'];
				$updated['details'] = wp_json_encode( self::safe_details( $details ) );
				$updated['message'] = self::text( $event['message'], 512 );
			}
			$ip = self::ip_address( $event['ip_address'], self::settings()['ip_mode'] );
			if ( $existing['ip_address'] === '' && $ip !== '' ) {
				$updated['ip_address'] = $ip;
			}
			if ( ! $updated ) {
				return true;
			}

			// Match the prior values so concurrent refreshes cannot overwrite an already recovered field.
			$keys = [ 'legacy_id' => $legacy_id, 'occurred_at' => $date, 'event' => self::IMPORT_EVENT ];
			return $wpdb->update( $table, $updated, $keys + $existing, '%s', [ '%d', '%s', '%s', '%s', '%s' ] ) !== false;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	public static function resolve_actor_label( int $actor_id, string $label ): string {
		if ( self::needs_actor_label( $actor_id, $label ) ) {
			// Earlier releases redacted account labels with the same rule as event text.
			return self::account_label( $actor_id );
		}
		return $label;
	}

	private static function needs_actor_label( int $actor_id, string $label ): bool {
		return $actor_id > 0 && ( $label === '' || str_contains( $label, self::REDACTED_EMAIL ) );
	}

	private static function account_label( int $actor_id ): string {
		$user = get_userdata( $actor_id );
		if ( ! $user ) {
			return '';
		}
		$label = $user->display_name !== '' ? $user->display_name : $user->user_login;
		return self::identity_text( $label );
	}

	private static function identity_text( string $value ): string {
		$value = sanitize_text_field( $value );
		return wp_html_excerpt( is_email( $value ) ? $value : self::redact_emails( $value ), 191 );
	}

	private static function text( string $value, int $limit, string $allowed_email = '' ): string {
		return wp_html_excerpt( self::redact_emails( sanitize_text_field( $value ), $allowed_email ), $limit );
	}

	private static function redact_emails( string $value, string $allowed_email = '' ): string {
		return preg_replace_callback(
			'/[^\s<>()"@]+@[^\s<>()"@]+\.[^\s<>()"@]+/u',
			static fn ( array $match ): string => $match[0] === $allowed_email ? $match[0] : self::REDACTED_EMAIL,
			$value
		) ?? '';
	}

	private static function safe_details( array $details, bool $login_failure = false ): array {
		$allowed = [
			'event_id', 'retention_days', 'ip_mode', 'disabled_event_count',
			'post_id', 'post_type', 'previous_status', 'status', 'changed_fields',
			'user_id', 'role', 'plugin', 'network', 'theme', 'previous_theme',
			'version', 'previous_version', 'taxonomy', 'term_id', 'comment_id', 'setting',
			'legacy_id', 'legacy_logger', 'legacy_level', 'legacy_message_key', 'attempted_username',
			'failure_reason', 'failure_code',
		];
		$result = [];
		foreach ( $allowed as $key ) {
			$value = $details[ $key ] ?? null;
			if ( is_string( $value ) ) {
				$result[ $key ] = $login_failure && $key === 'attempted_username' ? self::identity_text( $value ) : self::text( $value, 191 );
			} elseif ( is_int( $value ) || is_bool( $value ) ) {
				$result[ $key ] = $value;
			}
		}
		return $result;
	}

	private static function ip_address( $address, string $mode ): string {
		if ( $mode === 'off' || ! filter_var( $address, FILTER_VALIDATE_IP ) ) {
			return '';
		}

		$bytes = inet_pton( $address );
		if ( $mode === 'full' ) {
			return inet_ntop( $bytes );
		}

		if ( strlen( $bytes ) === 4 || substr( $bytes, 0, 12 ) === str_repeat( "\0", 10 ) . "\xff\xff" ) {
			return inet_ntop( substr( $bytes, 0, -1 ) . "\0" );
		}

		return inet_ntop( substr( $bytes, 0, 6 ) . str_repeat( "\0", 10 ) );
	}

	private static function forward( int $id, array $row ): void {
		if ( ! defined( 'WP_HISTORY_SYSLOG' ) || WP_HISTORY_SYSLOG !== true || ! function_exists( 'syslog' ) ) {
			return;
		}

		$severity = [ 'info' => LOG_INFO, 'notice' => LOG_NOTICE, 'warning' => LOG_WARNING ];
		syslog( $severity[ $row['level'] ], 'wp-history ' . wp_json_encode( [
			'site' => get_site_url(),
			'id' => $id,
			'time' => str_replace( ' ', 'T', $row['occurred_at'] ) . 'Z',
			'event' => $row['event'],
			'level' => $row['level'],
			'actor_id' => $row['actor_id'],
		] ) );
	}

	public static function set_pinned( int $id, bool $pinned ): bool {
		if ( $id < 1 || ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		global $wpdb;

		$changed = $wpdb->update( self::table(), [ 'pinned' => (int) $pinned ], [ 'id' => $id, 'pinned' => (int) ! $pinned ], [ '%d' ], [ '%d', '%d' ] );
		if ( $changed === 1 ) {
			self::record(
				$pinned ? 'history_pin' : 'history_unpin',
				$pinned
					/* translators: %d: History event ID. */
					? sprintf( __( 'Pinned history event #%d.', 'wp-history' ), $id )
					/* translators: %d: History event ID. */
					: sprintf( __( 'Unpinned history event #%d.', 'wp-history' ), $id ),
				[ 'event_id' => $id ]
			);
			return true;
		}

		return $changed === 0 && (bool) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', self::table(), $id )
		);
	}

	public static function dashboard_activity(): array {
		global $wpdb;

		$today = current_datetime()->setTime( 0, 0 );
		// Limit and order recent events before joining accounts. The counts use the
		// same date index and stay independent of the timeline's six-event limit.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT recent.occurred_at, recent.event, recent.level, recent.actor_id, recent.actor_label,
			        recent.message, recent.pinned, actor.display_name, actor.user_login,
			        counts.today_count, counts.week_count
			 FROM (
			     SELECT id, occurred_at, event, level, actor_id, actor_label, message, pinned
			     FROM %i ORDER BY occurred_at DESC, id DESC LIMIT 6
			 ) AS recent
			 LEFT JOIN %i AS actor ON actor.ID = recent.actor_id AND recent.actor_id > 0
			     AND (recent.actor_label = '' OR recent.actor_label LIKE %s)
			 CROSS JOIN (
			     SELECT COUNT(*) AS week_count, COUNT(CASE WHEN occurred_at >= %s THEN 1 END) AS today_count
			     FROM %i WHERE occurred_at >= %s AND occurred_at < %s
			 ) AS counts
			 ORDER BY recent.occurred_at DESC, recent.id DESC",
			self::table(),
			$wpdb->users,
			'%' . $wpdb->esc_like( self::REDACTED_EMAIL ) . '%',
			gmdate( 'Y-m-d H:i:s', $today->getTimestamp() ),
			self::table(),
			gmdate( 'Y-m-d H:i:s', $today->modify( '-6 days' )->getTimestamp() ),
			gmdate( 'Y-m-d H:i:s', $today->modify( '+1 day' )->getTimestamp() )
		), ARRAY_A );

		$events = [];
		foreach ( $rows as $row ) {
			$actor_id = (int) $row['actor_id'];
			$label = $row['actor_label'];
			if ( self::needs_actor_label( $actor_id, $label ) ) {
				$name = $row['display_name'] ?? '';
				$label = self::identity_text( $name !== '' ? $name : ( $row['user_login'] ?? '' ) );
			}
			$events[] = [
				'occurred_at' => $row['occurred_at'],
				'event' => $row['event'],
				'level' => $row['level'],
				'actor_id' => $actor_id,
				'actor_label' => $label,
				'message' => $row['message'],
				'pinned' => (bool) $row['pinned'],
			];
		}

		return [
			'today' => (int) ( $rows[0]['today_count'] ?? 0 ),
			'week' => (int) ( $rows[0]['week_count'] ?? 0 ),
			'events' => $events,
		];
	}

	public static function query( array $filters = [], int $page = 1, int $per_page = 30 ): array {
		global $wpdb;

		[ $where, $values ] = self::conditions( $filters );
		$args = [ self::table(), ...$values ];
		$sorts = [ 'date' => 'occurred_at', 'id' => 'id', 'level' => 'level' ];
		$sort = $sorts[ $filters['orderby'] ?? '' ] ?? 'occurred_at';
		$direction = ( $filters['order'] ?? '' ) === 'asc' ? 'ASC' : 'DESC';
		$per_page = min( 100, max( 1, $per_page ) );
		$page = max( 1, $page );

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $args ) );
		$offset = min( $page - 1, intdiv( PHP_INT_MAX, $per_page ) ) * $per_page;
		if ( $offset >= $total ) {
			return [ 'events' => [], 'total' => $total ];
		}

		// Sort expressions and conditions use fixed SQL fragments.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM %i WHERE {$where}
			 ORDER BY pinned DESC, {$sort} {$direction}, id {$direction} LIMIT %d OFFSET %d",
			[ ...$args, $per_page, $offset ]
		), ARRAY_A );

		return [ 'events' => self::format_rows( $rows ), 'total' => $total ];
	}

	private static function conditions( array $filters ): array {
		global $wpdb;
		$conditions = [ '1 = 1' ];
		$values = [];
		if ( ( $filters['search'] ?? '' ) !== '' ) {
			$like = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$conditions[] = '(message LIKE %s OR actor_label LIKE %s)';
			$values[] = $like;
			$values[] = $like;
		}
		if ( ! empty( $filters['event'] ) && isset( self::definitions()[ $filters['event'] ] ) ) {
			$conditions[] = 'event = %s';
			$values[] = $filters['event'];
		}
		if ( in_array( $filters['level'] ?? '', [ 'info', 'notice', 'warning' ], true ) ) {
			$conditions[] = 'level = %s';
			$values[] = $filters['level'];
		}
		if ( isset( $filters['actor_id'] ) && ctype_digit( (string) $filters['actor_id'] ) ) {
			$conditions[] = 'actor_id = %d';
			$values[] = $filters['actor_id'];
		}

		$from = self::date( $filters['from'] ?? '' );
		$to = self::date( $filters['to'] ?? '' );
		if ( $from ) {
			$conditions[] = 'occurred_at >= %s';
			$values[] = gmdate( 'Y-m-d H:i:s', $from->getTimestamp() );
		}
		if ( $to ) {
			$conditions[] = 'occurred_at < %s';
			$values[] = gmdate( 'Y-m-d H:i:s', $to->modify( '+1 day' )->getTimestamp() );
		}
		if ( ! empty( $filters['pinned'] ) ) {
			$conditions[] = 'pinned = 1';
		}

		return [ implode( ' AND ', $conditions ), $values ];
	}

	private static function date( string $value ): ?\DateTimeImmutable {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ) ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	private static function format_rows( array $rows ): array {
		foreach ( $rows as &$row ) {
			$row['id'] = (int) $row['id'];
			$row['actor_id'] = (int) $row['actor_id'];
			$row['pinned'] = (bool) $row['pinned'];
			$row['details'] = (array) json_decode( $row['details'], true );
		}
		return $rows;
	}

	public static function purge(): void {
		global $wpdb;
		$days = (int) self::settings()['retention_days'];
		if ( $days <= 0 ) {
			return;
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$table = self::table();
		for ( $batch = 0; $batch < 5; $batch++ ) {
			$ids = $wpdb->get_col( $wpdb->prepare(
				'SELECT id FROM %i WHERE pinned = 0 AND occurred_at < %s ORDER BY occurred_at, id LIMIT 500',
				$table,
				$cutoff
			) );
			if ( '' !== $wpdb->last_error ) {
				self::record_cleanup( 'read' );
				return;
			}
			if ( ! $ids ) {
				self::record_cleanup( 'complete' );
				return;
			}

			$id_list = implode( ',', array_map( 'intval', $ids ) );
			$deleted = $wpdb->query( $wpdb->prepare(
				"DELETE FROM %i WHERE pinned = 0 AND occurred_at < %s AND id IN ({$id_list})",
				$table,
				$cutoff
			) );
			if ( $deleted === false ) {
				self::record_cleanup( 'delete' );
				return;
			}
			if ( count( $ids ) < 500 ) {
				self::record_cleanup( 'complete' );
				return;
			}
		}

		$queued = wp_next_scheduled( self::PURGE_CONTINUATION ) ||
			true === wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::PURGE_CONTINUATION, [], true );
		self::record_cleanup( $queued ? 'pending' : 'continuation' );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wp_history_events';
	}
}
