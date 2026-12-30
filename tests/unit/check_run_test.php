<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/includes/constants.php';
	require_once dirname(__DIR__, 2) . '/includes/functions.php';
});

beforeEach(function () {
	webseer_test_reset_db_mocks();
});

/**
 * The statements run, each on one line, with their parameters.
 *
 * @return array<int, array{0: string, 1: array<int, mixed>}>
 */
function webseer_test_statements(): array {
	return array_map(fn ($call) => [trim((string) preg_replace('/\s+/', ' ', $call['sql'])), $call['params']], $GLOBALS['__test_db_calls']);
}

describe('the time of a run', function () {
	it('is enough for every try of the checks it starts and ends before the next run', function (int $interval, int $timeout) {
		$check = plugin_webseer_check_seconds(['timeout_trigger' => $timeout]);
		$last  = plugin_webseer_last_start(1000.0, $interval, $check) - 1000;

		expect($check)->toBeGreaterThan(3 * $timeout)
			->and($last)->toBeGreaterThan(0.9)
			->and($last + $check)->toBeLessThan($interval);
	})->with([[60, 4], [60, 8], [300, 4], [300, 8], [30, 3], [30, 4]]);

	it('starts a check that can take most of the run, or longer, in its first half', function () {
		expect(plugin_webseer_last_start(1000.0, 10, 33))->toBe(1004.0)
			->and(plugin_webseer_last_start(1000.0, 30, 33))->toBe(1014.0)
			->and(plugin_webseer_last_start(1000.0, 60, 33))->toBe(1027.5);
	});

	it('uses the default Time Out for a check without one', function () {
		expect(plugin_webseer_check_seconds([]))->toBe(15);
	});
});

describe('the running checks', function () {
	it('are counted from before their process starts until it ends', function () {
		plugin_webseer_register_check(7, 1);

		$GLOBALS['__test_db_affected_rows'] = 1;
		plugin_webseer_check_started(7, 1);

		// started by hand
		$GLOBALS['__test_db_affected_rows'] = 0;
		plugin_webseer_check_started(8, 1);
		plugin_webseer_check_ended(7);

		expect(webseer_test_statements())->toBe([
			['INSERT INTO plugin_webseer_processes (url_id, poller_id, pid, time) VALUES (?, ?, 0, NOW())', [7, 1]],
			['UPDATE plugin_webseer_processes SET pid = ?, time = NOW() WHERE url_id = ? AND poller_id = ? AND pid = 0', [getmypid(), 7, 1]],
			['UPDATE plugin_webseer_processes SET pid = ?, time = NOW() WHERE url_id = ? AND poller_id = ? AND pid = 0', [getmypid(), 8, 1]],
			['INSERT INTO plugin_webseer_processes (url_id, poller_id, pid, time) VALUES (?, ?, ?, NOW())', [8, 1, getmypid()]],
			['DELETE FROM plugin_webseer_processes WHERE url_id = ? AND pid IN (0, ?)', [7, getmypid()]],
		]);
	});

	it('leave out those that had the time for every try', function () {
		webseer_test_mock_db('db_fetch_assoc_prepared', 'SELECT url_id', [['url_id' => '7'], ['url_id' => '9']]);

		expect(plugin_webseer_running_checks(2))->toBe([7, 9])
			->and(webseer_test_statements()[0][0])->toStartWith('DELETE p FROM plugin_webseer_processes')
			->and(webseer_test_statements()[0][1])->toBe([2, 3, 3]);
	});

	it('are of one run at a time', function ($lock, bool $free) {
		webseer_test_mock_db('db_fetch_cell_prepared', 'GET_LOCK', $lock);

		expect(plugin_webseer_lock_run(2))->toBe($free)
			->and(webseer_test_statements()[0][1])->toBe(['webseer.2.']);
	})->with([['1', true], ['0', false], [false, true]]);
});

