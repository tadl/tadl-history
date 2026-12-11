# TADL History

TADL History records WordPress activity. Its administrator dashboard widget shows activity counts for today and the last seven days, six recent events, and a search that opens the full log.

## Install

1. Download the ZIP from the [TADL History catalog page](https://wordpress.tools.tadl.org/plugins/tadl-history). In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**, upload the ZIP, and activate it.
2. Open **Dashboard** and look for **TADL History**. If the widget is hidden, turn it on under **Screen Options**. Use **View full activity log** or **TADL History → Activity Log** to open the full log.

On WordPress Multisite, activate the plugin individually on each site where an activity log is needed.

## Find and pin an event

Search the message or actor’s display name. Filter by event type, level, user ID, date range, or pinned status. Click an actor in the log to filter by their user ID. Dates use the site’s configured time zone, and the **Through date** includes the whole day.

Use **Sort by** and **Order** to sort by date, event ID, or level. Pinned events appear first within the current filters. Expand **Details** to see the event ID and available context. Use **Pin** to keep an event at the top and exempt it from automatic cleanup. Use **Unpin** when the event can return to normal retention.

For native sign-in failures, the message shows the attempted username or email and the reason reported by WordPress. **Details** shows the associated error code. The log samples repeated failures during bursts.

## Review activity trends

Open **TADL History → Insights** and choose the last 7, 30, or 90 days. Review daily activity, warnings, event categories, peak hours and weekdays, and the accounts that appear most often. Choose a date or account to see the corresponding activity log entries. Dates and times use the site’s time zone.

Insights includes retained events, including imported records. Activity without a user ID counts toward event totals. Active account counts use WordPress user IDs.

## Configure retention and recording

Open **TADL History → Settings**.

When retention is enabled, check the last completed cleanup under **Retention in days**. Large backlogs run in batches. An administrator visit restores a missing daily event. If cleanup is overdue or failed, check WordPress Cron and database availability. The next completed cleanup clears the warning.

- **Retention in days** starts at 365. Enter 1–3650 days or 0 for indefinite retention. WordPress Cron removes expired, unpinned events. A pinned event can remain past the configured age.
- **IP address recording** defaults to **Off**. **Masked** retains the IPv4 /24 or IPv6 /48 network prefix. **Full address** stores the available address. The plugin uses the server-provided remote address, which may be a proxy address, and ignores client-supplied forwarding headers.
- **Recorded event types** lets you turn individual event messages on or off for future activity. Changes to TADL History settings and pin status are recorded.

Update availability and installation are separate event types. TADL History records newly advertised plugin, theme, and WordPress versions from WordPress’s regular update checks. The checkboxes cover the event types TADL History implements. Plugin-specific activity requires a corresponding WordPress hook or a dedicated integration.

## Send event metadata to your logging system

An operator can enable optional local syslog output in `wp-config.php` by adding this before WordPress loads.

```php
define( 'WP_HISTORY_SYSLOG', true );
```

Each successful new write emits a line with the prefix `wp-history ` and JSON containing the site URL, event ID, UTC timestamp, event type, level, and actor user ID. The plugin uses PHP’s syslog function and the host’s logging configuration. Configure the host’s collector for remote delivery. Confirm receipt after enabling it. The log message, event details, display name, and IP address stay in WordPress. Delivery uses the local logging system on a best-effort basis.

## Import a Simple History log

Set retention long enough to cover the original event dates and choose an IP recording setting. Confirm that new activity appears in TADL History, then deactivate Simple History and keep its database tables available. In **TADL History → Import**, choose **Start import**. Leave the tab open, or choose **Resume import** if it was interrupted. Verify the imported events before retiring the source.

## Check for updates

For an active installation, use **Dashboard → Updates → Check again** and install any available TADL History update. The update feed and ZIP are supplied by the [TADL WordPress catalog](https://wordpress.tools.tadl.org/plugins/tadl-history).
