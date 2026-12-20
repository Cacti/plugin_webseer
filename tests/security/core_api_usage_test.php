<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The entry points below run only inside a live Cacti, so their behavior is
 * covered by tests/integration/webseer_end_to_end_test.php. Where that behavior
 * is the same with or without the core API (an escaped value and a bound
 * one return the same rows), these checks keep the core API in place.
 */

function webseer_test_source(string $file): string {
	return plugin_test_read_source($file);
}

it('reads remote.php request fields only through the core request helpers', function () {
	expect(webseer_test_source('remote.php'))->not->toMatch('/\$_(POST|GET|REQUEST|COOKIE)\b/');
});

it('binds the proxy list filter instead of quoting it into the SQL', function () {
	$source = webseer_test_source('webseer_proxies.php');

	expect($source)->not->toContain("db_qstr('%' . get_request_var('filter')")
		->and($source)->toContain("'(name LIKE ? OR hostname LIKE ?)'");
});

it('binds the contact ids of a service check notification', function () {
	expect(webseer_test_source('webseer_process.php'))->not->toMatch("/IN \\(' \\. \\\$url\\['notify_accounts'\\]/");
});

it('shell-quotes the script path handed to exec_background', function (string $file, string $script) {
	expect(webseer_test_source($file))->toContain("cacti_escapeshellarg(\$config['base_path'] . '/plugins/webseer/$script')");
})->with([
	['setup.php', 'poller_webseer.php'],
	['poller_webseer.php', 'webseer_process.php'],
]);
