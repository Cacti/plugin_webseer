<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Wiring checks that each confirmation page lists the selected rows through an
 * escaped, prepared lookup wrapped in <li>, and that remote.php resolves the
 * server by ip with a prepared statement.
 *
 * Ported from the former tests/integration/test_webseer_confirmation_and_sql_wiring.php
 * script, which CI never ran. Assertions use the current short-array syntax.
 */

it('wraps the escaped prepared lookup in a list item on each confirmation page', function (string $file, string $query) {
	$source = plugin_test_read_source($file);

	expect($source)->toContain(
		"<li>' . html_escape(db_fetch_cell_prepared('$query', [\$matches[1]])) . '</li>"
	);
})->with([
	'proxies' => ['webseer_proxies.php', 'SELECT name FROM plugin_webseer_proxies WHERE id = ?'],
	'urls'    => ['webseer.php', 'SELECT display_name FROM plugin_webseer_urls WHERE id = ?'],
	'servers' => ['webseer_servers.php', 'SELECT name FROM plugin_webseer_servers WHERE id = ?'],
]);

it('keeps the proxy filter out of concatenated SQL', function () {
	$source = plugin_test_read_source('webseer_proxies.php');

	expect($source)
		->toContain('(name LIKE ? OR hostname LIKE ?)')
		->not->toContain("db_qstr('%' . get_request_var('filter')");
});

it('resolves the remote server by ip with a prepared statement', function () {
	$source = plugin_test_read_source('remote.php');

	expect($source)->toContain("db_fetch_row_prepared('SELECT * FROM plugin_webseer_servers WHERE ip = ?', [\$ip])");
});
