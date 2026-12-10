<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * What each remote.php action does with the request fields another
 * webseer server sends. remote.php is a top-level script, so the test runs
 * it from a throwaway Cacti tree whose include/cli_check.php and libraries
 * are empty: the db_* and request functions it calls are the bootstrap's
 * stubs, and the request fields come from webseer_test_set_request().
 */

beforeAll(function () {
	$root = sys_get_temp_dir() . '/webseer-remote-' . getmypid();

	foreach (['include/cli_check.php', 'lib/functions.php', 'plugins/webseer/includes/functions.php'] as $file) {
		if (!is_dir(dirname($root . '/' . $file))) {
			mkdir(dirname($root . '/' . $file), 0777, true);
		}

		file_put_contents($root . '/' . $file, "<?php\n");
	}

	$GLOBALS['__webseer_remote_root'] = $root;
});

beforeEach(function () {
	webseer_test_reset_db_mocks();
});

/**
 * Runs remote.php once for a request from $peer with the given fields and
 * returns what it printed.
 *
 * @param array<string, mixed> $request
 */
function webseer_test_run_remote(array $request, string $peer = '192.0.2.1'): string {
	global $config;

	$saved_base = $config['base_path'];
	$saved_cwd  = getcwd();
	$had_addr   = array_key_exists('REMOTE_ADDR', $_SERVER);
	$saved_addr = $_SERVER['REMOTE_ADDR'] ?? null;

	webseer_test_set_request($request);

	webseer_test_mock_db('db_fetch_assoc', 'FROM plugin_webseer_servers', [
		['id' => 1, 'ip' => '192.0.2.1', 'name' => 'peer'],
	]);

	$config['base_path']    = $GLOBALS['__webseer_remote_root'];
	$_SERVER['REMOTE_ADDR'] = $peer;

	chdir($GLOBALS['__webseer_remote_root'] . '/plugins/webseer');

	ob_start();

	try {
		require dirname(__DIR__, 2) . '/remote.php';
	} finally {
		$output = (string) ob_get_clean();

		chdir($saved_cwd);

		$config['base_path'] = $saved_base;

		if ($had_addr) {
			$_SERVER['REMOTE_ADDR'] = $saved_addr;
		} else {
			unset($_SERVER['REMOTE_ADDR']);
		}
	}

	return $output;
}

/**
 * The write statements remote.php issued, as [function, params] pairs.
 *
 * @return array<int, array{0: string, 1: array}>
 */
function webseer_test_remote_writes(): array {
	$writes = [];

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (preg_match('/^\s*(INSERT|REPLACE|UPDATE|DELETE)\b/i', $call['sql'])) {
			$writes[] = [trim((string) preg_replace('/\s+/', ' ', $call['sql'])), $call['params']];
		}
	}

	return $writes;
}

it('acts only for a registered server', function () {
	webseer_test_run_remote(['action' => 'DELETEURL', 'id' => '5'], '198.51.100.9');

	expect(webseer_test_remote_writes())->toBe([]);
});

it('adds a server with the flags that were posted', function () {
	webseer_test_run_remote([
		'action'   => 'ADDSERVER',
		'id'       => '7',
		'enabled'  => 'on',
		'master'   => 'on',
		'name'     => "x', master = '1",
		'url'      => 'http://example.org/remote.php',
		'ip'       => '192.0.2.7',
		'location' => 'rack 4',
	]);

	expect(webseer_test_remote_writes())->toBe([[
		'REPLACE INTO plugin_webseer_servers (id, enabled, master, name, url, ip, location) VALUES (?,?,?,?,?,?,?)',
		['7', 'on', '1', "x', master = '1", 'http://example.org/remote.php', '192.0.2.7', 'rack 4'],
	]]);
});

it('clears the flags that were not posted', function () {
	webseer_test_run_remote([
		'action'   => 'ADDSERVER',
		'id'       => '7',
		'name'     => 'peer 7',
		'url'      => '',
		'ip'       => '192.0.2.7',
		'location' => '',
	]);

	expect(webseer_test_remote_writes()[0][1])->toBe(['7', '', '0', 'peer 7', '', '192.0.2.7', '']);
});

it('ignores an action that needs an id when none was posted', function (string $action) {
	webseer_test_run_remote(['action' => $action, 'name' => 'peer 7']);

	expect(webseer_test_remote_writes())->toBe([]);
})->with(['ENABLEURL', 'DISABLEURL', 'ADDURL', 'UPDATEURL', 'ENABLESERVER', 'DISABLESERVER', 'ADDSERVER', 'UPDATESERVER', 'DELETEURL']);

