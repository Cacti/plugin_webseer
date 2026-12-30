<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once(__DIR__ . '/constants.php');
require_once(__DIR__ . '/arrays.php');
require_once(__DIR__ . '/../classes/cURL.php');
require_once(__DIR__ . '/../classes/mxlookup.php');

/**
 * Reports whether a URL uses the http or https scheme, the only schemes a
 * service check or a webseer server callback may use.
 *
 * @param string $url The URL to check.
 *
 * @return bool True for an http(s) URL without whitespace, quotes or angle
 *              brackets, false otherwise.
 */
function plugin_webseer_is_http_url($url) {
	return is_string($url) && preg_match('~^https?://[^\s<>"\']+$~i', $url) === 1;
}

/**
 * Hides the user name and password of the URLs in a text, for mails and the
 * log.
 *
 * @param string $text The text.
 *
 * @return string The text with *** for each login.
 */
function plugin_webseer_hide_logins($text) {
	return (string) preg_replace('~(https?://)[^/?#\s]*@~i', '$1***@', (string) $text);
}

/**
 * The longest time a service check takes: each try can use the whole Time
 * Out.
 *
 * @param array<string, mixed> $url The plugin_webseer_urls row.
 *
 * @return int The seconds.
 */
function plugin_webseer_check_seconds($url) {
	return WEBSEER_CHECK_TRIES * max(1, (int) ($url['timeout_trigger'] ?? 4)) + WEBSEER_CHECK_SPARE;
}

/**
 * The time by which a run ends, so that it is over before Cacti starts the
 * next one.
 *
 * @param float $start    When the run started.
 * @param int   $interval The poller interval in seconds.
 *
 * @return float The time.
 */
function plugin_webseer_run_end($start, $interval) {
	return $start + max(5, min(55, $interval - 2));
}

/**
 * The time by which the last service checks of a run have to start, so that
 * they end with the run.
 *
 * @param float $start         When the run started.
 * @param int   $interval      The poller interval in seconds.
 * @param int   $check_seconds The longest time the check takes.
 *
 * @return float The time. A check that can take longer still starts in the
 *               first half of the run, and goes on after it.
 */
function plugin_webseer_last_start($start, $interval, $check_seconds) {
	$run = plugin_webseer_run_end($start, $interval) - $start;

	return $start + max($run - $check_seconds, $run / 2);
}

/**
 * Registers a service check as running, before its process is started, so
 * that it is counted at once.
 *
 * @param int $url_id    The plugin_webseer_urls.id.
 * @param int $poller_id The poller it runs on.
 *
 * @return void
 */
function plugin_webseer_register_check($url_id, $poller_id) {
	db_execute_prepared('INSERT INTO plugin_webseer_processes
		(url_id, poller_id, pid, time)
		VALUES (?, ?, 0, NOW())',
		[$url_id, $poller_id]);
}

/**
 * Puts the process of a service check in the row its poller registered, or
 * in a new one when it was started by hand.
 *
 * @param int $url_id    The plugin_webseer_urls.id.
 * @param int $poller_id The poller it runs on.
 *
 * @return void
 */
function plugin_webseer_check_started($url_id, $poller_id) {
	db_execute_prepared('UPDATE plugin_webseer_processes
		SET pid = ?, time = NOW()
		WHERE url_id = ?
		AND poller_id = ?
		AND pid = 0',
		[getmypid(), $url_id, $poller_id]);

	if (db_affected_rows() < 1) {
		db_execute_prepared('INSERT INTO plugin_webseer_processes
			(url_id, poller_id, pid, time)
			VALUES (?, ?, ?, NOW())',
			[$url_id, $poller_id, getmypid()]);
	}
}

/**
 * Removes a service check from the running ones: that of this process, and
 * one its poller registered.
 *
 * @param int $url_id The plugin_webseer_urls.id.
 *
 * @return void
 */
function plugin_webseer_check_ended($url_id) {
	db_execute_prepared('DELETE FROM plugin_webseer_processes
		WHERE url_id = ?
		AND pid IN (0, ?)',
		[$url_id, getmypid()]);
}

/**
 * Finds the service checks of a poller that are running. One that is
 * registered for longer than it can take has ended without a word and is
 * removed first.
 *
 * @param int $poller_id The poller the checks run on.
 *
 * @return int[] The plugin_webseer_urls.id of each.
 */
