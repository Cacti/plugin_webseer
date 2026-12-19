<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

it('keeps contact IDs in the website editor’s own MultiSelect picker', function () {
	webseer_test_mock_db('db_table_exists', 'plugin_webseer_contacts', true);
	webseer_test_mock_db('db_fetch_assoc', 'FROM plugin_webseer_contacts', [
		['id' => 42, 'full_name' => 'Alex', 'type' => 'email'],
		['id' => 73, 'full_name' => 'Sam', 'type' => 'sms'],
	]);

	require dirname(__DIR__, 2) . '/includes/arrays.php';

	$field = $GLOBALS['webseer_url_fields']['notify_accounts'];

	expect($field['method'])->toBe('drop_multi')
		->and($field['class'])->toBe('multiselect')
		->and($field['array'])->toBe([42 => 'Alex - Email', 73 => 'Sam - Sms']);
});
