<?php
namespace Opencart\Catalog\Model\Extension\BlokbaySubscriptions\Payment;
/**
 * Class BlokbaySubscriptions
 *
 * Crypto subscriptions on the OpenCart subscription plans, paid with Blokbay one period at a time: at each due date a renewal order and
 * an email with a "Pay now" link that always opens a valid Blokbay payment; reminders, grace period, suspension and expiry. Nothing is
 * charged automatically and no new smart contract is involved.
 *
 * The Blokbay payments are stored in the table of the "Blokbay crypto payments" extension (oc_blokbay_payment): its webhook (the single
 * webhook URL of the Blokbay account), its return page and its checks (amount, currency, paid once) mark the orders paid. This extension
 * reacts to the paid order (event on addHistory) to start or renew the subscription.
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbaySubscriptions extends \Opencart\System\Engine\Model {
	const CODE = 'blokbay_subscriptions';

	/**
	 * Payment method: only for carts with a subscription plan, for a signed-in customer, when the Blokbay keys are set.
	 *
	 * @param array<string, mixed> $address
	 *
	 * @return array<string, mixed>
	 */
	public function getMethods(array $address = []): array {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$currency = isset($this->session->data['currency']) ? strtoupper((string)$this->session->data['currency']) : '';

		$this->lib();

		if (!$this->config->get('payment_blokbay_secret_key') || !\BlokbayApi::supported($currency) || !$this->cart->hasSubscription() || !$this->customer->isLogged()) {
			return [];
		}

		$option_data[self::CODE] = [
			'code' => self::CODE . '.' . self::CODE,
			'name' => $this->language->get('text_title')
		];

		return [
			'code'       => self::CODE,
			'name'       => $this->language->get('text_title'),
			'option'     => $option_data,
			'sort_order' => $this->config->get('payment_blokbay_subscriptions_sort_order')
		];
	}

	public function lib(): void {
		require_once DIR_EXTENSION . 'blokbay_subscriptions/system/library/blokbay_api.php';
		require_once DIR_EXTENSION . 'blokbay_subscriptions/system/library/blokbay_subs_schedule.php';
	}

	public function api(): \BlokbayApi {
		$this->lib();

		return new \BlokbayApi((string)$this->config->get('payment_blokbay_secret_key'), (string)$this->config->get('payment_blokbay_api_base'));
	}

	/** Model of the "Blokbay crypto payments" extension (payments table, webhook logic), or null when it is not installed. */
	public function gateway(): ?object {
		if (!is_file(DIR_EXTENSION . 'blokbay/catalog/model/payment/blokbay.php')) {
			return null;
		}

		$this->load->model('extension/blokbay/payment/blokbay');

		return $this->model_extension_blokbay_payment_blokbay;
	}

	/** @return array<string, mixed> */
	public function renewalConfig(): array {
		$this->lib();

		$cfg = [];

		foreach (['invoice_days', 'reminder_days', 'grace_days', 'expire_days'] as $k) {
			$v = $this->config->get('payment_blokbay_subscriptions_' . $k);

			if ($v !== null && $v !== '') {
				$cfg[$k] = $v;
			}
		}

		return \BlokbaySubsSchedule::config($cfg);
	}

	public static function paymentCode(array $order_info): string {
		if (isset($order_info['payment_method']['code'])) {
			return (string)$order_info['payment_method']['code'];
		}

		return isset($order_info['payment_code']) ? (string)$order_info['payment_code'] : '';
	}

	public function isOurs(array $order_info): bool {
		return strpos(self::paymentCode($order_info), self::CODE) === 0;
	}

	/** True when an order status means "paid": the paid status of the Blokbay settings or a complete status of the store. */
	public function isPaidStatus(int $status_id): bool {
		if ($status_id <= 0 || $status_id === (int)$this->config->get('payment_blokbay_pending_status_id')) {
			return false;
		}

		return $status_id === (int)($this->config->get('payment_blokbay_paid_status_id') ?: 2) || in_array((string)$status_id, array_map('strval', (array)$this->config->get('config_complete_status')), true);
	}

	// ------------------------------------------------------------------ Blokbay payments

	/**
	 * Creates a Blokbay payment for an order and stores it in the payments table of the gateway extension.
	 *
	 * @param array<string, mixed> $order_info
	 *
	 * @return array<string, string> id and url, or error
	 */
	public function startPayment(array $order_info, string $url_success, string $url_cancel, string $description): array {
		$gw = $this->gateway();

		if (!$gw) {
			return ['error' => 'gateway_missing'];
		}

		$this->lib();

		$currency = strtoupper((string)$order_info['currency_code']);

		if (!\BlokbayApi::supported($currency)) {
			return ['error' => 'currency'];
		}

		$order_id = (int)$order_info['order_id'];
		$amount = \BlokbayApi::amount((float)$order_info['total'] * (float)$order_info['currency_value'], $currency);
		$attempt = $gw->countPayments($order_id);

		$res = $this->api()->createPayment([
			'amount'         => $amount,
			'currency'       => $currency,
			'reference'      => (string)$order_id,
			'description'    => $description,
			'customer_email' => (string)$order_info['email'],
			'url_success'    => $url_success,
			'url_cancel'     => $url_cancel
		], $this->idempotencyKey($order_info, $amount, $attempt, $currency));

		if (empty($res['id']) || empty($res['url']) || !is_string($res['id']) || !is_string($res['url']) || (isset($res['amount']) && (string)$res['amount'] !== $amount)) {
			$this->log->write('Blokbay subscriptions: payment not created for order ' . $order_id . ' (' . (isset($res['error']) && is_string($res['error']) ? $res['error'] : 'error') . ')');

			return ['error' => isset($res['error']) && is_string($res['error']) ? $res['error'] : 'error'];
		}

		$gw->addPayment($res['id'], $order_id, $amount);

		$pending = (int)$this->config->get('payment_blokbay_pending_status_id');

		$this->load->model('checkout/order');

		$current = $this->model_checkout_order->getOrder($order_id);

		if ($current && (int)$current['order_status_id'] !== $pending) {
			$this->model_checkout_order->addHistory($order_id, $pending, 'Blokbay: ' . $res['id']);
		}

		return ['id' => $res['id'], 'url' => $res['url']];
	}

	/** Same key for the same attempt, never shared with another shop or an older order with the same number. */
	private function idempotencyKey(array $order_info, string $amount, int $attempt, string $currency): string {
		$shop = substr(hash('sha256', (defined('HTTP_SERVER') ? HTTP_SERVER : '') . '|' . DB_DATABASE . '|' . DB_PREFIX), 0, 10);

		return 'ocs-' . $shop . '-' . (int)$order_info['order_id'] . '-' . (int)strtotime((string)$order_info['date_added']) . '-' . $amount . ($currency === 'USD' ? '' : '-' . $currency) . '-' . (int)$attempt;
	}

	/** Latest Blokbay payment of an order (gateway table). @return array<string, mixed> */
	public function latestPayment(int $order_id): array {
		return $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_payment` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `created_at` DESC, `id` DESC LIMIT 1")->row;
	}

	/**
	 * Asks Blokbay the status of the latest payment of an order and applies it with the gateway logic (missed webhook).
	 * Returns the payment status, or '' when unknown.
	 */
	public function checkOrder(int $order_id): string {
		$row = $this->latestPayment($order_id);
		$gw = $this->gateway();

		if (!$row || !$gw || $row['status'] === 'paid') {
			return $row ? (string)$row['status'] : '';
		}

		$p = $this->api()->getPayment((string)$row['payment_id']);

		if (!isset($p['id']) || $p['id'] !== $row['payment_id'] || !isset($p['status'])) {
			return '';
		}

		if ($p['status'] === 'paid') {
			$gw->apply($p);
		}

		return (string)$p['status'];
	}

	// ------------------------------------------------------------------ links

	public function linkKey(int $order_id, int $customer_id): string {
		$secret = (string)$this->config->get('payment_blokbay_subscriptions_link_secret');

		if ($secret === '') {
			$secret = (string)$this->config->get('payment_blokbay_webhook_secret');
		}

		return substr(hash_hmac('sha256', 'pay|' . $order_id . '|' . $customer_id, $secret), 0, 32);
	}

	public function payUrl(int $order_id, int $customer_id, string $language = ''): string {
		return str_replace('&amp;', '&', $this->url->link('extension/blokbay_subscriptions/payment/blokbay_subscriptions.pay', ($language !== '' ? 'language=' . $language . '&' : '') . 'order_id=' . $order_id . '&key=' . $this->linkKey($order_id, $customer_id), true));
	}

	public function accountUrl(string $language = ''): string {
		return str_replace('&amp;', '&', $this->url->link('extension/blokbay_subscriptions/account/subscription', $language !== '' ? 'language=' . $language : '', true));
	}

	// ------------------------------------------------------------------ subscriptions

	/** @return array<string, mixed> */
	public function getSub(int $sub_id): array {
		$row = $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_sub` WHERE `sub_id` = '" . (int)$sub_id . "'")->row;

		return $row ? self::decode($row) : [];
	}

	/** @return array<int, array<string, mixed>> */
	public function getCustomerSubs(int $customer_id): array {
		$out = [];

		foreach ($this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_sub` WHERE `customer_id` = '" . (int)$customer_id . "' ORDER BY `sub_id` DESC")->rows as $row) {
			$out[] = self::decode($row);
		}

		return $out;
	}

	/** @param array<string, mixed> $row @return array<string, mixed> */
	public static function decode(array $row): array {
		$row['reminders'] = $row['reminders'] === '' ? [] : array_map('intval', explode(',', (string)$row['reminders']));
		$row['renewal'] = (int)$row['renewal_order_id'];

		foreach (['next', 'anchor', 'payments', 'suspended', 'trial_count', 'duration', 'cycle', 'trial_cycle', 'quantity'] as $k) {
			$row[$k] = (int)$row[$k];
		}

		return $row;
	}

	/** @param array<string, mixed> $data */
	public function updateSub(int $sub_id, array $data): void {
		$set = [];

		foreach ($data as $k => $v) {
			if ($k === 'reminders') {
				$v = implode(',', array_map('intval', (array)$v));
			}

			if ($k === 'renewal') {
				$k = 'renewal_order_id';
			}

			$set[] = "`" . preg_replace('/[^a-z_]/', '', $k) . "` = '" . $this->db->escape((string)$v) . "'";
		}

		$set[] = "`date_modified` = NOW()";

		$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_sub` SET " . implode(', ', $set) . " WHERE `sub_id` = '" . (int)$sub_id . "'");
	}

	private function note(int $order_id, string $comment): void {
		$row = $this->db->query("SELECT `order_status_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$order_id . "'")->row;

		if ($row) {
			$this->db->query("INSERT INTO `" . DB_PREFIX . "order_history` SET `order_id` = '" . (int)$order_id . "', `order_status_id` = '" . (int)$row['order_status_id'] . "', `notify` = '0', `comment` = '" . $this->db->escape($comment) . "', `date_added` = NOW()");
		}
	}

	private function hasTable(string $table): bool {
		return (bool)$this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . $table) . "'")->num_rows;
	}

	/** @return array<int, string> */
	private function columns(string $table): array {
		$out = [];

		foreach ($this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . $table . "`")->rows as $c) {
			$out[] = $c['Field'];
		}

		return $out;
	}

	/** Subscription created by OpenCart itself for the same order line (OpenCart 4.1 does it when the order is complete), or 0. */
	private function nativeId(int $order_id, int $order_product_id): int {
		if ($this->hasTable('subscription_product') && in_array('order_product_id', $this->columns('subscription_product'), true)) {
			$row = $this->db->query("SELECT `subscription_id` FROM `" . DB_PREFIX . "subscription_product` WHERE `order_id` = '" . (int)$order_id . "' AND `order_product_id` = '" . (int)$order_product_id . "' LIMIT 1")->row;
		} elseif (in_array('order_product_id', $this->columns('subscription'), true)) {
			$row = $this->db->query("SELECT `subscription_id` FROM `" . DB_PREFIX . "subscription` WHERE `order_id` = '" . (int)$order_id . "' AND `order_product_id` = '" . (int)$order_product_id . "' LIMIT 1")->row;
		} else {
			$row = [];
		}

		return $row ? (int)$row['subscription_id'] : 0;
	}

	/** Keeps the OpenCart subscription (when there is one) in line: next date and status. */
	private function syncNative(array $sub, string $status = ''): void {
		$id = (int)$sub['native_subscription_id'];

		if (!$id) {
			$id = $this->nativeId((int)$sub['order_id'], (int)$sub['order_product_id']);

			if ($id) {
				$this->updateSub((int)$sub['sub_id'], ['native_subscription_id' => $id]);
			}
		}

		if (!$id) {
			return;
		}

		$this->db->query("UPDATE `" . DB_PREFIX . "subscription` SET `date_next` = '" . $this->db->escape(gmdate('Y-m-d H:i:s', (int)$sub['next'])) . "' WHERE `subscription_id` = '" . (int)$id . "'");

		$map = ['active' => 'config_subscription_active_status_id', 'suspended' => 'config_subscription_suspended_status_id', 'expired' => 'config_subscription_expired_status_id', 'cancelled' => 'config_subscription_canceled_status_id', 'ended' => 'config_subscription_expired_status_id'];

		if ($status !== '' && isset($map[$status]) && (int)$this->config->get($map[$status])) {
			$this->db->query("UPDATE `" . DB_PREFIX . "subscription` SET `subscription_status_id` = '" . (int)$this->config->get($map[$status]) . "' WHERE `subscription_id` = '" . (int)$id . "'");
		}
	}

	/**
	 * Paid order (webhook, return page, cron check or the store): a renewal renews its subscription, a first order starts them.
	 * Runs once per order.
	 */
	public function orderPaid(int $order_id): void {
		$this->load->model('checkout/order');

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info || !$this->isOurs($order_info) || !$this->isPaidStatus((int)$order_info['order_status_id'])) {
			return;
		}

		$renewal = $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_sub_renewal` WHERE `order_id` = '" . (int)$order_id . "'")->row;

		if ($renewal) {
			// Atomic: the same paid order seen twice renews the subscription once.
			$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_sub_renewal` SET `status` = 'paid', `paid_at` = NOW() WHERE `renewal_id` = '" . (int)$renewal['renewal_id'] . "' AND `status` <> 'paid'");

			if ($this->db->countAffected() > 0) {
				$this->renewalPaid((int)$renewal['sub_id'], $order_id);
			}

			return;
		}

		$this->createFromOrder($order_info);
	}

	/**
	 * One crypto subscription for each subscription line of a paid first order.
	 *
	 * @param array<string, mixed> $order_info
	 *
	 * @return array<int, int> new subscription ids
	 */
	public function createFromOrder(array $order_info): array {
		$this->lib();

		$order_id = (int)$order_info['order_id'];
		$currency = strtoupper((string)$order_info['currency_code']);
		$dec = isset(\BlokbayApi::$currencies[$currency]) ? \BlokbayApi::$currencies[$currency] : 2;
		$rate = (float)$order_info['currency_value'] ?: 1.0;
		$ids = [];

		$rows = $this->db->query("SELECT `os`.*, `op`.`product_id`, `op`.`name`, `op`.`model`, `op`.`quantity` FROM `" . DB_PREFIX . "order_subscription` `os` LEFT JOIN `" . DB_PREFIX . "order_product` `op` ON (`os`.`order_product_id` = `op`.`order_product_id`) WHERE `os`.`order_id` = '" . $order_id . "'")->rows;

		foreach ($rows as $r) {
			$qty = max(1, (int)$r['quantity']);
			$trial = !empty($r['trial_status']) ? max(1, (int)$r['trial_duration']) : 0;
			$sub = [
				'trial_count'     => $trial,
				'trial_amount'    => \BlokbaySubsSchedule::money(((float)$r['trial_price'] + (float)$r['trial_tax']) * $qty * $rate, $dec),
				'trial_frequency' => \BlokbaySubsSchedule::frequency((string)$r['trial_frequency']),
				'trial_cycle'     => \BlokbaySubsSchedule::cycle($r['trial_cycle']),
				'amount'          => \BlokbaySubsSchedule::money(((float)$r['price'] + (float)$r['tax']) * $qty * $rate, $dec),
				'frequency'       => \BlokbaySubsSchedule::frequency((string)$r['frequency']),
				'cycle'           => \BlokbaySubsSchedule::cycle($r['cycle']),
				'duration'        => max(0, (int)$r['duration'])
			];
			$start = \BlokbaySubsSchedule::start($sub, time());

			$this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "blokbay_sub` SET `order_id` = '" . $order_id . "', `order_product_id` = '" . (int)$r['order_product_id'] . "', `customer_id` = '" . (int)$order_info['customer_id'] . "', `store_id` = '" . (int)$order_info['store_id'] . "', `email` = '" . $this->db->escape((string)$order_info['email']) . "', `language_code` = '" . $this->db->escape((string)$order_info['language_code']) . "', `currency_code` = '" . $this->db->escape($currency) . "', `currency_value` = '" . (float)$rate . "', `product_id` = '" . (int)$r['product_id'] . "', `name` = '" . $this->db->escape((string)$r['name']) . "', `quantity` = '" . $qty . "', `subscription_plan_id` = '" . (int)$r['subscription_plan_id'] . "', `unit_price` = '" . (float)$r['price'] . "', `unit_tax` = '" . (float)$r['tax'] . "', `trial_unit_price` = '" . (float)$r['trial_price'] . "', `trial_unit_tax` = '" . (float)$r['trial_tax'] . "', `amount` = '" . $this->db->escape($sub['amount']) . "', `trial_amount` = '" . $this->db->escape($sub['trial_amount']) . "', `frequency` = '" . $this->db->escape($sub['frequency']) . "', `cycle` = '" . (int)$sub['cycle'] . "', `trial_frequency` = '" . $this->db->escape($sub['trial_frequency']) . "', `trial_cycle` = '" . (int)$sub['trial_cycle'] . "', `trial_count` = '" . (int)$trial . "', `duration` = '" . (int)$sub['duration'] . "', `status` = 'active', `next` = '" . (int)$start['next'] . "', `anchor` = '" . (int)$start['anchor'] . "', `payments` = '1', `renewal_order_id` = '0', `reminders` = '', `suspended` = '0', `native_subscription_id` = '0', `date_added` = NOW(), `date_modified` = NOW()");

			if ($this->db->countAffected() < 1) {
				continue; // Already started (same order line).
			}

			$id = (int)$this->db->getLastId();
			$ids[] = $id;

			$this->syncNative($this->getSub($id), 'active');
			$this->note($order_id, 'Blokbay: crypto subscription #' . $id . ' started (' . $r['name'] . '), next payment ' . gmdate('Y-m-d', $start['next']) . '.');
		}

		return $ids;
	}

	/** A renewal order was paid: one more period (from the old due date, or from the payment when the subscription was suspended). */
	public function renewalPaid(int $sub_id, int $order_id): void {
		$sub = $this->getSub($sub_id);

		if (!$sub || !in_array($sub['status'], ['active', 'suspended', 'expired'], true)) {
			if ($sub) {
				$this->note($order_id, 'Blokbay: renewal paid for crypto subscription #' . $sub_id . ' (' . $sub['status'] . '): the subscription was not reactivated.');
			}

			return;
		}

		$this->lib();

		$dates = \BlokbaySubsSchedule::afterPayment($sub, time());

		$this->updateSub($sub_id, $dates + ['status' => 'active', 'renewal' => ($sub['renewal'] === $order_id ? 0 : $sub['renewal']), 'reminders' => [], 'suspended' => 0]);

		$this->syncNative($this->getSub($sub_id), 'active');
		$this->note($order_id, 'Blokbay: crypto subscription #' . $sub_id . ' renewed, next payment ' . gmdate('Y-m-d', $dates['next']) . '.');
	}

	/**
	 * Renewal order of the next period: a copy of the first order with the subscription line only, at the price of that period
	 * (trial or regular), in the currency and at the rate of the sign-up, no shipping. Status: waiting for payment.
	 *
	 * @param array<string, mixed> $sub
	 */
	public function createRenewalOrder(array $sub): int {
		if ($sub['renewal']) {
			$open = $this->db->query("SELECT `status` FROM `" . DB_PREFIX . "blokbay_sub_renewal` WHERE `order_id` = '" . (int)$sub['renewal'] . "'")->row;

			if ($open && $open['status'] === 'open') {
				return (int)$sub['renewal'];
			}
		}

		$this->lib();

		$first = (int)$sub['order_id'];
		$k = (int)$sub['payments'] + 1;
		list($amount, , , $is_trial) = \BlokbaySubsSchedule::term($sub, $k);
		$unit = $is_trial ? (float)$sub['trial_unit_price'] : (float)$sub['unit_price'];
		$tax = $is_trial ? (float)$sub['trial_unit_tax'] : (float)$sub['unit_tax'];
		$qty = max(1, (int)$sub['quantity']);
		$rate = (float)$sub['currency_value'] ?: 1.0;
		$total = round(((float)$amount) / $rate, 4);

		$cols = array_values(array_diff($this->columns('order'), ['order_id']));
		$list = '`' . implode('`, `', $cols) . '`';

		$this->db->query("INSERT INTO `" . DB_PREFIX . "order` (" . $list . ") SELECT " . $list . " FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $first . "'");

		$order_id = (int)$this->db->getLastId();

		if (!$order_id) {
			return 0;
		}

		$set = ["`order_status_id` = '0'", "`total` = '" . (float)$total . "'", "`comment` = ''", "`date_added` = NOW()", "`date_modified` = NOW()"];

		foreach (['invoice_no' => '0', 'affiliate_id' => '0', 'commission' => '0', 'marketing_id' => '0', 'tracking' => '', 'shipping_method' => '', 'shipping_code' => ''] as $c => $v) {
			if (in_array($c, $cols, true)) {
				$set[] = "`" . $c . "` = '" . $this->db->escape($v) . "'";
			}
		}

		if (in_array('subscription_id', $cols, true) && (int)$sub['native_subscription_id']) {
			$set[] = "`subscription_id` = '" . (int)$sub['native_subscription_id'] . "'";
		}

		$this->db->query("UPDATE `" . DB_PREFIX . "order` SET " . implode(', ', $set) . " WHERE `order_id` = '" . $order_id . "'");

		// The subscription line, copied from the first order with the price of this period.
		$pcols = array_values(array_diff($this->columns('order_product'), ['order_product_id', 'order_id']));
		$plist = '`' . implode('`, `', $pcols) . '`';

		$this->db->query("INSERT INTO `" . DB_PREFIX . "order_product` (`order_id`, " . $plist . ") SELECT '" . $order_id . "', " . $plist . " FROM `" . DB_PREFIX . "order_product` WHERE `order_product_id` = '" . (int)$sub['order_product_id'] . "'");

		$order_product_id = (int)$this->db->getLastId();

		$this->db->query("UPDATE `" . DB_PREFIX . "order_product` SET `quantity` = '" . $qty . "', `price` = '" . (float)$unit . "', `total` = '" . (float)($unit * $qty) . "', `tax` = '" . (float)$tax . "'" . (in_array('reward', $pcols, true) ? ", `reward` = '0'" : '') . " WHERE `order_product_id` = '" . $order_product_id . "'");

		if ($this->hasTable('order_option')) {
			$ocols = array_values(array_diff($this->columns('order_option'), ['order_option_id', 'order_id', 'order_product_id']));
			$olist = '`' . implode('`, `', $ocols) . '`';

			$this->db->query("INSERT INTO `" . DB_PREFIX . "order_option` (`order_id`, `order_product_id`, " . $olist . ") SELECT '" . $order_id . "', '" . $order_product_id . "', " . $olist . " FROM `" . DB_PREFIX . "order_option` WHERE `order_product_id` = '" . (int)$sub['order_product_id'] . "'");
		}

		$tcols = $this->columns('order_total');
		$ext = in_array('extension', $tcols, true);
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');
		$lines = [['sub_total', 'Sub-Total', $unit * $qty, 1]];

		if ($tax > 0) {
			$lines[] = ['tax', 'Tax', $tax * $qty, 5];
		}

		$lines[] = ['total', 'Total', $total, 9];

		foreach ($lines as $l) {
			$this->db->query("INSERT INTO `" . DB_PREFIX . "order_total` SET `order_id` = '" . $order_id . "', " . ($ext ? "`extension` = 'opencart', " : '') . "`code` = '" . $l[0] . "', `title` = '" . $this->db->escape($l[1]) . "', `value` = '" . (float)$l[2] . "', `sort_order` = '" . (int)$l[3] . "'");
		}

		$this->db->query("INSERT INTO `" . DB_PREFIX . "blokbay_sub_renewal` SET `sub_id` = '" . (int)$sub['sub_id'] . "', `order_id` = '" . $order_id . "', `number` = '" . $k . "', `due` = '" . (int)$sub['next'] . "', `amount` = '" . $this->db->escape($amount) . "', `status` = 'open', `date_added` = NOW()");

		$this->updateSub((int)$sub['sub_id'], ['renewal' => $order_id, 'reminders' => []]);

		$this->load->model('checkout/order');

		$this->model_checkout_order->addHistory($order_id, (int)$this->config->get('payment_blokbay_pending_status_id'), 'Blokbay: renewal ' . $k . ' of crypto subscription #' . (int)$sub['sub_id'] . ', due ' . gmdate('Y-m-d', (int)$sub['next']) . '. Payment link sent to the customer.');

		return $order_id;
	}

	/** Open renewal order of a subscription that still waits for payment, or 0. */
	public function openRenewal(array $sub): int {
		if (!$sub['renewal']) {
			return 0;
		}

		$row = $this->db->query("SELECT `status` FROM `" . DB_PREFIX . "blokbay_sub_renewal` WHERE `order_id` = '" . (int)$sub['renewal'] . "'")->row;

		return $row && $row['status'] === 'open' ? (int)$sub['renewal'] : 0;
	}

	/** Cancels the open renewal order (status "Expired" of the Blokbay settings): it is no longer due. */
	private function closeRenewal(array $sub, string $comment): void {
		$order_id = $this->openRenewal($sub);

		if (!$order_id) {
			return;
		}

		$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_sub_renewal` SET `status` = 'cancelled' WHERE `order_id` = '" . (int)$order_id . "' AND `status` = 'open'");

		$this->load->model('checkout/order');

		$this->model_checkout_order->addHistory($order_id, (int)($this->config->get('payment_blokbay_expired_status_id') ?: 14), $comment);
	}

	/** Final status (cancelled, expired or ended), with the open renewal order closed. */
	public function close(array $sub, string $status, string $comment, int $now): void {
		$this->closeRenewal($sub, $comment !== '' ? $comment : 'Blokbay: crypto subscription #' . (int)$sub['sub_id'] . ' ' . $status . ', renewal no longer due.');

		$this->updateSub((int)$sub['sub_id'], ['status' => $status, 'renewal' => 0, 'ended' => $now]);

		$this->syncNative($sub, $status);
	}

	/** Customer (or store) cancels. Returns the new status, '' when nothing changed. */
	public function cancel(int $sub_id, ?int $now = null): string {
		$this->lib();

		$sub = $this->getSub($sub_id);
		$now = $now === null ? time() : $now;

		if (!$sub) {
			return '';
		}

		$status = \BlokbaySubsSchedule::statusAfterCancel($sub, $now);

		if ($status === 'cancelled') {
			$this->close($sub, 'cancelled', '', $now);
		} elseif ($status === 'pending-cancel') {
			$this->closeRenewal($sub, 'Blokbay: crypto subscription #' . $sub_id . ' cancelled by the customer, renewal no longer due.');
			$this->updateSub($sub_id, ['status' => 'pending-cancel', 'renewal' => 0]);
		}

		return $status;
	}

	// ------------------------------------------------------------------ hourly run

	/** Hourly check of the live subscriptions. Returns a summary (for the cron log and the tests). @return array<string, int> */
	public function run(?int $now = null): array {
		$this->lib();

		$lock = $this->db->query("SELECT GET_LOCK('" . $this->db->escape(DB_DATABASE . '.blokbay_subs') . "', 0) AS `l`")->row;

		if (!$lock || !(int)$lock['l']) {
			return ['locked' => 1];
		}

		$now = $now === null ? time() : $now;
		$cfg = $this->renewalConfig();
		$done = ['checked' => 0];
		$checks = 0;

		$live = "'" . implode("', '", \BlokbaySubsSchedule::$live) . "'";

		foreach ($this->db->query("SELECT `sub_id` FROM `" . DB_PREFIX . "blokbay_sub` WHERE `status` IN (" . $live . ") ORDER BY `sub_id`")->rows as $r) {
			$sub = $this->getSub((int)$r['sub_id']);

			if (!$sub) {
				continue;
			}

			// A renewal paid without webhook: asked to Blokbay (at most 20 per run).
			if ($this->openRenewal($sub) && $checks < 20 && $this->latestPayment($sub['renewal'])) {
				$checks++;
				$this->checkOrder($sub['renewal']);
				$sub = $this->getSub((int)$r['sub_id']);
			}

			$decision = \BlokbaySubsSchedule::decide($sub, $now, $cfg);

			if ($decision['action'] !== 'none') {
				$this->applyDecision($sub, $decision, $now, $cfg);
				$done[$decision['action']] = (isset($done[$decision['action']]) ? $done[$decision['action']] : 0) + 1;
			}

			$done['checked']++;
		}

		$this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape(DB_DATABASE . '.blokbay_subs') . "')");

		return $done;
	}

	/** @param array<string, mixed> $sub @param array<string, mixed> $decision @param array<string, mixed> $cfg */
	public function applyDecision(array $sub, array $decision, int $now, array $cfg): void {
		$id = (int)$sub['sub_id'];

		switch ($decision['action']) {
			case 'invoice':
				$order_id = $this->createRenewalOrder($sub);

				if ($order_id) {
					$this->email('invoice', $this->getSub($id), $order_id, $cfg);
				}
				break;
			case 'remind':
				$this->updateSub($id, ['reminders' => array_merge($sub['reminders'], $decision['mark'])]);

				if ($this->openRenewal($sub)) {
					$this->email('reminder', $sub, (int)$sub['renewal'], $cfg);
					$this->note((int)$sub['renewal'], 'Blokbay: payment reminder sent to the customer.');
				}
				break;
			case 'suspend':
				$this->updateSub($id, ['status' => 'suspended', 'suspended' => $now]);
				$sub['status'] = 'suspended';
				$sub['suspended'] = $now;
				$this->syncNative($sub, 'suspended');
				$this->email('suspended', $sub, $this->openRenewal($sub), $cfg);
				break;
			case 'expire':
				$this->close($sub, 'expired', 'Blokbay: renewal not paid, the crypto subscription #' . $id . ' has expired.', $now);
				$this->email('expired', $sub, 0, $cfg);
				break;
			case 'end':
				$this->close($sub, 'ended', '', $now);
				break;
			case 'cancel':
				$this->close($sub, 'cancelled', '', $now);
				break;
		}
	}

	// ------------------------------------------------------------------ texts and emails

	/** Texts of the extension in a given language (folder of the OpenCart language), English when missing. @return array<string, string> */
	public function texts(string $code): array {
		$base = DIR_EXTENSION . 'blokbay_subscriptions/catalog/language/';
		$_ = [];

		require $base . 'en-gb/payment/blokbay_subscriptions.php';

		$code = preg_replace('/[^a-z0-9-]/', '', strtolower($code));

		if ($code !== '' && $code !== 'en-gb' && is_file($base . $code . '/payment/blokbay_subscriptions.php')) {
			require $base . $code . '/payment/blokbay_subscriptions.php';
		}

		return $_;
	}

	public function money(string $amount, string $currency): string {
		return $this->currency->format((float)$amount, $currency, 1.0);
	}

	/** Period of a subscription as text ("every 1 month", trial included when there is one). */
	public function periodText(array $sub, array $t): string {
		$k = 'text_every_' . $sub['frequency'];
		$text = sprintf(isset($t[$k]) ? $t[$k] : '%d', (int)$sub['cycle']);

		return $text;
	}

	/**
	 * Sends one of the customer emails (invoice, reminder, suspended, expired) in the language of the order.
	 *
	 * @param array<string, mixed> $sub
	 * @param array<string, mixed> $cfg
	 */
	public function email(string $type, array $sub, int $order_id, array $cfg): bool {
		$this->lib();

		$to = (string)$sub['email'];

		if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !$this->config->get('config_mail_engine')) {
			return false;
		}

		$t = $this->texts((string)$sub['language_code']);
		$name = html_entity_decode((string)$sub['name'], ENT_QUOTES, 'UTF-8');
		$due = gmdate('Y-m-d', (int)$sub['next']);
		$amount = '';

		if ($order_id) {
			$r = $this->db->query("SELECT `amount` FROM `" . DB_PREFIX . "blokbay_sub_renewal` WHERE `order_id` = '" . (int)$order_id . "'")->row;
			$amount = $r ? $this->money((string)$r['amount'], (string)$sub['currency_code']) : '';
		}

		switch ($type) {
			case 'invoice':
				$subject = sprintf($t['mail_invoice_subject'], $name);
				$text = sprintf($t['mail_invoice_text'], $name, $due, $amount);
				break;
			case 'reminder':
				$subject = sprintf($t['mail_reminder_subject'], $name);
				$text = sprintf($t['mail_reminder_text'], $name, $due, $amount, gmdate('Y-m-d', \BlokbaySubsSchedule::payBy($sub, $cfg)));
				break;
			case 'suspended':
				$subject = sprintf($t['mail_suspended_subject'], $name);
				$text = sprintf($t['mail_suspended_text'], $name, gmdate('Y-m-d', \BlokbaySubsSchedule::expiresAt($sub, $cfg)));
				break;
			default:
				$subject = sprintf($t['mail_expired_subject'], $name);
				$text = sprintf($t['mail_expired_text'], $name);
		}

		$lang = (string)$sub['language_code'];
		$e = function ($s) {
			return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
		};
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>' . $e($subject) . '</title></head><body style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#222">';
		$html .= '<p>' . $e($text) . '</p>';

		if ($order_id) {
			$html .= '<p><a href="' . $e($this->payUrl($order_id, (int)$sub['customer_id'], $lang)) . '" style="display:inline-block;padding:12px 24px;background:#111;color:#fff;text-decoration:none;border-radius:4px">' . $e($t['button_pay_now']) . '</a></p>';
		}

		$html .= '<p>' . $e($t['mail_account']) . ' <a href="' . $e($this->accountUrl($lang)) . '">' . $e($this->accountUrl($lang)) . '</a></p>';
		$html .= '<p style="color:#666;font-size:12px">' . $e($t['mail_footer']) . '</p></body></html>';

		$store = html_entity_decode((string)$this->config->get('config_name'), ENT_QUOTES, 'UTF-8');

		try {
			$mail = new \Opencart\System\Library\Mail((string)$this->config->get('config_mail_engine'), [
				'parameter'     => $this->config->get('config_mail_parameter'),
				'smtp_hostname' => $this->config->get('config_mail_smtp_hostname'),
				'smtp_username' => $this->config->get('config_mail_smtp_username'),
				'smtp_password' => html_entity_decode((string)$this->config->get('config_mail_smtp_password'), ENT_QUOTES, 'UTF-8'),
				'smtp_port'     => $this->config->get('config_mail_smtp_port'),
				'smtp_timeout'  => $this->config->get('config_mail_smtp_timeout')
			]);
			$mail->setTo($to);
			$mail->setFrom((string)$this->config->get('config_email'));
			$mail->setSender($store);
			$mail->setSubject($subject);
			$mail->setHtml($html);
			$mail->send();
		} catch (\Throwable $ex) {
			$this->log->write('Blokbay subscriptions: email not sent (' . $type . ', subscription ' . (int)$sub['sub_id'] . '): ' . $ex->getMessage());

			return false;
		}

		return true;
	}
}
