<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * What plugin_webseer_refresh_urls() stores from the master's GETURLS
 * answer. The master is PHP's built-in web server on a loopback port,
 * serving a fixed answer, so the request stays on this machine.
 */

require_once dirname(__DIR__, 2) . '/includes/functions.php';

beforeEach(function () {
	webseer_test_reset_db_mocks();
});

/**
 * One plugin_webseer_urls row as the master sends it.
 *
 * @return array<string, mixed>
 */
function webseer_test_master_url(int $id, array $extra = []): array {
	return $extra + [
		'id'              => $id,
		'enabled'         => 'on',
		'requiresauth'    => '',
		'checkcert'       => 'on',
		'ip'              => '',
		'display_name'    => 'check ' . $id,
		'notify_list'     => 0,
		'notify_accounts' => '',
		'url'             => 'https://example.org/' . $id,
		'search'          => 'ok',
		'search_maint'    => '',
		'search_failed'   => '',
		'notify_extra'    => '',
		'downtrigger'     => 3,
	];
}

it('keeps the notification format of service checks refreshed from the master', function () {
	$root = sys_get_temp_dir() . '/webseer-master-' . getmypid();
	$rows = [
		webseer_test_master_url(3, ['notify_format' => WEBSEER_FORMAT_PLAIN]),
		webseer_test_master_url(4),
	];

	if (!is_dir($root)) {
		mkdir($root);
	}

	file_put_contents($root . '/index.php', '<?php print "URLS=' . base64_encode(serialize($rows)) . '\n";');

	$probe = stream_socket_server('tcp://127.0.0.1:0');
	$port  = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
	fclose($probe);

	$master = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

	// Refused connections while the server starts are expected, not test warnings.
	set_error_handler(fn () => true);

	for ($try = 0; $try < 50; $try++) {
		$conn = fsockopen('127.0.0.1', $port);

		if ($conn) {
			fclose($conn);

			break;
		}

		usleep(100000);
	}

	restore_error_handler();

	webseer_test_mock_db('db_fetch_row', 'WHERE master = 1', ['id' => 1, 'url' => 'http://127.0.0.1:' . $port . '/index.php', 'compression' => 0]);

	try {
		plugin_webseer_refresh_urls();
	} finally {
		proc_terminate($master);
		proc_close($master);
		unlink($root . '/index.php');
		rmdir($root);
	}

	$formats = [];

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'db_execute_prepared' && str_starts_with(trim($call['sql']), 'REPLACE INTO plugin_webseer_urls')) {
			preg_match('/\(([^)]+)\)\s+VALUES/', $call['sql'], $columns);

			$values = array_combine(array_map('trim', explode(',', $columns[1])), $call['params']);

			$formats[$values['id']] = $values['notify_format'];
		}
	}

	expect($formats)->toBe([3 => WEBSEER_FORMAT_PLAIN, 4 => WEBSEER_FORMAT_HTML]);
});
