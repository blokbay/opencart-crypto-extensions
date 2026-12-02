<?php
namespace Opencart\Admin\Controller\Extension\BlokbaySubscriptions\Payment;
/**
 * Class BlokbaySubscriptions
 *
 * Settings of the crypto subscriptions (Extensions > Extensions > Payments) and list of the subscriptions.
 * Keys, webhook and order statuses are those of the "Blokbay crypto payments" extension (one webhook URL per Blokbay account).
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbaySubscriptions extends \Opencart\System\Engine\Controller {
	public function index(): void {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/blokbay_subscriptions/payment/blokbay_subscriptions', $token)]
		];

		$data['save'] = $this->url->link('extension/blokbay_subscriptions/payment/blokbay_subscriptions.save', $token);
		$data['cancel_action'] = $this->url->link('extension/blokbay_subscriptions/payment/blokbay_subscriptions.cancel', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=payment');
		$data['gateway'] = $this->url->link('extension/blokbay/payment/blokbay', $token);

		// Status panel and "Connect with Blokbay" of the main extension (the extras use its keys): '' when it is missing or older than 1.3.0.
		require_once DIR_EXTENSION . 'blokbay_subscriptions/system/library/blokbay_extra_connect.php';

		$data['blokbay_connect'] = (new \BlokbayExtraConnect($this->registry))->html();
		$data['gateway_missing'] = !is_file(DIR_EXTENSION . 'blokbay/admin/controller/payment/blokbay.php') || (!$this->config->get('payment_blokbay_secret_key') && $data['blokbay_connect'] === '');
		$data['webhook_url'] = HTTP_CATALOG . 'index.php?route=extension/blokbay/payment/blokbay.webhook';
		$data['cron_url'] = HTTP_CATALOG . 'index.php?route=extension/blokbay_subscriptions/cron/renewals.run&key=' . (string)$this->config->get('payment_blokbay_subscriptions_cron_key');

		$defaults = ['status' => '0', 'sort_order' => '', 'invoice_days' => '3', 'reminder_days' => '0, 3', 'grace_days' => '7', 'expire_days' => '14'];

		foreach ($defaults as $key => $default) {
			$v = $this->config->get('payment_blokbay_subscriptions_' . $key);
			$data['payment_blokbay_subscriptions_' . $key] = ($v === null || $v === '') ? $default : (string)$v;
		}

		$data['subscriptions'] = [];

		$query = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . 'blokbay_sub') . "'");

		if ($query->num_rows) {
			$rows = $this->db->query("SELECT `s`.*, CONCAT(`c`.`firstname`, ' ', `c`.`lastname`) AS `customer` FROM `" . DB_PREFIX . "blokbay_sub` `s` LEFT JOIN `" . DB_PREFIX . "customer` `c` ON (`c`.`customer_id` = `s`.`customer_id`) ORDER BY `s`.`sub_id` DESC LIMIT 200")->rows;

			foreach ($rows as $r) {
				$data['subscriptions'][] = [
					'sub_id'     => (int)$r['sub_id'],
					'customer'   => $r['customer'] ?: $r['email'],
					'name'       => $r['name'],
					'amount'     => $r['amount'] . ' ' . $r['currency_code'],
					'status'     => $this->language->get('status_' . str_replace('-', '_', $r['status'])),
					'code'       => $r['status'],
					'next'       => (int)$r['next'] ? gmdate('Y-m-d', (int)$r['next']) : '',
					'payments'   => (int)$r['payments'],
					'order'      => $this->url->link('sale/order.info', $token . '&order_id=' . (int)$r['order_id']),
					'order_id'   => (int)$r['order_id'],
					'renewal'    => (int)$r['renewal_order_id'] ? $this->url->link('sale/order.info', $token . '&order_id=' . (int)$r['renewal_order_id']) : '',
					'renewal_id' => (int)$r['renewal_order_id'],
					'can_cancel' => in_array($r['status'], ['active', 'suspended'], true)
				];
			}
		}

		$data['user_token'] = $this->session->data['user_token'];
		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/blokbay_subscriptions/payment/blokbay_subscriptions', $data));
	}

	public function save(): void {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/blokbay_subscriptions/payment/blokbay_subscriptions')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$post = $this->request->post;

		foreach (['invoice_days', 'grace_days', 'expire_days'] as $k) {
			$v = isset($post['payment_blokbay_subscriptions_' . $k]) ? trim((string)$post['payment_blokbay_subscriptions_' . $k]) : '';

			if (!ctype_digit($v) || (int)$v > 365) {
				$json['error'][str_replace('_', '-', $k)] = $this->language->get('error_days');
			}
		}

		$reminders = isset($post['payment_blokbay_subscriptions_reminder_days']) ? trim((string)$post['payment_blokbay_subscriptions_reminder_days']) : '';

		if ($reminders !== '' && !preg_match('/^\d{1,3}(\s*,\s*\d{1,3})*$/', $reminders)) {
			$json['error']['reminder-days'] = $this->language->get('error_reminders');
		}

		if (!$json) {
			$this->load->model('setting/setting');

			$settings = [
				'payment_blokbay_subscriptions_status'        => !empty($post['payment_blokbay_subscriptions_status']) ? '1' : '0',
				'payment_blokbay_subscriptions_sort_order'    => (string)(int)($post['payment_blokbay_subscriptions_sort_order'] ?? 0),
				'payment_blokbay_subscriptions_invoice_days'  => (string)(int)$post['payment_blokbay_subscriptions_invoice_days'],
				'payment_blokbay_subscriptions_reminder_days' => $reminders,
				'payment_blokbay_subscriptions_grace_days'    => (string)(int)$post['payment_blokbay_subscriptions_grace_days'],
				'payment_blokbay_subscriptions_expire_days'   => (string)(int)$post['payment_blokbay_subscriptions_expire_days'],
				// Secrets created at install: kept.
				'payment_blokbay_subscriptions_link_secret'   => (string)$this->config->get('payment_blokbay_subscriptions_link_secret'),
				'payment_blokbay_subscriptions_cron_key'      => (string)$this->config->get('payment_blokbay_subscriptions_cron_key')
			];

			$this->model_setting_setting->editSetting('payment_blokbay_subscriptions', $settings);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Cancel from the list: same rules as the customer (usable until the end of the paid period). The open renewal order, if any,
	 * gets the "Expired" status of the Blokbay settings.
	 */
	public function cancel(): void {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/blokbay_subscriptions/payment/blokbay_subscriptions')) {
			$json['error'] = $this->language->get('error_permission');
		}

		$sub_id = isset($this->request->post['sub_id']) ? (int)$this->request->post['sub_id'] : 0;
		$sub = $sub_id ? $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_sub` WHERE `sub_id` = '" . $sub_id . "'")->row : [];

		if (!$json && !$sub) {
			$json['error'] = $this->language->get('error_not_found');
		}

		if (!$json) {
			require_once DIR_EXTENSION . 'blokbay_subscriptions/system/library/blokbay_subs_schedule.php';

			$status = \BlokbaySubsSchedule::statusAfterCancel(['status' => $sub['status'], 'next' => (int)$sub['next']], time());

			if ($status === '') {
				$json['error'] = $this->language->get('error_not_found');
			} else {
				$renewal = (int)$sub['renewal_order_id'];

				if ($renewal) {
					$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_sub_renewal` SET `status` = 'cancelled' WHERE `order_id` = '" . $renewal . "' AND `status` = 'open'");

					if ($this->db->countAffected() > 0) {
						$expired = (int)($this->config->get('payment_blokbay_expired_status_id') ?: 14);

						$this->db->query("UPDATE `" . DB_PREFIX . "order` SET `order_status_id` = '" . $expired . "', `date_modified` = NOW() WHERE `order_id` = '" . $renewal . "'");
						$this->db->query("INSERT INTO `" . DB_PREFIX . "order_history` SET `order_id` = '" . $renewal . "', `order_status_id` = '" . $expired . "', `notify` = '0', `comment` = 'Blokbay: crypto subscription #" . $sub_id . " cancelled by the store, renewal no longer due.', `date_added` = NOW()");
					}
				}

				$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_sub` SET `status` = '" . $this->db->escape($status) . "', `renewal_order_id` = '0', `ended` = '" . ($status === 'cancelled' ? time() : 0) . "', `date_modified` = NOW() WHERE `sub_id` = '" . $sub_id . "'");

				$json['success'] = $this->language->get('status_' . str_replace('-', '_', $status));
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function install(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "blokbay_sub` (
			`sub_id` INT(11) NOT NULL AUTO_INCREMENT,
			`order_id` INT(11) NOT NULL,
			`order_product_id` INT(11) NOT NULL,
			`customer_id` INT(11) NOT NULL,
			`store_id` INT(11) NOT NULL DEFAULT '0',
			`email` VARCHAR(96) NOT NULL,
			`language_code` VARCHAR(10) NOT NULL DEFAULT '',
			`currency_code` VARCHAR(3) NOT NULL,
			`currency_value` DECIMAL(15,8) NOT NULL DEFAULT '1.00000000',
			`product_id` INT(11) NOT NULL,
			`name` VARCHAR(255) NOT NULL,
			`quantity` INT(4) NOT NULL DEFAULT '1',
			`subscription_plan_id` INT(11) NOT NULL DEFAULT '0',
			`unit_price` DECIMAL(15,4) NOT NULL,
			`unit_tax` DECIMAL(15,4) NOT NULL DEFAULT '0.0000',
			`trial_unit_price` DECIMAL(15,4) NOT NULL DEFAULT '0.0000',
			`trial_unit_tax` DECIMAL(15,4) NOT NULL DEFAULT '0.0000',
			`amount` VARCHAR(20) NOT NULL,
			`trial_amount` VARCHAR(20) NOT NULL DEFAULT '0',
			`frequency` VARCHAR(16) NOT NULL,
			`cycle` INT(4) NOT NULL DEFAULT '1',
			`trial_frequency` VARCHAR(16) NOT NULL DEFAULT 'month',
			`trial_cycle` INT(4) NOT NULL DEFAULT '1',
			`trial_count` INT(4) NOT NULL DEFAULT '0',
			`duration` INT(4) NOT NULL DEFAULT '0',
			`status` VARCHAR(16) NOT NULL,
			`next` INT(11) NOT NULL DEFAULT '0',
			`anchor` INT(2) NOT NULL DEFAULT '0',
			`payments` INT(4) NOT NULL DEFAULT '0',
			`renewal_order_id` INT(11) NOT NULL DEFAULT '0',
			`reminders` VARCHAR(64) NOT NULL DEFAULT '',
			`suspended` INT(11) NOT NULL DEFAULT '0',
			`ended` INT(11) NOT NULL DEFAULT '0',
			`native_subscription_id` INT(11) NOT NULL DEFAULT '0',
			`date_added` DATETIME NOT NULL,
			`date_modified` DATETIME NOT NULL,
			PRIMARY KEY (`sub_id`),
			UNIQUE KEY `order_line` (`order_id`, `order_product_id`),
			KEY `customer_id` (`customer_id`),
			KEY `status` (`status`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "blokbay_sub_renewal` (
			`renewal_id` INT(11) NOT NULL AUTO_INCREMENT,
			`sub_id` INT(11) NOT NULL,
			`order_id` INT(11) NOT NULL,
			`number` INT(4) NOT NULL,
			`due` INT(11) NOT NULL,
			`amount` VARCHAR(20) NOT NULL,
			`status` VARCHAR(10) NOT NULL DEFAULT 'open',
			`date_added` DATETIME NOT NULL,
			`paid_at` DATETIME NULL,
			PRIMARY KEY (`renewal_id`),
			UNIQUE KEY `order_id` (`order_id`),
			KEY `sub_id` (`sub_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

		$this->load->model('setting/event');

		// Model events: "order.addHistory" since OpenCart 4.1, "order/addHistory" in 4.0.2.x.
		$m = version_compare(VERSION, '4.1.0.0', '>=') ? '.' : '/';

		$events = [
			['blokbay_subscriptions_paid', 'Blokbay crypto subscriptions: a paid order starts or renews the subscription.', 'catalog/model/checkout/order' . $m . 'addHistory/after', 'extension/blokbay_subscriptions/event/blokbay_subscriptions.orderHistory'],
			['blokbay_subscriptions_core_cron', 'Blokbay crypto subscriptions: kept out of the OpenCart subscription cron (renewals are paid from the link).', 'catalog/model/checkout/subscription' . $m . 'getSubscriptions/after', 'extension/blokbay_subscriptions/event/blokbay_subscriptions.hideFromCoreCron'],
			['blokbay_subscriptions_account', 'Blokbay crypto subscriptions: link in the customer account.', 'catalog/view/account/account/after', 'extension/blokbay_subscriptions/event/blokbay_subscriptions.accountLink']
		];

		foreach ($events as $e) {
			$this->model_setting_event->deleteEventByCode($e[0]);
			$this->model_setting_event->addEvent(['code' => $e[0], 'description' => $e[1], 'trigger' => $e[2], 'action' => $e[3], 'status' => 1, 'sort_order' => 0]);
		}

		$this->load->model('setting/cron');

		$this->model_setting_cron->deleteCronByCode('blokbay_subscriptions');
		$this->model_setting_cron->addCron('blokbay_subscriptions', 'Blokbay crypto subscriptions: renewal orders, payment links, reminders, suspension and expiry.', 'hour', 'extension/blokbay_subscriptions/cron/renewals', true);

		$this->load->model('setting/setting');

		if (!$this->config->get('payment_blokbay_subscriptions_link_secret')) {
			$this->model_setting_setting->editSetting('payment_blokbay_subscriptions', [
				'payment_blokbay_subscriptions_status'        => '0',
				'payment_blokbay_subscriptions_sort_order'    => '0',
				'payment_blokbay_subscriptions_invoice_days'  => '3',
				'payment_blokbay_subscriptions_reminder_days' => '0, 3',
				'payment_blokbay_subscriptions_grace_days'    => '7',
				'payment_blokbay_subscriptions_expire_days'   => '14',
				'payment_blokbay_subscriptions_link_secret'   => bin2hex(random_bytes(32)),
				'payment_blokbay_subscriptions_cron_key'      => bin2hex(random_bytes(16))
			]);
		}
	}

	public function uninstall(): void {
		$this->load->model('setting/event');

		foreach (['blokbay_subscriptions_paid', 'blokbay_subscriptions_core_cron', 'blokbay_subscriptions_account'] as $code) {
			$this->model_setting_event->deleteEventByCode($code);
		}

		$this->load->model('setting/cron');

		$this->model_setting_cron->deleteCronByCode('blokbay_subscriptions');

		// The tables stay: they link the orders to the subscriptions.
	}
}
