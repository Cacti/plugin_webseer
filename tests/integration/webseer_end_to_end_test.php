<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * tests/ ships inside the plugin directory, so this file must do nothing when
 * a web server is asked for it, or when PHP runs it outside the test runner.
 * It reads no request data and takes every setting from the environment.
 */
if (!function_exists('beforeAll')) {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
	}

	exit;
}

/*
 * End-to-end coverage against a running Cacti with this plugin installed:
 * real logins and requests to webseer_proxies.php and remote.php, the real
 * remote.php, webseer_process.php and poller_webseer.php scripts run as
 * subprocesses, and the real database. It is skipped unless these
 * environment variables are set:
 *
 *   WEBSEER_E2E_HOST     host and port the web server listens on
 *   WEBSEER_E2E_SCHEME   scheme for that host, defaults to http
 *   WEBSEER_E2E_DB_HOST  database host
 *   WEBSEER_E2E_DB_NAME  database name
 *   WEBSEER_E2E_DB_USER  database user
 *   WEBSEER_E2E_DB_PASS  database password
 *   WEBSEER_E2E_CACTI    Cacti root directory (for the scripts and cacti.log);
 *                        defaults to two levels above the plugin
 *
 * The test empties the plugin_webseer_* tables, creates local users named
 * e2e_ws_* and removes them again. Do not run it against a production
 * installation.
 */

const WEBSEER_E2E_PASS = 'e2e-pass-1';

/*
 * Realm ids in user_auth_realm. The plugin realm id is 100 plus its row in
 * plugin_realms.
 */
const WEBSEER_E2E_REALM_CONSOLE = 8;

// What WebSeer reads of an answer
const WEBSEER_E2E_ANSWER_READ = 8388608;

const WEBSEER_E2E_TABLES = [
	'plugin_webseer_servers',
	'plugin_webseer_servers_log',
	'plugin_webseer_urls',
	'plugin_webseer_urls_log',
	'plugin_webseer_processes',
	'plugin_webseer_contacts',
	'plugin_webseer_proxies',
];

/**
 * Reads the environment configuration for the end-to-end tests.
 *
 * @return array|null The settings, or null when the stack is not configured.
 */
function webseer_e2e_config(): ?array {
	$host = getenv('WEBSEER_E2E_HOST');
	$db   = getenv('WEBSEER_E2E_DB_NAME');

	if ($host === false || $host === '' || $db === false || $db === '') {
		return null;
	}

	return [
		'base'  => (getenv('WEBSEER_E2E_SCHEME') ?: 'http') . '://' . $host,
		'dsn'   => 'mysql:host=' . (getenv('WEBSEER_E2E_DB_HOST') ?: '127.0.0.1') . ';dbname=' . $db,
		'user'  => (string) getenv('WEBSEER_E2E_DB_USER'),
		'pass'  => (string) getenv('WEBSEER_E2E_DB_PASS'),
		'cacti' => getenv('WEBSEER_E2E_CACTI') ?: dirname(__DIR__, 4),
	];
}

/**
 * Minimal cookie-keeping HTTP client; redirects are reported, not followed.
 */
final class WebseerE2eClient {
	/** @var array<string, string> */
	private array $cookies = [];

	private string $base;

	public function __construct(string $base) {
		$this->base = $base;
	}

	/**
	 * @param array<string, mixed> $fields
	 *
	 * @return array{status: int, location: string, body: string}
	 */
	public function request(string $method, string $path, array $fields = []): array {
		$header = "User-Agent: webseer-e2e\r\n";

		foreach ($this->cookies as $name => $value) {
			$header .= "Cookie: $name=$value\r\n";
		}

		$http = [
			'method'          => $method,
			'ignore_errors'   => true,
			'follow_location' => 0,
			'timeout'         => 120,
		];

		if ($method === 'POST') {
			$header .= "Content-Type: application/x-www-form-urlencoded\r\n";
			$http['content'] = http_build_query($fields);
		}

		$http['header'] = $header;

		$stream = fopen($this->base . $path, 'rb', false, stream_context_create(['http' => $http]));
		$body   = $stream === false ? false : stream_get_contents($stream);
		// $http_response_header is deprecated in PHP 8.5 and http_get_last_response_headers() needs 8.4; stream metadata works on every version.
		$response_headers = $stream === false ? [] : stream_get_meta_data($stream)['wrapper_data'];

		if ($stream !== false) {
			fclose($stream);
		}

		$status   = 0;
		$location = '';

		foreach ($response_headers as $line) {
			if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
				$status = (int) $m[1];
			} elseif (stripos($line, 'Location:') === 0) {
				$location = trim(substr($line, 9));
			} elseif (stripos($line, 'Set-Cookie:') === 0 && preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) {
				$this->cookies[$m[1]] = $m[2];
			}
		}

		return ['status' => $status, 'location' => $location, 'body' => (string) $body];
	}

	public function login(string $user, string $pass): bool {
		$page = $this->request('GET', '/index.php');

		if (!preg_match('/name=.__csrf_magic. value="([^"]+)"/', $page['body'], $m)) {
			return false;
		}

		$result = $this->request('POST', '/index.php', [
			'__csrf_magic'   => $m[1],
			'action'         => 'login',
			'login_username' => $user,
			'login_password' => $pass,
		]);

		return $result['status'] === 302;
	}
}

// ------------------------------------------------------------------
// database helpers
// ------------------------------------------------------------------

