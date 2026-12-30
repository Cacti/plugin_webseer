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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

$dir = __DIR__;
chdir($dir);

if (str_contains($dir, 'plugins')) {
	chdir('../../');
}

require('./include/cli_check.php');
require_once($config['base_path'] . '/plugins/webseer/includes/functions.php');
require_once($config['base_path'] . '/lib/poller.php');

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

$debug = false;
$force = false;
$start = microtime(true);

$poller_id = $config['poller_id'];

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '-f':
			case '--force':
				$force = true;

				break;
			case '-d':
			case '--debug':
				$debug = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit;
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit;
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . "\n\n";
				display_help();
				exit;
		}
	}
}

if (!function_exists('curl_init')) {
	print 'FATAL: You must install php-curl to use this Plugin' . PHP_EOL;
}

plugin_webseer_check_debug();

// The checks end by themselves; this is for a run that hangs
ini_set('max_execution_time', '300');

$interval = (int) read_config_option('poller_interval');
$interval = $interval > 0 ? $interval : 300;

if (!plugin_webseer_lock_run($poller_id)) {
	print "The previous run has not ended\n";

	cacti_log('NOTE: WebSeer starts no Service Checks, as the previous run has not ended.', false, 'WEBSEER', POLLER_VERBOSITY_MEDIUM);

	exit(0);
}

print "Running Service Checks\n";

plugin_webseer_register_server();

// Remove old Logs (ADD A SETTING!!!!!!)
$t = time() - (86400 * 30);

