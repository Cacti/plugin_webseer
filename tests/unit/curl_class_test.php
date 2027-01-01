<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * What the cURL wrapper refuses to fetch, what it writes to the debug log and
 * when a check is up or down. Nothing leaves this host: a file:// URL is local
 * and the web service is PHP's own server on a loopback address.
 */

require_once dirname(__DIR__, 2) . '/includes/functions.php';

beforeEach(function () {
	webseer_test_reset_db_mocks();
});

it('does not read a file url a service check points at', function () {
	$file = tempnam(sys_get_temp_dir(), 'webseer');
	file_put_contents($file, 'webseer-secret-marker');

	$cc = new cURL(false, '', WEBSEER_COMPRESSION_NONE, '', [
		'url'             => 'file://' . $file,
		'search'          => 'webseer-secret-marker',
		'checkcert'       => 'on',
		'timeout_trigger' => 2,
	]);

	$results = $cc->get();

	unlink($file);

	expect($results['result'])->toBe(0)
		->and($cc->data)->not->toContain('webseer-secret-marker');
});

it('does not post to a server url that is not http', function () {
	$cc = new cURL(false);

	expect($cc->post('file:///etc/hostname', ['action' => 'HEARTBEAT', 'note' => 'a&b=c']))->toBeFalse();
});

it('masks the proxy credentials in the debug log', function () {
	$cc = new cURL(false);

	$logged = $cc->debug_options([CURLOPT_PROXY => 'proxy.example.org', CURLOPT_PROXYUSERPWD => 'user:s3cret']);

	expect($logged)->toContain('proxy.example.org')
		->and($logged)->not->toContain('s3cret');
});

/**
 * Starts the web service in tests/support/check_server.php on a free port.
 *
 * @param string $address The address to listen on, an IPv6 address in brackets.
 *
 * @return array{process: resource, port: int, log: resource}|null Null when the address is not available.
 */