it('enables and disables a server by the posted id', function (string $action, string $enabled) {
	webseer_test_run_remote(['action' => $action, 'id' => '7']);

	expect(webseer_test_remote_writes())->toBe([
		['UPDATE plugin_webseer_servers SET enabled = ? WHERE id = ?', [$enabled, '7']],
	]);
})->with([
	['ENABLESERVER', 'on'],
	['DISABLESERVER', ''],
]);

it('enables and disables a service check by the posted id', function (string $action, string $enabled) {
	webseer_test_run_remote(['action' => $action, 'id' => '9']);

	expect(webseer_test_remote_writes())->toBe([
		['UPDATE plugin_webseer_urls SET enabled = ? WHERE id = ?', [$enabled, '9']],
	]);
})->with([
	['ENABLEURL', 'on'],
	['DISABLEURL', ''],
]);

it('adds a service check with a placeholder for every column', function () {
	webseer_test_run_remote([
		'action'       => 'ADDURL',
		'id'           => '9',
		'url'          => 'https://example.org/status?a=1&b=2',
		'display_name' => 'status',
		'downtrigger'  => '3',
	]);

	$writes = webseer_test_remote_writes();

	preg_match('/\((id,[^)]+)\) VALUES \(([^)]+)\)/', $writes[0][0], $parts);

	expect($writes)->toHaveCount(1)
		->and(count(explode(',', $parts[1])))->toBe(substr_count($parts[2], '?'))
		->and($writes[0][1])->toHaveCount(substr_count($parts[2], '?'));
});

it('validates a posted service check url with a usable pattern', function () {
	preg_match("/get_filter_request_var\\('url', FILTER_VALIDATE_REGEXP, \\['options' => \\['regexp' => '((?:[^'\\\\]|\\\\.)+)'\\]\\]\\)/", (string) file_get_contents(dirname(__DIR__, 2) . '/remote.php'), $match);

	$pattern = str_replace("\\'", "'", $match[1]);

	expect(filter_var('https://example.org/a-b/c.php?x=1&y=%20#top', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => $pattern]]))->not->toBeFalse()
		->and(filter_var('http://192.0.2.5:8080/', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => $pattern]]))->not->toBeFalse()
		->and(filter_var("https://example.org/<script>", FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => $pattern]]))->toBeFalse()
		->and(filter_var('file:///etc/passwd', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => $pattern]]))->toBeFalse()
		->and(filter_var('gopher://127.0.0.1:6379/_x', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => $pattern]]))->toBeFalse()
		->and(filter_var('javascript:alert(1)//', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => $pattern]]))->toBeFalse();
});

it('deletes a service check and its log by the posted id', function () {
	webseer_test_run_remote(['action' => 'DELETEURL', 'id' => '9']);

	expect(webseer_test_remote_writes())->toBe([
		['DELETE FROM plugin_webseer_urls WHERE id = ?', ['9']],
		['DELETE FROM plugin_webseer_urls_log WHERE url_id = ?', ['9']],
	]);
});

it('records an outage only when a url id was posted', function () {
	webseer_test_run_remote(['action' => 'HOSTDOWN', 'error' => 'timeout']);

	expect(webseer_test_remote_writes())->toBe([]);

	webseer_test_run_remote(['action' => 'HOSTDOWN', 'url_id' => '3', 'error' => "it's down"]);

	$writes = webseer_test_remote_writes();

	expect($writes)->toHaveCount(1)
		->and($writes[0][0])->toStartWith('INSERT INTO plugin_webseer_servers_log')
		->and($writes[0][1][0])->toBe('3')
		->and($writes[0][1][5])->toBe("it's down");
});

it('looks up the posted master ip with quotes and backslashes removed', function () {
	webseer_test_mock_db('db_fetch_row_prepared', 'WHERE ip = ?', ['id' => 8]);

	webseer_test_run_remote(['action' => 'SETMASTER', 'ip' => "192.0.2.8'\\"]);

	$lookup = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'db_fetch_row_prepared'));

	expect($lookup[0]['params'])->toBe(['192.0.2.8'])
		->and(webseer_test_remote_writes())->toBe([
			['UPDATE plugin_webseer_servers set master = 0', []],
			['UPDATE plugin_webseer_servers set master = 1 WHERE ip = ?', ['192.0.2.8']],
		]);
});

it('does not move the master without a posted ip', function () {
	webseer_test_run_remote(['action' => 'SETMASTER']);

	expect(webseer_test_remote_writes())->toBe([]);
});

it('serves the server list', function () {
	$output = webseer_test_run_remote(['action' => 'GETSERVERS']);

	expect($output)->toBe('SERVERS=' . base64_encode(serialize([['id' => 1, 'ip' => '192.0.2.1', 'name' => 'peer']])));
});
