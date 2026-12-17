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

chdir('../../');
require_once('./include/auth.php');
require_once($config['base_path'] . '/plugins/webseer/includes/functions.php');

set_default_action();

switch (get_request_var('action')) {
	case 'save':
		proxy_form_save();

		break;
	case 'actions':
		proxy_form_actions();

		break;
	case 'edit':
		top_header();
		proxy_edit();
		bottom_footer();

		break;
	default:
		proxies();
}

/**
 * Handles the bulk-actions form for the Proxies list (currently only
 * delete). On first display, renders the confirmation dialog listing
 * the selected proxies; once confirmed, applies the chosen action to
 * each selected row. Invoked from this file's dispatcher when the
 * request's 'action' is 'actions'.
 *
 * @return void Either redirects back to this page after applying the
 *              action, or prints the confirmation dialog and returns
 *              nothing.
 *
 * @global array $webseer_actions_proxy Map of bulk-action ids to their
 *                                      display labels, used for the
 *                                      confirmation dialog title.
 */
function proxy_form_actions() {
	global $webseer_actions_proxy;

	if (!plugin_webseer_is_post()) {
		header('Location: webseer_proxies.php?header=false');
		exit;
	}

	// if we are to save this form, instead of display it
	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			if (get_nfilter_request_var('drp_action') == WEBSEER_ACTION_PROXY_DELETE) { // delete
				// do a referential integrity check
				$proxies = [];

				if (cacti_sizeof($selected_items)) {
					foreach ($selected_items as $proxy) {
						$proxies[] = $proxy;
					}
				}

				if (cacti_sizeof($proxies)) {
					db_execute('DELETE FROM plugin_webseer_proxies WHERE ' . array_to_sql_or($proxies, 'id'));
				}
			}
		}

		header('Location: webseer_proxies.php?header=false');

		exit;
	}

	// setup some variables
	$proxy_list  = '';
	$proxy_array = [];

	// loop through each of the graphs selected on the previous page and get more info about them
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			// ================= input validation =================
			input_validate_input_number($matches[1]);
			// ====================================================

			$proxy_list .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM plugin_webseer_proxies WHERE id = ?', [$matches[1]])) . '</li>';
			$proxy_array[] = $matches[1];
		}
	}

	if (!array_key_exists((int) get_nfilter_request_var('drp_action'), $webseer_actions_proxy)) {
		header('Location: webseer_proxies.php');
		exit;
	}

	top_header();

	form_start('webseer_proxies.php');

	html_start_box($webseer_actions_proxy[(int) get_nfilter_request_var('drp_action')], '60%', false, 3, 'center', '');

	$save_html = '';

	if (cacti_sizeof($proxy_array) > 0) {
		if (get_nfilter_request_var('drp_action') == WEBSEER_ACTION_PROXY_DELETE) { // delete
			print "	<tr>
					<td class='topBoxAlt'>
						<p>" . __n('Click \'Continue\' to delete the following Proxy.', 'Click \'Continue\' to delete following Proxies.', cacti_sizeof($proxy_array), 'webseer') . "</p>
						<div class='itemlist'><ul>$proxy_list</ul></div>
					</td>
				</tr>\n";

			$save_html = "<input type='button' class='cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' value='" . __esc('Continue') . "' title='" . __esc_n('Delete Proxy', 'Delete Proxies', cacti_sizeof($proxy_array), 'webseer') . "'>";
		}
	} else {
		raise_message(40);
		header('Location: webseer_proxies.php');
		exit;
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . serialize($proxy_array) . "'>
			<input type='hidden' name='drp_action' value='" . html_escape(get_nfilter_request_var('drp_action')) . "'>
			$save_html
		</td>
	</tr>\n";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Validates and saves a single HTTP proxy configuration (name, hostname,
 * HTTP/HTTPS ports, optional username/password). Invoked from this
 * file's dispatcher when the request's 'action' is 'save'.
 *
 * @return void Redirects back to the edit form for this proxy; does not
 *              return a value.
 */
