<?php
/**
 * Capture WordPress activity using core hooks.
 *
 * @package WP_History
 */

namespace TADL\WPHistory;

use WP_Comment;
use WP_Error;
use WP_Post;
use WP_Theme;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Capture {
	private static array $menus_saved = array();

	public static function register(): void {
		add_action( 'wp_after_insert_post', array( self::class, 'after_insert_post' ), 10, 4 );
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 10, 2 );
		add_action( 'add_attachment', array( self::class, 'media_added' ) );
		add_action( 'attachment_updated', array( self::class, 'media_updated' ), 10, 3 );

		add_action( 'wp_login', array( self::class, 'login' ), 10, 2 );
		add_action( 'wp_logout', array( self::class, 'logout' ) );
		add_action( 'wp_login_failed', array( self::class, 'login_failed' ), 10, 2 );
		add_action( 'user_register', array( self::class, 'user_event' ) );
		add_action( 'profile_update', array( self::class, 'user_event' ) );
		add_action( 'deleted_user', array( self::class, 'user_event' ) );
		add_action( 'add_user_role', array( self::class, 'role_changed' ), 10, 2 );
		add_action( 'remove_user_role', array( self::class, 'role_changed' ), 10, 2 );
		add_action( 'after_password_reset', array( self::class, 'password_reset' ) );
		add_action( 'wp_create_application_password', array( self::class, 'application_password_changed' ) );
		add_action( 'wp_delete_application_password', array( self::class, 'application_password_changed' ) );

		add_action( 'activated_plugin', array( self::class, 'plugin_activation' ), 10, 2 );
		add_action( 'deactivated_plugin', array( self::class, 'plugin_activation' ), 10, 2 );
		add_action( 'deleted_plugin', array( self::class, 'extension_deleted' ), 10, 2 );
		add_action( 'deleted_theme', array( self::class, 'extension_deleted' ), 10, 2 );
		add_action( 'switch_theme', array( self::class, 'theme_switched' ), 10, 3 );
		add_filter( 'upgrader_install_package_result', array( self::class, 'extension_installed' ), PHP_INT_MAX, 2 );
		add_action( '_core_updated_successfully', array( self::class, 'core_updated' ) );
		foreach ( array( 'auto_update_plugins', 'auto_update_themes' ) as $option ) {
			add_action( 'add_site_option_' . $option, array( self::class, 'extension_auto_updates_changed' ), 10, 2 );
			add_action( 'update_site_option_' . $option, array( self::class, 'extension_auto_updates_changed' ), 10, 3 );
		}

		add_action( 'created_term', array( self::class, 'term_event' ), 10, 3 );
		add_action( 'edited_term', array( self::class, 'term_event' ), 10, 3 );
		add_action( 'delete_term', array( self::class, 'term_event' ), 10, 3 );
		add_action( 'wp_insert_comment', array( self::class, 'comment_event' ), 10, 2 );
		add_action( 'edit_comment', array( self::class, 'comment_edited' ) );
		add_action( 'deleted_comment', array( self::class, 'comment_event' ), 10, 2 );
		add_action( 'transition_comment_status', array( self::class, 'comment_status_changed' ), 10, 3 );
		add_action( 'wp_create_nav_menu', array( self::class, 'menu_changed' ) );
		add_action( 'wp_update_nav_menu', array( self::class, 'menu_changed' ) );
		add_action( 'wp_update_nav_menu_item', array( self::class, 'menu_changed' ) );
		add_action( 'wp_delete_nav_menu', array( self::class, 'menu_changed' ) );
		add_action( 'updated_option', array( self::class, 'option_changed' ) );
		add_action( 'added_option', array( self::class, 'option_changed' ) );
		add_action( 'deleted_option', array( self::class, 'option_changed' ) );
	}

	public static function definitions(): array {
		return array(
			'post_created'           => array( 'label' => __( 'Content created', 'wp-history' ), 'level' => 'info' ),
			'post_updated'           => array( 'label' => __( 'Content edited', 'wp-history' ), 'level' => 'info' ),
			'post_status_changed'   => array( 'label' => __( 'Content status changed', 'wp-history' ), 'level' => 'notice' ),
			'post_trashed'           => array( 'label' => __( 'Content trashed', 'wp-history' ), 'level' => 'notice' ),
			'post_restored'          => array( 'label' => __( 'Content restored', 'wp-history' ), 'level' => 'notice' ),
			'post_deleted'           => array( 'label' => __( 'Content deleted', 'wp-history' ), 'level' => 'warning' ),
			'media_added'            => array( 'label' => __( 'Media added', 'wp-history' ), 'level' => 'info' ),
			'media_updated'          => array( 'label' => __( 'Media edited', 'wp-history' ), 'level' => 'info' ),
			'media_deleted'          => array( 'label' => __( 'Media deleted', 'wp-history' ), 'level' => 'warning' ),
			'login'                  => array( 'label' => __( 'Login', 'wp-history' ), 'level' => 'info' ),
			'logout'                 => array( 'label' => __( 'Logout', 'wp-history' ), 'level' => 'info' ),
			'login_failed'           => array( 'label' => __( 'Failed login', 'wp-history' ), 'level' => 'warning' ),
			'user_created'           => array( 'label' => __( 'User created', 'wp-history' ), 'level' => 'notice' ),
			'user_updated'           => array( 'label' => __( 'User profile saved', 'wp-history' ), 'level' => 'info' ),
			'user_deleted'           => array( 'label' => __( 'User deleted', 'wp-history' ), 'level' => 'warning' ),
			'user_role_changed'      => array( 'label' => __( 'User role changed', 'wp-history' ), 'level' => 'warning' ),
			'user_password_reset'    => array( 'label' => __( 'Password reset', 'wp-history' ), 'level' => 'notice' ),
			'user_application_password_created' => array( 'label' => __( 'Application password created', 'wp-history' ), 'level' => 'notice' ),
			'user_application_password_revoked' => array( 'label' => __( 'Application password revoked', 'wp-history' ), 'level' => 'notice' ),
			'plugin_activated'       => array( 'label' => __( 'Plugin activated', 'wp-history' ), 'level' => 'notice' ),
			'plugin_deactivated'     => array( 'label' => __( 'Plugin deactivated', 'wp-history' ), 'level' => 'notice' ),
			'plugin_installed'       => array( 'label' => __( 'Plugin installed', 'wp-history' ), 'level' => 'notice' ),
			'plugin_updated'         => array( 'label' => __( 'Plugin updated', 'wp-history' ), 'level' => 'notice' ),
			'plugin_deleted'         => array( 'label' => __( 'Plugin deleted', 'wp-history' ), 'level' => 'warning' ),
			'plugin_auto_update_changed' => array( 'label' => __( 'Plugin auto-update setting changed', 'wp-history' ), 'level' => 'notice' ),
			'theme_switched'         => array( 'label' => __( 'Theme switched', 'wp-history' ), 'level' => 'notice' ),
			'theme_installed'        => array( 'label' => __( 'Theme installed', 'wp-history' ), 'level' => 'notice' ),
			'theme_updated'          => array( 'label' => __( 'Theme updated', 'wp-history' ), 'level' => 'notice' ),
			'theme_deleted'          => array( 'label' => __( 'Theme deleted', 'wp-history' ), 'level' => 'warning' ),
			'theme_auto_update_changed' => array( 'label' => __( 'Theme auto-update setting changed', 'wp-history' ), 'level' => 'notice' ),
			'core_updated'           => array( 'label' => __( 'WordPress updated', 'wp-history' ), 'level' => 'notice' ),
			'term_created'           => array( 'label' => __( 'Taxonomy term created', 'wp-history' ), 'level' => 'info' ),
			'term_updated'           => array( 'label' => __( 'Taxonomy term edited', 'wp-history' ), 'level' => 'info' ),
			'term_deleted'           => array( 'label' => __( 'Taxonomy term deleted', 'wp-history' ), 'level' => 'notice' ),
			'comment_added'          => array( 'label' => __( 'Comment added', 'wp-history' ), 'level' => 'info' ),
			'comment_edited'         => array( 'label' => __( 'Comment edited', 'wp-history' ), 'level' => 'info' ),
			'comment_status_changed' => array( 'label' => __( 'Comment status changed', 'wp-history' ), 'level' => 'notice' ),
			'comment_deleted'       => array( 'label' => __( 'Comment deleted', 'wp-history' ), 'level' => 'notice' ),
			'menu_created'          => array( 'label' => __( 'Classic navigation menu created', 'wp-history' ), 'level' => 'notice' ),
			'menu_saved'            => array( 'label' => __( 'Classic navigation menu saved', 'wp-history' ), 'level' => 'info' ),
			'menu_deleted'          => array( 'label' => __( 'Classic navigation menu deleted', 'wp-history' ), 'level' => 'notice' ),
			'widget_layout_changed' => array( 'label' => __( 'Widget layout changed', 'wp-history' ), 'level' => 'info' ),
			'widget_settings_changed' => array( 'label' => __( 'Widget settings changed', 'wp-history' ), 'level' => 'info' ),
			'setting_changed'        => array( 'label' => __( 'WordPress setting changed', 'wp-history' ), 'level' => 'notice' ),
		) + UpdateDiscovery::definitions();
	}

	public static function after_insert_post( int $post_id, WP_Post $post, bool $update, ?WP_Post $before ): void {
		if ( 'attachment' !== $post->post_type ) {
			self::post_saved( $post, $before );
		}
	}

	public static function media_added( int $post_id ): void {
		$post = get_post( $post_id );
		if ( $post ) {
			self::post_saved( $post, null );
		}
	}

	public static function media_updated( int $post_id, WP_Post $post, WP_Post $before ): void {
		self::post_saved( $post, $before );
	}

	private static function post_saved( WP_Post $post, ?WP_Post $before ): void {
		if ( ! self::track_post( $post ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}

		$media = 'attachment' === $post->post_type;
		$details = self::post_details( $post );
		$subject = self::post_subject( $post );
		if ( ! $before || 'auto-draft' === $before->post_status ) {
			/* translators: %s: content or media label and ID. */
			$message = $media ? __( 'Added %s.', 'wp-history' ) : __( 'Created %s.', 'wp-history' );
			Store::record( $media ? 'media_added' : 'post_created', sprintf( $message, $subject ), $details );
			return;
		}

		if ( $before->post_status !== $post->post_status ) {
			$details['previous_status'] = $before->post_status;
			if ( 'trash' === $post->post_status ) {
				/* translators: %s: content or media label and ID. */
				Store::record( 'post_trashed', sprintf( __( 'Moved %s to the trash.', 'wp-history' ), $subject ), $details );
			} elseif ( 'trash' === $before->post_status ) {
				/* translators: %s: content or media label and ID. */
				Store::record( 'post_restored', sprintf( __( 'Restored %s from the trash.', 'wp-history' ), $subject ), $details );
			} else {
				/* translators: 1: content label and ID, 2: old status, 3: new status. */
				$message = sprintf( __( 'Changed %1$s from %2$s to %3$s.', 'wp-history' ), $subject, self::post_status_label( $before->post_status ), self::post_status_label( $post->post_status ) );
				Store::record( 'post_status_changed', $message, $details );
			}
			return;
		}

		// Compare values in memory. The audit record contains field identifiers only.
		$changed = array();
		foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_author', 'post_parent', 'post_date_gmt', 'post_password', 'comment_status', 'ping_status', 'menu_order', 'post_mime_type' ) as $field ) {
			if ( $post->$field !== $before->$field ) {
				$changed[] = $field;
			}
		}
		if ( $changed ) {
			$details['changed_fields'] = implode( ', ', $changed );
			/* translators: %s: content or media label and ID. */
			Store::record( $media ? 'media_updated' : 'post_updated', sprintf( __( 'Updated %s.', 'wp-history' ), $subject ), $details );
		}
	}

	public static function post_deleted( int $post_id, WP_Post $post ): void {
		if ( self::track_post( $post ) ) {
			$event = 'attachment' === $post->post_type ? 'media_deleted' : 'post_deleted';
			/* translators: %s: content or media label and ID. */
			Store::record( $event, sprintf( __( 'Permanently deleted %s.', 'wp-history' ), self::post_subject( $post ) ), self::post_details( $post ) );
		}
	}

	private static function track_post( WP_Post $post ): bool {
		if ( in_array( $post->post_type, array( 'revision', 'user_request', 'oembed_cache', 'customize_changeset' ), true ) || 'auto-draft' === $post->post_status ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		return $type && ( $type->show_ui || $type->public || 'attachment' === $post->post_type );
	}

	private static function post_subject( WP_Post $post ): string {
		$type = get_post_type_object( $post->post_type );
		/* translators: 1: content type such as Page, 2: content ID. */
		$subject = sprintf( __( '%1$s #%2$d', 'wp-history' ), $type->labels->singular_name, $post->ID );
		if ( 'publish' === $post->post_status && '' === $post->post_password && is_post_type_viewable( $type ) && '' !== trim( $post->post_title ) ) {
			/* translators: 1: content label and ID, 2: public content title. */
			$subject = sprintf( __( '%1$s “%2$s”', 'wp-history' ), $subject, $post->post_title );
		}
		return $subject;
	}

	private static function post_details( WP_Post $post ): array {
		return array( 'post_id' => $post->ID, 'post_type' => $post->post_type, 'status' => $post->post_status );
	}

	private static function post_status_label( string $status ): string {
		$object = get_post_status_object( $status );
		return $object ? $object->label : $status;
	}

	public static function login( string $ignored_username, WP_User $user ): void {
		Store::record( 'login', __( 'Logged in to WordPress.', 'wp-history' ), array(), $user->ID );
	}

	public static function logout( int $user_id ): void {
		if ( $user_id > 0 ) {
			Store::record( 'logout', __( 'Logged out of WordPress.', 'wp-history' ), array(), $user_id );
		}
	}

	public static function login_failed( $username = '', $error = null ): void {
		// Sample failed attempts per site to limit noise during login bursts.
		if ( get_transient( 'wp_history_recent_failed_login' ) ) {
			return;
		}

		$username = is_string( $username ) ? wp_html_excerpt( sanitize_text_field( $username ), 191, '' ) : '';
		// Authentication plugins can include sensitive values in error text and data.
		$code = $error instanceof WP_Error ? $error->get_error_code() : '';
		$code = is_string( $code ) || is_int( $code ) ? (string) $code : '';
		$code = preg_match( '/^[a-z0-9][a-z0-9_.-]{0,63}$/iD', $code ) ? $code : 'authentication_failed';
		$reason = match ( $code ) {
			'invalid_username' => __( 'username does not exist', 'wp-history' ),
			'invalid_email' => __( 'email address does not exist', 'wp-history' ),
			'incorrect_password' => __( 'incorrect password', 'wp-history' ),
			'empty_username' => __( 'username is empty', 'wp-history' ),
			'empty_password' => __( 'password is empty', 'wp-history' ),
			'authentication_failed' => __( 'authentication failed', 'wp-history' ),
			'spammer_account' => __( 'account marked as spam', 'wp-history' ),
			'expired_session' => __( 'session expired', 'wp-history' ),
			'application_passwords_disabled' => __( 'application passwords are disabled', 'wp-history' ),
			'application_passwords_disabled_for_user' => __( 'application passwords are disabled for this account', 'wp-history' ),
			/* translators: %s: Authentication error code. */
			default => sprintf( __( 'authentication rejected, code %s', 'wp-history' ), $code ),
		};
		$message = $username === ''
			/* translators: %s: Reason the login failed. */
			? sprintf( __( 'Failed to log in (%s).', 'wp-history' ), $reason )
			/* translators: 1: Attempted login identifier, 2: Reason the login failed. */
			: sprintf( __( 'Failed to log in as "%1$s" (%2$s).', 'wp-history' ), $username, $reason );
		$details = array( 'attempted_username' => $username, 'failure_reason' => $reason, 'failure_code' => $code );
		if ( Store::record( 'login_failed', $message, $details, 0, __( 'Visitor', 'wp-history' ) ) ) {
			set_transient( 'wp_history_recent_failed_login', 1, MINUTE_IN_SECONDS );
		}
	}

	public static function user_event( int $user_id ): void {
		$details = array( 'user_id' => $user_id );
		switch ( current_filter() ) {
			case 'user_register':
				/* translators: %d: user account ID. */
				Store::record( 'user_created', sprintf( __( 'Created user account #%d.', 'wp-history' ), $user_id ), $details );
				break;
			case 'profile_update':
				/* translators: %d: user account ID. */
				Store::record( 'user_updated', sprintf( __( 'Saved the profile for user #%d.', 'wp-history' ), $user_id ), $details );
				break;
			case 'deleted_user':
				/* translators: %d: user account ID. */
				Store::record( 'user_deleted', sprintf( __( 'Deleted user account #%d.', 'wp-history' ), $user_id ), $details );
				break;
		}
	}

	public static function role_changed( int $user_id, string $role ): void {
		/* translators: 1: role slug, 2: user account ID. */
		$message = 'add_user_role' === current_filter() ? __( 'Granted the %1$s role to user #%2$d.', 'wp-history' ) : __( 'Removed the %1$s role from user #%2$d.', 'wp-history' );
		Store::record( 'user_role_changed', sprintf( $message, $role, $user_id ), array( 'user_id' => $user_id, 'role' => $role ) );
	}

	public static function password_reset( WP_User $user ): void {
		/* translators: %d: User account ID. */
		$message = sprintf( __( 'Reset the password for user #%d.', 'wp-history' ), $user->ID );
		Store::record( 'user_password_reset', $message, array( 'user_id' => $user->ID ) );
	}

	public static function application_password_changed( int $user_id ): void {
		$created = 'wp_create_application_password' === current_filter();
		/* translators: %d: User account ID. */
		$message = $created ? __( 'Created an application password for user #%d.', 'wp-history' ) : __( 'Revoked an application password for user #%d.', 'wp-history' );
		Store::record( $created ? 'user_application_password_created' : 'user_application_password_revoked', sprintf( $message, $user_id ), array( 'user_id' => $user_id ) );
	}

	public static function plugin_activation( string $plugin, bool $network ): void {
		$activate = 'activated_plugin' === current_filter();
		/* translators: %s: plugin basename. */
		$message = $activate ? __( 'Activated plugin %s.', 'wp-history' ) : __( 'Deactivated plugin %s.', 'wp-history' );
		Store::record( $activate ? 'plugin_activated' : 'plugin_deactivated', sprintf( $message, $plugin ), array( 'plugin' => $plugin, 'network' => $network ) );
	}

	public static function extension_deleted( string $extension, bool $deleted ): void {
		if ( ! $deleted ) {
			return;
		}
		$plugin = 'deleted_plugin' === current_filter();
		/* translators: %s: plugin basename or theme slug. */
		$message = $plugin ? __( 'Deleted plugin %s.', 'wp-history' ) : __( 'Deleted theme %s.', 'wp-history' );
		Store::record( $plugin ? 'plugin_deleted' : 'theme_deleted', sprintf( $message, $extension ), array( ( $plugin ? 'plugin' : 'theme' ) => $extension ) );
	}

	public static function theme_switched( string $ignored_name, WP_Theme $theme, WP_Theme $before ): void {
		$stylesheet = $theme->get_stylesheet();
		$previous = $before->get_stylesheet();
		if ( $previous !== $stylesheet ) {
			/* translators: 1: old theme slug, 2: new theme slug. */
			Store::record( 'theme_switched', sprintf( __( 'Switched themes from %1$s to %2$s.', 'wp-history' ), $previous, $stylesheet ), array( 'theme' => $stylesheet, 'previous_theme' => $previous ) );
		}
	}

	/**
	 * Observe package results for both individual and bulk installers without changing their result.
	 *
	 * @param mixed $result  Upgrader package installation result.
	 * @param array $context Operation metadata supplied by WordPress.
	 * @return mixed The original package installation result.
	 */
	public static function extension_installed( $result, array $context ) {
		if ( ! is_array( $result ) || empty( $result['destination_name'] ) ) {
			return $result;
		}

		// Bulk upgrades identify each item but omit the operation and type keys.
		$type = $context['type'] ?? ( isset( $context['plugin'] ) ? 'plugin' : ( isset( $context['theme'] ) ? 'theme' : '' ) );
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return $result;
		}

		$action = $context['action'] ?? 'update';
		$name = $context[ $type ] ?? $result['destination_name'];
		$messages = array(
			/* translators: %s: plugin basename or theme slug. */
			'plugin_installed' => __( 'Installed plugin %s.', 'wp-history' ),
			'plugin_updated'   => __( 'Updated plugin %s.', 'wp-history' ),
			'theme_installed'  => __( 'Installed theme %s.', 'wp-history' ),
			'theme_updated'    => __( 'Updated theme %s.', 'wp-history' ),
		);
		$event = $type . '_' . ( 'install' === $action ? 'installed' : 'updated' );
		if ( in_array( $action, array( 'install', 'update' ), true ) && isset( $messages[ $event ] ) && is_string( $name ) && '' !== $name ) {
			Store::record( $event, sprintf( $messages[ $event ], $name ), array( $type => $name ) );
		}
		return $result;
	}

	public static function core_updated( string $version ): void {
		/* translators: %s: WordPress version. */
		Store::record( 'core_updated', sprintf( __( 'Updated WordPress to %s.', 'wp-history' ), $version ), array( 'version' => $version ) );
	}

	public static function extension_auto_updates_changed( string $option, $value, $old_value = array() ): void {
		$plugin = 'auto_update_plugins' === $option;
		$before = array_filter( (array) $old_value, 'is_string' );
		$after = array_filter( (array) $value, 'is_string' );
		foreach ( array_unique( array_diff( $after, $before ) ) as $extension ) {
			self::extension_auto_update_event( $plugin, $extension, true );
		}
		foreach ( array_unique( array_diff( $before, $after ) ) as $extension ) {
			self::extension_auto_update_event( $plugin, $extension, false );
		}
	}

	private static function extension_auto_update_event( bool $plugin, string $extension, bool $enabled ): void {
		if ( ! preg_match( '#\A[a-zA-Z0-9_.-]+(?:/[a-zA-Z0-9_.-]+)*\z#', $extension ) || validate_file( $extension ) !== 0 || ( $plugin && ! str_ends_with( $extension, '.php' ) ) ) {
			return;
		}

		if ( $plugin ) {
			/* translators: %s: Plugin basename. */
			$message = $enabled ? __( 'Enabled automatic updates for plugin %s.', 'wp-history' ) : __( 'Disabled automatic updates for plugin %s.', 'wp-history' );
		} else {
			/* translators: %s: Theme slug. */
			$message = $enabled ? __( 'Enabled automatic updates for theme %s.', 'wp-history' ) : __( 'Disabled automatic updates for theme %s.', 'wp-history' );
		}

		Store::record(
			$plugin ? 'plugin_auto_update_changed' : 'theme_auto_update_changed',
			sprintf( $message, $extension ),
			array( ( $plugin ? 'plugin' : 'theme' ) => $extension, 'status' => $enabled ? 'enabled' : 'disabled' )
		);
	}

	public static function menu_changed( int $menu_id ): void {
		if ( $menu_id < 1 ) {
			return;
		}

		$details = array( 'term_id' => $menu_id, 'taxonomy' => 'nav_menu' );
		switch ( current_filter() ) {
			case 'wp_create_nav_menu':
				/* translators: %d: Classic navigation menu ID. */
				Store::record( 'menu_created', sprintf( __( 'Created classic navigation menu #%d.', 'wp-history' ), $menu_id ), $details );
				break;
			case 'wp_delete_nav_menu':
				/* translators: %d: Classic navigation menu ID. */
				Store::record( 'menu_deleted', sprintf( __( 'Deleted classic navigation menu #%d.', 'wp-history' ), $menu_id ), $details );
				break;
			default:
				// The menu editor calls the update hooks for the menu and each of its items.
				if ( ! isset( self::$menus_saved[ $menu_id ] ) ) {
					self::$menus_saved[ $menu_id ] = true;
					/* translators: %d: Classic navigation menu ID. */
					Store::record( 'menu_saved', sprintf( __( 'Saved classic navigation menu #%d.', 'wp-history' ), $menu_id ), $details );
				}
		}
	}

	public static function term_event( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
		$type = get_taxonomy( $taxonomy );
		if ( ! $type || ( ! $type->public && ! $type->show_ui ) ) {
			return;
		}
		$details = array( 'term_id' => $term_id, 'taxonomy' => $taxonomy );
		/* translators: 1: taxonomy type such as Category, 2: term ID. */
		$subject = sprintf( __( '%1$s #%2$d', 'wp-history' ), $type->labels->singular_name, $term_id );
		switch ( current_filter() ) {
			case 'created_term':
				/* translators: %s: taxonomy label and term ID. */
				Store::record( 'term_created', sprintf( __( 'Created %s.', 'wp-history' ), $subject ), $details );
				break;
			case 'edited_term':
				/* translators: %s: taxonomy label and term ID. */
				Store::record( 'term_updated', sprintf( __( 'Updated %s.', 'wp-history' ), $subject ), $details );
				break;
			case 'delete_term':
				/* translators: %s: taxonomy label and term ID. */
				Store::record( 'term_deleted', sprintf( __( 'Deleted %s.', 'wp-history' ), $subject ), $details );
				break;
		}
	}

	public static function comment_event( int $comment_id, WP_Comment $comment ): void {
		if ( ! self::track_comment( $comment ) ) {
			return;
		}
		$adding = 'wp_insert_comment' === current_filter();
		/* translators: %d: comment ID. */
		$message = $adding ? __( 'Added comment #%d.', 'wp-history' ) : __( 'Deleted comment #%d.', 'wp-history' );
		Store::record( $adding ? 'comment_added' : 'comment_deleted', sprintf( $message, $comment_id ), self::comment_details( $comment ) );
	}

	public static function comment_edited( int $comment_id ): void {
		$comment = get_comment( $comment_id );
		if ( $comment && self::track_comment( $comment ) ) {
			/* translators: %d: comment ID. */
			Store::record( 'comment_edited', sprintf( __( 'Edited comment #%d.', 'wp-history' ), $comment_id ), self::comment_details( $comment ) );
		}
	}

	public static function comment_status_changed( string $status, string $before, WP_Comment $comment ): void {
		if ( 'delete' === $status || ! self::track_comment( $comment ) ) {
			return;
		}
		$labels = array(
			'approved'   => __( 'approved', 'wp-history' ),
			'unapproved' => __( 'pending', 'wp-history' ),
			'spam'       => __( 'spam', 'wp-history' ),
			'trash'      => __( 'trash', 'wp-history' ),
		);
		if ( isset( $labels[ $status ] ) ) {
			/* translators: 1: comment ID, 2: new comment status. */
			$message = sprintf( __( 'Changed comment #%1$d to %2$s.', 'wp-history' ), $comment->comment_ID, $labels[ $status ] );
			Store::record( 'comment_status_changed', $message, self::comment_details( $comment ) + array( 'status' => $status, 'previous_status' => $before ) );
		}
	}

	private static function track_comment( WP_Comment $comment ): bool {
		return in_array( $comment->comment_type, array( '', 'comment', 'pingback', 'trackback' ), true );
	}

	private static function comment_details( WP_Comment $comment ): array {
		return array( 'comment_id' => (int) $comment->comment_ID, 'post_id' => (int) $comment->comment_post_ID );
	}

	public static function option_changed( string $option ): void {
		if ( 'sidebars_widgets' === $option && current_user_can( 'edit_theme_options' ) ) {
			Store::record( 'widget_layout_changed', __( 'Changed the widget layout.', 'wp-history' ) );
			return;
		}
		if ( str_starts_with( $option, 'widget_' ) && current_user_can( 'edit_theme_options' ) ) {
			global $wp_widget_factory;
			foreach ( $wp_widget_factory->widgets ?? array() as $widget ) {
				if ( $option === $widget->option_name ) {
					Store::record( 'widget_settings_changed', __( 'Changed widget settings.', 'wp-history' ), array( 'setting' => $option ) );
					return;
				}
			}
		}

		// WordPress options can contain service credentials and arbitrary plugin data.
		// These labels cover a fixed set of core settings, and no option value is read.
		$label = match ( $option ) {
			'blogname'                  => __( 'Site Title', 'wp-history' ),
			'blogdescription'           => __( 'Tagline', 'wp-history' ),
			'home'                      => __( 'Site Address', 'wp-history' ),
			'siteurl'                   => __( 'WordPress Address', 'wp-history' ),
			'timezone_string'           => __( 'Timezone', 'wp-history' ),
			'gmt_offset'                => __( 'UTC Offset', 'wp-history' ),
			'date_format'               => __( 'Date Format', 'wp-history' ),
			'time_format'               => __( 'Time Format', 'wp-history' ),
			'WPLANG'                    => __( 'Site Language', 'wp-history' ),
			'users_can_register'        => __( 'Membership', 'wp-history' ),
			'default_role'              => __( 'New User Default Role', 'wp-history' ),
			'admin_email'               => __( 'Administration Email Address', 'wp-history' ),
			'auto_update_core_major'    => __( 'Major WordPress Auto-Updates', 'wp-history' ),
			'show_on_front'             => __( 'Homepage Display', 'wp-history' ),
			'page_on_front'             => __( 'Homepage', 'wp-history' ),
			'page_for_posts'            => __( 'Posts Page', 'wp-history' ),
			'posts_per_page'            => __( 'Posts Per Page', 'wp-history' ),
			'blog_public'               => __( 'Search Engine Visibility', 'wp-history' ),
			'permalink_structure'       => __( 'Permalink Structure', 'wp-history' ),
			'category_base'             => __( 'Category Base', 'wp-history' ),
			'tag_base'                  => __( 'Tag Base', 'wp-history' ),
			'default_comment_status'    => __( 'Default Comment Status', 'wp-history' ),
			'default_ping_status'       => __( 'Default Ping Status', 'wp-history' ),
			'comment_registration'      => __( 'Comment Registration', 'wp-history' ),
			'require_name_email'        => __( 'Comment Author Name and Email Requirement', 'wp-history' ),
			'comment_moderation'        => __( 'Comment Moderation', 'wp-history' ),
			'comment_previously_approved' => __( 'Previously Approved Commenters', 'wp-history' ),
			'comment_max_links'         => __( 'Comment Link Threshold', 'wp-history' ),
			'moderation_keys'           => __( 'Comment Moderation Keys', 'wp-history' ),
			'disallowed_keys'           => __( 'Disallowed Comment Keys', 'wp-history' ),
			'close_comments_for_old_posts' => __( 'Automatic Closing of Comments', 'wp-history' ),
			'close_comments_days_old'   => __( 'Days Before Closing Comments', 'wp-history' ),
			default => null,
		};
		if ( $label !== null ) {
			/* translators: %s: WordPress setting label. */
			Store::record( 'setting_changed', sprintf( __( 'Changed the %s setting.', 'wp-history' ), $label ), array( 'setting' => $option ) );
		}
	}
}
