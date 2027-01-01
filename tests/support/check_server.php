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
 * tests/unit/curl_class_test.php are made against. The query string only
 * chooses: a status, texts of check_answers.php by their number, a host to
 * redirect to, and how many dots stand between the two texts.
 */

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);

	exit;
}

$answers = require __DIR__ . '/check_answers.php';
$number  = fn (string $name): int => (int) ($_GET[$name] ?? -1);

header('Content-Type: text/plain');
http_response_code((int) ($_GET['status'] ?? 200));

if (isset($answers['hosts'][$number('to')])) {
	header('Location: //' . $answers['hosts'][$number('to')] . ':' . (int) $_SERVER['SERVER_PORT'] . '/?body=' . array_search('moved', $answers['texts'], true));
}

// The host it was asked for, when it is a known one
foreach ($answers['hosts'] as $host) {
	if ($_SERVER['HTTP_HOST'] === $host . ':' . $_SERVER['SERVER_PORT']) {
		print 'Host: ' . $host . "\n";
	}
}

print $answers['texts'][$number('body')] ?? '';
print str_repeat('.', max(0, $number('more')));
print $answers['texts'][$number('end')] ?? '';