function plugin_webseer_running_checks($poller_id) {
	db_execute_prepared('DELETE p
		FROM plugin_webseer_processes AS p
		LEFT JOIN plugin_webseer_urls AS u
		ON u.id = p.url_id
		WHERE p.poller_id = ?
		AND p.time < FROM_UNIXTIME(UNIX_TIMESTAMP() - ? * GREATEST(IFNULL(u.timeout_trigger, 4), 1) - ?)',
		[$poller_id, WEBSEER_CHECK_TRIES, WEBSEER_CHECK_SPARE]);

	$running = db_fetch_assoc_prepared('SELECT url_id
		FROM plugin_webseer_processes
		WHERE poller_id = ?',
		[$poller_id]);

	return is_array($running) ? array_map('intval', array_column($running, 'url_id')) : [];
}

/**
 * Adds a run to the last ones of this poller. They tell how many runs a
 * service was down for, also when it had no turn in each of them.
 *
 * @param int   $poller_id The poller.
 * @param float $start     When the run started.
 *
 * @return int[] The times at which the last runs started, this one included.
 */
function plugin_webseer_register_run($poller_id, $start) {
	$runs = array_map('intval', array_filter(explode(',', (string) read_config_option('webseer_runs_' . $poller_id, true))));
	$runs = array_slice(array_merge($runs, [(int) $start]), -WEBSEER_RUNS_KEPT);

	set_config_option('webseer_runs_' . $poller_id, implode(',', $runs));

	return $runs;
}

/**
 * Looks up this poller's own plugin_webseer_servers.id by matching its
 * detected IP address. Called from webseer_process.php to record which
 * server performed a given check in the servers log, and to find these
 * records again.
 *
 * @return int The matching plugin_webseer_servers.id, or 0 if this
 *             poller is not registered.
 */
function plugin_webseer_whoami() {
	$ipaddress = gethostbyname(gethostname() ?: php_uname('n'));
	$server    = db_fetch_cell_prepared('SELECT id
		FROM plugin_webseer_servers
		WHERE ip = ?',
		[$ipaddress]);

	return $server ? $server : 0;
}

/**
 * Finds the services that were down at their last check and have not been
 * reported, with the first failed check since they were last up.
 *
 * @param int                              $poller_id The poller the checks run on.
 * @param array<int, array<string, mixed>> $urls      Its plugin_webseer_urls rows.
 * @param int                              $interval  The poller interval in seconds.
 *
 * @return array<int, int> The time of that check for each plugin_webseer_urls.id.
 */
function plugin_webseer_down_since($poller_id, $urls, $interval) {
	if (!cacti_sizeof($urls)) {
		return [];
	}

	// Older failures say nothing about this outage, as every check has two turns in this time
	$turns = 2 * ((int) ceil(cacti_sizeof($urls) / WEBSEER_CHECKS_AT_ONCE) + 1) * $interval
		+ 2 * max(array_map('plugin_webseer_check_seconds', $urls));

	$oldest = time() - $turns;
	$params = [$poller_id, plugin_webseer_stored_since($oldest - 60 * max(array_column($urls, 'downtrigger')))];

	$failures = db_fetch_assoc_prepared('SELECT l.url_id, l.lastcheck
		FROM plugin_webseer_urls AS u
		INNER JOIN plugin_webseer_servers_log AS l
		ON l.url_id = u.id
		WHERE u.poller_id = ?
		AND u.enabled = "on"
		AND u.result = 0
		AND u.triggered = 0
		AND l.lastcheck > ?
		AND l.server = ?',
		array_merge($params, [plugin_webseer_whoami()]));

	if (!cacti_sizeof($failures)) {
		return [];
	}

	$answers = db_fetch_assoc_prepared('SELECT l.url_id, l.lastcheck
		FROM plugin_webseer_urls AS u
		INNER JOIN plugin_webseer_urls_log AS l
		ON l.url_id = u.id
		WHERE u.poller_id = ?
		AND u.enabled = "on"
		AND u.result = 0
		AND u.triggered = 0
		AND l.lastcheck > ?
		AND l.result = 1',
		$params);

	$after = [];

	foreach ($urls as $url) {
		$after[$url['id']] = $oldest - $url['downtrigger'] * 60;
	}

	foreach (is_array($answers) ? $answers : [] as $row) {
		$after[$row['url_id']] = max($after[$row['url_id']] ?? 0, plugin_webseer_stored_time($row['lastcheck']));
	}

	$since = [];

	foreach ($failures as $row) {
		$time = plugin_webseer_stored_time($row['lastcheck']);

		if (isset($after[$row['url_id']]) && $time > $after[$row['url_id']]) {
			$since[$row['url_id']] = min($since[$row['url_id']] ?? $time, $time);
		}
	}

	return $since;
}

/**
 * Counts the failed checks of a service since a time. This server compares
 * its own ones in the time zone it stored them in. Those of another server
 * are compared by the database, as their time zone is not known here.
 *
 * @param int $url_id The plugin_webseer_urls.id.
 * @param int $since  Older ones do not count.
 *
 * @return int The number of failed checks.
 */
