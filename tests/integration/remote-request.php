<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * auto_prepend_file for the end-to-end tests that run remote.php as a
 * subprocess. Another webseer server sends its fields as an
 * application/x-www-form-urlencoded POST; PHP turns that body into $_POST
 * and $_REQUEST before the script starts. A CLI process has no request
 * body, so this file builds the same arrays from WEBSEER_E2E_POST.
 *
 * It does nothing outside the CLI or when the variable is not set.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$__webseer_e2e_body = getenv('WEBSEER_E2E_POST');

if ($__webseer_e2e_body !== false && $__webseer_e2e_body !== '') {
	parse_str($__webseer_e2e_body, $_POST);

	$_REQUEST = $_POST;
}

unset($__webseer_e2e_body);
