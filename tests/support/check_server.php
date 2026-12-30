<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Router for PHP's built-in web server: the web service that the checks in
 * tests/unit/curl_class_test.php are made against. It answers with the status,
 * body and Location given in the query string, after the Host it was asked for.
 */

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);

	exit;
}

http_response_code((int) ($_GET['status'] ?? 200));

if (isset($_GET['to'])) {
	header('Location: ' . $_GET['to']);
}

print 'Host: ' . $_SERVER['HTTP_HOST'] . "\n" . ($_GET['body'] ?? '') . str_repeat('.', (int) ($_GET['more'] ?? 0)) . ($_GET['end'] ?? '');
