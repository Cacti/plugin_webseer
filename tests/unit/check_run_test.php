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
	})->with([[60, 4], [60, 10], [300, 4], [300, 10], [30, 3]]);

	it('starts a check that takes longer than the whole run only at its beginning', function () {
		expect(plugin_webseer_last_start(1000.0, 10, 33))->toBe(1001.6)
			->and(plugin_webseer_last_start(1000.0, 30, 33))->toBe(1005.6);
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
		webseer_test_mock_db('db_fetch_cell_prepared', 'COUNT(*)', '3');

		expect(plugin_webseer_running_checks(2))->toBe(3)
			->and(webseer_test_statements()[0][0])->toStartWith('DELETE p FROM plugin_webseer_processes')
			->and(webseer_test_statements()[0][1])->toBe([2, 3, 3]);
	});

	it('are of one run at a time', function ($lock, bool $free) {
		webseer_test_mock_db('db_fetch_cell_prepared', 'GET_LOCK', $lock);

		expect(plugin_webseer_lock_run(2))->toBe($free)
			->and(webseer_test_statements()[0][1])->toBe(['webseer.2.']);
	})->with([['1', true], ['0', false], [false, true]]);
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
