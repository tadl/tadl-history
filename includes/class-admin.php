<?php

namespace TADL\WPHistory;

defined( 'ABSPATH' ) || exit;

final class Admin {

	private const CAPABILITY = 'manage_options';
	private const PAGE = 'wp-history';
	private const PER_PAGE = 30;
	private static string $screen = '';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_styles' ) );
		add_action( 'wp_dashboard_setup', array( self::class, 'register_widget' ) );
		add_action( 'admin_post_wp_history_settings', array( self::class, 'save_settings' ) );
		add_action( 'admin_post_wp_history_pin', array( self::class, 'update_pin' ) );
	}

	public static function menu(): void {
		self::$screen = add_dashboard_page(
			__( 'WP History', 'wp-history' ),
			__( 'WP History', 'wp-history' ),
			self::CAPABILITY,
			self::PAGE,
			array( self::class, 'screen' )
		) ?: '';
	}

	public static function enqueue_styles( string $hook ): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! in_array( $hook, array( 'index.php', self::$screen ), true ) ) {
			return;
		}

		wp_enqueue_style( 'wp-history-admin', plugin_dir_url( __DIR__ ) . 'assets/admin.css', array(), VERSION );
	}

	public static function register_widget(): void {
		if ( current_user_can( self::CAPABILITY ) ) {
			wp_add_dashboard_widget( 'wp_history_recent_activity', __( 'WP History', 'wp-history' ), array( self::class, 'widget' ) );
		}
	}

	public static function widget(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$events = Store::recent( 7 );
		if ( $events ) :
			?>
			<ul class="wp-history-widget-events" role="list">
				<?php foreach ( $events as $event ) : ?>
					<li>
						<div><?php echo esc_html( $event['message'] ); ?></div>
						<div class="wp-history-widget-meta">
							<?php self::event_time( $event['occurred_at'], true ); ?>
							<span><?php echo esc_html( self::actor_label( $event ) ); ?></span>
							<?php if ( $event['pinned'] ) : ?>
								<strong><?php esc_html_e( 'Pinned', 'wp-history' ); ?></strong>
							<?php endif; ?>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p><?php esc_html_e( 'No activity recorded yet.', 'wp-history' ); ?></p>
		<?php endif; ?>
		<p class="wp-history-widget-footer"><a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'View activity log', 'wp-history' ); ?></a></p>
		<?php
	}

	public static function screen(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view WP History.', 'wp-history' ), '', array( 'response' => 403 ) );
		}

		$request = wp_unslash( $_GET );
		$settings = self::input( $request, 'tab' ) === 'settings';
		?>
		<div class="wrap wp-history-admin">
			<h1><?php esc_html_e( 'WP History', 'wp-history' ); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'WP History pages', 'wp-history' ); ?>">
				<a class="nav-tab<?php echo $settings ? '' : ' nav-tab-active'; ?>" <?php if ( ! $settings ) { echo 'aria-current="page"'; } ?> href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Activity log', 'wp-history' ); ?></a>
				<a class="nav-tab<?php echo $settings ? ' nav-tab-active' : ''; ?>" <?php if ( $settings ) { echo 'aria-current="page"'; } ?> href="<?php echo esc_url( self::url( array( 'tab' => 'settings' ) ) ); ?>"><?php esc_html_e( 'Settings', 'wp-history' ); ?></a>
			</nav>
			<?php self::notice( self::input( $request, 'wp_history_notice' ) ); ?>
			<?php
			if ( $settings ) {
				self::settings();
			} else {
				self::log( $request );
			}
			?>
		</div>
		<?php
	}

	private static function log( array $request ): void {
		$definitions = Store::definitions();
		$filters = self::filters( $request, $definitions );
		$page = self::page_number( $request );
		$result = Store::query( $filters, $page, self::PER_PAGE );
		$pages = intdiv( max( 0, $result['total'] - 1 ), self::PER_PAGE ) + 1;
		if ( $page > $pages ) {
			$page = $pages;
			$result = Store::query( $filters, $page, self::PER_PAGE );
		}
		$levels = self::levels();
		self::filter_form( $filters, $definitions, $levels );
		$show_pinned_hint = ! $filters['pinned'] && in_array( true, array_column( $result['events'], 'pinned' ), true );
		?>
		<p class="wp-history-result-count">
			<?php
			printf(
				/* translators: %s: Number of matching events. */
				esc_html( _n( '%s event', '%s events', $result['total'], 'wp-history' ) ),
				esc_html( number_format_i18n( $result['total'] ) )
			);
			?>
			<?php if ( $show_pinned_hint ) : ?>
				<span class="wp-history-sort-hint"><?php esc_html_e( 'Pinned events appear first.', 'wp-history' ); ?></span>
			<?php endif; ?>
		</p>
		<?php if ( ! $result['events'] ) : ?>
			<p class="wp-history-panel"><?php esc_html_e( 'No events found.', 'wp-history' ); ?></p>
			<?php
			return;
		endif;
		$filter_args = self::filter_args( $filters );
		$pin_return = self::filter_args( $filters, $page );
		?>
		<table class="wp-history-events widefat striped" role="table" aria-label="<?php esc_attr_e( 'Activity events', 'wp-history' ); ?>">
			<thead role="rowgroup">
				<tr role="row">
					<th scope="col" role="columnheader"><?php esc_html_e( 'When and who', 'wp-history' ); ?></th>
					<th scope="col" role="columnheader"><?php esc_html_e( 'Activity', 'wp-history' ); ?></th>
					<th scope="col" role="columnheader"><?php esc_html_e( 'Level', 'wp-history' ); ?></th>
					<th scope="col" role="columnheader"><?php esc_html_e( 'Actions', 'wp-history' ); ?></th>
				</tr>
			</thead>
			<tbody role="rowgroup">
				<?php foreach ( $result['events'] as $event ) : ?>
					<tr role="row">
						<td class="wp-history-event-meta" role="cell">
							<?php self::event_time( $event['occurred_at'] ); ?>
							<div>
								<a href="<?php echo esc_url( self::url( array_merge( $filter_args, array( 'actor_id' => (int) $event['actor_id'] ) ) ) ); ?>" title="<?php esc_attr_e( 'Filter by this actor', 'wp-history' ); ?>"><?php echo esc_html( self::actor_label( $event ) ); ?></a>
							</div>
						</td>
						<td class="wp-history-event-content" role="cell">
							<div class="wp-history-event-message"><?php echo esc_html( $event['message'] ); ?></div>
							<div class="wp-history-event-type"><?php echo esc_html( $definitions[ $event['event'] ]['label'] ?? $event['event'] ); ?></div>
							<?php self::details( $event ); ?>
						</td>
						<td class="wp-history-event-level" role="cell">
							<span class="wp-history-level wp-history-level-<?php echo esc_attr( $event['level'] ); ?>"><?php echo esc_html( $levels[ $event['level'] ] ?? $event['level'] ); ?></span>
						</td>
						<td class="wp-history-event-actions" role="cell"><?php self::pin_form( $event, $pin_return ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php self::pagination( $filters, $page, $pages ); ?>
		<?php
	}

	private static function filter_form( array $filters, array $definitions, array $levels ): void {
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'index.php' ) ); ?>" class="wp-history-panel wp-history-filter" aria-label="<?php esc_attr_e( 'Filter activity', 'wp-history' ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
			<div class="wp-history-filter-fields">
				<label class="wp-history-field">
					<span><?php esc_html_e( 'Search', 'wp-history' ); ?></span>
				<input type="search" name="search" maxlength="150" placeholder="<?php esc_attr_e( 'Message or actor name', 'wp-history' ); ?>" value="<?php echo esc_attr( $filters['search'] ); ?>">
				</label>
				<label class="wp-history-field">
					<span><?php esc_html_e( 'Event type', 'wp-history' ); ?></span>
					<select name="event">
						<option value=""><?php esc_html_e( 'All types', 'wp-history' ); ?></option>
						<?php foreach ( $definitions as $key => $definition ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['event'], $key ); ?>><?php echo esc_html( $definition['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label class="wp-history-field">
					<span><?php esc_html_e( 'Level', 'wp-history' ); ?></span>
					<select name="level">
						<option value=""><?php esc_html_e( 'All levels', 'wp-history' ); ?></option>
						<?php foreach ( $levels as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['level'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			<div class="wp-history-field">
				<label for="wp-history-actor"><?php esc_html_e( 'User ID', 'wp-history' ); ?></label>
				<input type="number" name="actor_id" id="wp-history-actor" min="0" step="1" aria-describedby="wp-history-actor-help" value="<?php echo esc_attr( (string) $filters['actor_id'] ); ?>">
					<small id="wp-history-actor-help"><?php esc_html_e( 'Use 0 for activity without a user ID.', 'wp-history' ); ?></small>
			</div>
				<label class="wp-history-field">
					<span><?php esc_html_e( 'From date', 'wp-history' ); ?></span>
					<input type="date" name="from" value="<?php echo esc_attr( $filters['from'] ); ?>">
				</label>
				<label class="wp-history-field">
					<span><?php esc_html_e( 'Through date', 'wp-history' ); ?></span>
					<input type="date" name="to" value="<?php echo esc_attr( $filters['to'] ); ?>">
				</label>
				<label class="wp-history-field">
					<span><?php esc_html_e( 'Sort by', 'wp-history' ); ?></span>
					<select name="orderby">
						<option value="date" <?php selected( $filters['orderby'], 'date' ); ?>><?php esc_html_e( 'Date', 'wp-history' ); ?></option>
						<option value="id" <?php selected( $filters['orderby'], 'id' ); ?>><?php esc_html_e( 'Event ID', 'wp-history' ); ?></option>
						<option value="level" <?php selected( $filters['orderby'], 'level' ); ?>><?php esc_html_e( 'Level', 'wp-history' ); ?></option>
					</select>
				</label>
				<label class="wp-history-field">
					<span><?php esc_html_e( 'Order', 'wp-history' ); ?></span>
					<select name="order">
						<option value="desc" <?php selected( $filters['order'], 'desc' ); ?>><?php esc_html_e( 'Descending', 'wp-history' ); ?></option>
						<option value="asc" <?php selected( $filters['order'], 'asc' ); ?>><?php esc_html_e( 'Ascending', 'wp-history' ); ?></option>
					</select>
				</label>
			</div>
			<div class="wp-history-filter-actions">
				<label><input type="checkbox" name="pinned" value="1" <?php checked( $filters['pinned'] ); ?>> <?php esc_html_e( 'Pinned events only', 'wp-history' ); ?></label>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Apply filters', 'wp-history' ); ?></button>
				<a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Reset filters', 'wp-history' ); ?></a>
			</div>
		</form>
		<?php
	}

	private static function details( array $event ): void {
		$fields = array( 'event_id' => (int) $event['id'] );
		if ( (int) $event['actor_id'] > 0 ) {
			$fields['actor_id'] = (int) $event['actor_id'];
		}
		if ( $event['ip_address'] !== '' && $event['ip_address'] !== null ) {
			$fields['ip_address'] = $event['ip_address'];
		}
		foreach ( $event['details'] as $key => $value ) {
			$fields[ $key === 'event_id' ? 'affected_event_id' : $key ] = $value;
		}
		$labels = array(
			'event_id' => __( 'Event ID', 'wp-history' ),
			'actor_id' => __( 'Actor user ID', 'wp-history' ),
			'user_id' => __( 'Affected user ID', 'wp-history' ),
			'affected_event_id' => __( 'Affected event ID', 'wp-history' ),
			'ip_address' => __( 'IP address', 'wp-history' ),
			'post_id' => __( 'Post ID', 'wp-history' ),
			'post_type' => __( 'Post type', 'wp-history' ),
			'previous_status' => __( 'Previous status', 'wp-history' ),
			'status' => __( 'Status', 'wp-history' ),
			'changed_fields' => __( 'Changed fields', 'wp-history' ),
			'role' => __( 'Role', 'wp-history' ),
			'plugin' => __( 'Plugin', 'wp-history' ),
			'network' => __( 'Network-wide', 'wp-history' ),
			'theme' => __( 'Theme', 'wp-history' ),
			'previous_theme' => __( 'Previous theme', 'wp-history' ),
			'version' => __( 'Version', 'wp-history' ),
			'term_id' => __( 'Term ID', 'wp-history' ),
			'taxonomy' => __( 'Taxonomy', 'wp-history' ),
			'comment_id' => __( 'Comment ID', 'wp-history' ),
			'setting' => __( 'Setting', 'wp-history' ),
			'retention_days' => __( 'Retention in days', 'wp-history' ),
			'ip_mode' => __( 'IP address recording', 'wp-history' ),
			'disabled_event_count' => __( 'Disabled event types', 'wp-history' ),
		);
		?>
		<details class="wp-history-details">
			<summary><?php esc_html_e( 'Details', 'wp-history' ); ?></summary>
			<dl>
				<?php foreach ( $fields as $key => $value ) : ?>
					<?php if ( is_bool( $value ) ) { $value = $value ? __( 'Yes', 'wp-history' ) : __( 'No', 'wp-history' ); } ?>
					<?php if ( is_scalar( $value ) ) : ?>
						<dt><?php echo esc_html( $labels[ $key ] ?? ucfirst( str_replace( '_', ' ', $key ) ) ); ?></dt>
						<dd><?php echo esc_html( (string) $value ); ?></dd>
					<?php endif; ?>
				<?php endforeach; ?>
			</dl>
		</details>
		<?php
	}

	private static function pin_form( array $event, array $return_args ): void {
		$id = (int) $event['id'];
		$pinned = $event['pinned'];
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wp_history_pin">
			<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $id ); ?>">
			<input type="hidden" name="set_pinned" value="<?php echo $pinned ? '0' : '1'; ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'wp_history_pin_' . $id ) ); ?>">
			<?php foreach ( $return_args as $key => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
			<?php endforeach; ?>
			<?php if ( $pinned ) : ?>
				<span class="wp-history-pin-label"><?php esc_html_e( 'Pinned', 'wp-history' ); ?></span>
				<button class="button button-small" type="submit" aria-label="<?php /* translators: %s: Event ID. */ printf( esc_attr__( 'Unpin event %s', 'wp-history' ), esc_attr( (string) $id ) ); ?>"><?php esc_html_e( 'Unpin', 'wp-history' ); ?></button>
			<?php else : ?>
				<button class="button button-small" type="submit" aria-label="<?php /* translators: %s: Event ID. */ printf( esc_attr__( 'Pin event %s', 'wp-history' ), esc_attr( (string) $id ) ); ?>"><?php esc_html_e( 'Pin', 'wp-history' ); ?></button>
			<?php endif; ?>
		</form>
		<?php
	}

	private static function pagination( array $filters, int $page, int $pages ): void {
		if ( $pages <= 1 ) {
			return;
		}
		?>
		<nav class="wp-history-pagination" aria-label="<?php esc_attr_e( 'Activity log pages', 'wp-history' ); ?>">
			<?php if ( $page > 1 ) : ?>
				<a class="button" href="<?php echo esc_url( self::url( self::filter_args( $filters, $page - 1 ) ) ); ?>"><?php esc_html_e( 'Previous', 'wp-history' ); ?></a>
			<?php endif; ?>
			<span>
				<?php
				printf(
					/* translators: 1: Current page number. 2: Total number of pages. */
					esc_html__( 'Page %1$s of %2$s', 'wp-history' ),
					esc_html( number_format_i18n( $page ) ),
					esc_html( number_format_i18n( $pages ) )
				);
				?>
			</span>
			<?php if ( $page < $pages ) : ?>
				<a class="button" href="<?php echo esc_url( self::url( self::filter_args( $filters, $page + 1 ) ) ); ?>"><?php esc_html_e( 'Next', 'wp-history' ); ?></a>
			<?php endif; ?>
		</nav>
		<?php
	}

	private static function settings(): void {
		$settings = Store::settings();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wp-history-panel wp-history-settings">
			<input type="hidden" name="action" value="wp_history_settings">
			<?php wp_nonce_field( 'wp_history_settings', '_wpnonce', false ); ?>
			<h2><?php esc_html_e( 'Retention and privacy', 'wp-history' ); ?></h2>
			<label class="wp-history-field">
				<span><?php esc_html_e( 'Retention in days', 'wp-history' ); ?></span>
				<input type="number" name="retention_days" min="0" max="3650" step="1" required value="<?php echo esc_attr( (string) $settings['retention_days'] ); ?>" aria-describedby="wp-history-retention-help">
			</label>
			<p id="wp-history-retention-help" class="description"><?php esc_html_e( 'Enter 0 to keep events indefinitely. Pinned events are kept until unpinned.', 'wp-history' ); ?></p>
			<label class="wp-history-field">
				<span><?php esc_html_e( 'IP address recording', 'wp-history' ); ?></span>
				<select name="ip_mode" aria-describedby="wp-history-ip-help">
					<option value="off" <?php selected( $settings['ip_mode'], 'off' ); ?>><?php esc_html_e( 'Off', 'wp-history' ); ?></option>
					<option value="masked" <?php selected( $settings['ip_mode'], 'masked' ); ?>><?php esc_html_e( 'Masked', 'wp-history' ); ?></option>
					<option value="full" <?php selected( $settings['ip_mode'], 'full' ); ?>><?php esc_html_e( 'Full address', 'wp-history' ); ?></option>
				</select>
			</label>
			<p id="wp-history-ip-help" class="description"><?php esc_html_e( 'Applies to new events. Previously recorded addresses stay with their events until those events expire.', 'wp-history' ); ?></p>
			<fieldset class="wp-history-recording">
				<legend><?php esc_html_e( 'Recorded event types', 'wp-history' ); ?></legend>
				<p class="description"><?php esc_html_e( 'Choose which activity to record. Changes to WP History settings and pinned events are always recorded.', 'wp-history' ); ?></p>
				<div class="wp-history-event-options">
					<?php foreach ( Capture::definitions() as $key => $definition ) : ?>
						<label>
							<input type="checkbox" name="recorded_events[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( ! in_array( $key, $settings['disabled_events'], true ) ); ?>>
							<?php echo esc_html( $definition['label'] ); ?>
						</label>
					<?php endforeach; ?>
				</div>
			</fieldset>
			<?php submit_button( __( 'Save settings', 'wp-history' ) ); ?>
		</form>
		<?php
	}

	public static function save_settings(): void {
		self::require_post();
		check_admin_referer( 'wp_history_settings' );
		$post = wp_unslash( $_POST );
		$retention = filter_var( self::input( $post, 'retention_days' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0, 'max_range' => 3650 ) ) );
		$ip_mode = self::input( $post, 'ip_mode' );
		$recorded = isset( $post['recorded_events'] ) && is_array( $post['recorded_events'] )
			? array_filter( $post['recorded_events'], 'is_string' )
			: array();
		$notice = 'settings_error';
		if ( $retention !== false && in_array( $ip_mode, array( 'off', 'masked', 'full' ), true ) ) {
			$saved = Store::save_settings(
				array(
					'retention_days' => $retention,
					'ip_mode' => $ip_mode,
					'disabled_events' => array_values( array_diff( array_keys( Capture::definitions() ), $recorded ) ),
				)
			);
			$notice = $saved ? 'settings_saved' : 'settings_error';
		}
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'wp_history_notice' => $notice ) ) );
		exit;
	}

	public static function update_pin(): void {
		self::require_post();
		$post = wp_unslash( $_POST );
		$id = (int) self::input( $post, 'event_id' );
		check_admin_referer( 'wp_history_pin_' . $id );
		$target = self::input( $post, 'set_pinned' );
		$notice = 'pin_error';
		if ( $id > 0 && in_array( $target, array( '0', '1' ), true ) && Store::set_pinned( $id, $target === '1' ) ) {
			$notice = $target === '1' ? 'pinned' : 'unpinned';
		}
		$args = self::filter_args( self::filters( $post, Store::definitions() ), self::page_number( $post ) );
		$args['wp_history_notice'] = $notice;
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	private static function require_post(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change WP History.', 'wp-history' ), '', array( 'response' => 403 ) );
		}
		if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
			wp_die( esc_html__( 'Submit this action from the WP History page.', 'wp-history' ), '', array( 'response' => 405 ) );
		}
	}

	private static function filters( array $request, array $definitions ): array {
		$event = self::input( $request, 'event' );
		$level = self::input( $request, 'level' );
		$actor = self::input( $request, 'actor_id' );
		$sort = self::input( $request, 'orderby' );
		return array(
			'search' => wp_html_excerpt( sanitize_text_field( self::input( $request, 'search' ) ), 150 ),
			'event' => isset( $definitions[ $event ] ) ? $event : '',
			'level' => isset( self::levels()[ $level ] ) ? $level : '',
			'actor_id' => preg_match( '/^\d{1,19}$/D', $actor ) ? (int) $actor : '',
			'from' => self::date_filter( self::input( $request, 'from' ) ),
			'to' => self::date_filter( self::input( $request, 'to' ) ),
			'pinned' => self::input( $request, 'pinned' ) === '1',
			'orderby' => in_array( $sort, array( 'date', 'id', 'level' ), true ) ? $sort : 'date',
			'order' => self::input( $request, 'order' ) === 'asc' ? 'asc' : 'desc',
		);
	}

	private static function filter_args( array $filters, int $page = 1 ): array {
		$args = array_filter( $filters, static fn( $value ) => $value !== '' && $value !== false );
		if ( isset( $args['pinned'] ) ) {
			$args['pinned'] = '1';
		}
		if ( $args['orderby'] === 'date' ) {
			unset( $args['orderby'] );
		}
		if ( $args['order'] === 'desc' ) {
			unset( $args['order'] );
		}
		if ( $page > 1 ) {
			$args['paged'] = $page;
		}
		return $args;
	}

	private static function date_filter( string $value ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts ) ) {
			return '';
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $value : '';
	}

	private static function page_number( array $request ): int {
		return min( intdiv( PHP_INT_MAX, self::PER_PAGE ), max( 1, (int) self::input( $request, 'paged' ) ) );
	}

	private static function input( array $request, string $key ): string {
		return isset( $request[ $key ] ) && is_string( $request[ $key ] ) ? $request[ $key ] : '';
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'index.php' ) );
	}

	private static function notice( string $key ): void {
		$messages = array(
			'settings_saved' => __( 'WP History settings saved.', 'wp-history' ),
			'settings_error' => __( 'WP History could not save these settings.', 'wp-history' ),
			'pinned' => __( 'Event pinned.', 'wp-history' ),
			'unpinned' => __( 'Event unpinned.', 'wp-history' ),
			'pin_error' => __( 'WP History could not change the pinned status of this event.', 'wp-history' ),
		);
		if ( isset( $messages[ $key ] ) ) {
			wp_admin_notice( $messages[ $key ], array( 'type' => str_ends_with( $key, '_error' ) ? 'error' : 'success', 'dismissible' => true ) );
		}
	}

	private static function levels(): array {
		return array(
			'info' => __( 'Info', 'wp-history' ),
			'notice' => __( 'Notice', 'wp-history' ),
			'warning' => __( 'Warning', 'wp-history' ),
		);
	}

	private static function actor_label( array $event ): string {
		if ( $event['actor_label'] !== '' ) {
			return $event['actor_label'];
		}
		if ( (int) $event['actor_id'] > 0 ) {
			/* translators: %s: User ID. */
			return sprintf( __( 'User %s', 'wp-history' ), number_format_i18n( (int) $event['actor_id'] ) );
		}
		return __( 'No user', 'wp-history' );
	}

	private static function event_time( string $utc, bool $relative = false ): void {
		$timestamp = strtotime( $utc . ' UTC' );
		if ( $timestamp === false ) {
			return;
		}
		$absolute = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
		/* translators: %s: Elapsed time, such as "2 hours". */
		$label = $relative ? sprintf( __( '%s ago', 'wp-history' ), human_time_diff( $timestamp ) ) : $absolute;
		?>
		<time datetime="<?php echo esc_attr( gmdate( DATE_W3C, $timestamp ) ); ?>" title="<?php echo esc_attr( $absolute ); ?>"><?php echo esc_html( $label ); ?></time>
		<?php
	}
}