function plugin_webseer_count_failures($url_id, $since) {
	$server = plugin_webseer_whoami();

	$own = db_fetch_assoc_prepared('SELECT lastcheck
		FROM plugin_webseer_servers_log
		WHERE url_id = ?
		AND server = ?
		AND lastcheck > ?',
		[$url_id, $server, plugin_webseer_stored_since($since)]);

	$others = db_fetch_cell_prepared('SELECT COUNT(url_id)
		FROM plugin_webseer_servers_log
		WHERE url_id = ?
		AND server != ?
		AND UNIX_TIMESTAMP(lastcheck) > ?',
		[$url_id, $server, $since]);

	$own = array_filter(is_array($own) ? $own : [], fn ($row) => plugin_webseer_stored_time($row['lastcheck']) > $since);

	return cacti_sizeof($own) + (int) $others;
}

/**
 * The time of a check as this server stored it, in the time zone of PHP. The
 * database can have another one, so UNIX_TIMESTAMP() does not tell it. In the
 * hour that repeats when daylight saving ends it is the last one that is not
 * in the future.
 *
 * @param string $stored The lastcheck of a check this server made.
 *
 * @return int The Unix time, 0 for a service that was never checked.
 */
function plugin_webseer_stored_time($stored) {
	$time = (int) strtotime($stored);

	if (date('Y-m-d H:i:s', $time + 3600) === $stored && $time + 3600 <= time()) {
		$time += 3600;
	}

	return max(0, $time);
}

/**
 * A time as the database compares it with the lastcheck of the checks this
 * server made. It is an hour early, so none is missed when daylight saving
 * ends; plugin_webseer_stored_time() then tells which ones count.
 *
 * @param int $time The Unix time.
 *
 * @return string The bound for lastcheck.
 */
function plugin_webseer_stored_since($time) {
	return date('Y-m-d H:i:s', $time - 3600);
}

/**
 * Whether a service that is still down has to be reported in this run: the
 * Trigger is reached when it was down for as many runs as fit in it. The
 * runs count, not the checks, as a service has no turn in each run when many
 * of them do not answer.
 *
 * @param array<string, mixed> $url      The plugin_webseer_urls row.
 * @param int                  $since    Its first failed check.
 * @param int[]                $runs     The times at which the last runs started.
 * @param int                  $interval The poller interval in seconds.
 *
 * @return bool True when the next failed check is to be reported.
 */
function plugin_webseer_alert_due($url, $since, $runs, $interval) {
	$later = array_filter($runs, fn ($run) => $run > $since);

	return cacti_sizeof($later) + 1 >= $url['downtrigger'] * 60 / $interval;
}

/**
 * Puts the services first that are to be reported if they are still down, so
 * that they are not reported later because of the others. Each of them goes
 * first until it had one check, whatever came of its mail.
 *
 * @param array<int, array<string, mixed>> $urls     The plugin_webseer_urls rows, in the order of their turns.
 * @param array<int, int>                  $since    The first failed check of those that are down.
 * @param int[]                            $runs     The times at which the last runs started.
 * @param int                              $interval The poller interval in seconds.
 *
 * @return array<int, array<string, mixed>> The rows, each with alert_from: the
 *                                          time from which a failed check is reported, or null.
 */
function plugin_webseer_order_checks($urls, $since, $runs, $interval) {
	$first = [];
	$other = [];

	foreach ($urls as $url) {
		$url['alert_from'] = null;

		if (!isset($since[$url['id']])) {
			$other[] = $url;

			continue;
		}

		$down   = $since[$url['id']];
		$before = array_filter($runs, fn ($run) => $run <= plugin_webseer_stored_time($url['lastcheck']));

		if (plugin_webseer_alert_due($url, $down, $runs, $interval)) {
			$url['alert_from'] = $down;

			if (!plugin_webseer_alert_due($url, $down, $before, $interval)) {
				$first[] = $url;

				continue;
			}
		} else {
			$url['alert_from'] = $down + $url['downtrigger'] * 60;
		}

		$other[] = $url;
	}

	return array_merge($first, $other);
}

/**
 * Takes the lock that keeps a run from starting while the previous one of
 * the same poller works. The database gives it back when the script ends.
 *
 * @param int $poller_id The poller.
 *
 * @return bool False when a run works already.
 */
function plugin_webseer_lock_run($poller_id) {
	$lock = db_fetch_cell_prepared('SELECT GET_LOCK(LEFT(CONCAT(?, DATABASE()), 64), 0)', ['webseer.' . $poller_id . '.']);

	return (string) $lock !== '0';
}