describe('the turns of the checks', function () {
	/**
	 * A row of plugin_webseer_urls.
	 *
	 * @return array<string, mixed>
	 */
	function webseer_test_url(int $id, int $lastcheck, int $minutes = 3): array {
		return ['id' => $id, 'lastcheck' => date('Y-m-d H:i:s', $lastcheck), 'downtrigger' => $minutes, 'timeout_trigger' => 4];
	}

	it('are remembered for the last runs', function () {
		webseer_test_set_config_option('webseer_runs_2', '');

		expect(plugin_webseer_register_run(2, 1000.9))->toBe([1000]);

		webseer_test_set_config_option('webseer_runs_2', implode(',', range(1, WEBSEER_RUNS_KEPT)));

		$runs = plugin_webseer_register_run(2, 1000.9);

		expect($runs)->toHaveCount(WEBSEER_RUNS_KEPT)
			->and([$runs[0], end($runs)])->toBe([2, 1000]);
	});

	it('count toward the Trigger whether or not the service was checked in them', function (int $minutes, int $interval, int $later, bool $due) {
		$runs = range(1000, 1000 + $later * $interval, $interval);

		// The check was made some seconds after its run started
		expect(plugin_webseer_alert_due(webseer_test_url(1, 0, $minutes), 1020, $runs, $interval))->toBe($due);
	})->with([
		'fifth run, 30 seconds' => [3, 30, 4, false],
		'sixth run, 30 seconds' => [3, 30, 5, true],
		'second run, a minute'  => [3, 60, 1, false],
		'third run, a minute'   => [3, 60, 2, true],
		'second run, 5 minutes' => [3, 300, 1, true],
		'10 minutes in 5 minutes' => [10, 300, 1, true],
		'10 minutes at once'    => [10, 300, 0, false],
	]);

	it('come first once for a service that is to be reported', function () {
		$runs = range(1000, 1150, 30);
		$urls = [webseer_test_url(1, 1031), webseer_test_url(2, 1062), webseer_test_url(3, 1125), webseer_test_url(4, 1151), webseer_test_url(5, 1152)];

		// 1 is up, 2 is not down for long enough, 3 is, 4 is to be reported and had its turn, but no mail was sent
		$order = plugin_webseer_order_checks($urls, [2 => 1062, 3 => 1001, 4 => 1001], $runs, 30);

		expect(array_column($order, 'alert_from', 'id'))->toBe([3 => 1001, 1 => null, 2 => 1242, 4 => 1001, 5 => null]);
	});

	it('are asked for with the first failure since the service was up', function () {
		$now = time();
		$ago = fn (int $seconds) => ['url_id' => '7', 'lastcheck' => date('Y-m-d H:i:s', $now - $seconds)];

		webseer_test_mock_db('db_fetch_cell_prepared', 'plugin_webseer_servers', '6');

		$since = function (array|false $failures, array|false $answers): array {
			webseer_test_mock_db('db_fetch_assoc_prepared', 'plugin_webseer_servers_log', $failures);
			webseer_test_mock_db('db_fetch_assoc_prepared', 'plugin_webseer_urls_log', $answers);

			return plugin_webseer_down_since(2, [webseer_test_url(7, 1001)], 30);
		};

		// Two turns of two runs, twice the time of the check and its Trigger are 330 seconds
		expect($since([$ago(30), $ago(300), $ago(400)], []))->toBe([7 => $now - 300])
			->and($since([$ago(30), $ago(300)], [$ago(100), $ago(200)]))->toBe([7 => $now - 30])
			->and($since([$ago(300)], [$ago(100)]))->toBe([])
			->and($since([$ago(300)], false))->toBe([7 => $now - 300])
			->and($since([['url_id' => '8'] + $ago(30)], []))->toBe([])
			->and($since(false, []))->toBe([])
			->and(plugin_webseer_down_since(2, [], 30))->toBe([]);

		$statements = webseer_test_statements();

		expect($statements[1][1])->toBe([2, $statements[2][1][1], '6'])
			->and(time() - 3600 - strtotime($statements[2][1][1]))->toBeGreaterThanOrEqual(330)->toBeLessThan(335);
	});

	it('count the failures of this server in its own time zone', function () {
		$now = time();

		webseer_test_mock_db('db_fetch_cell_prepared', 'SELECT id', '6');
		webseer_test_mock_db('db_fetch_cell_prepared', 'server != ?', '2');
		webseer_test_mock_db('db_fetch_assoc_prepared', 'server = ?', array_map(fn ($ago) => ['lastcheck' => date('Y-m-d H:i:s', $now - $ago)], [10, 170, 190, 3000]));

		expect(plugin_webseer_count_failures(7, $now - 180))->toBe(4)
			->and(webseer_test_statements()[1][1])->toBe([7, '6', date('Y-m-d H:i:s', $now - 3780)])
			->and(webseer_test_statements()[2][1])->toBe([7, '6', $now - 180]);

		webseer_test_mock_db('db_fetch_assoc_prepared', 'server = ?', false);
		webseer_test_mock_db('db_fetch_cell_prepared', 'server != ?', false);

		expect(plugin_webseer_count_failures(7, $now - 180))->toBe(0);
	});
});

