<?php
/**
 * Rules of the "donate in crypto" form: suggested amounts, amount chosen by the donor with minimum and maximum, purpose. Pure logic, no OpenCart
 * classes, unit-testable on its own. The amount is always checked on the server against the settings of the module: the value sent by
 * the browser is never trusted.
 *
 * @author  Blokbay
 * @license MIT
 */
if (!class_exists('BlokbayDonations', false)) {
	class BlokbayDonations {
		/** Limits of the Blokbay API for one payment, in USD (other currencies are checked again by the API at the current rate). */
		const API_MIN = 1;
		const API_MAX = 1000000;

		/** Decimal amount typed by a person ("25", "25.5", "1,000.50" is refused, "25,50" accepted) in minor units, or -1. */
		public static function toMinor($value, $decimals) {
			$s = trim(str_replace(' ', '', is_scalar($value) ? (string)$value : ''));

			if (preg_match('/^\d+,\d{1,2}$/', $s)) {
				$s = str_replace(',', '.', $s);
			}

			$decimals = (int)$decimals;
			$re = $decimals > 0 ? '/^(\d{1,9})(?:\.(\d{1,' . $decimals . '}))?$/' : '/^(\d{1,12})$/';

			if (!preg_match($re, $s, $m)) {
				return -1;
			}

			return (int)$m[1] * (int)pow(10, $decimals) + (isset($m[2]) ? (int)str_pad($m[2], $decimals, '0') : 0);
		}

		public static function minorStr($minor, $decimals) {
			$minor = (int)$minor;
			$decimals = (int)$decimals;

			if ($decimals === 0) {
				return (string)$minor;
			}

			$s = str_pad((string)abs($minor), $decimals + 1, '0', STR_PAD_LEFT);

			return ($minor < 0 ? '-' : '') . substr($s, 0, -$decimals) . '.' . substr($s, -$decimals);
		}

		/** Suggested amounts from "10, 25, 50" (dot for decimals): valid, unique, sorted, at most 6, within min and max. @return int[] minor units */
		public static function presets($value, $decimals, $min, $max) {
			$out = array();

			foreach (preg_split('/[,;\s]+/', (string)$value) as $v) {
				$m = self::toMinor($v, $decimals);

				if ($m > 0 && $m >= $min && $m <= $max) {
					$out[$m] = $m;
				}
			}

			sort($out);

			return array_slice(array_values($out), 0, 6);
		}

		/**
		 * Cleans the settings of a module. Input: currency, presets, custom (bool), min, max, purposes (one per line), purpose_free.
		 * Returns the clean settings with amounts in minor units.
		 */
		public static function settings(array $in, array $currencies) {
			$cur = isset($in['currency']) ? strtoupper((string)$in['currency']) : 'USD';
			$cur = isset($currencies[$cur]) ? $cur : 'USD';
			$dec = (int)$currencies[$cur];
			$min = self::toMinor(isset($in['min']) ? $in['min'] : '', $dec);
			$max = self::toMinor(isset($in['max']) ? $in['max'] : '', $dec);
			$min = $min > 0 ? $min : self::API_MIN * (int)pow(10, $dec);
			$max = $max > 0 ? $max : 10000 * (int)pow(10, $dec);

			if ($max < $min) {
				$max = $min;
			}

			$purposes = array();

			foreach (preg_split('/\r\n|\r|\n/', isset($in['purposes']) ? (string)$in['purposes'] : '') as $p) {
				$p = self::cleanText($p, 80);

				if ($p !== '' && !self::hasLink($p)) {
					$purposes[$p] = $p;
				}
			}

			return array(
				'currency'     => $cur,
				'decimals'     => $dec,
				'min'          => $min,
				'max'          => $max,
				'presets'      => self::presets(isset($in['presets']) ? $in['presets'] : '', $dec, $min, $max),
				'custom'       => !empty($in['custom']),
				'purposes'     => array_slice(array_values($purposes), 0, 20),
				'purpose_free' => !empty($in['purpose_free'])
			);
		}

		/**
		 * Checks a donation sent by the browser against the clean settings.
		 * Returns array('amount' => minor units, 'purpose' => text) or array('error' => amount|min|max|purpose).
		 */
		public static function check(array $s, $choice, $custom, $purpose) {
			$choice = is_scalar($choice) ? (string)$choice : '';
			$amount = -1;

			if ($choice !== '' && $choice !== 'custom') {
				$m = self::toMinor($choice, $s['decimals']);

				if ($m > 0 && in_array($m, $s['presets'], true)) {
					$amount = $m;
				}
			} elseif ($s['custom']) {
				$amount = self::toMinor($custom, $s['decimals']);
			}

			if ($amount <= 0) {
				return array('error' => 'amount');
			}

			if ($amount < $s['min']) {
				return array('error' => 'min');
			}

			if ($amount > $s['max']) {
				return array('error' => 'max');
			}

			$purpose = self::cleanText($purpose, 80);

			if ($purpose !== '') {
				if ($s['purposes'] && !in_array($purpose, $s['purposes'], true) && !$s['purpose_free']) {
					return array('error' => 'purpose');
				}

				if (!$s['purposes'] && !$s['purpose_free']) {
					$purpose = '';
				}

				if (self::hasLink($purpose)) {
					return array('error' => 'purpose');
				}
			}

			return array('amount' => $amount, 'purpose' => $purpose);
		}

		/** Plain text without tags or control characters, at most $len characters. */
		public static function cleanText($value, $len) {
			$s = is_scalar($value) ? trim(preg_replace('/[\x00-\x1F\x7F<>]/u', '', strip_tags((string)$value))) : '';

			return function_exists('mb_substr') ? mb_substr($s, 0, $len) : substr($s, 0, $len);
		}

		/** Web addresses are not accepted in the purpose (the text goes in the payment description). */
		public static function hasLink($s) {
			return (bool)preg_match('#https?://|www\.|\b[a-z0-9-]+\.(com|net|org|io|xyz|ru|cn)\b#i', (string)$s);
		}

		/** Key that authenticates the thank-you link of a donation. */
		public static function key($donation_id, $token, $secret) {
			return substr(hash_hmac('sha256', 'donation|' . (int)$donation_id . '|' . (string)$token, (string)$secret), 0, 32);
		}

		/** Published Cloudflare ranges: only from these addresses the CF-Connecting-IP header is trusted. */
		const CF_RANGES = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];

		public static function inRange($ip, $cidr) {
			list($net, $bits) = explode('/', $cidr);
			$a = @inet_pton($ip);
			$b = @inet_pton($net);

			if ($a === false || $b === false || strlen($a) !== strlen($b)) {
				return false;
			}

			$bits = (int)$bits;
			$bytes = intdiv($bits, 8);

			if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
				return false;
			}

			$rest = $bits % 8;

			return $rest === 0 || ((ord($a[$bytes]) ^ ord($b[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0;
		}

		/**
		 * Address of the visitor for the light limit. Behind Cloudflare (REMOTE_ADDR in its ranges) the CF-Connecting-IP header; behind a
		 * local proxy (REMOTE_ADDR private or reserved) the last public address of X-Forwarded-For. Otherwise REMOTE_ADDR: headers sent
		 * straight by the visitor are never trusted.
		 *
		 * @param array<string, mixed> $server
		 */
		public static function clientIp(array $server) {
			$remote = trim((string)($server['REMOTE_ADDR'] ?? ''));

			if (filter_var($remote, FILTER_VALIDATE_IP) === false) {
				return $remote;
			}

			foreach (self::CF_RANGES as $range) {
				if (self::inRange($remote, $range)) {
					$cf = trim((string)($server['HTTP_CF_CONNECTING_IP'] ?? ''));

					return filter_var($cf, FILTER_VALIDATE_IP) !== false ? $cf : $remote;
				}
			}

			if (filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
				$list = array_reverse(array_map('trim', explode(',', (string)($server['HTTP_X_FORWARDED_FOR'] ?? ''))));

				foreach ($list as $ip) {
					if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
						return $ip;
					}
				}

				$real = trim((string)($server['HTTP_X_REAL_IP'] ?? ''));

				if (filter_var($real, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
					return $real;
				}
			}

			return $remote;
		}
	}
}
