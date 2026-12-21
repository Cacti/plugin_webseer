<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The bulk actions of the Service Checks, Servers and Proxies pages change
 * state only for a POST, which Cacti's CSRF token check covers; any other
 * method is sent back to the list, as the enable, disable and purge actions
 * already are. (Cacti's include/global.php already refuses action=save
 * without a POSTed token, but not action=actions.) The page scripts are
 * top-level and end in exit, so each request runs in a child PHP process from
 * a throwaway Cacti tree whose include/auth.php loads
 * tests/support/page_request.php.
 */

beforeAll(function () {
	$root = sys_get_temp_dir() . '/webseer-page-' . getmypid();

	@mkdir($root . '/include', 0777, true);
	@mkdir($root . '/plugins/webseer', 0777, true);

	file_put_contents($root . '/include/auth.php', "<?php\nrequire " . var_export(dirname(__DIR__) . '/support/page_request.php', true) . ";\n");

	$GLOBALS['__webseer_page_root'] = $root;
});

afterAll(function () {
	$root = $GLOBALS['__webseer_page_root'];

	unlink($root . '/include/auth.php');
	rmdir($root . '/include');
	rmdir($root . '/plugins/webseer');
	rmdir($root . '/plugins');
	rmdir($root);
});

/**
 * Runs one webseer page script once in a child process.
 *
 * @param string               $page   Page script name.
 * @param string               $method HTTP method of the request.
 * @param array<string, mixed> $fields Request fields.
 *
 * @return array{code: int|false, writes: array<int, array{fn: string, args: array}>, stderr: string}
 */
function webseer_test_run_page(string $page, string $method, array $fields): array {
	$root   = $GLOBALS['__webseer_page_root'];
	$result = tempnam(sys_get_temp_dir(), 'webseer-page-result');
	$env    = [
		'WEBSEER_PAGE_REQUEST' => json_encode(['method' => $method, 'fields' => $fields]),
		'WEBSEER_PAGE_RESULT'  => $result,
	];

	$process = proc_open(
		[PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', dirname(__DIR__, 2) . '/' . $page],
		[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
		$pipes,
		$root . '/plugins/webseer',
		$env
	);

	fclose($pipes[0]);
	stream_get_contents($pipes[1]);
	$stderr = (string) stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($process);

	$response = json_decode((string) file_get_contents($result), true);
	unlink($result);

	return ['code' => $response['code'] ?? false, 'writes' => $response['calls'] ?? [], 'stderr' => $stderr];
}

dataset('webseer bulk actions', [
	'service check delete' => [
		'webseer.php',
		['action' => 'actions', 'drp_action' => '1', 'selected_items' => serialize(['3'])],
		['fn' => 'db_execute_prepared', 'args' => ['DELETE FROM plugin_webseer_urls WHERE id = ?']],
	],
	'server delete' => [
		'webseer_servers.php',
		['action' => 'actions', 'drp_action' => '1', 'selected_items' => serialize(['3'])],
		['fn' => 'db_execute_prepared', 'args' => ['DELETE FROM plugin_webseer_servers WHERE id = ?']],
	],
	'proxy delete' => [
		'webseer_proxies.php',
		['action' => 'actions', 'drp_action' => '1', 'selected_items' => serialize(['3'])],
		['fn' => 'db_execute', 'args' => ["DELETE FROM plugin_webseer_proxies WHERE (id IN('3'))"]],
	],
]);

describe('webseer bulk actions', function () {
	it('changes state for a POST', function (string $page, array $fields, array $write) {
		$response = webseer_test_run_page($page, 'POST', $fields);

		expect($response['stderr'])->toBe('')
			->and($response['code'])->toBe(302)
			->and($response['writes'][0])->toBe($write);
	})->with('webseer bulk actions');

	it('sends any other method back to the list and changes nothing', function (string $page, array $fields, array $write, string $method) {
		$response = webseer_test_run_page($page, $method, $fields);

		expect($response['stderr'])->toBe('')
			->and($response['code'])->toBe(302)
			->and($response['writes'])->toBe([]);
	})->with('webseer bulk actions')->with(['GET', 'HEAD']);
});
