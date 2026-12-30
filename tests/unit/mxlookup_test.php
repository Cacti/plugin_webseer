<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Which addresses a DNS check takes from a name server's answer. The answers
 * are built here byte by byte (RFC 1035, section 4), so no name server is
 * asked.
 */

require_once dirname(__DIR__, 2) . '/includes/functions.php';

/**
 * One resource record.
 *
 * @param string $name The encoded name; defaults to a pointer to the question.
 */
function webseer_test_dns_record(int $type, string $data, string $name = "\xc0\x0c"): string {
	return $name . pack('nnNn', $type, 1, 300, strlen($data)) . $data;
}

/**
 * The addresses mxlookup reads from an answer to a question for www.example.org.
 *
 * @param string[] $records The answer section.
 * @param int|null $count   The number of records the header gives, when it is not the real one.
 *
 * @return string[]
 */
function webseer_test_dns_addresses(array $records, ?int $count = null): array {
	$lookup = (new ReflectionClass(mxlookup::class))->newInstanceWithoutConstructor();

	$lookup->dns_reply = pack('nnnnnn', 1, 0x8180, 1, $count ?? count($records), 0, 0)
		. "\x03www\x07example\x03org\x00" . pack('nn', 1, 1)
		. implode('', $records);

	$lookup->parse_reply();

	return $lookup->arrMX;
}

it('reads the addresses of a DNS answer', function (array $records, array $addresses) {
	expect(webseer_test_dns_addresses($records))->toBe($addresses);
})->with([
	'no record'                  => [[], []],
	'one address'                => [[webseer_test_dns_record(1, "\xc0\x00\x02\x01")], ['192.0.2.1']],
	'several addresses'          => [[webseer_test_dns_record(1, "\xc0\x00\x02\x01"), webseer_test_dns_record(1, "\xc0\x00\x02\x02"), webseer_test_dns_record(1, "\xc0\x00\x02\x03")], ['192.0.2.1', '192.0.2.2', '192.0.2.3']],
	'an alias and its address'   => [[webseer_test_dns_record(5, "\x03web\xc0\x10"), webseer_test_dns_record(1, "\xc0\x00\x02\x01", "\x03web\xc0\x10")], ['192.0.2.1']],
	'an alias without address'   => [[webseer_test_dns_record(5, "\x03web\xc0\x10")], []],
	'four bytes of another type'  => [[webseer_test_dns_record(16, "\x03abc"), webseer_test_dns_record(1, "\xc0\x00\x02\x01")], ['192.0.2.1']],
	'a name that is not a pointer' => [[webseer_test_dns_record(1, "\xc0\x00\x02\x01", "\x03www\x07example\x03org\x00")], ['192.0.2.1']],
]);

it('reads more than 255 records', function () {
	$records = array_fill(0, 256, webseer_test_dns_record(1, "\xc0\x00\x02\x01"));

	expect(webseer_test_dns_addresses($records))->toHaveCount(256);
});

it('stops at the end of an answer that is cut off', function () {
	expect(webseer_test_dns_addresses([webseer_test_dns_record(1, "\xc0\x00\x02\x01"), "\xc0\x0c\x00\x01"]))->toBe(['192.0.2.1'])
		->and(webseer_test_dns_addresses([webseer_test_dns_record(1, "\xc0\x00\x02\x01"), substr(webseer_test_dns_record(1, "\xc0\x00\x02\x02"), 0, -2)]))->toBe(['192.0.2.1'])
		->and(webseer_test_dns_addresses([], 3))->toBe([]);
});

it('reads no address when there is no answer', function () {
	$lookup = (new ReflectionClass(mxlookup::class))->newInstanceWithoutConstructor();

	$lookup->parse_reply();

	expect($lookup->arrMX)->toBe([]);
});

it('gives a DNS check every value its history row needs', function () {
	// Nothing listens on this port, so the check reads no answer; PHP notes the refused read
	set_error_handler(fn () => true);
	$results = plugin_webseer_check_dns(['url' => '127.0.0.1', 'search' => 'www.example.org', 'search_maint' => '192.0.2.1']);
	restore_error_handler();

	expect($results['result'])->toBe(0)
		->and($results['data'])->toBe('')
		->and($results['options'])->toHaveKeys(['compression', 'http_code', 'total_time', 'namelookup_time', 'connect_time', 'redirect_time', 'redirect_count', 'size_download', 'speed_download'])
		->and($results['options'])->not->toContain(null);
});

it('waits for a name server no longer than the Time Out', function () {
	// This one takes the question and never answers
	$server = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
	$port   = (int) substr((string) stream_socket_get_name($server, false), 10);
	$wait   = ini_set('default_socket_timeout', '4');
	$start  = microtime(true);

	$lookup = new mxlookup('www.example.org', '127.0.0.1', 1, $port);

	ini_set('default_socket_timeout', (string) $wait);

	expect($lookup->arrMX)->toBe([])
		->and(microtime(true) - $start)->toBeGreaterThan(0.9)->toBeLessThan(3);
});
