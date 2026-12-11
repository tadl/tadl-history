=== TADL History ===
Requires at least: 6.5
Requires PHP: 8.0
Tested up to: 7.2
Stable tag: 0.3.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See and manage your WordPress activity log.

== Description ==

TADL History records WordPress activity and displays recent events in a dashboard widget. Administrators can search, filter, sort, and pin events and manage how long events and IP addresses are kept.

For setup and instructions, visit https://wordpress.tools.tadl.org/plugins/tadl-history.

== Changelog ==

= 0.3.5 =
* Restore missing cleanup schedules during administrator visits and show the last completed cleanup, pending batches and any scheduling or database failures.
* Share catalog update checks and verify downloaded ZIPs against the published SHA-256 checksum.

= 0.3.4 =
* Load dashboard activity counts, recent events, and legacy actor labels in a single database query.

= 0.3.3 =
* Show email-based WordPress account labels, including existing activity linked to those accounts.
* Include the attempted username and WordPress error in native failed-login events.

= 0.3.2 =
* Use TADL URLs for the activity log, Insights, settings and import. Redirect existing bookmarks and keep the selected filters or Insights range.

= 0.3.1 =
* Renamed the plugin to TADL History and changed its installation slug to tadl-history.

= 0.3.0 =
* Verified compatibility with WordPress 7.2.
* Added Insights with 7-, 30-, and 90-day views of activity, warning counts, event categories, peak times, and active accounts.
* Linked daily activity and active accounts to matching events in the full log.
* Logged newly discovered plugin, theme, and WordPress core updates separately from completed installations.
* Added native audit events for password resets, application password lifecycle, auto-update settings, classic navigation menus, and widgets.

= 0.2.1 =
* Preserved usernames on supported imported failed-login events and recognized masked Simple History IPv4 addresses.
* Added an option to fill missing details on existing imports from retained Simple History tables.

= 0.2.0 =
* Added a resumable one-time import from the site's Simple History tables.
* Moved WP History to its own admin menu with Activity Log, Settings, and Import pages.
* Added activity counts, search, and a grouped timeline to the dashboard widget.

= 0.1.0 =
* Added a dashboard widget and WordPress activity logging.
* Added a searchable, filterable, sortable log with pinned events.
* Added configurable retention, IP recording and event type controls.
* Added optional forwarding to the host's syslog.
