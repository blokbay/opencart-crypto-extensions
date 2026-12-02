<?php
namespace Opencart\Catalog\Model\Extension\BlokbayTickets\Module;
/**
 * Class BlokbayTickets
 *
 * Revenue split of event tickets: for the products with shares (organizer, venue, partners, at most 7 wallets with the main one) the
 * Blokbay payment is created with the "split" field, so that a public contract pays every part to its wallet in the same transaction.
 * When the order cannot be split automatically (split not active on the account, order below 10 USD, a part below 1 USD, more than
 * 7 wallets) the payment goes in full to the wallet of the Blokbay account and the order history lists the parts to pay by hand.
 * Same rules and rounding as the Blokbay Crypto Tickets plugin for WooCommerce (BlokbayTicketsShares).
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbayTickets extends \Opencart\System\Engine\Model {
	/** Reasons for which the order is still paid, in full, to the main wallet. */
	public static $fallback = ['split_unavailable', 'amount', 'min', 'rest', 'too_many', 'blocked', 'others', 'wallet_reserved', 'wallet_token'];

	public function lib(): void {
		require_once DIR_EXTENSION . 'blokbay_tickets/system/library/blokbay_api.php';
		require_once DIR_EXTENSION . 'blokbay_tickets/system/library/blokbay_tickets_lib.php';
	}

	public function enabled(): bool {
		return (bool)$this->config->get('module_blokbay_tickets_status');
	}

	/** @return array<string, mixed> shares of a product, or [] */
	public function getEvent(int $product_id): array {
		$row = $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_ticket_event` WHERE `product_id` = '" . (int)$product_id . "'")->row;

		if (!$row) {
			return [];
		}

		$partners = json_decode((string)$row['partners'], true);

		$row['config'] = [
			'organizer_name'   => (string)$row['organizer_name'],
			'organizer_wallet' => (string)$row['organizer_wallet'],
			'partners'         => is_array($partners) ? $partners : []
		];

		return $row;
	}

	/** Lines of an order that belong to an event with shares. @return array<int, array<string, mixed>> */
	public function orderLines(array $order_info): array {
		$this->lib();

		$currency = strtoupper((string)$order_info['currency_code']);
		$dec = isset(\BlokbayApi::$currencies[$currency]) ? \BlokbayApi::$currencies[$currency] : 2;
		$rate = (float)$order_info['currency_value'] ?: 1.0;
		$lines = [];

		foreach ($this->db->query("SELECT * FROM `" . DB_PREFIX . "order_product` WHERE `order_id` = '" . (int)$order_info['order_id'] . "'")->rows as $p) {
			$event = $this->getEvent((int)$p['product_id']);

			if (!$event) {
				continue;
			}

			$lines[] = [
				'event'      => (string)$p['product_id'],
				'event_name' => $event['name'] !== '' ? (string)$event['name'] : (string)$p['name'],
				'ticket'     => true,
				'qty'        => (int)$p['quantity'],
				'gross'      => \BlokbayTicketsShares::to_minor(((float)$p['total'] + (float)$p['tax'] * (int)$p['quantity']) * $rate, $dec),
				'config'     => $event['config']
			];
		}

		return $lines;
	}

	public function hasEvents(array $order_info): bool {
		return $this->enabled() && (bool)$this->orderLines($order_info);
	}

	/** @return array<string, mixed> plan of an order (BlokbayTicketsShares::plan) */
	public function plan(array $order_info): array {
		$this->lib();

		$currency = strtoupper((string)$order_info['currency_code']);
		$dec = isset(\BlokbayApi::$currencies[$currency]) ? \BlokbayApi::$currencies[$currency] : 2;

		return \BlokbayTicketsShares::plan([
			'total'       => \BlokbayTicketsShares::to_minor((float)$order_info['total'] * ((float)$order_info['currency_value'] ?: 1.0), $dec),
			'currency'    => $currency,
			'main_wallet' => \BlokbayTicketsWallet::normalize((string)$this->config->get('module_blokbay_tickets_main_wallet')),
			'main_name'   => (string)$this->config->get('module_blokbay_tickets_main_name'),
			'lines'       => $this->orderLines($order_info)
		]);
	}

	/** Recipients of a split plan in the format of the API "split" field. @return array<int, array<string, mixed>> */
	public static function apiSplit(array $plan, int $dec): array {
		$out = [];

		foreach ($plan['recipients'] as $r) {
			$row = ['wallet' => $r['wallet']];

			if ($r['name'] !== '') {
				$row['name'] = $r['name'];
			}

			if ($r['rest']) {
				$row['rest'] = true;
			} else {
				$row['role'] = 'other';
				$row['amount'] = \BlokbayTicketsShares::minor_str($r['net'], $dec);
			}

			$out[] = $row;
		}

		return $out;
	}

	/** Recipients of a Blokbay payment (API answer or webhook): lowercase wallet => amount ('' for the rest), null when not split. */
	public static function paymentRecipients($raw): ?array {
		if (!is_array($raw) || !isset($raw['kind'], $raw['split']) || $raw['kind'] !== 'split' || !is_array($raw['split'])) {
			return null;
		}

		$out = [];

		foreach ($raw['split'] as $r) {
			$w = is_array($r) ? \BlokbayTicketsWallet::normalize(isset($r['wallet']) ? $r['wallet'] : '') : '';

			if ($w === '') {
				return null;
			}

			$out[strtolower($w)] = !empty($r['rest']) ? '' : (isset($r['amount']) && is_scalar($r['amount']) ? (string)$r['amount'] : 'x');
		}

		return $out;
	}

	/** Recipients sent or stored, in the same form as paymentRecipients(). @return array<string, string> */
	public static function sentRecipients(array $split): array {
		$out = [];

		foreach ($split as $r) {
			$out[strtolower((string)$r['wallet'])] = !empty($r['rest']) ? '' : (string)$r['amount'];
		}

		return $out;
	}

	/** True when a payment returned by the API belongs to the order (reference, amount, currency, and the same split or no split). */
	public static function matches($raw, array $fields): bool {
		if (!is_array($raw) || !isset($raw['reference'], $raw['amount'], $raw['currency']) || (string)$raw['reference'] !== (string)$fields['reference'] || (string)$raw['amount'] !== (string)$fields['amount'] || (string)$raw['currency'] !== (string)$fields['currency']) {
			return false;
		}

		$got = self::paymentRecipients($raw);

		if (empty($fields['split'])) {
			return $got === null;
		}

		if ($got === null) {
			return false;
		}

		$want = self::sentRecipients($fields['split']);

		ksort($got);
		ksort($want);

		return $got === $want;
	}

	/**
	 * Plan as stored with the order: wallets are public addresses, names are those typed by the store; no buyer data.
	 *
	 * @return array<string, mixed>
	 */
	public static function storedPlan(array $plan, int $dec, bool $split, string $reason, string $main): array {
		$recipients = [];

		foreach ($plan['recipients'] as $r) {
			if (!$split && (\BlokbayTicketsShares::same($r['wallet'], $main) || $r['wallet'] === \BlokbayTicketsShares::MAIN)) {
				continue; // Not split: the part of the main wallet is the payment itself.
			}

			$recipients[] = ['wallet' => $r['wallet'], 'name' => $r['name'], 'rest' => $split && $r['rest'], 'amount' => $split && $r['rest'] ? null : \BlokbayTicketsShares::minor_str($r['net'], $dec)];
		}

		$events = [];

		foreach ($plan['events'] as $key => $e) {
			$parts = [];

			foreach ($e['parts'] as $p) {
				$parts[] = ['wallet' => $p['wallet'] === \BlokbayTicketsShares::MAIN ? '' : $p['wallet'], 'name' => $p['name'], 'net' => (int)$p['net']];
			}

			$events[(string)$key] = ['name' => $e['name'], 'qty' => (int)$e['qty'], 'gross' => (int)$e['gross'], 'ticket' => !empty($e['ticket']), 'parts' => $parts];
		}

		return ['mode' => $split ? 'split' : 'single', 'reason' => $reason, 'recipients' => $recipients, 'events' => $events, 'decimals' => $dec];
	}

	public function reasonText(string $code): string {
		$this->load->language('extension/blokbay_tickets/module/blokbay_tickets');

		$key = 'reason_' . (in_array($code, ['split_unavailable', 'main_wallet', 'too_many', 'amount', 'min', 'rest', 'one_wallet', 'blocked'], true) ? ($code === 'rest' ? 'min' : $code) : 'other');

		return $this->language->get($key);
	}

	public function partsText(array $stored, string $currency): string {
		$this->load->language('extension/blokbay_tickets/module/blokbay_tickets');

		$out = [];

		foreach ($stored['recipients'] as $r) {
			$who = (string)$r['name'] !== '' ? $r['name'] . ' ' : '';
			$out[] = $who . '(' . substr($r['wallet'], 0, 6) . '...' . substr($r['wallet'], -4) . '): ' . (!empty($r['rest']) ? $this->language->get('text_rest') : $r['amount'] . ' ' . $currency);
		}

		return implode('; ', $out);
	}

	public function splitOff(): bool {
		return (int)$this->config->get('module_blokbay_tickets_split_off_until') > time();
	}

	/** Remembers the state of the split on the account (shown in the settings); "off" pauses split attempts for one hour. */
	public function setSplitState(string $state): void {
		$this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = 'module_blokbay_tickets' AND `key` IN ('module_blokbay_tickets_split_state', 'module_blokbay_tickets_split_off_until')");
		$this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = 'module_blokbay_tickets', `key` = 'module_blokbay_tickets_split_state', `value` = '" . $this->db->escape($state) . "', `serialized` = '0'");
		$this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = 'module_blokbay_tickets', `key` = 'module_blokbay_tickets_split_off_until', `value` = '" . ($state === 'off' ? time() + 3600 : 0) . "', `serialized` = '0'");
	}

	/** @return array<string, mixed> */
	public function getTicketOrder(int $order_id): array {
		return $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_ticket_order` WHERE `order_id` = '" . (int)$order_id . "'")->row;
	}

	public function saveTicketOrder(int $order_id, string $payment_id, array $stored, string $currency, int $total): void {
		$this->db->query("REPLACE INTO `" . DB_PREFIX . "blokbay_ticket_order` SET `order_id` = '" . (int)$order_id . "', `payment_id` = '" . $this->db->escape($payment_id) . "', `mode` = '" . $this->db->escape($stored['mode']) . "', `reason` = '" . $this->db->escape($stored['reason']) . "', `plan` = '" . $this->db->escape(json_encode($stored)) . "', `currency` = '" . $this->db->escape($currency) . "', `total` = '" . (int)$total . "', `date_added` = NOW()");
	}
}
