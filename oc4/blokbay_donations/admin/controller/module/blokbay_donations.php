<?php
namespace Opencart\Admin\Controller\Extension\BlokbayDonations\Module;
/**
 * Class BlokbayDonations
 *
 * Extensions > Extensions > Modules > Blokbay crypto donations: one module per donation box (amounts, purpose), to place in any layout
 * position (Design > Layouts), and the list of the donations received.
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbayDonations extends \Opencart\System\Engine\Controller {
	const CODE = 'blokbay_donations.blokbay_donations';

	private function lib(): void {
		require_once DIR_EXTENSION . 'blokbay_donations/system/library/blokbay_api.php';
		require_once DIR_EXTENSION . 'blokbay_donations/system/library/blokbay_donations_lib.php';
	}

	public function index(): void {
		$this->load->language('extension/blokbay_donations/module/blokbay_donations');
		$this->lib();

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];
		$module_id = isset($this->request->get['module_id']) ? (int)$this->request->get['module_id'] : 0;

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=module')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/blokbay_donations/module/blokbay_donations', $token . ($module_id ? '&module_id=' . $module_id : ''))]
		];

		$data['save'] = $this->url->link('extension/blokbay_donations/module/blokbay_donations.save', $token . ($module_id ? '&module_id=' . $module_id : ''));
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');
		$data['gateway'] = $this->url->link('extension/blokbay/payment/blokbay', $token);
		$data['layouts'] = $this->url->link('design/layout', $token);
		// Status panel and "Connect with Blokbay" of the main extension (the extras use its keys): '' when it is missing or older than 1.3.0.
		require_once DIR_EXTENSION . 'blokbay_donations/system/library/blokbay_extra_connect.php';

		$data['blokbay_connect'] = (new \BlokbayExtraConnect($this->registry))->html();
		$data['gateway_missing'] = !is_file(DIR_EXTENSION . 'blokbay/admin/controller/payment/blokbay.php') || (!$this->config->get('payment_blokbay_secret_key') && $data['blokbay_connect'] === '');
		$data['webhook_url'] = HTTP_CATALOG . 'index.php?route=extension/blokbay/payment/blokbay.webhook';

		$info = [];

		if ($module_id) {
			$this->load->model('setting/module');

			$info = $this->model_setting_module->getModule($module_id);
		}

		$defaults = ['name' => $this->language->get('text_default_name'), 'status' => 1, 'title' => '', 'text' => '', 'currency' => in_array(strtoupper((string)$this->config->get('config_currency')), array_keys(\BlokbayApi::$currencies), true) ? strtoupper((string)$this->config->get('config_currency')) : 'USD', 'presets' => '10, 25, 50, 100', 'custom' => 1, 'min' => '5', 'max' => '10000', 'purposes' => '', 'purpose_free' => 1];

		foreach ($defaults as $k => $v) {
			$data[$k] = isset($info[$k]) ? $info[$k] : $v;
		}

		$data['module_id'] = $module_id;
		$data['currencies'] = array_keys(\BlokbayApi::$currencies);

		// Donations received (all the boxes), newest first, with the totals paid per currency.
		$data['donations'] = [];
		$data['totals'] = [];

		if ($this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . 'blokbay_donation') . "'")->num_rows) {
			foreach ($this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_donation` WHERE `status` <> 'new' ORDER BY `donation_id` DESC LIMIT 200")->rows as $r) {
				$data['donations'][] = [
					'donation_id' => (int)$r['donation_id'],
					'date'        => $r['date_added'],
					'amount'      => $r['amount'] . ' ' . $r['currency'],
					'purpose'     => $r['purpose'],
					'name'        => $r['name'],
					'email'       => $r['email'],
					'status'      => $this->language->get('status_' . $r['status']),
					'code'        => $r['status'],
					'paid'        => $r['status'] === 'paid' ? trim($r['coin'] . ' ' . $r['network']) : '',
					'payment_id'  => $r['payment_id']
				];
			}

			foreach ($this->db->query("SELECT `currency`, COUNT(*) AS `n`, `amount` FROM `" . DB_PREFIX . "blokbay_donation` WHERE `status` = 'paid' GROUP BY `currency`, `amount`")->rows as $r) {
				$dec = isset(\BlokbayApi::$currencies[$r['currency']]) ? \BlokbayApi::$currencies[$r['currency']] : 2;

				if (!isset($data['totals'][$r['currency']])) {
					$data['totals'][$r['currency']] = ['minor' => 0, 'count' => 0, 'dec' => $dec];
				}

				$data['totals'][$r['currency']]['minor'] += (int)$r['n'] * \BlokbayDonations::toMinor($r['amount'], $dec);
				$data['totals'][$r['currency']]['count'] += (int)$r['n'];
			}

			foreach ($data['totals'] as $cur => $t) {
				$data['totals'][$cur] = sprintf($this->language->get('text_total'), $t['count'], \BlokbayDonations::minorStr($t['minor'], $t['dec']) . ' ' . $cur);
			}
		}

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/blokbay_donations/module/blokbay_donations', $data));
	}

	public function save(): void {
		$this->load->language('extension/blokbay_donations/module/blokbay_donations');
		$this->lib();

		$json = [];
		$post = $this->request->post;
		$module_id = !empty($post['module_id']) ? (int)$post['module_id'] : (isset($this->request->get['module_id']) ? (int)$this->request->get['module_id'] : 0);

		if (!$this->user->hasPermission('modify', 'extension/blokbay_donations/module/blokbay_donations')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$name = trim((string)($post['name'] ?? ''));

		if (mb_strlen($name) < 3 || mb_strlen($name) > 64) {
			$json['error']['name'] = $this->language->get('error_name');
		}

		$currency = strtoupper((string)($post['currency'] ?? ''));
		$dec = isset(\BlokbayApi::$currencies[$currency]) ? \BlokbayApi::$currencies[$currency] : 2;
		$min = \BlokbayDonations::toMinor($post['min'] ?? '', $dec);
		$max = \BlokbayDonations::toMinor($post['max'] ?? '', $dec);

		if (!isset(\BlokbayApi::$currencies[$currency])) {
			$json['error']['currency'] = $this->language->get('error_currency');
		}

		if ($min <= 0) {
			$json['error']['min'] = $this->language->get('error_min_setting');
		}

		if ($max <= 0 || $max < $min) {
			$json['error']['max'] = $this->language->get('error_max_setting');
		}

		$custom = !empty($post['custom']);
		$clean = \BlokbayDonations::settings(['currency' => $currency, 'presets' => (string)($post['presets'] ?? ''), 'custom' => $custom, 'min' => $post['min'] ?? '', 'max' => $post['max'] ?? ''], \BlokbayApi::$currencies);

		if (!$json && !$clean['presets'] && !$custom) {
			$json['error']['presets'] = $this->language->get('error_presets');
		}

		if (!$json) {
			$this->load->model('setting/module');

			$setting = [
				'name'         => $name,
				'status'       => !empty($post['status']) ? 1 : 0,
				'title'        => \BlokbayDonations::cleanText($post['title'] ?? '', 120),
				'text'         => \BlokbayDonations::cleanText($post['text'] ?? '', 500),
				'currency'     => $currency,
				'presets'      => implode(', ', array_map(function ($m) use ($dec) { return \BlokbayDonations::minorStr($m, $dec); }, $clean['presets'])),
				'custom'       => $custom ? 1 : 0,
				'min'          => \BlokbayDonations::minorStr($min, $dec),
				'max'          => \BlokbayDonations::minorStr($max, $dec),
				'purposes'     => implode("\n", \BlokbayDonations::settings(['purposes' => (string)($post['purposes'] ?? '')], \BlokbayApi::$currencies)['purposes']),
				'purpose_free' => !empty($post['purpose_free']) ? 1 : 0
			];

			if (!$module_id) {
				$module_id = $this->model_setting_module->addModule(self::CODE, $setting);
			}

			$this->model_setting_module->editModule($module_id, $setting + ['module_id' => $module_id]);

			$json['success'] = $this->language->get('text_success');
			$json['module_id'] = $module_id;
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function install(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "blokbay_donation` (
			`donation_id` INT(11) NOT NULL AUTO_INCREMENT,
			`module_id` INT(11) NOT NULL,
			`amount` VARCHAR(20) NOT NULL,
			`currency` VARCHAR(3) NOT NULL,
			`purpose` VARCHAR(255) NOT NULL DEFAULT '',
			`name` VARCHAR(80) NOT NULL DEFAULT '',
			`email` VARCHAR(96) NOT NULL DEFAULT '',
			`language_code` VARCHAR(10) NOT NULL DEFAULT '',
			`token` VARCHAR(32) NOT NULL,
			`payment_id` VARCHAR(40) NOT NULL DEFAULT '',
			`status` VARCHAR(10) NOT NULL DEFAULT 'new',
			`coin` VARCHAR(16) NOT NULL DEFAULT '',
			`network` VARCHAR(32) NOT NULL DEFAULT '',
			`tx` VARCHAR(120) NOT NULL DEFAULT '',
			`date_added` DATETIME NOT NULL,
			`paid_at` DATETIME NULL,
			`ip_hash` VARCHAR(64) NOT NULL DEFAULT '',
			PRIMARY KEY (`donation_id`),
			KEY `ip_hash` (`ip_hash`, `date_added`),
			KEY `payment_id` (`payment_id`),
			KEY `status` (`status`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

		$this->load->model('setting/event');

		$this->model_setting_event->deleteEventByCode('blokbay_donations_webhook');
		$this->model_setting_event->addEvent(['code' => 'blokbay_donations_webhook', 'description' => 'Blokbay crypto donations: signed events of the donations, from the webhook URL of the Blokbay crypto payments extension.', 'trigger' => 'catalog/controller/extension/blokbay/payment/blokbay.webhook/before', 'action' => 'extension/blokbay_donations/event/blokbay_donations.webhook', 'status' => 1, 'sort_order' => 0]);

		$this->load->model('setting/setting');

		if (!$this->config->get('module_blokbay_donations_secret')) {
			$this->model_setting_setting->editSetting('module_blokbay_donations', ['module_blokbay_donations_secret' => bin2hex(random_bytes(32))]);
		}
	}

	public function uninstall(): void {
		$this->load->model('setting/event');

		$this->model_setting_event->deleteEventByCode('blokbay_donations_webhook');

		// The table stays: it is the record of the donations received.
	}
}
