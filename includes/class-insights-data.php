<?php

namespace TADL\WPHistory;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

final class InsightsData {
	private const CATEGORIES = [
		'content' => [
			'prefixes' => [ 'post_', 'term_', 'comment_' ],
			'events' => [],
			'loggers' => [ 'SimplePostLogger', 'SimpleCategoriesLogger', 'SimpleCommentsLogger' ],
		],
		'media' => [
			'prefixes' => [ 'media_' ],
			'events' => [],
			'loggers' => [ 'SimpleMediaLogger', 'PluginEnableMediaReplaceLogger' ],
		],
		'plugins' => [
			'prefixes' => [ 'plugin_' ],
			'events' => [],
			'loggers' => [ 'SimplePluginLogger' ],
		],
		'accounts' => [
			'prefixes' => [ 'user_', 'login_' ],
			'events' => [ 'login', 'logout' ],
			'loggers' => [ 'SimpleUserLogger', 'SimpleRoleCapabilityLogger', 'PluginTwoFactorLogger', 'PluginUserSwitchingLogger' ],
		],
		'site' => [
			'prefixes' => [ 'theme_', 'core_', 'setting_', 'menu_', 'widget_' ],
			'events' => [ 'history_settings' ],
			'loggers' => [ 'SimpleOptionsLogger', 'SimpleThemeLogger', 'SimpleCoreUpdatesLogger', 'SimpleMenuLogger', 'SiteEditorLogger', 'SiteHealthLogger', 'CoreFilesLogger' ],
		],
	];

	public static function report( int $days, ?DateTimeImmutable $now = null ): array {
		$days = in_array( $days, [ 7, 30, 90 ], true ) ? $days : 30;
		$timezone = wp_timezone();
		$today = ( $now ?? current_datetime() )->setTimezone( $timezone )->format( 'Y-m-d' );

		// Use UTC only for date arithmetic. These midnight values represent the site's
		// local calendar boundaries until wall_intervals() applies the site offsets.
		$calendar_today = new DateTimeImmutable( $today, new DateTimeZone( 'UTC' ) );
		$from = $calendar_today->modify( sprintf( '-%d days', $days - 1 ) );
		$until = $calendar_today->modify( '+1 day' );
		$intervals = self::wall_intervals( $timezone, $from->getTimestamp(), $until->getTimestamp() );
		[ $where, $values ] = self::range( $intervals );

		return [
			'from' => $from->format( 'Y-m-d' ),
			'to' => $today,
		] + self::timeline( $intervals, $from, $days ) + [
			'categories' => self::categories( $where, $values ),
			'accounts' => self::account_count( $where, $values ),
			'actors' => self::actors( $where, $values ),
		];
	}

	private static function wall_intervals( DateTimeZone $timezone, int $from, int $until ): array {
		// Constant UTC offsets on either side of a timezone change form independent
		// ranges. Intersect each with the requested local dates to handle midnight
		// transitions and days when the local clock skips or repeats an hour.
		$lower = $from - DAY_IN_SECONDS;
		$upper = $until + DAY_IN_SECONDS;
		$transitions = $timezone->getTransitions( $lower, $upper );
		if ( $transitions === false ) {
			$transitions = [ [
				'ts' => $lower,
				'offset' => $timezone->getOffset( new DateTimeImmutable( '@' . $lower ) ),
			] ];
		}

		$intervals = [];
		foreach ( $transitions as $index => $transition ) {
			$offset = $transition['offset'];
			$start = max( $transition['ts'], $from - $offset );
			$end = min( $transitions[ $index + 1 ]['ts'] ?? $upper, $until - $offset );
			if ( $start < $end ) {
				$intervals[] = [ 'start' => $start, 'end' => $end, 'offset' => $offset ];
			}
		}
		return $intervals;
	}

	private static function timeline( array $intervals, DateTimeImmutable $from, int $days ): array {
		global $wpdb;

		$daily = [];
		$day_names = [];
		for ( $day = 0; $day < $days; $day++ ) {
			$date = $from->modify( sprintf( '+%d days', $day ) );
			$key = $date->format( 'Y-m-d' );
			$daily[ $key ] = [ 'date' => $key, 'count' => 0, 'warnings' => 0 ];
			$day_names[ $key ] = (int) $date->format( 'N' );
		}

		$weekdays = array_fill( 1, 7, 0 );
		$hours = array_fill( 0, 24, 0 );
		$total = 0;
		$warnings = 0;
		foreach ( $intervals as $interval ) {
			// Group inside the database. A 90-day report yields roughly 2,160
			// local hour buckets irrespective of the number of retained events.
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT LEFT(DATE_ADD(occurred_at, INTERVAL %d SECOND), 13) AS local_hour,
				 COUNT(*) AS event_count, COUNT(CASE WHEN level = 'warning' THEN 1 END) AS warning_count
				 FROM %i WHERE occurred_at >= %s AND occurred_at < %s GROUP BY local_hour",
				$interval['offset'],
				Store::table(),
				self::utc( $interval['start'] ),
				self::utc( $interval['end'] )
			), ARRAY_A );

