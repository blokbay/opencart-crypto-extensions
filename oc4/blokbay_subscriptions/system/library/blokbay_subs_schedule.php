<?php
/**
 * Renewal calendar of a Blokbay crypto subscription: pure functions, no OpenCart classes, unit-testable on their own.
 *
 * Model (same as the Blokbay Crypto Subscriptions plugin for WooCommerce): the customer pays one period in advance. "next" is the end of
 * the period already paid, i.e. the due date of the next payment. Some days before "next" a renewal order is created and the "Pay now"
 * link is emailed; reminders follow after the due date; after the grace period an unpaid subscription is suspended and, after more days,
 * it expires. Nothing is ever charged automatically: every renewal is a new Blokbay payment made by the customer.
 *
 * Periods follow the OpenCart subscription plans: frequency day, week, semi_month (15 days), month or year, repeated "cycle" times,
 * an optional trial (trial price for "trial_count" periods, the first one paid at checkout) and a duration (number of regular payments,
 * 0 = until cancelled). All times are Unix timestamps (UTC).
 *
 * @author  Blokbay
 * @license MIT
 */
if (!class_exists('BlokbaySubsSchedule', false)) {
	class BlokbaySubsSchedule {
		const DAY = 86400;

		/** Frequencies of the OpenCart subscription plans. */
		public static $frequencies = array('day', 'week', 'semi_month', 'month', 'year');

		/** Statuses that still need the hourly check. */
		public static $live = array('active', 'suspended', 'pending-cancel');

		/** Default renewal settings. */
		public static $defaults = array('invoice_days' => 3, 'reminder_days' => array(0, 3), 'grace_days' => 7, 'expire_days' => 14);

		public static function frequency($f) {
			return in_array($f, self::$frequencies, true) ? $f : 'month';
		}

		public static function cycle($c) {
			$c = (int)$c;

			return $c >= 1 && $c <= 365 ? $c : 1;
		}

		public static function dayOf($ts) {
			return (int)gmdate('j', (int)$ts);
		}

		/**
		 * Adds "cycle" periods. Months and years keep the day of the month of the start ($anchor), moved to the last day when the month
		 * is shorter (31 January -> 28/29 February -> 31 March), and keep the time of day.
		 */
		public static function addPeriod($ts, $frequency, $cycle = 1, $anchor = 0) {
			$ts = (int)$ts;
			$frequency = self::frequency($frequency);
			$cycle = self::cycle($cycle);

			if ($frequency === 'day') {
				return $ts + $cycle * self::DAY;
			}

			if ($frequency === 'week') {
				return $ts + 7 * $cycle * self::DAY;
			}

			if ($frequency === 'semi_month') {
				return $ts + 15 * $cycle * self::DAY;
			}

			$anchor = ($anchor >= 1 && $anchor <= 31) ? (int)$anchor : self::dayOf($ts);
			$y = (int)gmdate('Y', $ts);
			$m = (int)gmdate('n', $ts);

			if ($frequency === 'year') {
				$y += $cycle;
			} else {
				$m += $cycle;
				$y += intdiv($m - 1, 12);
				$m = (($m - 1) % 12) + 1;
			}

			$dim = (int)gmdate('t', gmmktime(0, 0, 0, $m, 1, $y));

			return gmmktime((int)gmdate('G', $ts), (int)gmdate('i', $ts), (int)gmdate('s', $ts), $m, min($anchor, $dim), $y);
		}

		/**
		 * Terms of payment number $k (1 = the payment made at checkout): trial price and period while $k is within the trial, then the
		 * regular ones. Returns array(amount, frequency, cycle, trial).
		 */
		public static function term(array $sub, $k) {
			$trial = (int)(isset($sub['trial_count']) ? $sub['trial_count'] : 0);

			if ($k <= $trial) {
				return array((string)$sub['trial_amount'], self::frequency($sub['trial_frequency']), self::cycle($sub['trial_cycle']), true);
			}

			return array((string)$sub['amount'], self::frequency($sub['frequency']), self::cycle($sub['cycle']), false);
		}

		/** Total number of payments of a subscription, 0 when it runs until cancelled. */
		public static function length(array $sub) {
			$duration = (int)(isset($sub['duration']) ? $sub['duration'] : 0);

			return $duration > 0 ? (int)(isset($sub['trial_count']) ? $sub['trial_count'] : 0) + $duration : 0;
		}

		/** Cleans the renewal settings (whole days 0-365, reminders sorted and before the suspension). */
		public static function config(array $cfg) {
			$out = self::$defaults;

			foreach (array('invoice_days', 'grace_days', 'expire_days') as $k) {
				if (isset($cfg[$k]) && is_numeric($cfg[$k])) {
					$out[$k] = max(0, min(365, (int)$cfg[$k]));
				}
			}

			if (isset($cfg['reminder_days'])) {
				$out['reminder_days'] = self::daysList($cfg['reminder_days'], $out['grace_days']);
			}

			return $out;
		}

		/** Reminder days from "0, 3, 5" (or an array): unique, sorted, below the grace period. */
		public static function daysList($value, $max) {
			$items = is_array($value) ? $value : explode(',', (string)$value);
			$days = array();

			foreach ($items as $v) {
				$v = trim((string)$v);

				if ($v !== '' && ctype_digit($v) && (int)$v < (int)$max) {
					$days[(int)$v] = (int)$v;
				}
			}

			sort($days);

			return array_values($days);
		}

		/** Start of a subscription paid at $paid_at: payment 1 covers the first period. Returns next, anchor, payments. */
		public static function start(array $sub, $paid_at) {
			list(, $frequency, $cycle) = self::term($sub, 1);
			$anchor = self::dayOf($paid_at);

			return array('next' => self::addPeriod($paid_at, $frequency, $cycle, $anchor), 'anchor' => $anchor, 'payments' => 1);
		}

		/**
		 * Dates after a renewal payment. Paid while active (before the end of the grace period): the new period starts at the old due
		 * date, so the calendar never drifts. Paid while suspended (or after expiry): the new period starts at the payment.
		 */
		public static function afterPayment(array $sub, $paid_at) {
			$k = (int)(isset($sub['payments']) ? $sub['payments'] : 0) + 1;
			list(, $frequency, $cycle) = self::term($sub, $k);

			if (isset($sub['status']) && in_array($sub['status'], array('suspended', 'expired'), true)) {
				$base = max((int)$paid_at, (int)$sub['next']);
				$anchor = self::dayOf($base);
			} else {
				$base = (int)$sub['next'];
				$anchor = !empty($sub['anchor']) ? (int)$sub['anchor'] : self::dayOf($base);

				// From the trial to the regular period (or the other way) the day of the month starts again from the due date.
				if ($k > 1 && self::term($sub, $k - 1)[1] !== $frequency) {
					$anchor = self::dayOf($base);
				}
			}

			return array('next' => self::addPeriod($base, $frequency, $cycle, $anchor), 'anchor' => $anchor, 'payments' => $k);
		}

		public static function allPaid(array $sub) {
			$length = self::length($sub);

			return $length > 0 && (int)(isset($sub['payments']) ? $sub['payments'] : 0) >= $length;
		}

		/**
		 * What the hourly check must do now. Fields: status, next, renewal (open renewal order id, 0 when none), reminders (offsets
		 * already sent), suspended (time of the suspension), payments and the plan terms.
		 * Returns action (none, invoice, remind, suspend, expire, end, cancel) and, for remind, the offsets to mark as sent.
		 */
		public static function decide(array $sub, $now, array $cfg) {
			$cfg = self::config($cfg);
			$status = isset($sub['status']) ? (string)$sub['status'] : '';
			$next = (int)(isset($sub['next']) ? $sub['next'] : 0);
			$now = (int)$now;
			$none = array('action' => 'none');

			if ($status === 'pending-cancel') {
				return $now >= $next ? array('action' => 'cancel') : $none;
			}

			if ($status === 'suspended') {
				$since = (int)(isset($sub['suspended']) ? $sub['suspended'] : 0);

				return $now >= $since + $cfg['expire_days'] * self::DAY ? array('action' => 'expire') : $none;
			}

			if ($status !== 'active' || $next <= 0) {
				return $none;
			}

			if (self::allPaid($sub)) {
				return $now >= $next ? array('action' => 'end') : $none;
			}

			if (empty($sub['renewal'])) {
				return $now >= $next - $cfg['invoice_days'] * self::DAY ? array('action' => 'invoice') : $none;
			}

			if ($now >= $next + $cfg['grace_days'] * self::DAY) {
				return array('action' => 'suspend');
			}

			$sent = array_map('intval', isset($sub['reminders']) && is_array($sub['reminders']) ? $sub['reminders'] : array());
			$due = array();

			foreach ($cfg['reminder_days'] as $d) {
				if ($now >= $next + $d * self::DAY && !in_array($d, $sent, true)) {
					$due[] = $d;
				}
			}

			// After a pause of the cron several reminders may be due: one email only, all of them marked as sent.
			return $due ? array('action' => 'remind', 'mark' => $due) : $none;
		}

		/**
		 * Status after the customer (or the store) cancels: while the paid period runs the subscription stays usable until its end
		 * ("pending-cancel"); after the due date, or when suspended, it is cancelled at once. '' = cannot be cancelled.
		 */
		public static function statusAfterCancel(array $sub, $now) {
			$status = isset($sub['status']) ? (string)$sub['status'] : '';

			if ($status === 'suspended') {
				return 'cancelled';
			}

			if ($status !== 'active') {
				return '';
			}

			return (int)$now < (int)(isset($sub['next']) ? $sub['next'] : 0) ? 'pending-cancel' : 'cancelled';
		}

		/** Last moment to pay the open renewal before the suspension (due date + grace period). */
		public static function payBy(array $sub, array $cfg) {
			$cfg = self::config($cfg);

			return (int)$sub['next'] + $cfg['grace_days'] * self::DAY;
		}

		/** Moment at which a suspended subscription expires. */
		public static function expiresAt(array $sub, array $cfg) {
			$cfg = self::config($cfg);

			return (int)(isset($sub['suspended']) ? $sub['suspended'] : 0) + $cfg['expire_days'] * self::DAY;
		}

		/** Decimal amount times a quantity and a rate, as a string with the decimals of the currency (no float drift on cents). */
		public static function money($value, $decimals) {
			$decimals = (int)$decimals;

			return number_format(round((float)$value, $decimals), $decimals, '.', '');
		}
	}
}