/**
 * Writes the state of a service check. When the database does not take the
 * answer of the web service, the state is written without it.
 *
 * @param array<string, mixed> $url     The plugin_webseer_urls row with the
 *                                      new triggered and failures.
 * @param array<string, mixed> $results The result of the check.
 *
 * @return bool True when the state is written.
 */
function plugin_webseer_save_state($url, $results) {
	$options = $results['options'];
	$answer  = mb_strcut((string) ($results['data'] ?? ''), 0, WEBSEER_ANSWER_STORED, 'UTF-8');

	foreach (array_unique([$answer, '']) as $data) {
		$saved = db_execute_prepared('UPDATE plugin_webseer_urls
			SET result = ?, triggered = ?, failures = ?,
			lastcheck = ?, error = ?, http_code = ?, total_time = ?, namelookup_time = ?,
			connect_time = ?, redirect_time = ?, redirect_count = ?, speed_download = ?,
			size_download = ?, debug = ?
			WHERE id = ?',
			[$results['result'], $url['triggered'], $url['failures'], date('Y-m-d H:i:s', $results['time']),
				$results['error'], $options['http_code'], $options['total_time'],
				$options['namelookup_time'], $options['connect_time'],
				$options['redirect_time'], $options['redirect_count'],
				$options['speed_download'], $options['size_download'],
				$data, $url['id']
			]
		);

		if ($saved) {
			return true;
		}
	}

	return false;
}

/**
 * Reports whether a server's address and callback URL are acceptable: the
 * address must be an IP address and the URL either empty or http(s).
 * Called from webseer_servers.php's form_save() and remote.php before a
 * server row is written.
 *
 * @param string $ip  The server's IP address.
 * @param string $url The server's callback URL.
 *
 * @return bool True when both values are acceptable.
 */
function plugin_webseer_valid_server_address($ip, $url) {
	return filter_var($ip, FILTER_VALIDATE_IP) !== false && ($url == '' || plugin_webseer_is_http_url($url));
}

/**
 * Decides whether remote.php may act on a request. Only a POST from the
 * address of an enabled peer server is accepted: never this server's own
 * row, and never a loopback address, which a local process or a reverse
 * proxy on this host would present for any client. Requiring POST also
 * keeps a redirect followed by a service check, always a GET, out.
 *
 * @param string $method The request method.
 * @param string $ip     The connection's remote address.
 *
 * @return bool True when the request comes from an enabled peer.
 */
function plugin_webseer_remote_peer_allowed($method, $ip) {
	if ($method !== 'POST' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
		return false;
	}

	if (preg_match('/^(?:127\..*|::1|::ffff:127\..*)$/i', $ip)) {
		return false;
	}

	$peer = db_fetch_cell_prepared('SELECT id
		FROM plugin_webseer_servers
		WHERE ip = ?
		AND isme = 0
		AND enabled IN ("on", "1")',
		[$ip]);

	return !empty($peer);
}

/**
 * Reports whether the current request is a POST. Pages check this before
 * an action that changes state, so the action is covered by Cacti's CSRF
 * token check, which only applies to POST.
 *
 * @return bool True for a POST request.
 */
function plugin_webseer_is_post() {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

/**
 * Validate and store the shared list-page request variables (rows, page,
 * refresh, sort and the optional state and regex filters) under $session.
 *
 * The urls, servers and proxies list pages differ only in their session key,
 * default sort column, default refresh interval and whether they expose the
 * state and regex filters, so those are the only parameters. Called from
 * each list page's request-validation function (e.g. list_urls()'s
 * webseer_request_validation(), list_servers()'s
 * webseer_request_validation(), and webseer_proxies.php's
 * request_validation()).
 *
 * @param string $session         The session key to store the validated
 *                                filter values under.
 * @param string $sort_default    The default sort column for this list.
 * @param int    $refresh_default The default page auto-refresh interval
 *                                in seconds.
 * @param bool   $with_state      Whether this list exposes a 'state'
 *                                (enabled/disabled) filter; defaults to
 *                                true.
 * @param bool   $with_rfilter    Whether this list exposes a regex
 *                                'rfilter' filter; defaults to false.
 *
 * @return void
 */
function webseer_validate_list_request($session, $sort_default, $refresh_default, $with_state = true, $with_rfilter = false) {
	$filters = [
		'rows' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'page' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
			],
		'refresh' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => $refresh_default
			],
	];

	if ($with_rfilter) {
		$filters['rfilter'] = [
			'filter'  => FILTER_VALIDATE_IS_REGEX,
			'default' => '',
			'pageset' => true,
			'options' => ['options' => 'sanitize_search_string']
			];
	}

	$filters['sort_column'] = [
		'filter'  => FILTER_CALLBACK,
		'default' => $sort_default,
		'options' => ['options' => 'sanitize_search_string']
		];

	$filters['sort_direction'] = [
		'filter'  => FILTER_CALLBACK,
		'default' => 'ASC',
		'options' => ['options' => 'sanitize_search_string']
		];

	if ($with_state) {
		$filters['state'] = [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			];
	}

	validate_store_request_vars($filters, $session);
}