describe('the time of a stored check', function () {
	beforeEach(function () {
		$this->zone = date_default_timezone_get();
	});

	afterEach(function () {
		date_default_timezone_set($this->zone);
	});

	it('is read in the time zone of PHP', function (string $zone, string $stored, string $time) {
		date_default_timezone_set($zone);

		expect(plugin_webseer_stored_time($stored))->toBe(strtotime($time));
	})->with([
		['America/New_York', '2025-12-30 05:00:00', '2025-12-30 10:00:00 UTC'],
		['Asia/Tokyo', '2025-12-30 19:00:00', '2025-12-30 10:00:00 UTC'],
		'last one of the hour that repeats' => ['America/New_York', '2025-11-02 01:30:00', '2025-11-02 06:30:00 UTC'],
		'first one while the last is in the future' => ['America/New_York', '2037-11-01 01:30:00', '2037-11-01 05:30:00 UTC'],
		'never checked'                     => ['America/New_York', '0000-00-00 00:00:00', '1970-01-01 00:00:00 UTC'],
	]);

	it('has a bound that leaves out no check when an hour repeats', function () {
		date_default_timezone_set('America/New_York');

		// Five minutes before 01:05 of the second time are 01:00, and before 01:00 is 01:55 of the first time
		expect(plugin_webseer_stored_since(strtotime('2025-11-02 05:55:00 UTC')))->toBe('2025-11-02 00:55:00');
	});
});

describe('the state of a check', function () {
	/**
	 * Saves the state after a check that got an answer.
	 */
	function webseer_test_save(string $answer): bool {
		$options = array_fill_keys(['http_code', 'total_time', 'namelookup_time', 'connect_time', 'redirect_time', 'redirect_count', 'speed_download', 'size_download'], 0);

		return plugin_webseer_save_state(['id' => 7, 'triggered' => 1, 'failures' => 2], ['result' => 0, 'time' => 1000, 'error' => 'e', 'data' => $answer, 'options' => $options]);
	}

	it('is stored with the first part of the answer, cut between characters', function () {
		expect(webseer_test_save(str_repeat('é', 40000) . 'x'))->toBeTrue()
			->and(webseer_test_save('x' . str_repeat('é', 40000)))->toBeTrue();

		$stored = array_map(fn ($call) => $call[1][13], webseer_test_statements());

		expect($stored)->toBe([str_repeat('é', 32768), 'x' . str_repeat('é', 32767)]);
	});

	it('is stored without the answer when the database does not take it', function () {
		webseer_test_mock_db('db_execute_prepared', 'UPDATE plugin_webseer_urls', fn ($sql, $params) => $params[13] === '');

		expect(webseer_test_save('answer'))->toBeTrue()
			->and(webseer_test_statements())->toHaveCount(2)
			->and(webseer_test_statements()[1][1][1])->toBe(1);

		webseer_test_mock_db('db_execute_prepared', 'UPDATE plugin_webseer_urls', false);

		expect(webseer_test_save('answer'))->toBeFalse();
	});
});

it('hides the login of a URL', function (string $text, string $hidden) {
	expect(plugin_webseer_hide_logins($text))->toBe($hidden);
})->with([
	['https://user:pass@www.example.com/a@b', 'https://***@www.example.com/a@b'],
	['Launching HTTP://user@host:80, then https://a:p@ss@h/', 'Launching HTTP://***@host:80, then https://***@h/'],
	['https://www.example.com/?mail=a@example.com', 'https://www.example.com/?mail=a@example.com'],
	['http://host http://b:c@d', 'http://host http://***@d'],
	['mail a@example.com', 'mail a@example.com'],
]);
