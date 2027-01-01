<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * All that check_server.php can answer with. The tests name a text or a host,
 * and the server is asked for its number.
 */

return [
	'texts' => ['All is well', 'Hello', 'Back soon', 'Database is down', 'Hello. Database is down', 'moved', 'found'],
	'hosts' => ['check.invalid', 'other.invalid'],
];