			foreach ( $rows as $row ) {
				$date = substr( $row['local_hour'], 0, 10 );
				$hour = (int) substr( $row['local_hour'], 11, 2 );
				$count = (int) $row['event_count'];
				$warning_count = (int) $row['warning_count'];
				$daily[ $date ]['count'] += $count;
				$daily[ $date ]['warnings'] += $warning_count;
				$weekdays[ $day_names[ $date ] ] += $count;
				$hours[ $hour ] += $count;
				$total += $count;
				$warnings += $warning_count;
			}
		}

		return [
			'total' => $total,
			'warnings' => $warnings,
			'daily' => array_values( $daily ),
			'weekdays' => $weekdays,
			'hours' => $hours,
		];
	}

	private static function categories( string $where, array $values ): array {
		global $wpdb;

		$cases = [];
		$arguments = [];
		$counts = array_fill_keys( [ ...array_keys( self::CATEGORIES ), 'other' ], 0 );
		foreach ( self::CATEGORIES as $key => $rules ) {
			$tests = [];
			foreach ( $rules['prefixes'] as $prefix ) {
				$tests[] = 'event LIKE %s';
				$arguments[] = $wpdb->esc_like( $prefix ) . '%';
			}
			foreach ( $rules['events'] as $event ) {
				$tests[] = 'event = %s';
				$arguments[] = $event;
			}

			$legacy = implode( ' OR ', array_fill( 0, count( $rules['loggers'] ), 'details LIKE %s' ) );
			$tests[] = "(event = %s AND ({$legacy}))";
			$arguments[] = Store::IMPORT_EVENT;
			foreach ( $rules['loggers'] as $logger ) {
				// TADL History writes this allowlisted field as compact JSON. Match
				// only its complete key and value, across supported DB versions.
				$arguments[] = '%' . $wpdb->esc_like( '"legacy_logger":"' . $logger . '"' ) . '%';
			}

			$cases[] = 'WHEN ' . implode( ' OR ', $tests ) . ' THEN %s';
			$arguments[] = $key;
		}

		$case = implode( ' ', $cases );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT CASE {$case} ELSE 'other' END AS category, COUNT(*) AS event_count
			 FROM %i WHERE {$where} GROUP BY category",
			[ ...$arguments, Store::table(), ...$values ]
		), ARRAY_A );
		foreach ( $rows as $row ) {
			$counts[ $row['category'] ] = (int) $row['event_count'];
		}
		return $counts;
	}

	private static function account_count( string $where, array $values ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT actor_id) FROM %i WHERE ({$where}) AND actor_id > 0",
			[ Store::table(), ...$values ]
		) );
	}

	private static function actors( string $where, array $values ): array {
		global $wpdb;

		$args = [ Store::table(), ...$values ];
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT actor_id, COUNT(*) AS event_count FROM %i WHERE ({$where}) AND actor_id > 0
			 GROUP BY actor_id ORDER BY event_count DESC, actor_id ASC LIMIT 5",
			$args
		), ARRAY_A );

		$actors = [];
		foreach ( $rows as $row ) {
			$id = (int) $row['actor_id'];
			$label = $wpdb->get_var( $wpdb->prepare(
				"SELECT actor_label FROM %i WHERE ({$where}) AND actor_id = %d AND actor_label <> ''
				 ORDER BY occurred_at DESC, id DESC LIMIT 1",
				[ ...$args, $id ]
			) );
			$actors[] = [
				'id' => $id,
				/* translators: %s: User ID. */
				'label' => $label ?? sprintf( __( 'User %s', 'wp-history' ), number_format_i18n( $id ) ),
				'count' => (int) $row['event_count'],
			];
		}
		return $actors;
	}

	private static function range( array $intervals ): array {
		$ranges = [];
		foreach ( $intervals as $interval ) {
			$last = count( $ranges ) - 1;
			if ( $last >= 0 && $ranges[ $last ]['end'] === $interval['start'] ) {
				$ranges[ $last ]['end'] = $interval['end'];
			} else {
				$ranges[] = $interval;
			}
		}

		$tests = [];
		$values = [];
		foreach ( $ranges as $range ) {
			$tests[] = '(occurred_at >= %s AND occurred_at < %s)';
			$values[] = self::utc( $range['start'] );
			$values[] = self::utc( $range['end'] );
		}
		return [ $tests ? implode( ' OR ', $tests ) : '1 = 0', $values ];
	}

	private static function utc( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}
}
