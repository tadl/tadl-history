# TADL History features

- **Dashboard widget** shows recent activity grouped by day with daily and weekly counts and a search box.
- **Activity log** supports text search, filters for event type, level, user, date and pinned status, and sorting by date, event ID, or level.
- **Insights** shows trends, warning counts, peak times, event categories, and active accounts across 7, 30, or 90 days.
- **Simple History import** copies existing records in batches and can resume after interruption.
- **WordPress activity** covers content and media lifecycle, logins and logouts, user and role changes, plugin and theme lifecycle, update discovery and installation, terms, comments, and selected site settings. Failed logins are sampled during bursts.
- **Administrative changes** include password resets, application password creation and revocation, auto-update settings, classic navigation menus, and widgets.
- **Retention and pinning** keep events for one year by default. Administrators can choose a different retention period or indefinite storage and pin individual events.
- **Recording controls** let administrators select event types and choose whether to omit, mask, or store IP addresses.
- **Optional local syslog** emits a compact event record for an existing server-side collector.

Access requires WordPress’s `manage_options` capability. The logs live in the WordPress database. For setup, cutover, and forwarding details, see the [TADL History guide](https://wordpress.tools.tadl.org/plugins/tadl-history).
