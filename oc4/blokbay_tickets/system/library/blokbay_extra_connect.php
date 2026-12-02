<?php
/**
 * "Connect with Blokbay" for the extras (subscriptions, tickets, donations).
 *
 * The extras have no keys of their own: they use the keys, the webhook and the connection of the "Blokbay crypto payments" extension.
 * This helper shows, on the settings page of an extra, the status panel and the "Connect with Blokbay" box of that extension (same
 * library, same texts in the language of the admin) and points every button to the routes of that extension: the state, the verifier,
 * the permission check, the user token and the saving of the keys all stay in the main extension. Nothing is duplicated here.
 *
 * @author  Blokbay
 * @license MIT
 */
if (!class_exists('BlokbayExtraConnect', false)) {
	/**
	 * Properties of the registry, read through __get().
	 *
	 * @property \Opencart\System\Engine\Config $config
	 * @property \Opencart\System\Library\DB $db
	 * @property \Opencart\System\Library\Language $language
	 * @property \Opencart\System\Library\Session $session
	 * @property \Opencart\System\Library\Url $url
	 */
	class BlokbayExtraConnect {
		private $registry;

		public function __construct($registry) {
			$this->registry = $registry;
		}

		public function __get($key) {
			return $this->registry->get($key);
		}

		/**
		 * @return bool the main extension is installed and has the one-click connection (1.3.0 or later)
		 */
		public function available(): bool {
			$file = DIR_EXTENSION . 'blokbay/admin/controller/payment/blokbay.php';

			// The library of the one-click connection and the "connect" action exist from the main extension 1.3.0 on.
			return is_file($file) && is_file(DIR_EXTENSION . 'blokbay/system/library/blokbay_connect.php') && strpos((string)file_get_contents($file), 'public function connect(') !== false;
		}

		private function link(string $method, string $args = ''): string {
			return str_replace('&amp;', '&', $this->url->link('extension/blokbay/payment/blokbay' . ($method !== '' ? '.' . $method : ''), 'user_token=' . $this->session->data['user_token'] . $args));
		}

		/**
		 * Server switch of the connection, cached as the main extension does (6 hours when on, 15 minutes when off or unreachable).
		 */
		private function status(\BlokbayConnect $connect): array {
			$cached = json_decode((string)$this->config->get('blokbay_connect_status'), true);

			if (is_array($cached) && isset($cached['base'], $cached['t']) && $cached['base'] === $connect->base() && (int)$cached['t'] > time() - (!empty($cached['connect']) ? 21600 : 900)) {
				return $cached;
			}

			$status = $connect->status() + ['base' => $connect->base(), 't' => time()];

			$this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = 'blokbay_connect' AND `key` = 'blokbay_connect_status'");
			$this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = 'blokbay_connect', `key` = 'blokbay_connect_status', `value` = '" . $this->db->escape((string)json_encode($status)) . "', `serialized` = '0'");

			return $status;
		}

		/**
		 * Status panel and connection box of the main extension; '' when it is not available (the caller shows the old notice).
		 */
		public function html(): string {
			if (!$this->available()) {
				return '';
			}

			require_once DIR_EXTENSION . 'blokbay/system/library/blokbay_connect.php';

			$connect = new \BlokbayConnect((string)$this->config->get('payment_blokbay_api_base'), (string)$this->language->get('code'));
			$status = $this->status($connect);
			$sk = (string)$this->config->get('payment_blokbay_secret_key');
			$start = $this->link('connect');
			$html = '';

			if ($sk !== '') {
				$port = (int)parse_url(HTTP_CATALOG, PHP_URL_PORT);
				$host = (string)parse_url(HTTP_CATALOG, PHP_URL_HOST) . ($port ? ':' . $port : '');
				$html .= $connect->statusPanel($connect->account($sk), (int)$this->config->get('blokbay_connect_webhook_seen'), $host, !empty($status['connect']) ? $start : $connect->base() . '/dashboard/gateway#keys');
			}

			$info = json_decode((string)$this->config->get('blokbay_connect_connected'), true);

			return $html . $connect->box($sk !== '', is_array($info) && !empty($info['email']) ? (string)$info['email'] : '', $status, $start, [
				'action' => $this->link('express'),
				'fields' => '',
				'email'  => (string)$this->config->get('config_email')
			]);
		}
	}
}
