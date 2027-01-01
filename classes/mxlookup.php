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

class mxlookup {
	/** @var resource|false|null */
	var $dns_socket = null;
	/** @var string */
	var $QNAME      = '';
	/** @var string */
	var $dns_packet = '';
	/** @var array<int,string> */
	var $arrMX      = [];
	/** @var string */
	var $dns_reply = '';

	/**
	 * Performs a raw UDP DNS A-record lookup for a domain against a DNS
	 * server, building and sending a QTYPE 1 (A) query packet, then
	 * parsing the reply into a list of resolved IPv4 addresses. Called
	 * when a new mxlookup object is constructed, e.g. from this plugin's
	 * 'dns' type service checks.
	 *
	 * @param string $domain  The domain name to look up.
	 * @param string $dns     The DNS server IP address to query; defaults
	 *                        to '4.2.2.1'.
	 * @param int    $timeout The seconds to wait for the answer; defaults
	 *                        to 4.
	 * @param int    $port    The port of the DNS server; defaults to 53.
	 *
	 * @return void
	 */
	function __construct($domain, $dns = '4.2.2.1', $timeout = 4, $port = 53) {
		$this->QNAME($domain);
		$this->pack_dns_packet();

		$dns_socket = fsockopen("udp://$dns", $port, $errno, $error, max(1, $timeout));

		if ($dns_socket === false) {
			return;
		}

		stream_set_timeout($dns_socket, max(1, $timeout));

		fwrite($dns_socket, $this->dns_packet, strlen($this->dns_packet));

		$reply            = fread($dns_socket, 1);
		$this->dns_reply  = is_string($reply) ? $reply : '';
		$bytes            = stream_get_meta_data($dns_socket);

		if ($bytes['unread_bytes'] > 0) {
			$more = fread($dns_socket, $bytes['unread_bytes']);
			$this->dns_reply .= is_string($more) ? $more : '';
		}

		fclose($dns_socket);

		$this->parse_reply();
	}

	/**
	 * No-op destructor. Invoked automatically by PHP when the object is
	 * destroyed.
	 *
	 * @return void
	 */
	function __destruct() {
	}

	/**
	 * Reads the addresses from the A records of the reply (RFC 1035, section
	 * 4) into $this->arrMX. Records of another type, such as the CNAME of an
	 * alias, are skipped, and reading stops where the reply is cut off. Called
	 * from the constructor.
	 *
	 * @return void
	 */
	function parse_reply() {
		if (strlen($this->dns_reply) < 12) {
			return;
		}

		$count = unpack('nquestions/nanswers', $this->dns_reply, 4);
		$pos   = 12;

		for ($i = 0; $i < $count['questions']; $i++) {
			$pos = $this->skip_name($pos) + 4;
		}

		for ($i = 0; $i < $count['answers']; $i++) {
			$pos = $this->skip_name($pos);

			if ($pos + 10 > strlen($this->dns_reply)) {
				return;
			}

			$record = unpack('ntype/nclass/Nttl/nlength', $this->dns_reply, $pos);
			$data   = substr($this->dns_reply, $pos + 10, $record['length']);
			$pos   += 10 + $record['length'];

			if ($record['type'] == 1 && strlen($data) == 4) {
				$this->arrMX[] = implode('.', unpack('C4', $data));
			}
		}
	}

	/**
	 * Finds the end of an encoded domain name in the reply: a list of labels
	 * that ends with an empty label or with a pointer to an earlier name.
	 *
	 * @param int $pos The position of the name.
	 *
	 * @return int The position after the name.
	 */
	function skip_name($pos) {
		while ($pos < strlen($this->dns_reply)) {
			$length = ord($this->dns_reply[$pos]);

			if ($length >= 192) {
				return $pos + 2;
			}

			$pos += 1 + $length;

			if ($length == 0) {
				break;
			}
		}

		return $pos;
	}

	/**
	 * Encodes a domain name into DNS query label format (length-prefixed
	 * labels terminated by a zero byte) and appends it to $this->QNAME.
	 * Called from the constructor to build the outgoing query packet.
	 *
	 * @param string $domain The domain name to encode.
	 *
	 * @return void
	 */
	function QNAME($domain) {
		$dot_pos = 0;
		$temp    = '';

		while ($dot_pos = strpos($domain, '.')) {
			$temp         = substr($domain, 0, $dot_pos);
			$domain       = substr($domain, $dot_pos + 1);
			$this->QNAME .= chr(strlen($temp)) . $temp;
		}

		$this->QNAME .= chr(strlen($domain)) . $domain . chr(0);
	}

	/**
	 * Builds the raw outgoing DNS query packet (header flags/counts plus
	 * the encoded question name and type/class) for an A record (QTYPE 1)
	 * query, storing it on $this->dns_packet. Called from the
	 * constructor before sending the query.
	 *
	 * @return void
	 */
	function pack_dns_packet() {
		$this->dns_packet =
			chr(0) . chr(1) .
			chr(1) . chr(0) .
			chr(0) . chr(1) .
			chr(0) . chr(0) .
			chr(0) . chr(0) .
			chr(0) . chr(0) .
			$this->QNAME .
			chr(0) . chr(1) .
			chr(0) . chr(1);
	}
}