if ($poller_id == 1) {
	db_execute_prepared('DELETE FROM plugin_webseer_urls_log
		WHERE lastcheck < ?',
		[date('Y-m-d H:i:s', $t)]);

	db_execute('DELETE FROM plugin_webseer_processes
		WHERE time < FROM_UNIXTIME(UNIX_TIMESTAMP() - 3600)');
}

// The check made longest ago goes first, so one that had no turn in this run is early in the next
$urls = db_fetch_assoc_prepared('SELECT *
	FROM plugin_webseer_urls
	WHERE enabled = "on"
	AND poller_id = ?
	ORDER BY lastcheck, id',
	[$poller_id]);

$urls    = is_array($urls) ? $urls : [];
$runs    = plugin_webseer_register_run($poller_id, $start);
$urls    = plugin_webseer_order_checks($urls, plugin_webseer_down_since($poller_id, $urls, $interval), $runs, $interval);
$started = 0;
$left    = 0;

if (cacti_sizeof($urls)) {
	// A check from the previous run that still works makes room for the others first
	$running = plugin_webseer_running_checks($poller_id);
	$waiting = array_filter($urls, fn ($url) => in_array((int) $url['id'], $running, true));

	foreach (array_diff_key($urls, $waiting) + $waiting as $url) {
		$last_start = plugin_webseer_last_start($start, $interval, plugin_webseer_check_seconds($url));

		while (true) {
			$running = plugin_webseer_running_checks($poller_id);
			$itself  = in_array((int) $url['id'], $running, true);

			if ((!$itself && cacti_sizeof($running) < WEBSEER_CHECKS_AT_ONCE) || microtime(true) >= $last_start) {
				break;
			}

			usleep(100000);
		}

		// A check with a shorter Time Out can still have the time
		if ($itself || microtime(true) >= $last_start) {
			$left += $itself ? 0 : 1;

			continue;
		}

		$url['debug_type'] = 'Url';

		plugin_webseer_debug('Launching Service Check ' . $url['url'], $url);

		$command_string = read_config_option('path_php_binary');
		$extra_args     = '-q ' . cacti_escapeshellarg($config['base_path'] . '/plugins/webseer/webseer_process.php') . ' --id=' . $url['id'] . ($url['alert_from'] === null ? '' : ' --alert-from=' . $url['alert_from']) . ($debug ? ' --debug' : '');

		plugin_webseer_register_check($url['id'], $poller_id);

		exec_background($command_string, $extra_args);

		$started++;

		usleep(10000);
	}

	if ($left > 0) {
		cacti_log('WARNING: WebSeer had no time left to start ' . $left . ' of ' . cacti_sizeof($urls) . ' Service Checks.  They are first in the next run.', false, 'WEBSEER');
	}
}

// A check that takes longer than the run ends by itself, and the next run starts the others meanwhile
while (cacti_sizeof(plugin_webseer_running_checks($poller_id)) && microtime(true) < plugin_webseer_run_end($start, $interval)) {
	usleep(500000);
}

$servers = plugin_webseer_update_servers();

$end   = microtime(true);
$ttime = round($end - $start, 2);

$stats = 'Time:' . $ttime . ' Checks:' . $started . ' Servers:' . $servers;

cacti_log("WEBSEER STATS: $stats", false, 'SYSTEM');

if ($poller_id == 1) {
	set_config_option('stats_webseer', $stats);
}

set_config_option('stats_webseer_' . $poller_id, $stats);

/**
 * Registers this Cacti poller (master or remote) as a webseer server in
 * plugin_webseer_servers, if it is not already registered, recording its
 * detected hostname/IP, master/remote role, and callback URL. Called
 * from this script's main flow at the start of every poller run.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       determine this poller's id/role and to build
 *                       its callback URL.
 */
function plugin_webseer_register_server() {
	global $config;

	// The checks write it with NOW() too
	$lastcheck = db_fetch_cell('SELECT NOW()');

	if (function_exists('gethostname')) {
		$hostname = gethostname();
	} else {
		$hostname = false;
	}

	if ($hostname === false) {
		$hostname = php_uname('n');
	}

	$ipaddress = gethostbyname($hostname);

	$found = db_fetch_cell_prepared('SELECT id
		FROM plugin_webseer_servers
		WHERE ip = ?',
		[$ipaddress]);

	if (!$found) {
		$found               = [];
		$found['debug_type'] = 'Server';

		plugin_webseer_debug('Registering Server ' . $ipaddress, $found);

		if (preg_match('/^(?:127\..*|::1)$/', $ipaddress)) {
			cacti_log('WARNING: WebSeer registered this server with the loopback address ' . $ipaddress . '. Map the host name to its network address so remote servers can identify it.', false, 'WEBSEER');
		}

		$save              = [];
		$save['enabled']   = 'on';
		$save['isme']      = 1;
		$save['lastcheck'] = $lastcheck;
		$save['ip']        = $ipaddress;

		if (isset($config['poller_id']) && $config['poller_id'] == 1) {
			$save['master'] = 1;
			$save['name']   = __('Cacti Master', 'webseer');
		} else {
			$save['master'] = 0;
			$save['name']   = __('Cacti Remote Server', 'webseer');
		}

		if (substr_count($hostname, '.') > 0) {
			$urlhost = $hostname;
		} else {
			$urlhost = $ipaddress;
		}

		if (isset($config['url_path'])) {
			$save['url'] = (read_config_option('force_https') == 'on' ? 'https://' : 'http://') . $urlhost . $config['url_path'] . 'index.php';
		} else {
			$save['url'] = 'http://' . $urlhost;
		}

		$id = sql_save($save, 'plugin_webseer_servers');
	}
}

/**
 * Sends a HEARTBEAT request to every other registered, enabled webseer
 * server so they can record this server as still alive. Called from
 * this script's main flow after all service checks have run.
 *
 * @return int The number of remote servers a heartbeat was sent to.
 */
function plugin_webseer_update_servers() {
	$servers = db_fetch_assoc('SELECT *
		FROM plugin_webseer_servers
		WHERE isme = 0
		AND enabled IN ("on", "1")');

	if ($servers !== false && cacti_sizeof($servers)) {
		foreach ($servers as $server) {
			$server['debug_type'] = 'Server';

			$cc = new cURL(true, 'cookies.txt', $server['compression'], '', $server);

			$data           = [];
			$data['action'] = 'HEARTBEAT';
			$results        = $cc->post($server['url'], $data);
		}
	}

	return cacti_sizeof($servers);
}

/**
 * display_version - displays version information
 *
 * Prints this poller script's name/plugin version/copyright. Called
 * from the CLI argument parser for the '--version' flag, and from
 * display_help() to prefix the usage text.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate and load setup.php for the version
 *                       lookup.
 */
function display_version() {
	global $config;

	if (!function_exists('plugin_webseer_version')) {
		require_once($config['base_path'] . '/plugins/webseer/setup.php');
	}

	$info = plugin_webseer_version();

	print 'Cacti Service Check Master Process, Version ' . ($info['version'] ?? 'unknown') . ', ' . COPYRIGHT_YEARS . "\n";
}

/**
 * display_help - displays the usage of the function
 *
 * Prints this script's version banner followed by its command-line
 * usage/argument summary. Called from the CLI argument parser for the
 * '--help' flag, and whenever an invalid argument is supplied.
 *
 * @return void
 */
function display_help() {
	display_version();

	print "\nusage: poller_webseer.php [--debug] [--force]\n\n";
	print "This binary will exec all the Web Service check child processes.\n\n";
	print "--force    - Force all the service checks to run now\n";
	print "--debug    - Display verbose output during execution\n\n";
}
