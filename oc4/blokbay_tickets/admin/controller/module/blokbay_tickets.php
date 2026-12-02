<?php
namespace Opencart\Admin\Controller\Extension\BlokbayTickets\Module;
/**
 * Class BlokbayTickets
 *
 * Extensions > Extensions > Modules > Blokbay crypto tickets: main wallet, shares of each ticket product (organizer, venue, partners,
 * at most 7 wallets with the main one) and the summary of the paid orders per event.
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbayTickets extends \Opencart\System\Engine\Controller {
	private function lib(): void {
		require_once DIR_EXTENSION . 'blokbay_tickets/system/library/blokbay_api.php';
		require_once DIR_EXTENSION . 'blokbay_tickets/system/library/blokbay_tickets_lib.php';
	}

	public function index(): void {
		$this->load->language('extension/blokbay_tickets/module/blokbay_tickets');
		$this->lib();

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=module')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/blokbay_tickets/module/blokbay_tickets', $token)]
		];

		$data['save'] = $this->url->link('extension/blokbay_tickets/module/blokbay_tickets.save', $token);
		$data['save_event'] = str_replace('&amp;', '&', $this->url->link('extension/blokbay_tickets/module/blokbay_tickets.saveEvent', $token));
		$data['delete_event'] = str_replace('&amp;', '&', $this->url->link('extension/blokbay_tickets/module/blokbay_tickets.deleteEvent', $token));
		$data['autocomplete'] = str_replace('&amp;', '&', $this->url->link('catalog/product.autocomplete', $token));
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');
		$data['gateway'] = $this->url->link('extension/blokbay/payment/blokbay', $token);
		// Status panel and "Connect with Blokbay" of the main extension (the extras use its keys): '' when it is missing or older than 1.3.0.
		require_once DIR_EXTENSION . 'blokbay_tickets/system/library/blokbay_extra_connect.php';

		$data['blokbay_connect'] = (new \BlokbayExtraConnect($this->registry))->html();
		$data['gateway_missing'] = !is_file(DIR_EXTENSION . 'blokbay/admin/controller/payment/blokbay.php') || (!$this->config->get('payment_blokbay_secret_key') && $data['blokbay_connect'] === '');
		$data['split_off'] = $this->config->get('module_blokbay_tickets_split_state') === 'off';

		$data['module_blokbay_tickets_status'] = (int)$this->config->get('module_blokbay_tickets_status');
		$data['module_blokbay_tickets_main_wallet'] = (string)$this->config->get('module_blokbay_tickets_main_wallet');
		$data['module_blokbay_tickets_main_name'] = (string)$this->config->get('module_blokbay_tickets_main_name');
		$data['max_partners'] = \BlokbayTicketsShares::MAX_PARTNERS;

		$data['events'] = [];

		$rows = $this->db->query("SELECT `e`.*, `pd`.`name` AS `product_name` FROM `" . DB_PREFIX . "blokbay_ticket_event` `e` LEFT JOIN `" . DB_PREFIX . "product_description` `pd` ON (`pd`.`product_id` = `e`.`product_id` AND `pd`.`language_id` = '" . (int)$this->config->get('config_language_id') . "') ORDER BY `e`.`event_id` DESC")->rows;

		foreach ($rows as $r) {
			$partners = json_decode((string)$r['partners'], true);
			$partners = is_array($partners) ? $partners : [];
			$sum = 0;
			$list = [];

			foreach ($partners as $p) {
				$sum += (int)$p['bps'];
				$list[] = ['name' => $p['name'], 'wallet' => $p['wallet'], 'share' => \BlokbayTicketsShares::pct($p['bps'])];
			}

			$data['events'][] = [
				'event_id'         => (int)$r['event_id'],
				'product_id'       => (int)$r['product_id'],
				'product_name'     => (string)$r['product_name'],
				'name'             => (string)$r['name'],
				'organizer_name'   => (string)$r['organizer_name'],
				'organizer_wallet' => (string)$r['organizer_wallet'],
				'organizer_share'  => \BlokbayTicketsShares::pct(10000 - $sum),
				'partners'         => $list,
				'json'             => json_encode(['event_id' => (int)$r['event_id'], 'product_id' => (int)$r['product_id'], 'product_name' => (string)$r['product_name'], 'name' => (string)$r['name'], 'organizer_name' => (string)$r['organizer_name'], 'organizer_wallet' => (string)$r['organizer_wallet'], 'partners' => $list])
			];
		}

		$data['summary'] = $this->summary();
		$data['user_token'] = $this->session->data['user_token'];
		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/blokbay_tickets/module/blokbay_tickets', $data));
	}

	/**
	 * Paid orders per event and currency: tickets sold, gross amount, net part of each wallet (after the shared 1%), orders split
	 * automatically and orders with parts to pay by hand.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function summary(): array {
		$rows = $this->db->query("SELECT `t`.* FROM `" . DB_PREFIX . "blokbay_ticket_order` `t` INNER JOIN `" . DB_PREFIX . "blokbay_payment` `p` ON (`p`.`payment_id` = `t`.`payment_id`) WHERE `p`.`status` = 'paid' ORDER BY `t`.`order_id`")->rows;
		$out = [];

		foreach ($rows as $row) {
			$plan = json_decode((string)$row['plan'], true);

			if (!is_array($plan) || empty($plan['events'])) {
				continue;
			}

			$dec = (int)$plan['decimals'];

			foreach ($plan['events'] as $key => $e) {
				$k = $key . '|' . $row['currency'];

				if (!isset($out[$k])) {
					$out[$k] = ['name' => $e['name'], 'currency' => $row['currency'], 'dec' => $dec, 'orders' => 0, 'qty' => 0, 'gross' => 0, 'split' => 0, 'manual' => 0, 'parts' => []];
				}

				$out[$k]['orders']++;
				$out[$k]['qty'] += (int)$e['qty'];
				$out[$k]['gross'] += (int)$e['gross'];
				$out[$k][$row['mode'] === 'split' ? 'split' : 'manual']++;

				foreach ($e['parts'] as $p) {
					$w = $p['wallet'] !== '' ? strtolower($p['wallet']) : 'main';

					if (!isset($out[$k]['parts'][$w])) {
						$out[$k]['parts'][$w] = ['name' => $p['name'], 'wallet' => $p['wallet'] !== '' ? $p['wallet'] : $this->language->get('text_main_wallet'), 'net' => 0];
					}

					$out[$k]['parts'][$w]['net'] += (int)$p['net'];
				}
			}
		}

		$list = [];

		foreach ($out as $s) {
			$parts = [];

			foreach ($s['parts'] as $p) {
				$parts[] = ['name' => $p['name'], 'wallet' => $p['wallet'], 'net' => \BlokbayTicketsShares::minor_str($p['net'], $s['dec']) . ' ' . $s['currency']];
			}

			$list[] = ['name' => $s['name'], 'currency' => $s['currency'], 'orders' => $s['orders'], 'qty' => $s['qty'], 'gross' => \BlokbayTicketsShares::minor_str($s['gross'], $s['dec']) . ' ' . $s['currency'], 'split' => $s['split'], 'manual' => $s['manual'], 'parts' => $parts];
		}

		return $list;
	}

	public function save(): void {
		$this->load->language('extension/blokbay_tickets/module/blokbay_tickets');
		$this->lib();

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/blokbay_tickets/module/blokbay_tickets')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$raw = isset($this->request->post['module_blokbay_tickets_main_wallet']) ? trim((string)$this->request->post['module_blokbay_tickets_main_wallet']) : '';
		$wallet = $raw === '' ? '' : \BlokbayTicketsWallet::normalize($raw);

		if ($raw !== '' && $wallet === '') {
			$json['error']['main-wallet'] = $this->language->get('error_wallet_' . \BlokbayTicketsWallet::problem($raw));
		}

		if (!$json) {
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('module_blokbay_tickets', [
				'module_blokbay_tickets_status'      => !empty($this->request->post['module_blokbay_tickets_status']) ? '1' : '0',
				'module_blokbay_tickets_main_wallet' => $wallet,
				'module_blokbay_tickets_main_name'   => \BlokbayTicketsShares::clean_name($this->request->post['module_blokbay_tickets_main_name'] ?? ''),
				'module_blokbay_tickets_split_state' => (string)$this->config->get('module_blokbay_tickets_split_state'),
				'module_blokbay_tickets_split_off_until' => '0'
			]);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/** Saves the shares of one ticket product (event). Errors per row: 0 = organizer, 1-6 = partners. */
	public function saveEvent(): void {
		$this->load->language('extension/blokbay_tickets/module/blokbay_tickets');
		$this->lib();

		$json = [];
		$post = $this->request->post;

		if (!$this->user->hasPermission('modify', 'extension/blokbay_tickets/module/blokbay_tickets')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$product_id = isset($post['product_id']) ? (int)$post['product_id'] : 0;
		$event_id = isset($post['event_id']) ? (int)$post['event_id'] : 0;

		if (!$json) {
			$this->load->model('catalog/product');

			if (!$product_id || !$this->model_catalog_product->getProduct($product_id)) {
				$json['error']['product'] = $this->language->get('error_product');
			} else {
				$other = $this->db->query("SELECT `event_id` FROM `" . DB_PREFIX . "blokbay_ticket_event` WHERE `product_id` = '" . $product_id . "' AND `event_id` <> '" . $event_id . "'")->row;

				if ($other) {
					$json['error']['product'] = $this->language->get('error_product_used');
				}
			}
		}

		$res = \BlokbayTicketsShares::normalize([
			'organizer_name'   => isset($post['organizer_name']) ? (string)$post['organizer_name'] : '',
			'organizer_wallet' => isset($post['organizer_wallet']) ? (string)$post['organizer_wallet'] : '',
			'partners'         => isset($post['partners']) && is_array($post['partners']) ? array_slice(array_values($post['partners']), 0, 12) : []
		]);

		foreach ($res['errors'] as $e) {
			$json['error']['row-' . (int)$e['row']] = $this->language->get('error_' . $e['code']);
		}

		if (!$json) {
			$c = $res['config'];
			$set = "`product_id` = '" . $product_id . "', `name` = '" . $this->db->escape(\BlokbayTicketsShares::clean_name($post['name'] ?? '')) . "', `organizer_name` = '" . $this->db->escape($c['organizer_name']) . "', `organizer_wallet` = '" . $this->db->escape($c['organizer_wallet']) . "', `partners` = '" . $this->db->escape(json_encode($c['partners'])) . "', `date_modified` = NOW()";

			if ($event_id) {
				$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_ticket_event` SET " . $set . " WHERE `event_id` = '" . $event_id . "'");
			} else {
				$this->db->query("INSERT INTO `" . DB_PREFIX . "blokbay_ticket_event` SET " . $set . ", `date_added` = NOW()");
			}

			$sum = array_sum(array_column($c['partners'], 'bps'));

			$json['success'] = sprintf($this->language->get('text_event_saved'), \BlokbayTicketsShares::pct(10000 - $sum));
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function deleteEvent(): void {
		$this->load->language('extension/blokbay_tickets/module/blokbay_tickets');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/blokbay_tickets/module/blokbay_tickets')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$this->db->query("DELETE FROM `" . DB_PREFIX . "blokbay_ticket_event` WHERE `event_id` = '" . (int)($this->request->post['event_id'] ?? 0) . "'");

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function install(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "blokbay_ticket_event` (
			`event_id` INT(11) NOT NULL AUTO_INCREMENT,
			`product_id` INT(11) NOT NULL,
			`name` VARCHAR(80) NOT NULL DEFAULT '',
			`organizer_name` VARCHAR(80) NOT NULL DEFAULT '',
			`organizer_wallet` VARCHAR(42) NOT NULL DEFAULT '',
			`partners` TEXT NOT NULL,
			`date_added` DATETIME NOT NULL,
			`date_modified` DATETIME NOT NULL,
			PRIMARY KEY (`event_id`),
			UNIQUE KEY `product_id` (`product_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "blokbay_ticket_order` (
			`order_id` INT(11) NOT NULL,
			`payment_id` VARCHAR(40) NOT NULL,
			`mode` VARCHAR(10) NOT NULL,
			`reason` VARCHAR(40) NOT NULL DEFAULT '',
			`plan` MEDIUMTEXT NOT NULL,
			`currency` VARCHAR(3) NOT NULL,
			`total` BIGINT NOT NULL,
			`date_added` DATETIME NOT NULL,
			PRIMARY KEY (`order_id`),
			KEY `payment_id` (`payment_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

		$m = version_compare(VERSION, '4.1.0.0', '>=') ? '.' : '/';

		$this->load->model('setting/event');

		$events = [
			['blokbay_tickets_confirm', 'Blokbay crypto tickets: split payment for orders with tickets of an event with shares.', 'catalog/controller/extension/blokbay/payment/blokbay.confirm/before', 'extension/blokbay_tickets/event/blokbay_tickets.confirm'],
			['blokbay_tickets_verify', 'Blokbay crypto tickets: a paid split payment must have the recipients sent for the order.', 'catalog/model/extension/blokbay/payment/blokbay' . $m . 'apply/before', 'extension/blokbay_tickets/event/blokbay_tickets.verify']
		];

		foreach ($events as $e) {
			$this->model_setting_event->deleteEventByCode($e[0]);
			$this->model_setting_event->addEvent(['code' => $e[0], 'description' => $e[1], 'trigger' => $e[2], 'action' => $e[3], 'status' => 1, 'sort_order' => 0]);
		}
	}

	public function uninstall(): void {
		$this->load->model('setting/event');

		$this->model_setting_event->deleteEventByCode('blokbay_tickets_confirm');
		$this->model_setting_event->deleteEventByCode('blokbay_tickets_verify');

		// The tables stay: shares and order plans remain available after a reinstall.
	}
}
