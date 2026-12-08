# TADL History

A WordPress activity log and dashboard widget maintained by Traverse Area District Library. See the [usage guide](https://github.com/tadl/tadl-history/blob/main/USAGE.md) for settings and setup, including how to switch over from Simple History.

## Storage and coverage

TADL History uses a site-prefixed `wp_history_events` table and WordPress Cron for retention. Deactivation stops its cleanup jobs. Reactivation resumes recording and cleanup. The plugin retains the data if its files are removed.

Activity comes from WordPress core hooks. For content, the log records object IDs and changed field names. Titles are included for published, unprotected, viewable content. The log stores actor user IDs and their account labels, which can be email addresses. Successful logins use authenticated account IDs. Native failed-login events record the attempted username or email and the WordPress error code with a readable reason. Failed logins are sampled during bursts. Passwords, raw error data, post bodies, comment text, and settings values are excluded. Administrators should apply their organization’s retention policy to the database and any forwarded logs.

WordPress operations that bypass these hooks and third-party plugin actions without corresponding core hooks are outside live capture. Administrators can import historical Simple History events from the same site through **TADL History → Import**. The database log is under the site operator’s control.

## Development

Requires WordPress 6.5 or later and PHP 8.0 or later. Lint the source with `find . -name '*.php' -exec php -l {} \;`. Build the installable ZIP through the [TADL WordPress packaging workflow](https://github.com/tadl/TADLWordpress#publish-a-release).

Run the integration check against a disposable WordPress installation with an administrator, an empty TADL History table, and `WP_ENVIRONMENT_TYPE` set to `local`.

```sh
WP_HISTORY_RUN_INTEGRATION=1 php tests/integration.php /path/to/disposable/wordpress
WP_HISTORY_RUN_INTEGRATION=1 php tests/insights.php /path/to/disposable/wordpress
WP_HISTORY_RUN_INTEGRATION=1 php tests/discovery.php /path/to/disposable/wordpress
```

Run the import check in an empty disposable fixture without Simple History tables or an external object cache.

```sh
WP_HISTORY_RUN_INTEGRATION=1 php tests/import.php /path/to/disposable/wordpress
```
