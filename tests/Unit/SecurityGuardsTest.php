<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Source-level guards for the output-escaping and prepared-SQL fixes in the
 * HTTP entry points. These entry points cannot be loaded without a full Cacti
 * page context, so the assertions inspect the source text.
 *
 * Ported from the former tests/unit/test_webseer_security_guards.php script,
 * which CI never ran. The proxy filter assertion was rewritten: the filter is
 * now bound as a prepared-statement parameter rather than quoted with db_qstr().
 */

$escaped_confirmation_lists = [
	'webseer_proxies.php' => 'plugin_webseer_proxies',
	'webseer.php'         => 'plugin_webseer_urls',
	'webseer_servers.php' => 'plugin_webseer_servers',
];

it('html-escapes the drp_action value echoed into the confirmation form', function (string $file) {
	$source = plugin_test_read_source($file);

	expect($source)->toContain("html_escape(get_nfilter_request_var('drp_action'))");
})->with(['webseer_proxies.php', 'webseer.php', 'webseer_servers.php']);

it('html-escapes the prepared name lookup in confirmation lists', function (string $file, string $table) {
	$source = plugin_test_read_source($file);
	$column = $table === 'plugin_webseer_urls' ? 'display_name' : 'name';

	expect($source)->toContain(
		"html_escape(db_fetch_cell_prepared('SELECT $column FROM $table WHERE id = ?', [\$matches[1]]))"
	);
})->with(array_map(null, array_keys($escaped_confirmation_lists), array_values($escaped_confirmation_lists)));

it('binds the proxy list filter as prepared parameters', function () {
	$source = plugin_test_read_source('webseer_proxies.php');

	expect($source)
		->toContain("(name LIKE ? OR hostname LIKE ?)")
		->toContain("array_fill(0, 2, '%' . get_request_var('filter') . '%')")
		->not->toContain("db_qstr('%' . get_request_var('filter')");
});

it('looks up the remote server by ip with a prepared statement', function () {
	$source = plugin_test_read_source('remote.php');

	expect($source)->toContain("db_fetch_row_prepared('SELECT * FROM plugin_webseer_servers WHERE ip = ?', [\$ip])");
});
