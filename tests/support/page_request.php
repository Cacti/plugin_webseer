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
 * Stand-in for Cacti's include/auth.php when a test runs one of webseer's
 * page scripts in a child PHP process. The page handlers end in exit, so they
 * cannot run inside the Pest process. This file builds the request from
 * WEBSEER_PAGE_REQUEST, declares the Cacti functions the pages call, records
 * each database write, and writes the response code and the recorded calls to
 * WEBSEER_PAGE_RESULT when the child exits.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$webseer_page_spec = json_decode((string) getenv('WEBSEER_PAGE_REQUEST'), true);

$_SERVER['REQUEST_METHOD'] = $webseer_page_spec['method'];
$_GET                      = $webseer_page_spec['method'] === 'POST' ? [] : $webseer_page_spec['fields'];
$_POST                     = $webseer_page_spec['method'] === 'POST' ? $webseer_page_spec['fields'] : [];
$_REQUEST                  = $webseer_page_spec['fields'];

$config = [
	'base_path'       => dirname(__DIR__, 4),
	'url_path'        => '/cacti/',
	'cacti_server_os' => 'unix',
];

$GLOBALS['__page_calls'] = [];

register_shutdown_function(function () {
	file_put_contents((string) getenv('WEBSEER_PAGE_RESULT'), json_encode([
		'code'  => http_response_code(),
		'calls' => $GLOBALS['__page_calls'],
	]));
});

function webseer_page_record($fn, $args) {
	$GLOBALS['__page_calls'][] = ['fn' => $fn, 'args' => $args];
}

function __($text, ...$args) {
	return $text;
}

function set_default_action($default = '') {
	if (!isset($_REQUEST['action'])) {
		$_REQUEST['action'] = $default;
	}
}

function get_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function isset_request_var($name) {
	return isset($_REQUEST[$name]);
}

function sanitize_unserialize_selected_items($items) {
	return unserialize($items, ['allowed_classes' => false]);
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

/*
 * The SQL a handler builds depends on Cacti's own array_to_sql_or(), so the
 * function is copied from the Cacti checkout the suite runs against instead of
 * being re-implemented here. It only needs db_qstr(), which quotes the value
 * without a connection.
 */
function db_qstr($value) {
	return "'" . addslashes((string) $value) . "'";
}

$webseer_core_database = (string) file_get_contents($config['base_path'] . '/lib/database.php');

if (!preg_match('/^function array_to_sql_or\s*\(.*?^}\n/ms', $webseer_core_database, $webseer_core_function)) {
	throw new RuntimeException('array_to_sql_or() not found in the Cacti checkout');
}

$webseer_core_file = sys_get_temp_dir() . '/webseer-array-to-sql-or-' . getmypid() . '.php';

file_put_contents($webseer_core_file, "<?php\n" . $webseer_core_function[0]);
require $webseer_core_file;
unlink($webseer_core_file);

function db_table_exists($table) {
	return false;
}

function db_fetch_assoc($sql) {
	return [];
}

function db_execute($sql) {
	webseer_page_record('db_execute', [$sql]);

	return true;
}

function db_execute_prepared($sql, $params = []) {
	webseer_page_record('db_execute_prepared', [$sql]);

	return true;
}
