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

define('WEBSEER_ACTION_PROXY_DELETE', 1);

define('WEBSEER_ACTION_URL_DELETE',    1);
define('WEBSEER_ACTION_URL_DISABLE',   2);
define('WEBSEER_ACTION_URL_ENABLE',    3);
define('WEBSEER_ACTION_URL_DUPLICATE', 4);

define('WEBSEER_ACTION_SERVER_DELETE',  1);
define('WEBSEER_ACTION_SERVER_DISABLE', 2);
define('WEBSEER_ACTION_SERVER_ENABLE',  3);

define('WEBSEER_COMPRESSION_NONE', 0);
define('WEBSEER_COMPRESSION_GZIP', 6);

define('WEBSEER_FORMAT_HTML', 0);
define('WEBSEER_FORMAT_PLAIN', 1);

// how often a service check is tried, and the seconds it may take besides the tries
define('WEBSEER_CHECK_TRIES', 3);
define('WEBSEER_CHECK_SPARE', 3);

// the bytes read of an answer, and those kept with the service check
define('WEBSEER_ANSWER_READ', 8388608);
define('WEBSEER_ANSWER_STORED', 65536);

// the checks a poller makes at once, and how many of its last runs it remembers
define('WEBSEER_CHECKS_AT_ONCE', 12);
define('WEBSEER_RUNS_KEPT', 200);
