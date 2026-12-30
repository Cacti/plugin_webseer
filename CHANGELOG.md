# ChangeLog

--- develop ---

* issue#135: Report a service check without a search string as up when the web service answers, and always look for its failed string
* issue#135: Connect to the IP Address of a service check, IPv4 or IPv6, when it has one and no proxy
* issue#135: Read every address of a DNS answer, also for an alias, and keep the history of DNS checks
* issue#135: Use the HTTPS port of the proxy for a service check of an https URL
* issue#135: Start every service check in a run, also when twelve are running already, and log the ones there was no time for
* issue#135: Start no run while the previous one works, and end a run before the next one is due, also with a poller interval below a minute
* issue#135: Count the runs a service was down for toward its Trigger, also those that had no time to check it, and check it first when the Trigger is reached
* issue#135: Count failed checks right when PHP and the database have different time zones; until now a service was not reported down, or not as recovered for hours
* issue#135: Leave a service up or down as it was, with an error that says so, when its answer is longer than 8 MB and the part that is read lacks the search string
* issue#135: Decide a service check that has a failed string only by that string, as the form says; until now a page without the search string was down as well
* issue#135: Store the state of a service check before its mail is sent, keep the first 64 KB of the answer and read at most 8 MB of it
* issue#135: Send the mail with the next service check when no recipient could be mailed
* issue#135: Find the maintenance string on an error page, such as one with the status 503
* issue#135: Use the Time Out for DNS checks, and give each service check the time for all its tries
* issue#135: Leave the user name and password of a URL out of mails and the debug log

--- 4.0.1 ---

* issue#125: Show one Notify Accounts picker when editing a website

--- 4.0 ---