function webseer_e2e_db(): PDO {
	static $pdo = null;

	if ($pdo === null) {
		$config = webseer_e2e_config();

		$pdo = new PDO($config['dsn'], $config['user'], $config['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}

	return $pdo;
}

function webseer_e2e_cell(string $sql, array $params = []) {
	$stmt = webseer_e2e_db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchColumn();
}

function webseer_e2e_rows(string $sql, array $params = []): array {
	$stmt = webseer_e2e_db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function webseer_e2e_exec(string $sql, array $params = []): void {
	webseer_e2e_db()->prepare($sql)->execute($params);
}

function webseer_e2e_realm(string $file): int {
	return 100 + (int) webseer_e2e_cell('SELECT id FROM plugin_realms WHERE file LIKE ?', ['%' . $file . '%']);
}

/**
 * Creates (or recreates) a local user with exactly the given realms.
 *
 * @param int[] $realms
 */
function webseer_e2e_make_user(string $name, array $realms): int {
	webseer_e2e_drop_user($name);

	webseer_e2e_exec(
		'INSERT INTO user_auth (username, password, realm, full_name, must_change_password, enabled, login_opts) VALUES (?, ?, 0, ?, ?, ?, 1)',
		[$name, password_hash(WEBSEER_E2E_PASS, PASSWORD_DEFAULT), $name, '', 'on']
	);

	$id = (int) webseer_e2e_cell('SELECT id FROM user_auth WHERE username = ?', [$name]);

	foreach ($realms as $realm) {
		webseer_e2e_exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)', [$id, $realm]);
	}

	return $id;
}

function webseer_e2e_drop_user(string $name): void {
	$id = (int) webseer_e2e_cell('SELECT id FROM user_auth WHERE username = ?', [$name]);

	if ($id === 0) {
		return;
	}

	foreach ([
		'DELETE FROM user_auth_realm WHERE user_id = ?',
		'DELETE FROM user_auth_perms WHERE user_id = ?',
		'DELETE FROM settings_user WHERE user_id = ?',
		'DELETE FROM user_auth WHERE id = ?',
	] as $sql) {
		webseer_e2e_exec($sql, [$id]);
	}
}

function webseer_e2e_client(string $user): WebseerE2eClient {
	static $clients = [];

	if (!isset($clients[$user])) {
		$client = new WebseerE2eClient(webseer_e2e_config()['base']);

		expect($client->login($user, WEBSEER_E2E_PASS))->toBeTrue("login as $user failed");

		$clients[$user] = $client;
	}

	return $clients[$user];
}

/**
 * Sets a global setting for the scripts run by the test and remembers the
 * original row so afterEach() can put it back.
 */
function webseer_e2e_setting(string $name, string $value): void {
	if (!array_key_exists($name, $GLOBALS['__webseer_e2e_settings'])) {
		$GLOBALS['__webseer_e2e_settings'][$name] = webseer_e2e_cell('SELECT value FROM settings WHERE name = ?', [$name]);
	}

	webseer_e2e_exec('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
}

/**
 * When a service was last checked. The scripts store it in the time zone of
 * PHP, so the database cannot tell when its own zone is another one.
 *
 * @return int The Unix time, 0 when it was never checked.
 */
function webseer_e2e_checked(int $id, string $table = 'plugin_webseer_urls', string $column = 'id'): int {
	return max(0, (int) strtotime((string) webseer_e2e_cell("SELECT lastcheck FROM $table WHERE $column = ?", [$id])));
}

/**
 * Gives this test and the scripts it runs, with all they start, a time zone
 * that differs from that of the database by these hours; null puts it back.
 */
function webseer_e2e_time_zone(?int $hours): void {
	static $zone = null;
	static $scan = null;

	$zone ??= date_default_timezone_get();
	$scan ??= getenv('PHP_INI_SCAN_DIR');
	$dir    = sys_get_temp_dir() . '/webseer-e2e-zone-' . getmypid();

	if ($hours === null) {
		date_default_timezone_set($zone);
		putenv('PHP_INI_SCAN_DIR' . ($scan === false ? '' : '=' . $scan));

		if (is_dir($dir)) {
			unlink($dir . '/zone.ini');
			rmdir($dir);
		}

		return;
	}

	$hours += (int) webseer_e2e_cell('SELECT TIMESTAMPDIFF(HOUR, UTC_TIMESTAMP(), NOW())');
	$hours -= $hours > 14 ? 24 : 0;
	$hours += $hours < -12 ? 24 : 0;

	// The sign of these names is the other way round
	$name = sprintf('Etc/GMT%+d', -$hours);

	mkdir($dir, 0700);
	file_put_contents($dir . '/zone.ini', 'date.timezone = "' . $name . '"');
	date_default_timezone_set($name);
	putenv('PHP_INI_SCAN_DIR=' . $scan . PATH_SEPARATOR . $dir);
}

function webseer_e2e_add_self(): void {
	webseer_e2e_exec("INSERT INTO plugin_webseer_servers (enabled, isme, master, name, url, ip, location) VALUES (1, 1, 1, 'e2e-self', '', ?, '')", [gethostbyname(gethostname())]);
}

/**
 * Adds a service check row; columns not given keep a plain default.
 *
 * @param array<string, mixed> $fields
 */
function webseer_e2e_add_url(array $fields): int {
	$row = array_merge([
		'enabled'         => 'on',
		'display_name'    => 'e2e-check',
		'url'             => 'http://127.0.0.1:9/',
		'search'          => '',
		'search_maint'    => '',
		'search_failed'   => '',
		'notify_accounts' => '',
		'notify_extra'    => '',
	], $fields);

	$columns = implode(', ', array_keys($row));
	$marks   = implode(', ', array_fill(0, count($row), '?'));

	webseer_e2e_exec("INSERT INTO plugin_webseer_urls ($columns) VALUES ($marks)", array_values($row));

	return (int) webseer_e2e_db()->lastInsertId();
}

// ------------------------------------------------------------------
// subprocess helpers
// ------------------------------------------------------------------

/**
 * Runs a plugin script with the PHP CLI from the plugin directory, the way
 * Cacti starts it.
 *
 * @param string[]             $args Already shell-quoted arguments.
 * @param array<string,string> $env  Extra environment variables.
 *
 * @return array{status: int, output: string}
 */
function webseer_e2e_script(string $script, array $args = [], array $env = [], string $php_args = ''): array {
	$dir     = webseer_e2e_config()['cacti'] . '/plugins/webseer';
	$command = escapeshellarg(PHP_BINARY) . ' ' . $php_args . ' -q ' . escapeshellarg($script) . ' ' . implode(' ', $args) . ' 2>&1';

	$process = proc_open($command, [1 => ['pipe', 'w']], $pipes, $dir, array_merge(getenv(), $env));
	$output  = stream_get_contents($pipes[1]);

	fclose($pipes[1]);

	return ['status' => proc_close($process), 'output' => (string) $output];
}

/**
 * Runs remote.php with the given fields delivered as a form POST would
 * deliver them (see remote-request.php).
 *
 * @param array<string, mixed> $fields
 *
 * @return array{status: int, output: string}
 */
function webseer_e2e_remote(array $fields): array {
	$prepend = webseer_e2e_config()['cacti'] . '/plugins/webseer/tests/integration/remote-request.php';

	return webseer_e2e_script(
		'remote.php',
		[],
		['WEBSEER_E2E_POST' => http_build_query($fields)],
		'-d auto_prepend_file=' . escapeshellarg($prepend)
	);
}

// ------------------------------------------------------------------
// cacti.log helpers
// ------------------------------------------------------------------

function webseer_e2e_log_file(): string {
	return webseer_e2e_config()['cacti'] . '/log/cacti.log';
}

/**
 * Returns the size of cacti.log, or null when it is missing or not writable
 * by this process (the CI job makes it writable before the tests run).
 */
function webseer_e2e_log_size(): ?int {
	$log = webseer_e2e_log_file();

	clearstatcache();

	return (is_file($log) && is_writable($log)) ? (int) filesize($log) : null;
}

/**
 * Text added to cacti.log since the mark taken before the test.
 */
function webseer_e2e_log_since_mark(): string {
	$mark = $GLOBALS['__webseer_e2e_log_mark'];

	if ($mark === null) {
		test()->markTestSkipped('cacti.log is not writable by the test process.');
	}

	return (string) file_get_contents(webseer_e2e_log_file(), false, null, $mark);
}

// ------------------------------------------------------------------
// fixture
// ------------------------------------------------------------------

beforeAll(function () {
	if (webseer_e2e_config() === null) {
		return;
	}

	webseer_e2e_make_user('e2e_ws_admin', [webseer_e2e_realm('webseer_proxies.php'), WEBSEER_E2E_REALM_CONSOLE]);
	webseer_e2e_make_user('e2e_ws_none', [WEBSEER_E2E_REALM_CONSOLE]);
});

afterAll(function () {
	if (webseer_e2e_config() === null) {
		return;
	}

	webseer_e2e_drop_user('e2e_ws_admin');
	webseer_e2e_drop_user('e2e_ws_none');

	foreach (WEBSEER_E2E_TABLES as $table) {
		webseer_e2e_exec("DELETE FROM $table");
	}
});

beforeEach(function () {
	if (webseer_e2e_config() === null) {
		$this->markTestSkipped('Set WEBSEER_E2E_HOST and WEBSEER_E2E_DB_NAME to run the end-to-end tests.');
	}

	foreach (WEBSEER_E2E_TABLES as $table) {
		webseer_e2e_exec("DELETE FROM $table");
	}

	$GLOBALS['__webseer_e2e_settings'] = [];
	$GLOBALS['__webseer_e2e_log_mark'] = webseer_e2e_log_size();
});

afterEach(function () {
	if (webseer_e2e_config() === null) {
		return;
	}

	foreach ($GLOBALS['__webseer_e2e_settings'] as $name => $value) {
		if ($value === false) {
			webseer_e2e_exec('DELETE FROM settings WHERE name = ?', [$name]);
		} else {
			webseer_e2e_exec('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
		}
	}

	// Mail transport lines and the like are expected here; keep the log as it was
	$mark = $GLOBALS['__webseer_e2e_log_mark'];

	if ($mark !== null) {
		$handle = fopen(webseer_e2e_log_file(), 'r+');

		if ($handle !== false) {
			ftruncate($handle, $mark);
			fclose($handle);
		}
	}
});

// ------------------------------------------------------------------
// remote.php
// ------------------------------------------------------------------

describe('remote.php', function () {
	/*
	 * Other webseer servers POST their fields to remote.php, but the script
	 * includes cli_check.php. Cacti answers a web request for it with 404,
	 * and global.php stops a CLI-only script that has request variables.
	 * These tests pin that transport down; tests/unit/remote_actions_test.php
	 * covers what each action does with its fields.
	 */
	beforeEach(function () {
		// A CLI process has no peer address, so remote.php answers the
		// registered server whose ip is 127.0.0.1
		webseer_e2e_exec("INSERT INTO plugin_webseer_servers (id, enabled, isme, master, name, url, ip, location, lastcheck) VALUES (1, 1, 0, 0, 'e2e-peer', '', '127.0.0.1', '', NOW())");
	});

	it('is not served over HTTP', function () {
		$response = (new WebseerE2eClient(webseer_e2e_config()['base']))->request('POST', '/plugins/webseer/remote.php', [
			'action' => 'DISABLESERVER',
			'id'     => 1,
		]);

		expect($response['status'])->toBe(404)
			->and($response['body'])->toBe('')
			->and(webseer_e2e_cell('SELECT enabled FROM plugin_webseer_servers WHERE id = 1'))->toBe('1');
	});

	it('does nothing from the command line without fields', function () {
		$result = webseer_e2e_remote([]);

		expect($result)->toBe(['status' => 0, 'output' => ''])
			->and(webseer_e2e_rows('SELECT id, enabled, master FROM plugin_webseer_servers'))->toBe([['id' => 1, 'enabled' => '1', 'master' => 0]]);
	});

	it('is stopped by Cacti when request fields reach the command line', function () {
		$result = webseer_e2e_remote(['action' => 'DISABLESERVER', 'id' => 1]);

		expect($result['output'])->toContain('This file can only be called from the command line')
			->and(webseer_e2e_cell('SELECT enabled FROM plugin_webseer_servers WHERE id = 1'))->toBe('1');
	});
});

// ------------------------------------------------------------------
// notification recipients in webseer_process.php
// ------------------------------------------------------------------

describe('webseer_process.php notifications', function () {
	beforeEach(function () {
		// Only the master server sends notifications, and the script finds
		// itself by the address of its host name
		webseer_e2e_add_self();

		webseer_e2e_exec("INSERT INTO plugin_webseer_contacts (id, user_id, type, data) VALUES (11, 9001, 'email', 'e2e-a@example.org'), (12, 9002, 'email', 'e2e-b@example.org'), (13, 9003, 'email', 'e2e-c@example.org')");

		webseer_e2e_setting('settings_how', '1');
		webseer_e2e_setting('settings_from_email', 'e2e-from@example.org');
		webseer_e2e_setting('settings_from_name', '');

		$this->mail = webseer_e2e_mail_program('');
	});

	afterEach(function () {
		// Not set in a skipped test
		if (isset($this->mail)) {
			array_map('unlink', glob($this->mail . '*') ?: []);
		}
	});

	/**
	 * Makes a program that takes mails as sendmail does and keeps them in a file.
	 *
	 * @param string $php What else the program does.
	 *
	 * @return string The program; the mails are in the file of that name with .txt.
	 */
	function webseer_e2e_mail_program(string $php): string {
		$program = (string) tempnam(sys_get_temp_dir(), 'webseer-sendmail');

		file_put_contents($program, '#!' . PHP_BINARY . "\n<?php file_put_contents(__FILE__ . '.txt', file_get_contents('php://stdin'), FILE_APPEND); " . $php);
		chmod($program, 0700);

		return $program;
	}

	/**
	 * Runs one check, with the program that takes its mails.
	 *
	 * @return array{status: int, output: string}
	 */
	function webseer_e2e_mail_check(int $id, string $program): array {
		return webseer_e2e_script('webseer_process.php', ['--id=' . $id, '--debug'], [], '-d sendmail_path=' . escapeshellarg($program));
	}

	/**
	 * Runs one check of a service that is down and was up before, so the
	 * script sends the down notification, and returns the recipients the
	 * mailer was asked to mail.
	 *
	 * @return string[]
	 */
	function webseer_e2e_notified(string $accounts, string $program): array {
		$id = webseer_e2e_add_url([
			'notify_accounts' => $accounts,
			'result'          => 1,
			'downtrigger'     => 1,
			'lastcheck'       => date('Y-m-d H:i:s', time() - 60),
		]);

		$run = webseer_e2e_mail_check($id, $program);

		expect($run['status'])->toBe(0, $run['output'])
			->and(webseer_e2e_cell('SELECT triggered FROM plugin_webseer_urls WHERE id = ?', [$id]))->toBe(1);

		// The mailer logs each attempt with its recipient, whether or not a
		// mail transport is installed
		preg_match_all("/Mail (?:successfully sent|failed) via [^,]*, to '([^']*)'/", webseer_e2e_log_since_mark(), $m);

		sort($m[1]);

		return $m[1];
	}

	it('mails exactly the contacts listed on the check', function () {
		expect(webseer_e2e_notified('11,13', $this->mail))->toBe(['e2e-a@example.org', 'e2e-c@example.org']);
	});

	it('mails a single listed contact', function () {
		expect(webseer_e2e_notified('12', $this->mail))->toBe(['e2e-b@example.org']);
	});

	it('treats the stored list as ids only, never as SQL', function () {
		expect(webseer_e2e_notified('11) OR (1=1', $this->mail))->toBe(['e2e-a@example.org']);
	});

	it('logs that nobody is notified when the listed ids match no contact', function () {
		expect(webseer_e2e_notified('99', $this->mail))->toBe([])
			->and(webseer_e2e_log_since_mark())->toContain('No users to send WEBSEER Notification for e2e-check');
	});

	/**
	 * Adds a check of a service that is down and was up before.
	 *
	 * @param array<string, mixed> $fields
	 */
	function webseer_e2e_add_down(array $fields = []): int {
		return webseer_e2e_add_url($fields + ['notify_accounts' => '11', 'result' => 1, 'downtrigger' => 1, 'lastcheck' => date('Y-m-d H:i:s', time() - 60)]);
	}

	it('stores the state before it mails, and mails without the login of the URL', function () {
		$config = webseer_e2e_config();
		$id     = webseer_e2e_add_down(['display_name' => '', 'url' => 'http://monitor:s3cret@127.0.0.1:9/status']);
		$state  = $this->mail . '.state';

		$program = webseer_e2e_mail_program('$pdo = new PDO(' . implode(', ', array_map(fn ($key) => var_export($config[$key], true), ['dsn', 'user', 'pass'])) . '); '
			. 'file_put_contents(' . var_export($state, true) . ', $pdo->query("SELECT triggered FROM plugin_webseer_urls WHERE id = ' . $id . '")->fetchColumn() . " " . $pdo->query("SELECT COUNT(*) FROM plugin_webseer_processes")->fetchColumn());');

		$run  = webseer_e2e_mail_check($id, $program);
		$mail = (string) file_get_contents($program . '.txt');

		array_map('unlink', glob($program . '*') ?: []);

		expect($run['status'])->toBe(0, $run['output'])
			->and(file_get_contents($state))->toBe('1 0')
			->and($mail)->toContain('***@127.0.0.1:9/status')->not->toContain('s3cret')
			->and(webseer_e2e_log_since_mark())->toContain('***@127.0.0.1:9/status')->not->toContain('s3cret');
	});

	it('mails with the next check when no mail could be sent', function () {
		$id = webseer_e2e_add_down();

		webseer_e2e_mail_check($id, '/no-sendmail');

		expect(webseer_e2e_rows('SELECT result, triggered FROM plugin_webseer_urls WHERE id = ?', [$id]))->toBe([['result' => 0, 'triggered' => 0]]);

		webseer_e2e_mail_check($id, $this->mail);
		webseer_e2e_mail_check($id, $this->mail);

		expect(substr_count((string) file_get_contents($this->mail . '.txt'), 'Subject: Site Down'))->toBe(1)
			->and(webseer_e2e_cell('SELECT triggered FROM plugin_webseer_urls WHERE id = ?', [$id]))->toBe(1);
	});
});

// ------------------------------------------------------------------
// webseer_process.php, proxy
// ------------------------------------------------------------------

describe('webseer_process.php', function () {
	it('reports a service that is down from the time the poller gives', function (int $from, int $triggered) {
		// No failure is in the last three minutes, as this service has few turns
		$id = webseer_e2e_add_url(['result' => 0, 'downtrigger' => 3, 'lastcheck' => date('Y-m-d H:i:s', time() - 400)]);

		webseer_e2e_setting('poller_interval', '30');
		webseer_e2e_script('webseer_process.php', ['--id=' . $id, '--alert-from=' . (time() + $from)]);

		expect(webseer_e2e_cell('SELECT triggered FROM plugin_webseer_urls WHERE id = ?', [$id]))->toBe($triggered);
	})->with(['reached' => [-1, 1], 'not reached' => [60, 0]]);

	it('leaves a service as it was when the answer is too long to tell', function (int $before) {
		$router = tempnam(sys_get_temp_dir(), 'webseer-long');
		$probe  = stream_socket_server('tcp://127.0.0.1:0');
		$name   = (string) stream_socket_get_name($probe, false);

		fclose($probe);
		file_put_contents($router, '<?php print str_repeat(".", ' . (WEBSEER_E2E_ANSWER_READ + 10) . ') . "All is well";');

		$server = proc_open([PHP_BINARY, '-S', $name, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);

		do {
			$line = fgets($pipes[2]);
		} while ($line !== false && strpos($line, ') started') === false);

		$id  = webseer_e2e_add_url(['url' => "http://$name/", 'search' => 'All is well', 'result' => $before, 'downtrigger' => 1, 'lastcheck' => date('Y-m-d H:i:s', time() - 60)]);
		$run = webseer_e2e_script('webseer_process.php', ['--id=' . $id, '--alert-from=1']);

		proc_terminate($server);
		proc_close($server);
		unlink($router);

		$row = webseer_e2e_rows('SELECT result, triggered, error FROM plugin_webseer_urls WHERE id = ?', [$id])[0];

		expect($run['status'])->toBe(0, $run['output'])
			->and([$row['result'], $row['triggered']])->toBe([$before, 0])
			->and($row['error'])->toContain('longer than 8 MB')
			->and(time() - webseer_e2e_checked($id))->toBeLessThan(30)
			->and(webseer_e2e_cell('SELECT COUNT(*) FROM plugin_webseer_servers_log'))->toBe(0)
			->and(webseer_e2e_log_since_mark())->toContain('stays ' . ($before === 1 ? 'up' : 'down'));
	})->with([1, 0]);

	it('is made at the time of its first try', function () {
		$service = stream_socket_server('tcp://127.0.0.1:0');
		$id      = webseer_e2e_add_url(['url' => webseer_test_address((string) stream_socket_get_name($service, false)), 'timeout_trigger' => 1]);
		$start   = time();

		webseer_e2e_script('webseer_process.php', ['--id=' . $id]);

		// Three tries of a second each
		expect(time() - $start)->toBeGreaterThanOrEqual(3)
			->and(webseer_e2e_checked($id, 'plugin_webseer_servers_log', 'url_id') - $start)->toBeLessThan(2)
			->and(webseer_e2e_checked($id) - $start)->toBeLessThan(2);
	});

	it('has the time for each of its tries', function () {
		$id    = webseer_e2e_add_url(['timeout_trigger' => 10]);
		$limit = (string) tempnam(sys_get_temp_dir(), 'webseer-limit');

		// The limit in force when the script ends; the check itself sends no mail
		file_put_contents($limit, '<?php register_shutdown_function(function () { file_put_contents(' . var_export($limit . '.txt', true) . ', ini_get("max_execution_time")); });');

		webseer_e2e_script('webseer_process.php', ['--id=' . $id], [], '-d auto_prepend_file=' . escapeshellarg($limit));

		$seconds = (int) file_get_contents($limit . '.txt');

		array_map('unlink', glob($limit . '*') ?: []);

		expect($seconds)->toBeGreaterThan(3 * 10);
	});
});

describe('webseer_process.php proxy', function () {
	it('uses the proxy port for the scheme of the URL', function (string $scheme, string $column, string $request) {
		$proxy = stream_socket_server('tcp://127.0.0.1:0');
		$port  = (int) substr(strrchr(stream_socket_get_name($proxy, false), ':'), 1);
		$ports = array_merge(['http_port' => 9, 'https_port' => 9], [$column => $port]);

		webseer_e2e_exec("INSERT INTO plugin_webseer_proxies (id, name, hostname, http_port, https_port, username, password) VALUES (5, 'e2e-proxy', '127.0.0.1', ?, ?, '', '')", array_values($ports));

		$id = webseer_e2e_add_url(['url' => $scheme . '://check.invalid/', 'proxy_server' => 5, 'timeout_trigger' => 1]);

		// The proxy never answers; the system accepts the connection and keeps what was sent
		$run    = webseer_e2e_script('webseer_process.php', ['--id=' . $id]);
		$client = stream_socket_accept($proxy, 5);

		expect($run['status'])->toBe(0, $run['output'])
			->and($client)->toBeResource()
			->and(fgets($client))->toStartWith($request);
	})->with([
		'http'  => ['http', 'http_port', 'GET http://check.invalid/'],
		'https' => ['https', 'https_port', 'CONNECT check.invalid:443'],
	]);
});

// ------------------------------------------------------------------
// poller_webseer.php
// ------------------------------------------------------------------

describe('poller_webseer.php', function () {
	afterEach(function () {
		webseer_e2e_time_zone(null);
	});

	it('starts a check process for each enabled service check', function () {
		$on  = webseer_e2e_add_url(['display_name' => 'e2e-on']);
		$off = webseer_e2e_add_url(['display_name' => 'e2e-off', 'enabled' => '']);

		webseer_e2e_setting('path_php_binary', PHP_BINARY);

		$run = webseer_e2e_script('poller_webseer.php');

		expect($run['status'])->toBe(0, $run['output']);

		// The checks run in the background; wait for the enabled one to finish
		$deadline = time() + 60;

		while (time() < $deadline && webseer_e2e_checked($on) <= 0) {
			usleep(250000);
		}

		// and for it to unregister, so it logs nothing after this test ends
		while (time() < $deadline && (int) webseer_e2e_cell('SELECT COUNT(*) FROM plugin_webseer_processes') > 0) {
			usleep(250000);
		}

		expect(webseer_e2e_checked($on))->toBeGreaterThan(0)
			->and(webseer_e2e_checked($off))->toBe(0);
	});

	it('waits for a free place instead of leaving a check out', function () {
		$id = webseer_e2e_add_url([]);

		// Twelve checks may run at once; these ended without a word and count for 15 seconds
		for ($i = 1; $i <= 12; $i++) {
			webseer_e2e_exec('INSERT INTO plugin_webseer_processes (url_id, poller_id, pid, time) VALUES (?, 1, ?, NOW() - INTERVAL 12 SECOND)', [$id + $i, $i]);
		}

		webseer_e2e_setting('path_php_binary', PHP_BINARY);

		$run      = webseer_e2e_script('poller_webseer.php');
		$deadline = time() + 30;

		while (time() < $deadline && (webseer_e2e_checked($id) <= 0 || (int) webseer_e2e_cell('SELECT COUNT(*) FROM plugin_webseer_processes') > 0)) {
			usleep(250000);
		}

		expect($run['status'])->toBe(0, $run['output'])
			->and(webseer_e2e_checked($id))->toBeGreaterThan(0);
	});

	/**
	 * A stand-in for the PHP binary the poller starts its checks with. It lets
	 * only the first ones of a run be made, as a run has time for no more when
	 * the services do not answer, so the test does not wait for each Time Out.
	 *
	 * The first ones are those the poller started first. Their processes can
	 * overtake each other, so the id of the row the poller registered tells.
	 *
	 * @return string The program. The file of that name with .last has the id before the run. It adds a dot
	 *                to .made for a check it makes, and one to .ended when that has sent its mail.
	 */
	function webseer_e2e_limited_php(int $limit, string $mail): string {
		$config  = webseer_e2e_config();
		$program = (string) tempnam(sys_get_temp_dir(), 'webseer-php');

		file_put_contents($program, '#!' . PHP_BINARY . "\n<?php " . '
			preg_match("/--id=(\d+)/", implode(" ", $argv), $id);
			$pdo = new PDO(' . implode(', ', array_map(fn ($key) => var_export($config[$key], true), ['dsn', 'user', 'pass'])) . ');
			$row = (int) $pdo->query("SELECT MIN(id) FROM plugin_webseer_processes WHERE url_id = " . (int) $id[1])->fetchColumn();

			if ($row - (int) file_get_contents(__FILE__ . ".last") > ' . $limit . ') {
				$pdo->exec("DELETE FROM plugin_webseer_processes WHERE url_id = " . (int) $id[1]);
				exit;
			}

			$pdo = null;
			file_put_contents(__FILE__ . ".made", ".", FILE_APPEND | LOCK_EX);
			passthru(implode(" ", array_map("escapeshellarg", array_merge([PHP_BINARY, "-d", "sendmail_path=' . $mail . '"], array_slice($argv, 1)))));
			file_put_contents(__FILE__ . ".ended", ".", FILE_APPEND | LOCK_EX);');
		chmod($program, 0700);

		return $program;
	}

	/**
	 * Makes everything stored older, as if this time had passed.
	 */
	function webseer_e2e_pass_time(int $seconds): void {
		foreach (['plugin_webseer_urls', 'plugin_webseer_urls_log', 'plugin_webseer_servers_log'] as $table) {
			webseer_e2e_exec("UPDATE $table SET lastcheck = lastcheck - INTERVAL $seconds SECOND WHERE lastcheck > '2000-01-01'");
		}

		$runs = (string) webseer_e2e_cell("SELECT value FROM settings WHERE name = 'webseer_runs_1'");

		webseer_e2e_setting('webseer_runs_1', implode(',', array_map(fn ($run) => (int) $run - $seconds, array_filter(explode(',', $runs)))));
	}

	it('reports every service of a large outage once, in the run its Trigger is reached or as soon as it has a turn', function (int $checks, int $interval, int $turns, array $reported, ?int $zone) {
		webseer_e2e_time_zone($zone);

		$mail = webseer_e2e_mail_program('');
		$php  = webseer_e2e_limited_php($turns, $mail);

		webseer_e2e_add_self();
		webseer_e2e_setting('path_php_binary', $php);
		webseer_e2e_setting('poller_interval', (string) $interval);
		webseer_e2e_setting('webseer_runs_1', '');
		webseer_e2e_setting('settings_how', '1');
		webseer_e2e_setting('settings_from_email', 'e2e-from@example.org');

		for ($i = 1; $i <= $checks; $i++) {
			webseer_e2e_add_url(['display_name' => "e2e-$i", 'result' => 1, 'lastcheck' => date('Y-m-d H:i:s', time() - $interval), 'notify_extra' => 'e2e-a@example.org']);
		}

		$run = function () use ($php, $interval): int {
			$start = microtime(true);

			// The number of the last row before this run
			webseer_e2e_exec('INSERT INTO plugin_webseer_processes (url_id, poller_id, pid) VALUES (0, 0, 0)');
			file_put_contents($php . '.last', webseer_e2e_cell('SELECT MAX(id) FROM plugin_webseer_processes'));
			webseer_e2e_exec('DELETE FROM plugin_webseer_processes WHERE poller_id = 0');

			webseer_e2e_script('poller_webseer.php');

			// A check gives its place back before it sends its mail
			for ($i = 0; $i < 300 && filesize($php . '.ended') < filesize($php . '.made'); $i++) {
				usleep(100000);
				clearstatcache();
			}

			expect(filesize($php . '.ended'))->toBe(filesize($php . '.made'));

			webseer_e2e_pass_time($interval - (int) round(microtime(true) - $start));

			return (int) webseer_e2e_cell('SELECT COUNT(*) FROM plugin_webseer_urls WHERE triggered = 1');
		};

		$mailed = function (string $state) use ($mail): array {
			preg_match_all("/^Subject: Site $state: (e2e-\d+)\s*$/m", (string) file_get_contents($mail . '.txt'), $names);
			natsort($names[1]);

			return array_values($names[1]);
		};

		array_map('touch', [$php . '.made', $php . '.ended']);

		$found = array_map($run, $reported);
		$down  = $mailed('Down');

		// All services work again
		webseer_e2e_exec('UPDATE plugin_webseer_urls SET url = ?', [webseer_e2e_config()['base'] . '/plugins/webseer/INFO']);
		webseer_e2e_pass_time(600);

		for ($i = 0; $i < 10 && $run() > 0; $i++);

		$mails = [$mailed('Down'), $mailed('Recovered')];
		$names = array_map(fn ($i) => "e2e-$i", range(1, $checks));

		array_map('unlink', array_merge(glob($mail . '*') ?: [], glob($php . '*') ?: []));

		expect($found)->toBe($reported)
			// One mail for each service
			->and($down)->toBe($names)
			->and($mails)->toBe([$names, $names]);
	})->with([
		// Three minutes are the sixth run in a row with 30 seconds, and the third one with 60
		'40 checks, 30 seconds' => [40, 30, 24, [0, 0, 0, 0, 0, 24, 40], null],
		'80 checks, 30 seconds' => [80, 30, 24, [0, 0, 0, 0, 0, 24, 48, 72, 80], null],
		'80 checks, 60 seconds' => [80, 60, 48, [0, 0, 48, 80], null],
		'all in every run'      => [12, 30, 24, [0, 0, 0, 0, 0, 12], null],
		// PHP has another time zone than the database
		'PHP 5 hours behind'    => [6, 30, 4, [0, 0, 0, 0, 0, 4, 6], -5],
		'PHP 9 hours ahead'     => [6, 30, 4, [0, 0, 0, 0, 0, 4, 6], 9],
	]);

	it('counts a service as down only since it was last up', function (?int $up, int $triggered) {
		$id = webseer_e2e_add_url(['result' => 0, 'downtrigger' => 3, 'lastcheck' => date('Y-m-d H:i:s', time() - 30)]);

		webseer_e2e_add_self();

		$fail = fn (int $ago) => webseer_e2e_exec("INSERT INTO plugin_webseer_servers_log (url_id, server, lastcheck, result, http_code, error, total_time, namelookup_time, connect_time, redirect_time, redirect_count, size_download, speed_download) VALUES (?, (SELECT id FROM plugin_webseer_servers), ?, 0, 0, '', 0, 0, 0, 0, 0, 0, 0)", [$id, date('Y-m-d H:i:s', time() - $ago)]);

		$fail(170);
		$fail(30);

		if ($up !== null) {
			webseer_e2e_exec("INSERT INTO plugin_webseer_urls_log (url_id, lastcheck, result, http_code, error, total_time, namelookup_time, connect_time, redirect_time, redirect_count, size_download, speed_download) VALUES (?, ?, 1, 200, '', 0, 0, 0, 0, 0, 0, 0)", [$id, date('Y-m-d H:i:s', time() - $up)]);
		}

		webseer_e2e_setting('path_php_binary', PHP_BINARY);
		webseer_e2e_setting('poller_interval', '30');
		webseer_e2e_setting('webseer_runs_1', implode(',', array_map(fn ($ago) => time() - $ago, [180, 150, 120, 90, 60, 30])));
		webseer_e2e_script('poller_webseer.php');

		expect(webseer_e2e_cell('SELECT COUNT(*) FROM plugin_webseer_servers_log WHERE url_id = ?', [$id]))->toBe(3)
			->and(webseer_e2e_cell('SELECT triggered FROM plugin_webseer_urls WHERE id = ?', [$id]))->toBe($triggered);
	})->with(['down all the time' => [null, 1], 'up in between' => [100, 0]]);

	it('does not keep the other checks waiting for a slow one', function () {
		// Three tries of five seconds are longer than a run of eight, and still go on when the next one has started its last check
		$service = stream_socket_server('tcp://127.0.0.1:0');
		$slow    = webseer_e2e_add_url(['url' => webseer_test_address((string) stream_socket_get_name($service, false)), 'timeout_trigger' => 5]);
		$fast    = webseer_e2e_add_url([]);
		$failed  = 'SELECT COUNT(*) FROM plugin_webseer_servers_log WHERE url_id = ?';

		webseer_e2e_setting('path_php_binary', PHP_BINARY);
		webseer_e2e_setting('poller_interval', '10');
		webseer_e2e_setting('webseer_runs_1', '');

		$start = microtime(true);
		$first = webseer_e2e_script('poller_webseer.php');
		$took  = microtime(true) - $start;

		expect($first['status'])->toBe(0, $first['output'])
			->and($took)->toBeLessThan(10)
			->and(webseer_e2e_cell($failed, [$fast]))->toBe(1)
			->and(webseer_e2e_cell($failed, [$slow]))->toBe(0)
			->and(webseer_e2e_cell('SELECT COUNT(*) FROM plugin_webseer_processes WHERE url_id = ?', [$slow]))->toBe(1);

		webseer_e2e_script('poller_webseer.php');

		$deadline = time() + 30;

		while (time() < $deadline && (int) webseer_e2e_cell('SELECT COUNT(*) FROM plugin_webseer_processes') > 0) {
			usleep(250000);
		}

		// The slow check was not started again while it worked, and is not taken for one without time
		$times = array_map('strtotime', array_column(webseer_e2e_rows('SELECT lastcheck FROM plugin_webseer_servers_log WHERE url_id = ? ORDER BY id', [$slow]), 'lastcheck'));

		expect(webseer_e2e_cell($failed, [$fast]))->toBe(2)
			->and(count($times) === 1 || $times[1] - $times[0] >= 15)->toBeTrue()
			->and(webseer_e2e_log_since_mark())->not->toContain('no time left');
	});

	it('starts no check while the previous run works', function () {
		$id = webseer_e2e_add_url([]);

		webseer_e2e_setting('path_php_binary', PHP_BINARY);

		expect(webseer_e2e_cell("SELECT GET_LOCK(CONCAT('webseer.1.', DATABASE()), 0)"))->toBe(1);

		$run = webseer_e2e_script('poller_webseer.php');

		webseer_e2e_cell("SELECT RELEASE_LOCK(CONCAT('webseer.1.', DATABASE()))");

		expect($run['status'])->toBe(0)
			->and($run['output'])->toContain('The previous run has not ended')->not->toContain('Running Service Checks')
			->and(webseer_e2e_checked($id))->toBe(0);
	});

	it('starts the check made longest ago first, and logs those it has no time for', function () {
		// This service takes connections and never answers
		$service = stream_socket_server('tcp://127.0.0.1:0');
		$url     = webseer_test_address((string) stream_socket_get_name($service, false));
		$new     = webseer_e2e_add_url(['url' => $url, 'timeout_trigger' => 3, 'lastcheck' => '2020-01-02 00:00:00']);
		$old     = webseer_e2e_add_url(['url' => $url, 'timeout_trigger' => 3, 'lastcheck' => '2020-01-01 00:00:00']);

		// One place is left, and only in the first second of so short a run
		for ($i = 1; $i <= 11; $i++) {
			webseer_e2e_exec('INSERT INTO plugin_webseer_processes (url_id, poller_id, pid, time) VALUES (?, 1, ?, NOW() - INTERVAL 5 SECOND)', [$old + $i, $i]);
		}

		webseer_e2e_setting('path_php_binary', PHP_BINARY);
		webseer_e2e_setting('poller_interval', '10');

		$run = webseer_e2e_script('poller_webseer.php');

		expect($run['status'])->toBe(0, $run['output'])
			->and(webseer_e2e_log_since_mark())->toContain('no time left to start 1 of 2 Service Checks')
			->and(webseer_e2e_cell('SELECT lastcheck FROM plugin_webseer_urls WHERE id = ?', [$new]))->toBe('2020-01-02 00:00:00');

		// Its check goes on for a second after so short a run
		$deadline = time() + 15;

		while (time() < $deadline && (int) webseer_e2e_cell('SELECT COUNT(*) FROM plugin_webseer_processes WHERE url_id = ?', [$old]) > 0) {
			usleep(250000);
		}

		expect(webseer_e2e_cell('SELECT lastcheck FROM plugin_webseer_urls WHERE id = ?', [$old]))->not->toBe('2020-01-01 00:00:00');
	});
});

// ------------------------------------------------------------------
// webseer_proxies.php
// ------------------------------------------------------------------

describe('webseer_proxies.php filter', function () {
	beforeEach(function () {
		webseer_e2e_exec("INSERT INTO plugin_webseer_proxies (name, hostname, http_port, https_port, username, password) VALUES
			('e2e-alpha', 'alpha.example', 3128, 3129, '', ''),
			('e2e-o''brien', 'obrien.example', 3128, 3129, '', ''),
			('e2e-gamma', 'gamma-proxy.example', 3128, 3129, '', '')");
	});

	/**
	 * Lists the proxies with the given filter as the admin user and returns
	 * the proxy names shown.
	 *
	 * @return string[]
	 */
	function webseer_e2e_listed(string $filter): array {
		$page = webseer_e2e_client('e2e_ws_admin')->request('GET', '/plugins/webseer/webseer_proxies.php?header=false&rows=-1&page=1&filter=' . rawurlencode($filter));

		expect($page['status'])->toBe(200);

		$names = [];

		foreach (webseer_e2e_rows('SELECT id, name FROM plugin_webseer_proxies ORDER BY name') as $row) {
			if (strpos($page['body'], "id='line" . $row['id'] . "'") !== false) {
				$names[] = $row['name'];
			}
		}

		return $names;
	}

	it('lists every proxy without a filter', function () {
		expect(webseer_e2e_listed(''))->toBe(['e2e-alpha', 'e2e-gamma', "e2e-o'brien"]);
	});

	it('matches the filter against the name and the hostname', function () {
		expect(webseer_e2e_listed('alpha'))->toBe(['e2e-alpha'])
			->and(webseer_e2e_listed('proxy.example'))->toBe(['e2e-gamma']);
	});

	it('matches a filter that contains a quote', function () {
		expect(webseer_e2e_listed("o'b"))->toBe(["e2e-o'brien"]);
	});

	it('treats an SQL-shaped filter as text', function () {
		expect(webseer_e2e_listed("%' OR '1'='1"))->toBe([]);
	});

	it('shows the matching count in the navigation bar', function () {
		$page = webseer_e2e_client('e2e_ws_admin')->request('GET', '/plugins/webseer/webseer_proxies.php?header=false&rows=-1&page=1&filter=e2e-');

		expect($page['body'])->toMatch('/All 3 Proxies|1 to 3 of 3/');
	});

	it('denies the page to a user without the webseer realm', function () {
		$page = webseer_e2e_client('e2e_ws_none')->request('GET', '/plugins/webseer/webseer_proxies.php?header=false&filter=e2e');

		expect($page['body'])->toContain('Permission Denied')
			->and($page['body'])->not->toContain('e2e-alpha');
	});
});
