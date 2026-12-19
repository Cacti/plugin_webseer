<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * plugin_webseer_poller_bottom() hands the poller script path to
 * exec_background() as one shell-quoted argument.
 */

require_once dirname(__DIR__, 2) . '/setup.php';

beforeEach(function () {
	webseer_test_reset_db_mocks();

	$GLOBALS['__test_exec_calls']         = [];
	$GLOBALS['__test_saved_base_path']    = $GLOBALS['config']['base_path'];
	$GLOBALS['__test_saved_library_path'] = $GLOBALS['config']['library_path'];

	// The function loads lib/database.php, whose db_* functions the bootstrap already stubs
	$library = sys_get_temp_dir() . '/webseer-poller-bottom-lib';

	if (!is_dir($library)) {
		mkdir($library, 0777, true);
	}

	file_put_contents($library . '/database.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $library;

	webseer_test_set_config_option('path_php_binary', '/usr/bin/php');
});

afterEach(function () {
	$GLOBALS['config']['base_path']    = $GLOBALS['__test_saved_base_path'];
	$GLOBALS['config']['library_path'] = $GLOBALS['__test_saved_library_path'];
});

it('passes the poller script as a single quoted argument', function (string $base, string $expected) {
	$GLOBALS['config']['base_path'] = $base;

	plugin_webseer_poller_bottom();

	expect($GLOBALS['__test_exec_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_exec_calls'][0]['args'])->toBe(' -q ' . $expected);
})->with([
	'plain path'              => ['/var/www/cacti', "'/var/www/cacti/plugins/webseer/poller_webseer.php'"],
	'path with a space'       => ['/srv/my cacti', "'/srv/my cacti/plugins/webseer/poller_webseer.php'"],
	'path with an apostrophe' => ["/srv/o'neil", "'/srv/o'\"'\"'neil/plugins/webseer/poller_webseer.php'"],
]);

it('reaches a POSIX shell as exactly one argument', function () {
	$GLOBALS['config']['base_path'] = "/srv/a b'c";

	plugin_webseer_poller_bottom();

	$quoted = substr($GLOBALS['__test_exec_calls'][0]['args'], strlen(' -q '));
	$words  = explode("\n", rtrim((string) shell_exec("printf '%s\\n' " . $quoted), "\n"));

	expect($words)->toBe(["/srv/a b'c/plugins/webseer/poller_webseer.php"]);
});
