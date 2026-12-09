<?php

namespace TADL\WPHistory;

defined( 'ABSPATH' ) || exit;

final class Widget {
	public static function render( string $log_url ): void {
		$activity = Store::dashboard_activity();
		$days = self::timeline( $activity['events'] );
		?>
		<div class="wp-history-widget">
			<dl class="wp-history-widget-counts">
				<div>
					<dt><?php esc_html_e( 'Events today', 'wp-history' ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( $activity['today'] ) ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Events in the last 7 days', 'wp-history' ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( $activity['week'] ) ); ?></dd>
				</div>
			</dl>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="wp-history-widget-search" role="search" aria-label="<?php esc_attr_e( 'Search TADL History', 'wp-history' ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PAGE ); ?>">
				<label class="screen-reader-text" for="wp-history-widget-query"><?php esc_html_e( 'Search activity', 'wp-history' ); ?></label>
				<input type="search" name="search" id="wp-history-widget-query" maxlength="150" placeholder="<?php esc_attr_e( 'Search activity', 'wp-history' ); ?>">
				<button class="button" type="submit"><?php esc_html_e( 'Search', 'wp-history' ); ?></button>
			</form>

			<?php if ( ! $days ) : ?>
				<p class="wp-history-widget-empty"><?php esc_html_e( 'No activity recorded yet.', 'wp-history' ); ?></p>
			<?php endif; ?>

			<?php foreach ( $days as $day ) : ?>
				<div class="wp-history-widget-day">
					<h3><?php echo esc_html( $day['label'] ); ?></h3>
					<ul class="wp-history-widget-timeline" role="list">
						<?php foreach ( $day['events'] as $entry ) : ?>
							<?php self::event( $entry['event'], $entry['timestamp'], $log_url ); ?>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endforeach; ?>

			<div class="wp-history-widget-footer">
				<a href="<?php echo esc_url( $log_url ); ?>"><?php esc_html_e( 'View full activity log', 'wp-history' ); ?><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></a>
			</div>
		</div>
		<?php
	}

	private static function timeline( array $events ): array {
		$days = [];
		$today = current_datetime();
		$today_key = $today->format( 'Y-m-d' );
		$yesterday_key = $today->modify( '-1 day' )->format( 'Y-m-d' );

		foreach ( $events as $event ) {
			$timestamp = strtotime( $event['occurred_at'] . ' UTC' );
			if ( $timestamp === false ) {
				continue;
			}

			$key = wp_date( 'Y-m-d', $timestamp );
			if ( ! isset( $days[ $key ] ) ) {
				$days[ $key ] = [
					'label' => match ( $key ) {
						$today_key => __( 'Today', 'wp-history' ),
						$yesterday_key => __( 'Yesterday', 'wp-history' ),
						default => wp_date( get_option( 'date_format' ), $timestamp ),
					},
					'events' => [],
				];
			}
			$days[ $key ]['events'][] = [ 'event' => $event, 'timestamp' => $timestamp ];
		}

		return $days;
	}

	private static function event( array $event, int $timestamp, string $log_url ): void {
		$actor = Admin::actor_label( $event, resolve: false );
		$warning = $event['level'] === 'warning';
		$icon = $warning ? 'warning' : self::icon( $event['event'] );
		$absolute = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
		/* translators: %s: Elapsed time, for example "14 minutes". */
		$relative = sprintf( __( '%s ago', 'wp-history' ), human_time_diff( $timestamp ) );
		?>
		<li class="wp-history-widget-event<?php echo $warning ? ' wp-history-widget-event--warning' : ''; ?>">
			<span class="wp-history-widget-icon dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
			<div class="wp-history-widget-entry">
				<div class="wp-history-widget-message"><?php echo esc_html( $event['message'] ); ?></div>
				<div class="wp-history-widget-meta">
					<?php if ( $event['actor_id'] > 0 ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'actor_id', $event['actor_id'], $log_url ) ); ?>"><?php echo esc_html( $actor ); ?></a>
					<?php else : ?>
						<span><?php echo esc_html( $actor ); ?></span>
					<?php endif; ?>
					<time datetime="<?php echo esc_attr( gmdate( DATE_W3C, $timestamp ) ); ?>" title="<?php echo esc_attr( $absolute ); ?>"><?php echo esc_html( $relative ); ?></time>
					<?php if ( $warning ) : ?>
						<span class="wp-history-widget-warning"><?php esc_html_e( 'Warning', 'wp-history' ); ?></span>
					<?php endif; ?>
					<?php if ( $event['pinned'] ) : ?>
						<span class="wp-history-widget-pinned"><?php esc_html_e( 'Pinned', 'wp-history' ); ?></span>
					<?php endif; ?>
				</div>
			</div>
		</li>
		<?php
	}

	private static function icon( string $event ): string {
		return match ( strtok( $event, '_' ) ) {
			'post' => 'admin-page',
			'media' => 'admin-media',
			'login', 'logout', 'user' => 'admin-users',
			'plugin' => 'admin-plugins',
			'theme' => 'admin-appearance',
			'term' => 'tag',
			'comment' => 'admin-comments',
			'setting', 'history' => 'admin-settings',
			'simple' => 'backup',
			default => 'update',
		};
	}
}