/**
 * Validate and store the shared history/log request variables under $session.
 *
 * Called from each history/log view's request-validation function (e.g.
 * webseer.php's webseer_log_request_validation() and
 * webseer_servers.php's webseer_log_request_validation()).
 *
 * @param string $session The session key to store the validated filter
 *                        values under.
 *
 * @return void
 */
function webseer_validate_log_request($session) {
	$filters = [
		'id' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '-1'
		],
		'rows' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
		'page' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
		],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'lastcheck',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'DESC',
			'options' => ['options' => 'sanitize_search_string']
		],
	];

	validate_store_request_vars($filters, $session);
}

/**
 * Renders this plugin's shared tab bar (Checks/Servers/Proxies), adding a
 * 'Log History' tab when a history view is currently displayed, and
 * highlighting the currently active tab. Called from each of this
 * plugin's list pages before rendering their content.
 *
 * @param string $current_tab The currently active page's filename (e.g.
 *                            'webseer.php'), used to determine which tab
 *                            to highlight.
 *
 * @return void Outputs the tab bar HTML directly.
 *
 * @global array $config Cacti global configuration array; used to build
 *                       the tab link URLs.
 */
function webseer_show_tab($current_tab) {
	global $config;

	$tabs = [
		'webseer.php'         => __('Checks', 'webseer'),
		'webseer_servers.php' => __('Servers', 'webseer'),
		'webseer_proxies.php' => __('Proxies', 'webseer')
	];

	if (get_request_var('action') == 'history') {
		if ($current_tab == 'webseer.php') {
			$current_tab        = 'webseer.php?action=history&id=' . get_filter_request_var('id');
			$tabs[$current_tab] = __('Log History', 'webseer');
		} else {
			$current_tab        = 'webseer_servers.php?action=history&id=' . get_filter_request_var('id');
			$tabs[$current_tab] = __('Log History', 'webseer');
		}
	}

	print "<div class='tabs'><nav><ul>\n";

	if (cacti_sizeof($tabs)) {
		foreach ($tabs as $url => $name) {
			print "<li><a class='" . (($url == $current_tab) ? 'pic selected' : 'pic') . "' href='" . $config['url_path'] .
				"plugins/webseer/$url'>$name</a></li>";
		}
	}

	print '</ul></nav></div>';
}

/**
 * Fetches the current server list from the master webseer server (via a
 * GETSERVERS request) and replaces this poller's local
 * plugin_webseer_servers table with the result. Currently has no call
 * site in this plugin; remote.php's own GETSERVERS case responds
 * directly (serving its own $servers list) rather than invoking this
 * function.
 *
 * @return void
 */
function plugin_webseer_refresh_servers() {
	$server = db_fetch_row('SELECT * FROM plugin_webseer_servers WHERE master = 1');
	$server = is_array($server) ? $server : [];

	if (empty($server['url'])) {
		return;
	}

	$server['debug_type'] = 'Server';

	$cc              = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
	$data            = [];
	$data['action']  = 'GETSERVERS';
	$results         = $cc->post($server['url'], $data);
	$results         = is_string($results) ? $results : '';

	$results         = explode("\n", $results);

	foreach ($results as $r) {
		if (substr($r, 0, 8) == 'SERVERS=') {
			$servers = substr($r, 8);
			$decoded = base64_decode($servers, true);
			$servers = $decoded === false ? false : unserialize($decoded, ['allowed_classes' => false]);

			if (isset($servers[0]['id'])) {
				db_execute('TRUNCATE TABLE plugin_webseer_servers');

				foreach ($servers as $save) {
					db_execute_prepared('REPLACE INTO plugin_webseer_servers (id, enabled, master, name, url, ip, location)
						VALUES (?,?,?,?,?,?,?)',
						[
							$save['id'], $save['enabled'], $save['master'], $save['name'], $save['url'], $save['ip'], $save['location']
						]
					);
				}
			}

			break;
		}
	}
}

/**
 * Fetches the current service check URL list from the master webseer
 * server (via a GETURLS request) and replaces this poller's local
 * plugin_webseer_urls table with the result. Called from
 * webseer_servers.php's form_save() when the saved server is marked as
 * 'isme' (this poller), to synchronize a remote poller's URL list with
 * the master.
 *
 * @return void
 */