function proxy_form_save() {
	if (isset_request_var('save_component_proxy')) {
		$save['id']         = get_filter_request_var('id');
		$save['name']       = form_input_validate(get_nfilter_request_var('name'), 'name', '', false, 3);
		$save['hostname']   = form_input_validate(get_nfilter_request_var('hostname'), 'hostname', '', false, 3);
		$save['http_port']  = form_input_validate(get_nfilter_request_var('http_port'), 'http_port', '', false, 3);
		$save['https_port'] = form_input_validate(get_nfilter_request_var('https_port'), 'https_port', '', false, 3);
		$save['username']   = form_input_validate(get_nfilter_request_var('username'), 'username', '', true, 3);
		$save['password']   = form_input_validate(get_nfilter_request_var('password'), 'password', '', true, 3);

		// The edit form never shows the stored password, so a blank field
		// keeps it while the proxy still has a user name.
		if ($save['password'] == '' && $save['username'] != '' && $save['id'] > 0) {
			unset($save['password']);
		}

		if (!is_error_message()) {
			$proxy_id = sql_save($save, 'plugin_webseer_proxies');

			if ($proxy_id) {
				raise_message(1);
			} else {
				raise_message(2);
			}
		}

		header('Location: webseer_proxies.php?action=edit&header=false&id=' . (empty($proxy_id) ? get_request_var('id') : $proxy_id));
	}
}

/**
 * Renders the add/edit form for a single HTTP proxy configuration,
 * pre-populating its fields when editing an existing proxy. Invoked
 * from this file's dispatcher when the request's 'action' is 'edit'.
 *
 * @return void Outputs the edit form HTML directly.
 *
 * @global array $webseer_proxy_fields The edit form's field
 *                                     definitions, filled in here with
 *                                     the proxy's current values.
 */
function proxy_edit() {
	global $webseer_proxy_fields;

	// ================= input validation =================
	get_filter_request_var('id');
	// ====================================================

	if (!isempty_request_var('id')) {
		$proxy = db_fetch_row_prepared('SELECT *
			FROM plugin_webseer_proxies
			WHERE id = ?',
			[get_request_var('id')]);

		$proxy        = is_array($proxy) ? $proxy : [];
		$header_label = html_escape(__('Proxy [edit: %s]', $proxy['name'] ?? '', 'webseer'));

		$proxy['password'] = '';
	} else {
		$header_label = __('Proxy [new]', 'webseer');
	}

	top_header();

	form_start('webseer_proxies.php');

	html_start_box($header_label, '100%', true, 3, 'center', '');

	draw_edit_form(
		[
			'config' => ['no_form_tag' => true],
			'fields' => inject_form_variables($webseer_proxy_fields, ($proxy ?? []))
		]
	);

	html_end_box(true, true);

	form_hidden_box('save_component_proxy', '1', '');

	form_save_button('webseer_proxies.php', 'return');

	bottom_footer();
}

// file: rra.php, action: edit
/**
 *  This is a generic function for this page that makes sure that
 *  we have a good request.  We want to protect against people who
 *  like to create issues with Cacti.
 *
 * Validates and normalizes the current request's filter/sort/pagination
 * variables for the Proxies list, persisting them to the session.
 * Called from proxies() before rendering the list.
 *
 * @return void
 */
function request_validation() {
	webseer_validate_list_request('sess_ws_proxy', 'name', 20, false, false);
}

/**
 * Renders the main Proxies list page: validates the request, draws the
 * filter toolbar, and prints the paginated, sortable table of configured
 * HTTP proxies. Invoked from this file's dispatcher for the default (no
 * 'action') request.
 *
 * @return void Outputs the list page HTML directly.
 *
 * @global array $webseer_actions_proxy Map of bulk-action ids to their
 *                                      display labels, used to populate
 *                                      the actions dropdown.
 */