function webseer_test_start_server(string $address): ?array {
	// The suite fails on a warning, even a suppressed one
	set_error_handler(fn () => true);
	$probe = stream_socket_server("tcp://$address:0");
	restore_error_handler();

	if ($probe === false) {
		return null;
	}

	$name = (string) stream_socket_get_name($probe, false);
	$port = (int) substr($name, (int) strrpos($name, ':') + 1);

	fclose($probe);

	$process = proc_open(
		[PHP_BINARY, '-S', "$address:$port", dirname(__DIR__) . '/support/check_server.php'],
		[1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
		$pipes
	);

	// "PHP x Development Server (http://...) started"; reads end when the server fails
	do {
		$line = fgets($pipes[2]);
	} while ($line !== false && strpos($line, ') started') === false);

	return $line === false ? null : ['process' => $process, 'port' => $port, 'log' => $pipes[2]];
}

/**
 * The path that asks the test web service for an answer.
 *
 * @param array<string, int|string> $answer The status, the body, the end after more dots, and the host to redirect to.
 */
function webseer_test_path(array $answer): string {
	$known = require dirname(__DIR__) . '/support/check_answers.php';

	foreach (['body' => 'texts', 'end' => 'texts', 'to' => 'hosts'] as $name => $list) {
		if (isset($answer[$name])) {
			$number = array_search($answer[$name], $known[$list], true);

			expect($number)->toBeInt();

			$answer[$name] = $number;
		}
	}

	return '?' . http_build_query($answer);
}

/**
 * Checks the test web service once.
 *
 * @param array<string, mixed> $check  Fields of the service check.
 * @param array<string, mixed> $answer What the service answers with, see webseer_test_path().
 *
 * @return array{result: int, error: string, data: string, cut: bool, received: float}
 */
function webseer_test_check(array $check, array $answer = []): array {
	$server = $GLOBALS['__webseer_check_server'];

	$check += [
		'url'             => webseer_test_address('127.0.0.1:' . $server['port']) . webseer_test_path($answer),
		'ip'              => '',
		'search'          => '',
		'search_maint'    => '',
		'search_failed'   => '',
		'requiresauth'    => '',
		'checkcert'       => 'on',
		'timeout_trigger' => 3,
	];

	$cc      = new cURL(false, '', WEBSEER_COMPRESSION_NONE, '', $check);
	$results = $cc->get();

	return ['result' => $results['result'], 'error' => $results['error'], 'data' => $cc->data, 'cut' => !empty($results['cut']), 'received' => $results['options']['size_download']];
}

beforeAll(function () {
	$GLOBALS['__webseer_check_server'] = webseer_test_start_server('127.0.0.1');
});

afterAll(function () {
	proc_terminate($GLOBALS['__webseer_check_server']['process']);
	proc_close($GLOBALS['__webseer_check_server']['process']);
});

describe('a check of a web service', function () {
	it('is up or down by its search strings', function (array $check, array $answer, int $result, string $error) {
		$got = webseer_test_check($check, $answer);

		expect($got['result'])->toBe($result)
			->and($got['error'])->toBe($error);
	})->with([
		'search string found'                    => [['search' => 'All is well'], ['body' => 'All is well'], 1, ''],
		'search string missing'                  => [['search' => 'All is well'], ['body' => 'Hello'], 0, 'Search string not found'],
		'maintenance string found'               => [['search' => 'All is well', 'search_maint' => 'Back soon'], ['body' => 'Back soon'], 1, ''],
		'maintenance string on an error page'    => [['search' => 'All is well', 'search_maint' => 'Back soon'], ['status' => 503, 'body' => 'Back soon'], 1, ''],
		'error page without the maintenance one' => [['search' => 'All is well', 'search_maint' => 'Back soon'], ['status' => 503, 'body' => 'All is well'], 0, 'HTTP ERROR: The requested URL returned error: 503'],
		'error page without a search string'     => [[], ['status' => 503, 'body' => 'Hello'], 0, 'HTTP ERROR: The requested URL returned error: 503'],
		'no search string'                       => [[], ['body' => 'Hello'], 1, ''],
		'no search string, only for maintenance' => [['search_maint' => 'Back soon'], ['body' => 'Hello'], 1, ''],
		'no search string, error page'           => [[], ['status' => 500], 0, 'HTTP ERROR: The requested URL returned error: 500'],
		'no search string, needs a login'        => [['requiresauth' => 'on'], ['status' => 401], 1, ''],
		'no search string, needs no login'       => [['requiresauth' => 'on'], ['body' => 'Hello'], 0, 'The requested URL returned error: 200'],
		'failed string found'                    => [['search_failed' => 'Database is down'], ['body' => 'Database is down'], 0, 'Failure Search string found!'],
		'failed string found, search string too' => [['search' => 'Hello', 'search_failed' => 'Database is down'], ['body' => 'Hello. Database is down'], 0, 'Failure Search string found!'],
		'failed string found on an error page'   => [['search_failed' => 'Database is down'], ['status' => 500, 'body' => 'Database is down'], 0, 'Failure Search string found!'],
		'failed string missing'                  => [['search_failed' => 'Database is down'], ['body' => 'Hello'], 1, ''],
		'failed string missing, search string too' => [['search' => 'All is well', 'search_failed' => 'Database is down'], ['body' => 'Hello'], 1, ''],
	]);

	it('reads only the first part of a long answer', function () {
		$got = webseer_test_check(['search' => 'All is well'], ['body' => 'All is well', 'more' => 5 * WEBSEER_ANSWER_READ]);

		expect($got['result'])->toBe(1)
			->and($got['error'])->toBe('')
			->and(strlen($got['data']))->toBe(WEBSEER_ANSWER_READ)
			// The rest was not received either
			->and($got['received'])->toBeLessThan(2 * WEBSEER_ANSWER_READ);
	});

	it('does not tell when the text can be in the part that was not read', function (array $check, array $answer, int $result, string $error, bool $cut) {
		$got = webseer_test_check($check, $answer + ['more' => WEBSEER_ANSWER_READ]);

		expect($got['result'])->toBe($result)
			->and(substr($got['error'], 0, strlen($error) ?: null))->toBe($error)
			->and($got['cut'])->toBe($cut);
	})->with([
		'search string at the end'    => [['search' => 'All is well'], ['end' => 'All is well'], 0, 'The answer is longer than 8 MB', true],
		'failed string at the end'    => [['search_failed' => 'Database is down'], ['end' => 'Database is down'], 0, 'The answer is longer than 8 MB', true],
		'maintenance string at the end' => [['search' => 'All is well', 'search_maint' => 'Back soon'], ['end' => 'Back soon'], 0, 'The answer is longer than 8 MB', true],
		'failed string at the start'  => [['search_failed' => 'Database is down'], ['body' => 'Database is down'], 0, 'Failure Search string found', false],
		'maintenance string at the start' => [['search' => 'All is well', 'search_maint' => 'Back soon'], ['body' => 'Back soon'], 1, '', false],
		'nothing to look for'         => [[], [], 1, '', false],
		'an error page'               => [['search' => 'All is well'], ['status' => 500], 0, 'HTTP ERROR: The requested URL returned error: 500', false],
	]);

	it('reads an answer of just that length to its end', function () {
		// The headers count too
		$head = strlen(webseer_test_check([])['data']);
		$got  = webseer_test_check(['search' => 'gone'], ['more' => WEBSEER_ANSWER_READ - $head]);

		expect(strlen($got['data']))->toBe(WEBSEER_ANSWER_READ)
			->and($got['error'])->toBe('Search string not found')
			->and($got['cut'])->toBeFalse();
	});

	it('ignores a web service that does not answer when only the failed string counts', function () {
		$got = webseer_test_check(['url' => 'http://127.0.0.1:9/', 'search_failed' => 'Database is down']);

		expect($got['result'])->toBe(1)
			->and($got['error'])->toBe('');
	});

	it('connects to the IP address of the check and asks for the host of its URL', function () {
		$port = $GLOBALS['__webseer_check_server']['port'];
		$got  = webseer_test_check(['url' => webseer_test_address("check.invalid:$port"), 'ip' => '127.0.0.1']);

		expect($got['error'])->toBe('')
			->and($got['data'])->toContain('Host: check.invalid');
	});

	it('keeps the IP address after a redirect to the same host, and only then', function () {
		$port = $GLOBALS['__webseer_check_server']['port'];
		$same = webseer_test_check(['url' => webseer_test_address("check.invalid:$port") . webseer_test_path(['status' => 302, 'to' => 'check.invalid']), 'ip' => '127.0.0.1', 'search' => 'moved']);
		$else = webseer_test_check(['url' => webseer_test_address("check.invalid:$port") . webseer_test_path(['status' => 302, 'to' => 'other.invalid']), 'ip' => '127.0.0.1', 'search' => 'moved']);

		expect($same['result'])->toBe(1)
			->and($else['result'])->toBe(0)
			->and($else['error'])->toContain('other.invalid');
	});

	it('connects to an IPv6 address', function (string $ip) {
		$server = webseer_test_start_server('[::1]');

		if ($server === null) {
			$this->markTestSkipped('This host has no IPv6 loopback address.');
		}

		$got = webseer_test_check(['url' => webseer_test_address('check.invalid:' . $server['port']), 'ip' => $ip]);

		proc_terminate($server['process']);
		proc_close($server['process']);

		expect($got['error'])->toBe('')
			->and($got['data'])->toContain('Host: check.invalid');
	})->with(['::1', '[::1]']);

	it('leaves the IP address of the check aside when it has a proxy', function () {
		$server = $GLOBALS['__webseer_check_server'];

		// The test server stands in for the proxy; nothing listens at the IP address
		$cc = new cURL(false, '', WEBSEER_COMPRESSION_NONE, '127.0.0.1', [
			'url' => webseer_test_address('check.invalid') . webseer_test_path(['body' => 'found']), 'ip' => '127.0.0.2', 'search' => 'found', 'search_maint' => '', 'search_failed' => '',
			'requiresauth' => '', 'checkcert' => 'on', 'timeout_trigger' => 3,
		]);

		$cc->proxy_http_port = $server['port'];

		$results = $cc->get();

		expect($results['error'])->toBe('')
			->and($results['result'])->toBe(1);
	});

	it('is down when its IP address is not one', function () {
		$port = $GLOBALS['__webseer_check_server']['port'];
		$got  = webseer_test_check(['url' => webseer_test_address("127.0.0.1:$port"), 'ip' => '127.0.0.1:80:80']);

		expect($got['result'])->toBe(0)
			->and($got['error'])->not->toBe('');
	});
});
