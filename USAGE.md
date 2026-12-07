# WP History

WP History records WordPress activity and shows the latest seven events in an administrator’s dashboard widget.

## Install and switch over

1. Download the ZIP from the [WP History catalog page](https://wordpress.tools.tadl.org/plugins/wp-history). In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**, upload the ZIP, and activate it.
2. Open **Dashboard** and look for **WP History**. If the widget is hidden, turn it on under **Screen Options**. Use **View activity log** or **Dashboard → WP History** to open the full log.
3. If replacing Simple History, keep it active during a short overlap. Make a test edit and confirm it appears in the WP History widget and full log. Save any Simple History records your site needs through its export tools or an existing database backup, then deactivate Simple History. WP History begins collecting when activated and has no historical importer. [Simple History documentation](https://wordpress.org/plugins/simple-history/)

On WordPress Multisite, activate the plugin individually on each site where an activity log is needed.

## Find and pin an event

Search the message or actor’s display name. Filter by event type, level, user ID, date range, or pinned status. Click an actor in the log to filter by their user ID. Dates use the site’s configured time zone, and the **Through date** includes the whole day.

Use **Sort by** and **Order** to sort by date, event ID, or level. Pinned events appear first within the current filters. Expand **Details** to see the event ID and available context. Use **Pin** to keep an event at the top and exempt it from automatic cleanup. Use **Unpin** when the event can return to normal retention.

## Configure retention and recording

Open **Dashboard → WP History → Settings**.

- **Retention in days** starts at 365. Enter 1–3650 days or 0 for indefinite retention. WordPress Cron removes expired, unpinned events. A pinned event can remain past the configured age.
- **IP address recording** defaults to **Off**. **Masked** retains the IPv4 /24 or IPv6 /48 network prefix. **Full address** stores the complete address. This applies to future entries. WordPress reads the server’s remote address, which may be a proxy address, and WP History ignores client-supplied forwarding headers.
- **Recorded event types** lets you turn individual event messages on or off for future activity. Changes to WP History settings and pin status are recorded.

## Send event metadata to your logging system

An operator can enable optional local syslog output in `wp-config.php` by adding this before WordPress loads.

```php
define( 'WP_HISTORY_SYSLOG', true );
```

Each successful new write emits a line with the prefix `wp-history ` and JSON containing the site URL, event ID, UTC timestamp, event type, level, and actor user ID. The plugin uses PHP’s syslog function and the host’s logging configuration. Configure the host’s collector for remote delivery. Confirm receipt after enabling it. The log message, event details, display name, and IP address stay in WordPress. Delivery uses the local logging system on a best-effort basis.

## Check for updates

For an active installation, use **Dashboard → Updates → Check again** and install any available WP History update. The update feed and ZIP are supplied by the [TADL WordPress catalog](https://wordpress.tools.tadl.org/plugins/wp-history).
