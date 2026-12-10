<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * What the cURL wrapper refuses to fetch and what it writes to the debug
 * log. Both cases run without a network: a file:// URL is local.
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
