<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/


/*
 * Regression guards against reintroducing the raw (unescaped or concatenated)
 * patterns that the confirmation pages and remote.php used to contain.
 *
 * Ported from the former tests/Security/test_webseer_no_raw_reuse_regression.php
 * script, which Pest never collected. Its needles only matched the old
 * array(...) syntax, so they could no longer fire against the current []
 * syntax; the patterns below match both forms.
 */

$entry_points = ['webseer_proxies.php', 'webseer.php', 'webseer_servers.php', 'remote.php'];

it('does not interpolate the ip into a raw server lookup', function (string $file) {
	expect(plugin_test_read_source($file))
		->not->toMatch('/db_fetch_row\(\s*"SELECT \* FROM plugin_webseer_servers WHERE ip = \'\$ip\'"/');
})->with($entry_points);

it('does not echo drp_action into the form without escaping', function (string $file) {
	expect(plugin_test_read_source($file))
		->not->toContain("name='drp_action' value='\" . get_nfilter_request_var('drp_action') . \"'>");
})->with($entry_points);

it('does not print a prepared name lookup into a list item unescaped', function (string $file) {
	expect(plugin_test_read_source($file))
		->not->toMatch('/<li>\' \. db_fetch_cell_prepared\(\'SELECT (display_name|name) FROM plugin_webseer_(proxies|urls|servers) WHERE id = \?\', (array\(|\[)\$matches\[1\]/');
})->with($entry_points);

it('does not concatenate the proxy filter into a double-quoted LIKE', function (string $file) {
	expect(plugin_test_read_source($file))
		->not->toContain(' name LIKE "%\' . get_request_var(\'filter\') . \'%" OR hostname LIKE "%\' . get_request_var(\'filter\') . \'%"');
})->with($entry_points);
