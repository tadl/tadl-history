<?php

namespace TADL\WPHistory;

defined( 'ABSPATH' ) || exit;

final class Insights {
	private const RANGES = [ 7, 30, 90 ];

	public static function screen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view TADL History insights.', 'wp-history' ), '', [ 'response' => 403 ] );
		}

		$requested = $_GET['days'] ?? '';
		$days = is_string( $requested ) && in_array( $requested, [ '7', '30', '90' ], true ) ? (int) $requested : 30;
		$report = InsightsData::report( $days );
		$range = [ 'from' => $report['from'], 'to' => $report['to'] ];
		?>
		<div class="wrap wp-history-insights">
			<header class="wp-history-insights-header">
				<div>
					<h1><?php esc_html_e( 'History Insights', 'wp-history' ); ?></h1>
					<p class="wp-history-insights-period">
						<?php
						printf(
							/* translators: 1: First date. 2: Last date. */
							esc_html__( '%1$s through %2$s', 'wp-history' ),
							esc_html( self::date_label( $range['from'], get_option( 'date_format' ) ) ),
							esc_html( self::date_label( $range['to'], get_option( 'date_format' ) ) )
						);
						?>
					</p>
				</div>
				<nav class="wp-history-insights-ranges" aria-label="<?php esc_attr_e( 'Date range', 'wp-history' ); ?>">
					<?php foreach ( self::RANGES as $option ) : ?>
						<?php $selected = $option === $days; ?>
						<a class="button<?php echo $selected ? ' button-primary' : ''; ?>" href="<?php echo esc_url( self::url( 'wp-history-insights', [ 'days' => $option ] ) ); ?>" <?php echo $selected ? 'aria-current="page"' : ''; ?>>
							<?php
							printf(
								/* translators: %s: Number of days. */
								esc_html__( 'Last %s days', 'wp-history' ),
								esc_html( number_format_i18n( $option ) )
							);
							?>
						</a>
					<?php endforeach; ?>
				</nav>
			</header>

			<?php self::metrics( $report, $range ); ?>

			<?php if ( $report['total'] > 0 ) : ?>
				<?php self::daily( $report['daily'], $range ); ?>
				<div class="wp-history-insights-grid">
					<?php self::categories( $report['categories'], $report['total'] ); ?>
					<?php self::actors( $report['actors'], $range ); ?>
				</div>
				<?php self::peak_activity( $report['weekdays'] ?? [], $report['hours'] ?? [] ); ?>
			<?php else : ?>
				<section class="wp-history-insights-panel">
					<h2><?php esc_html_e( 'Daily activity', 'wp-history' ); ?></h2>
					<p><?php esc_html_e( 'No events were recorded in this date range.', 'wp-history' ); ?></p>
				</section>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function metrics( array $report, array $range ): void {
		?>
		<dl class="wp-history-insights-metrics">
			<div>
				<dt><?php esc_html_e( 'Events', 'wp-history' ); ?></dt>
				<dd><?php echo esc_html( number_format_i18n( $report['total'] ) ); ?></dd>
			</div>
			<div>
				<dt><?php esc_html_e( 'Active accounts', 'wp-history' ); ?></dt>
				<dd><?php echo esc_html( number_format_i18n( $report['accounts'] ) ); ?></dd>
			</div>
			<div class="wp-history-insights-warnings">
				<dt>
					<?php if ( $report['warnings'] > 0 ) : ?>
						<a href="<?php echo esc_url( self::url( 'wp-history', $range + [ 'level' => 'warning' ] ) ); ?>"><?php esc_html_e( 'Warnings', 'wp-history' ); ?></a>
					<?php else : ?>
						<?php esc_html_e( 'Warnings', 'wp-history' ); ?>
					<?php endif; ?>
				</dt>
				<dd><?php echo esc_html( number_format_i18n( $report['warnings'] ) ); ?></dd>
			</div>
		</dl>
		<?php
	}

	private static function daily( array $daily, array $range ): void {
		$peak = max( 1, ...array_column( $daily, 'count' ) );
		$days = count( $daily );
		$tick = $days <= 7 ? 1 : ( $days <= 30 ? 7 : 14 );
		?>
		<section class="wp-history-insights-panel" aria-labelledby="wp-history-insights-daily-heading">
			<div class="wp-history-insights-panel-heading">
				<h2 id="wp-history-insights-daily-heading"><?php esc_html_e( 'Daily activity', 'wp-history' ); ?></h2>
				<a href="<?php echo esc_url( self::url( 'wp-history', $range ) ); ?>"><?php esc_html_e( 'View activity log', 'wp-history' ); ?></a>
			</div>
			<ul class="wp-history-insights-legend" role="list">
				<li><?php esc_html_e( 'Other events', 'wp-history' ); ?></li>
				<li><?php esc_html_e( 'Warnings', 'wp-history' ); ?></li>
			</ul>
			<div class="wp-history-insights-chart-scroll" role="region" aria-label="<?php esc_attr_e( 'Events by day', 'wp-history' ); ?>" tabindex="0">
				<div class="wp-history-insights-chart" style="--wp-history-day-count: <?php echo esc_attr( (string) $days ); ?>;">
					<div class="wp-history-insights-axis" aria-hidden="true">
						<span><?php echo esc_html( number_format_i18n( $peak ) ); ?></span>
						<span><?php echo esc_html( number_format_i18n( 0 ) ); ?></span>
					</div>
					<ol class="wp-history-insights-days" role="list">
						<?php foreach ( $daily as $index => $entry ) : ?>
							<?php self::day( $entry, $peak, $index === $days - 1 || ( $index % $tick === 0 && $days - 1 - $index >= $tick ) ); ?>
						<?php endforeach; ?>
					</ol>
				</div>
			</div>
		</section>
		<?php
	}

	private static function day( array $entry, int $peak, bool $show_tick ): void {
		$date = $entry['date'];
		$count = $entry['count'];
		$warnings = $entry['warnings'];
		$label = sprintf(
			/* translators: 1: Date. 2: Number of events. 3: Number of warnings. */
			__( '%1$s, %2$s, %3$s', 'wp-history' ),
			self::date_label( $date, get_option( 'date_format' ) ),
			sprintf( _n( '%s event', '%s events', $count, 'wp-history' ), number_format_i18n( $count ) ),
			sprintf( _n( '%s warning', '%s warnings', $warnings, 'wp-history' ), number_format_i18n( $warnings ) )
		);
		$bar_style = sprintf( '--wp-history-height: %s%%; --wp-history-warning-part: %s%%;', round( 100 * $count / $peak, 2 ), $count > 0 ? round( 100 * $warnings / $count, 2 ) : 0 );
		?>
		<li class="wp-history-insights-day">
			<a href="<?php echo esc_url( self::url( 'wp-history', [ 'from' => $date, 'to' => $date ] ) ); ?>" aria-label="<?php echo esc_attr( $label ); ?>" title="<?php echo esc_attr( $label ); ?>">
				<span class="wp-history-insights-bar<?php echo $count > 0 ? '' : ' wp-history-insights-bar-empty'; ?>" style="<?php echo esc_attr( $bar_style ); ?>" aria-hidden="true"></span>
			</a>
			<?php if ( $show_tick ) : ?>
				<time datetime="<?php echo esc_attr( $date ); ?>" aria-hidden="true"><?php echo esc_html( self::date_label( $date, 'M j' ) ); ?></time>
			<?php endif; ?>
		</li>
		<?php
	}

	private static function categories( array $counts, int $total ): void {
		$names = [
			'content' => __( 'Content', 'wp-history' ),
			'media' => __( 'Media', 'wp-history' ),
			'plugins' => __( 'Plugins', 'wp-history' ),
			'accounts' => __( 'Accounts and sign-ins', 'wp-history' ),
			'site' => __( 'Site administration', 'wp-history' ),
			'other' => __( 'Other', 'wp-history' ),
		];
		arsort( $counts, SORT_NUMERIC );
		?>
		<section class="wp-history-insights-panel">
			<h2><?php esc_html_e( 'Events by category', 'wp-history' ); ?></h2>
			<ul class="wp-history-insights-breakdown" role="list">
				<?php foreach ( $counts as $category => $count ) : ?>
					<?php if ( $count > 0 ) : ?>
						<li>
							<span><?php echo esc_html( $names[ $category ] ?? $names['other'] ); ?></span>
							<strong><?php echo esc_html( number_format_i18n( $count ) ); ?></strong>
							<span class="wp-history-insights-category-track" aria-hidden="true" style="--wp-history-category-share: <?php echo esc_attr( (string) round( 100 * $count / $total, 2 ) ); ?>%;"></span>
						</li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	private static function actors( array $actors, array $range ): void {
		?>
		<section class="wp-history-insights-panel">
			<h2><?php esc_html_e( 'Most active accounts', 'wp-history' ); ?></h2>
			<?php if ( ! $actors ) : ?>
				<p><?php esc_html_e( 'No events in this range were attributed to a WordPress account.', 'wp-history' ); ?></p>
			<?php else : ?>
				<ol class="wp-history-insights-actors" role="list">
					<?php foreach ( $actors as $actor ) : ?>
						<li>
							<a href="<?php echo esc_url( self::url( 'wp-history', $range + [ 'actor_id' => $actor['id'] ] ) ); ?>"><?php echo esc_html( Admin::actor_label( [ 'actor_id' => $actor['id'], 'actor_label' => $actor['label'] ] ) ); ?></a>
							<span>
								<?php
								printf(
									/* translators: %s: Number of events. */
									esc_html( _n( '%s event', '%s events', $actor['count'], 'wp-history' ) ),
									esc_html( number_format_i18n( $actor['count'] ) )
								);
								?>
							</span>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function peak_activity( array $weekdays, array $hours ): void {
		if ( ! $weekdays || ! $hours ) {
			return;
		}
		global $wp_locale;
		$weekday = (int) array_search( max( $weekdays ), $weekdays, true );
		$hour = (int) array_search( max( $hours ), $hours, true );
		$hour_name = wp_date( get_option( 'time_format' ), $hour * HOUR_IN_SECONDS, new \DateTimeZone( 'UTC' ) );
		?>
		<section class="wp-history-insights-panel wp-history-insights-peak">
			<h2><?php esc_html_e( 'Peak activity', 'wp-history' ); ?></h2>
			<dl>
				<div>
					<dt><?php esc_html_e( 'Busiest weekday', 'wp-history' ); ?></dt>
					<dd><?php echo esc_html( $wp_locale->get_weekday( $weekday % 7 ) ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Busiest hour starts at', 'wp-history' ); ?></dt>
					<dd><?php echo esc_html( $hour_name ); ?></dd>
				</div>
			</dl>
		</section>
		<?php
	}

	private static function date_label( string $date, string $format ): string {
		$local = new \DateTimeImmutable( $date, wp_timezone() );
		return wp_date( $format, $local->getTimestamp() );
	}

	private static function url( string $page, array $args ): string {
		return add_query_arg( [ 'page' => $page ] + $args, admin_url( 'admin.php' ) );
	}
}