function plugin_webseer_refresh_urls() {
	$server = db_fetch_row('SELECT * FROM plugin_webseer_servers WHERE master = 1');
	$server = is_array($server) ? $server : [];

	if (empty($server['url'])) {
		return;
	}

	$server['debug_type'] = 'Server';

	$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
	$data           = [];
	$data['action'] = 'GETURLS';
	$results        = $cc->post($server['url'], $data);
	$results        = is_string($results) ? $results : '';
	$results        = explode("\n", $results);

	foreach ($results as $r) {
		if (substr($r, 0, 5) == 'URLS=') {
			$urls    = substr($r, 5);
			$decoded = base64_decode($urls, true);
			$urls    = $decoded === false ? false : unserialize($decoded, ['allowed_classes' => false]);

			if (isset($urls[0]['id'])) {
				db_execute('TRUNCATE TABLE plugin_webseer_urls');

				foreach ($urls as $save) {
					db_execute_prepared('REPLACE INTO plugin_webseer_urls
						(id, enabled, requiresauth, checkcert, ip, display_name, notify_list, notify_accounts, url, search, search_maint, search_failed, notify_extra, notify_format, downtrigger)
						VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
						[
							$save['id'], $save['enabled'], $save['requiresauth'], $save['checkcert'],
							$save['ip'], $save['display_name'], $save['notify_list'], $save['notify_accounts'],
							$save['url'], $save['search'], $save['search_maint'],
							$save['search_failed'], $save['notify_extra'], $save['notify_format'] ?? WEBSEER_FORMAT_HTML, $save['downtrigger']
						]
					);
				}
			}

			break;
		}
	}
}

/**
 * Deletes any webseer notification contacts belonging to Cacti users
 * that no longer exist. Called from webseer.php's form_save() after
 * saving a service check URL's notification settings.
 *
 * @return void
 */
function plugin_webseer_remove_old_users() {
	$users = db_fetch_assoc('SELECT id FROM user_auth');

	$u = [];

	foreach ($users as $user) {
		$u[] = $user['id'];
	}

	$contacts = db_fetch_assoc('SELECT DISTINCT user_id FROM plugin_webseer_contacts');

	foreach ($contacts as $c) {
		if (!in_array($c['user_id'], $u, true)) {
			db_execute_prepared('DELETE FROM plugin_webseer_contacts WHERE user_id = ?', [$c['user_id']]);
		}
	}
}

/**
 * Performs a 'dns' type service check: looks up the configured search
 * term as a DNS A record via mxlookup, and considers the check
 * successful if the resolved IP matches the configured maintenance
 * value. Called from webseer_process.php's main flow for each 'dns'
 * type service check.
 *
 * @param array $host The plugin_webseer_urls row being checked,
 *                    providing the domain ('search') and DNS server
 *                    ('url') to query, and the expected IP
 *                    ('search_maint').
 *
 * @return array|false The check result ('result', 'error', 'time',
 *                     'options' timing fields, and 'data' listing the
 *                     resolved A records), or false if $host is empty.
 */
function plugin_webseer_check_dns($host) {
	$results = false;

	if (cacti_sizeof($host)) {
		$results                               = [];
		$results['result']                     = 0;
		$results['options']['http_code']       = 0;
		$results['options']['compression']     = WEBSEER_COMPRESSION_NONE;
		$results['error']                      = '';
		$results['options']['total_time']      = 0;
		$results['options']['namelookup_time'] = 0;
		$results['options']['connect_time']    = 0;
		$results['options']['redirect_time']   = 0;
		$results['options']['redirect_count']  = 0;
		$results['options']['size_download']   = 0;
		$results['options']['speed_download']  = 0;
		$results['time']                       = time();

		$s                                  = microtime(true);
		$a                                  = new mxlookup($host['search'], $host['url'], (int) ($host['timeout_trigger'] ?? 4));
		$t                                  = microtime(true) - $s;
		$results['options']['connect_time'] = $results['options']['total_time'] = $results['options']['namelookup_time'] = round($t, 4);

		$results['data'] = '';

		foreach ($a->arrMX as $m) {
			$results['data'] .= "A RECORD: $m\n";

			if ($m == $host['search_maint']) {
				$results['result'] = 1;
			}
		}
	}

	return $results;
}

/**
 * Notifies every other registered remote server of a new master server
 * IP (via a SETMASTER request), then updates this poller's local
 * plugin_webseer_servers table to reflect the new master. Currently
 * has no call site in this plugin.
 *
 * @param string $ip The IP address of the newly designated master
 *                   server.
 *
 * @return void
 */
function plugin_webseer_set_remote_masters($ip) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$server['debug_type'] = 'Server';
		plugin_webseer_set_remote_master($server['url'], $ip);
	}

	db_execute('UPDATE plugin_webseer_servers set master = 0');
	db_execute_prepared('UPDATE plugin_webseer_servers set master = 1 WHERE ip = ?', [$ip]);
}