* security: Identify remote webseer servers by their real connection address (`REMOTE_ADDR`) instead of the client-supplied `X-Forwarded-For` header, so an unauthenticated request can no longer pass `remote.php`'s server check by naming a registered server's IP address (GHSA-4mjw-jrmh-qq7r)
* security: Read `remote.php` request fields through Cacti's request helpers, bind the Proxies list filter and the notification contact ids as prepared-statement values, and shell-quote the script paths passed to `exec_background()`
* security: Decode the server and service check lists received from the master server with `unserialize()` restricted to plain data, and skip a payload that is not valid base64 instead of passing `false` to `unserialize()`
* security: Add a version-safe CSP nonce (`plugin_webseer_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* security: Replace the confirmation-page Cancel buttons' inline `onClick='cactiReturnTo()'` with the CSP-safe `cactiReturnTo` class so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive; see the README for the one-time `applySkin()` snippet needed when running Cacti below 1.2.31 (1.2.31+ binds the class automatically)
* security: Accept `remote.php` requests only as a POST from an enabled peer server, never from this server's own address or a loopback address, so a local process, a reverse proxy on the same host or a redirect followed by a service check can no longer drive it; peers can no longer choose a service check's notification recipients, and the server addresses and URLs they send are validated
* security: Restrict service checks and server requests to http and https so a check can no longer read local files through `file://` or use other protocols, and require an http(s) URL for service checks and an IP address and empty or http(s) URL for servers when they are saved
* security: Escape server names, addresses and locations, proxy host and user names, and the edit-page titles on the Servers, Proxies and Service Checks pages
* security: Require POST, and so Cacti's CSRF token, to enable or disable a service check or server and to purge a service check's log
* security: Open a list row's URL tooltip only for http(s) URLs
* security: Mask proxy credentials in the debug log, and stop printing the stored proxy password into the edit form; leave the field blank to keep it
* security: URL-encode the fields sent to peer servers
* security: Escape the service check URL, name and error text in HTML notification emails
* issue#60: Send down and recovery notifications again: the failure count doubled instead of incrementing, so a check whose earlier failures fell outside the trigger window stayed at zero and never alerted
* issue#60: Split notification recipients on commas, semicolons and whitespace, and drop blank and duplicate addresses before mailing
* issue#67: Parameterize the remaining interpolated SQL, including the RLIKE/LIKE list filters
* issue#103: Fix misspelled `'webeer'` gettext text domain to `'webseer'` for `'Log History'` tabs in `includes/functions.php` and add a test that every translation helper call passes the plugin text domain, and remove orphan `locales/LC_MESSAGES/ka.mo`
* issue#114: Use PHP 8 idioms (`str_starts_with()`, `str_contains()`, `??`) in the poller, processor and setup code, and replace constructs deprecated in PHP 8.5 (`curl_close()`, and `$http_response_header` in the integration test client)
* issue: Save the service check's Notification Format, so the Plain Text choice is kept instead of always reverting to HTML
* issue: Send poller heartbeats to enabled remote servers; the query compared the `'on'` flag with `1` and matched no server
* issue: Enable or disable the server on peers when a server is enabled or disabled, instead of the service check with the same id
* issue: Default a new service check to verifying the TLS certificate, as the field's help text says
* issue: Log a warning when this server registers itself with a loopback address
* issue: Handle `DISABLEURL` in `remote.php`, supply all 15 values to the `ADDURL` insert, use a valid pattern that accepts only http and https URLs to validate a posted service check URL, and store a remote server's enabled flag as `'on'`/`''` like the Servers page, honouring a cleared enabled or master flag; replicate a service check's Notification Format to peers and when refreshing from the master
* issue: Remove a finished check's row from `plugin_webseer_processes`; the cleanup matched a column that does not exist
* issue: Fix the fatal ``PRIMARY KEY (`Array`)`` error that stopped plugin tables being created on a fresh install on Cacti 1.2.29-1.2.31
* issue: Include the maint plugin's relocated `includes/functions.php`, falling back to the old path, instead of failing with a fatal error when maint is enabled
* issue: Re-introduce the `plugin_webseer_contacts` `user_id_type` UNIQUE key (on `user_id`, `type`) that Cacti 1.2.29-1.2.31's `db_update_table()` silently dropped - those releases rebuild a table's indexes only from its `keys` definition and ignore `unique_keys`. The repair runs automatically on upgrade when running one of those releases and is a no-op on 1.2.32+. WARNING: if duplicate `(user_id, type)` contact rows were inserted while the constraint was absent, re-adding the key fails; the upgrade logs the affected table and leaves the recorded version unchanged so it retries on the next request. To recover, de-duplicate `plugin_webseer_contacts` (keep a single row per `user_id`/`type`) and re-run the upgrade. Sites already upgraded to 1.2.32+ that lost the key on an earlier 1.2.29-1.2.31 run are not auto-repaired
* issue: Fix bug where the 'gzip' compression option was passed to the cURL class as a literal string instead of the expected WEBSEER_COMPRESSION_GZIP constant, silently disabling gzip compression on 12 call sites
* issue: Fix bug where the bulk-actions forms for Service Checks and Servers did not validate the drp_action request value against the known action set before using it to index the actions-menu array
* issue: Fix cURL class's proxy_port property being set but never read (correct properties are proxy_http_port/proxy_https_port)
* issue: Fix bug where SERVERS/URLS refresh from a master server did not narrow db_fetch_row()/post() results before use
* issue: Pass the `webseer` text domain to 29 translation calls that lacked it, JSON-encode the translated strings embedded in JavaScript, and fix the hi-IN plural forms and a bidi control character in he-IL
* issue: Move all schema management into includes/database.php (the thold model) and manage the seven plugin_webseer_* tables through Cacti's plugin table API - create with api_plugin_db_table_create() and refresh existing tables with db_update_table() from a single shared definition, replacing the raw CREATE TABLE/version-gated ALTER TABLE migrations (the historical plugin_webseer_url_log -> plugin_webseer_urls_log rename is kept as a guarded pre-step); the upgrade path now also updates the full plugin_config row. Also switches every file inclusion from include/include_once to require/require_once
* issue: Refresh the README's release/source compatibility, installation guidance and source-checked behavior
* issue: Run the CI poller with the shared runner group, batch permission changes, and fail the log check when the Cacti log is missing or unreadable
* issue: Measure CI coverage with xdebug instead of pcov, enforce patch coverage of changed lines, and remove the inert COMPOSER_ROOT_VERSION env from the Pest step
* issue: Pin the CI database image and shared test dependencies, disable persisted checkout credentials, limit workflow permissions and runtime, test PHP 8.5 and 8.6, and validate translations and the POT file
* feature: Note in the README that plugin_servcheck replaces webseer, so sites can plan their migration
* feature: Lower the minimum Cacti compatibility floor from 1.2.32 to 1.2.29
* feature: Add a root `manifest.json` and an upgrade-time file prune that removes dev-only bundled files (e.g. `tests/`) on a version change, refuses any path resolving outside the plugin directory, and logs anything it cannot remove
* feature: Add Bosnian (bs-BA), Croatian (hr-HR), Serbian (sr-RS), Ukrainian (uk-UA) and 15 African language catalogs matching Cacti core

--- 3.2 ---

* issue: Correct issue with enable/disable service checks and servers

* issue: Correct issues with page refresh

* issue: Correct issues with tooltip text not being appropriate

* issue: Separate the CHANGELOG from the README

* issue: Properly assign background colors for errors in logs

* feature: Add pagination to the Log history of both servers and service check

* feature: Show Log History in it's own tab

* feature: Add Notification List support

--- 3.1 ---

* issue#41: Maintenance schedule check add

* issue#42: Search string fix

* issue#44: Webseer and CURL

* issue#46: Unable to delete proxy server

* issue: When creating a service check after save, return to that service check

* feature: Convert images to Glyphs

* feature: Support PHP 8.x

* feature: Minimum Cacti version 1.2.24

* feature: Remove webseer_edit.php and webseer_servers_edit.php

* feature: Prompt for Removal, Enable, Disable, and Duplicate Actions

--- 3.0 ---

* issue#18: Some sites require compression to properly redirect

* issue#26: Undefined variable 'key' error in webseer_proxies.php

* issue#27: Notification email sent twice with different info

* issue#28: Notification email not sent

* issue#31: Undefined variable 'del' error in webseer.php

* issue#34: Undefined index 'search' when saving Webseer Server

* feature: PHP 7.2 compatibility

--- 2.0 ---

* issue#10: Check shows as Down even though site is up if there is no search
  string

* issue#12: Add proxy support to URL's

* issue#16: WebSeer not notifying users in dropdown list

* issue#19: Enabled does not display correctly when viewing and editing a server

* issue#20: Redirection results in permanently Moved errors with proxy use

* issue#21: Long processing time for DELETE queries

* issue#22: Make additional room on page for long URL's

--- 1.1 ---

* feature: Changes to facilitate i18n by contributors

--- 1.0 ---

* issue#4: Resolving issues with Servers display

* issue#5: Remote incorrectly assumes communications from the CLI

* issue#6: Resolving issues with Servers display

* issue#9: Warning message about empty needle in file

* feature: Refactor database schema to match Cacti standards

* feature: Add duplication of Service Check

* feature: Automatically register Server

* feature: Internationalization of GUI

* feature: Enhance GUI to comform to modern Cacti

--- 0.1 ---

* Initial public release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.

