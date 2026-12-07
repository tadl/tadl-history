<?php

namespace TADL\WPHistory;

defined( 'ABSPATH' ) || exit;

final class Store {
	const SCHEMA = 1;
	const SCHEMA_OPTION = 'wp_history_schema';
	const SETTINGS_OPTION = 'wp_history_settings';
	const PURGE_HOOK = 'wp_history_purge';
	const PURGE_CONTINUATION = 'wp_history_continue_purge';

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
				PRIMARY KEY  (id),
				KEY recent (occurred_at,id),
				KEY pinned (pinned,occurred_at,id),
				KEY event (event,occurred_at),
				KEY actor (actor_id,occurred_at)
			) {$charset};"
		);

		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = 0', $table ) ) === null ) {
			return false;
		}

		update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
		return true;
	}

	public static function activate( bool $network_wide ): void {
		if ( $network_wide ) {
			wp_die( esc_html__( 'Activate WP History separately on each site that should keep an activity log.', 'wp-history' ) );
		}

		if ( ! self::upgrade() ) {
			wp_die( esc_html__( 'WordPress could not create the WP History activity table.', 'wp-history' ) );
		}

		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::PURGE_HOOK );
		wp_clear_scheduled_hook( self::PURGE_CONTINUATION );
	}

	public static function definitions(): array {
		return Capture::definitions() + self::governance_events();
	}

	private static function governance_events(): array {
		return [
			'history_settings' => [ 'label' => __( 'WP History settings changed', 'wp-history' ), 'level' => 'notice' ],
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

		self::record( 'history_settings', __( 'Changed WP History settings.', 'wp-history' ), [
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
		if ( $definition === null || in_array( $event, $settings['disabled_events'], true ) ) {
			return false;
		}

		global $wpdb;

		$actor_id = max( 0, $actor_id ?? get_current_user_id() );
		if ( $actor_label === null && $actor_id > 0 ) {
			$user = get_userdata( $actor_id );
			$actor_label = $user ? $user->display_name : '';
		}

		$row = [
			'occurred_at' => gmdate( 'Y-m-d H:i:s' ),
			'event' => $event,
			'level' => $definition['level'],
			'actor_id' => $actor_id,
			'actor_label' => self::text( $actor_label ?? '', 191 ),
			'message' => self::text( $message, 512 ),
			'details' => wp_json_encode( self::safe_details( $details ) ),
			'ip_address' => self::request_ip( $settings['ip_mode'] ),
		];
		if ( false === $wpdb->insert( self::table(), $row, [ '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ] ) ) {
			return false;
		}

		self::forward( (int) $wpdb->insert_id, $row );
		return true;
	}

	private static function text( string $value, int $limit ): string {
		$value = sanitize_text_field( $value );
		// Display names and content titles sometimes include an email address.
		$value = preg_replace( '/[^\s<>()"@]+@[^\s<>()"@]+\.[^\s<>()"@]+/u', '[email omitted]', $value ) ?? '';
		return wp_html_excerpt( $value, $limit );
	}

	private static function safe_details( array $details ): array {
		$allowed = [
			'event_id', 'retention_days', 'ip_mode', 'disabled_event_count',
			'post_id', 'post_type', 'previous_status', 'status', 'changed_fields',
			'user_id', 'role', 'plugin', 'network', 'theme', 'previous_theme',
			'version', 'taxonomy', 'term_id', 'comment_id', 'setting',
		];
		$result = [];
		foreach ( $allowed as $key ) {
			$value = $details[ $key ] ?? null;
			if ( is_string( $value ) ) {
				$result[ $key ] = self::text( $value, 191 );
			} elseif ( is_int( $value ) || is_bool( $value ) ) {
				$result[ $key ] = $value;
			}
		}
		return $result;
	}

	private static function request_ip( string $mode ): string {
		$address = $_SERVER['REMOTE_ADDR'] ?? '';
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

	public static function recent( int $limit = 7 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY occurred_at DESC, id DESC LIMIT %d', self::table(), min( 30, max( 1, $limit ) ) ),
			ARRAY_A
		);
		return self::format_rows( $rows );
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
			if ( ! $ids ) {
				return;
			}

			$id_list = implode( ',', array_map( 'intval', $ids ) );
			$deleted = $wpdb->query( $wpdb->prepare(
				"DELETE FROM %i WHERE pinned = 0 AND occurred_at < %s AND id IN ({$id_list})",
				$table,
				$cutoff
			) );
			if ( $deleted === false || count( $ids ) < 500 ) {
				return;
			}
		}

		if ( ! wp_next_scheduled( self::PURGE_CONTINUATION ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::PURGE_CONTINUATION );
		}
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wp_history_events';
	}
}