/**
 * Sends a SETMASTER request to a single remote server, informing it of
 * the current master server's IP. Called from
 * plugin_webseer_set_remote_masters() for each other registered server.
 *
 * @param array  $url The remote server row to notify (its 'url' field is
 *                    the endpoint posted to).
 * @param string $ip  The IP address of the master server to announce.
 *
 * @return void
 */
function plugin_webseer_set_remote_master($url, $ip) {
	$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $url);
	$data           = [];
	$data['action'] = 'SETMASTER';
	$data['ip']     = $ip;
	$results        = $cc->post($url['url'], $data);
}

/**
 * Notifies every other registered remote server to enable or disable a
 * service check URL (via an ENABLEURL/DISABLEURL request). Called from
 * webseer.php's 'enable'/'disable' actions to keep remote pollers in
 * sync.
 *
 * @param int  $id    The plugin_webseer_urls.id to enable/disable
 *                    remotely.
 * @param bool $value True to enable, false to disable; defaults to
 *                    true.
 *
 * @return void
 */
function plugin_webseer_enable_remote_hosts($id, $value = true) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
		$data           = [];
		$data['action'] = ($value ? 'ENABLEURL' : 'DISABLEURL');
		$data['id']     = $id;
		$results        = $cc->post($server['url'], $data);
	}
}

/**
 * Notifies every other registered remote server to delete a service
 * check URL (via a DELETEURL request). Called from webseer.php's
 * form_actions() when a URL is deleted.
 *
 * @param int $id The plugin_webseer_urls.id to delete remotely.
 *
 * @return void
 */
function plugin_webseer_delete_remote_hosts($id) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
		$data           = [];
		$data['action'] = 'DELETEURL';
		$data['id']     = $id;
		$results        = $cc->post($server['url'], $data);
	}
}

/**
 * Notifies every other registered remote server to add a new service
 * check URL (via an ADDURL request). Called from webseer.php's
 * form_save() when a new service check URL is created.
 *
 * @param int   $id   The newly created plugin_webseer_urls.id.
 * @param array $save The URL's field values to replicate to remote
 *                    servers.
 *
 * @return void
 */
function plugin_webseer_add_remote_hosts($id, $save) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$server['debug_type'] = 'Server';

		$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
		$save['action'] = 'ADDURL';
		$save['id']     = $id;
		$results        = $cc->post($server['url'], $save);
	}
}

/**
 * Notifies every other registered remote server to update an existing
 * service check URL (via an UPDATEURL request). Called from
 * webseer.php's form_save() when an existing service check URL is
 * updated.
 *
 * @param array $save The URL's updated field values (including its
 *                    'id') to replicate to remote servers.
 *
 * @return void
 */
function plugin_webseer_update_remote_hosts($save) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$server['debug_type'] = 'Server';

		$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
		$save['action'] = 'UPDATEURL';
		$results        = $cc->post($server['url'], $save);
	}
}

/**
 * Notifies every other registered remote server to add a new webseer
 * server registration (via an ADDSERVER request). Called from
 * webseer_servers.php's form_save() when a new server is created.
 *
 * @param int   $id   The newly created plugin_webseer_servers.id.
 * @param array $save The server's field values to replicate to remote
 *                    servers.
 *
 * @return void
 */
function plugin_webseer_add_remote_server($id, $save) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$server['debug_type'] = 'Server';

		$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
		$save['action'] = 'ADDSERVER';
		$save['id']     = $id;
		$results        = $cc->post($server['url'], $save);
	}
}

/**
 * Notifies every other registered remote server to update an existing
 * webseer server registration (via an UPDATESERVER request). Called from
 * webseer_servers.php's form_save() when an existing server is updated.
 *
 * @param array $save The server's updated field values (including its
 *                    'id') to replicate to remote servers.
 *
 * @return void
 */
function plugin_webseer_update_remote_server($save) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$server['debug_type'] = 'Server';

		$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
		$save['action'] = 'UPDATESERVER';
		$results        = $cc->post($server['url'], $save);
	}
}

/**
 * Notifies every other registered remote server to enable or disable a
 * webseer server registration (via an ENABLESERVER/DISABLESERVER
 * request). Called from webseer_servers.php's 'enable'/'disable' actions
 * to keep remote pollers in sync.
 *
 * @param int  $id    The plugin_webseer_servers.id to enable/disable
 *                    remotely.
 * @param bool $value True to enable, false to disable; defaults to
 *                    true.
 *
 * @return void
 */