function proxies() {
	global $webseer_actions_proxy;

	request_validation();

	top_header();

	webseer_show_tab('webseer_proxies.php');

	webseer_filter();

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	$sql_where  = '';
	$sql_params = [];

	if (get_request_var('filter') != '') {
		$sql_where .= ($sql_where == '' ? 'WHERE ' : ' AND ') . '(name LIKE ? OR hostname LIKE ?)';
		$sql_params = array_fill(0, 2, '%' . get_request_var('filter') . '%');
	}

	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ',' . $rows;

	$result = db_fetch_assoc_prepared("SELECT *
		FROM plugin_webseer_proxies
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(id)
		FROM plugin_webseer_proxies
		$sql_where",
		$sql_params);

	$display_text = [
		'name' => [
			'display' => __('Name', 'webseer'),
			'sort'    => 'ASC'
		],
		'hostname' => [
			'display' => __('Hostname', 'webseer'),
			'sort'    => 'ASC'
		],
		'nosort1' => [
			'display' => __('Ports (http/https)', 'webseer'),
			'sort'    => 'ASC'
		],
		'username' => [
			'display' => __('Username', 'webseer'),
			'sort'    => 'ASC'
		],
	];

	$columns = cacti_sizeof($display_text);

	$nav = html_nav_bar('webseer_proxies.php', MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $columns, __('Proxies', 'webseer'), 'page', 'main');

	form_start('webseer_proxies.php', 'chk');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($result)) {
		foreach ($result as $row) {
			form_alternate_row('line' . $row['id'], true);

			form_selectable_cell(filter_value($row['name'], get_request_var('filter'), 'webseer_proxies.php?header=false&action=edit&id=' . $row['id']), $row['id']);
			form_selectable_cell(html_escape($row['hostname']), $row['id']);
			form_selectable_cell(html_escape($row['http_port'] . '/' . $row['https_port']), $row['id']);
			form_selectable_cell($row['username'] == '' ? __('Not Set', 'webseer') : html_escape($row['username']), $row['id']);
			form_checkbox_cell($row['name'], $row['id']);

			form_end_row();
		}
	} else {
		print '<tr><td colspan="' . $columns . '"><em>' . __('No Servers Found', 'webseer') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($result)) {
		print $nav;
	}

	draw_actions_dropdown($webseer_actions_proxy);

	form_end();

	bottom_footer();
}

/**
 * Renders the Proxies list's filter toolbar (free-text search,
 * rows-per-page) and its client-side JavaScript. Called from proxies()
 * before the proxies table itself is rendered.
 *
 * @return void Outputs HTML and JavaScript directly.
 *
 * @global array $item_rows Rows-per-page options offered by Cacti core,
 *                          used to populate the 'rows' select list.
 */
function webseer_filter() {
	global $item_rows;

	html_start_box(__('Webseer Proxy Management', 'webseer') , '100%', false, 3, 'center', 'webseer_proxies.php?action=edit&header=false');

	?>
	<tr class='even noprint'>
		<td class='noprint'>
		<form id='webseer' action='webseer_proxies.php' method='post'>
			<table class='filterTable'>
				<tr class='noprint'>
					<td>
						<?php print __('Search', 'webseer'); ?>
					</td>
					<td>
						<input type='text' size='30' id='filter' value='<?php print html_escape_request_var('filter'); ?>'>
					</td>
					<td>
						<?php print __('Proxies', 'webseer'); ?>
					</td>
					<td>
						<select id='rows'>
							<?php
							print "<option value='-1'" . (get_request_var('rows') == -1 ? ' selected' : '') . '>' . __('Default', 'webseer') . "</option>\n";

	if (cacti_sizeof($item_rows)) {
		foreach ($item_rows as $key => $value) {
			print "<option value='" . $key . "'";

			if (get_request_var('rows') == $key) {
				print ' selected';
			} print '>' . htmlspecialchars($value) . "</option>\n";
		}
	}
	?>
						</select>
					</td>
					<td>
						<span class='nowrap'>
							<input type='submit' id='go' value='<?php print __esc('Go', 'webseer'); ?>'>
							<input type='button' id='clear' value='<?php print __esc('Clear', 'webseer'); ?>'>
						</span>
					</td>
				</tr>
			</table>
		</form>
		<script type='text/javascript' <?php print plugin_webseer_csp_nonce(); ?>>

		function applyFilter() {
			strURL  = 'webseer_proxies.php?header=false';
			strURL += '&filter=' + $('#filter').val();
			strURL += '&rows=' + $('#rows').val();
			loadPageNoHeader(strURL);
		}

		function clearFilter() {
			strURL = 'webseer_proxies.php?clear=1&header=false';
			loadPageNoHeader(strURL);
		}

		$(function() {
			$('#rows').change(function() {
				applyFilter();
			});

			$('#clear').click(function() {
				clearFilter();
			});

			$('#webseer').submit(function(event) {
				event.preventDefault();
				applyFilter();
			});
		});

		</script>
		</td>
	</tr>
	<?php
	html_end_box();
}