function plugin_webseer_enable_remote_server($id, $value = true) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$server['debug_type'] = 'Server';

		$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
		$data           = [];
		$data['action'] = ($value ? 'ENABLESERVER' : 'DISABLESERVER');
		$data['id']     = $id;
		$results        = $cc->post($server['url'], $data);
	}
}

/**
 * Notifies every other registered remote server to delete a webseer
 * server registration (via a DELETESERVER request). Called from
 * webseer_servers.php's form_actions() and do_webseer() when a server is
 * deleted.
 *
 * @param int $id The plugin_webseer_servers.id to delete remotely.
 *
 * @return void
 */
function plugin_webseer_delete_remote_server($id) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$server['debug_type'] = 'Server';

		$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
		$data           = [];
		$data['action'] = 'DELETESERVER';
		$data['id']     = $id;
		$results        = $cc->post($server['url'], $data);
	}
}

/**
 * Notifies every other registered remote server that a service check URL
 * is currently down (via a HOSTDOWN request), so they can record the
 * outage in their own servers log. Called from webseer_process.php's
 * main flow when a service check fails.
 *
 * @param array $save The check result/URL identification data to report
 *                    to remote servers.
 *
 * @return void
 */
function plugin_webseer_down_remote_hosts($save) {
	$servers = db_fetch_assoc('SELECT * FROM plugin_webseer_servers WHERE isme = 0');

	foreach ($servers as $server) {
		$cc             = new cURL(true, 'cookies.txt', WEBSEER_COMPRESSION_GZIP, '', $server);
		$save['action'] = 'HOSTDOWN';
		$results        = $cc->post($server['url'], $save);
	}
}

/**
 * Synchronizes plugin_webseer_contacts with every Cacti user's email
 * address, adding/updating an 'email' type contact entry for each user
 * that has one configured. Currently unused/dead code: not called from
 * anywhere else in this file.
 *
 * @return void
 */
function plugin_webseer_update_contacts() {
	$users = db_fetch_assoc("SELECT id, 'email' AS type, email_address FROM user_auth WHERE email_address!=''");

	if (cacti_sizeof($users)) {
		foreach ($users as $u) {
			$cid = db_fetch_cell_prepared('SELECT id FROM plugin_webseer_contacts WHERE type="email" AND user_id=?', [$u['id']]);

			if ($cid) {
				db_execute_prepared(
					'REPLACE INTO plugin_webseer_contacts (id, user_id, type, data) VALUES (?, ?, \'email\', ?)',
					[$cid, $u['id'], $u['email_address']]
				);
			} else {
				db_execute_prepared(
					'REPLACE INTO plugin_webseer_contacts (user_id, type, data) VALUES (?, \'email\', ?)',
					[$u['id'], $u['email_address']]
				);
			}
		}
	}
}

/**
 * Enables debug output for this run when webseer is selectively enabled
 * via Cacti's 'selective_plugin_debug' setting, without overriding an
 * already-enabled global debug flag. Called from poller_webseer.php's
 * and webseer_process.php's main flow at the start of each run.
 *
 * @return void
 *
 * @global bool $debug Set to true when webseer-specific debug output is
 *                     enabled.
 */
function plugin_webseer_check_debug() {
	global $debug;

	if (!$debug) {
		$plugin_debug = read_config_option('selective_plugin_debug');

		if (preg_match('/(^|[, ]+)(webseer)($|[, ]+)/', $plugin_debug, $matches)) {
			$debug = (cacti_sizeof($matches) == 4 && $matches[2] == 'webseer');
		}
	}
}

/**
 * Logs a debug message to the Cacti log (and stdout) when debug output
 * is enabled, prefixed with the target host/server's debug type and id
 * for context. Called throughout this plugin's poller/processor scripts
 * and the cURL class to report progress during checks.
 *
 * @param string $message The debug message to log.
 * @param array  $host    The related host/server/URL row, used to
 *                        prefix the message with its 'debug_type' and
 *                        'id' when present; defaults to an empty array.
 *
 * @return void
 *
 * @global bool $debug Whether debug output is enabled; when false, this
 *                     function is a no-op.
 */
function plugin_webseer_debug($message = '', $host = []) {
	global $debug;

	if ($debug) {
		$prefix  = (empty($host['id']) && empty($host['debug_type'])) ? '' : '[';
		$suffix  = (empty($host['id']) && empty($host['debug_type'])) ? '' : '] ';
		$spacer  = (empty($host['id']) || empty($host['debug_type'])) ? '' : ' ';
		$host_id = (empty($host['id'])) ? '' : $host['id'];
		$host_dt = (empty($host['debug_type'])) ? '' : $host['debug_type'];
		cacti_log('DEBUG: ' . $prefix . $host_dt . $spacer . $host_id . $suffix . trim(plugin_webseer_hide_logins($message)), true, 'WEBSEER');
	}
}
