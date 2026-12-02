<?php
namespace Opencart\Catalog\Controller\Extension\BlokbaySubscriptions\Cron;
/**
 * Class Renewals
 *
 * Hourly renewal check of the crypto subscriptions (renewal orders, "Pay now" emails, reminders, suspension, expiry, missed webhooks).
 * - OpenCart cron (System > Maintenance > Cron Jobs, entry "blokbay_subscriptions", every hour): calls index().
 * - Server cron without the OpenCart cron: index.php?route=extension/blokbay_subscriptions/cron/renewals.run&key=KEY (key shown in the
 *   settings of the payment method).
 *
 * @author  Blokbay
 * @license MIT
 */
class Renewals extends \Opencart\System\Engine\Controller {
	public function index(int $cron_id = 0, string $code = '', string $cycle = '', string $date_added = '', string $date_modified = ''): void {
		if ($cron_id <= 0) {
			return; // Called from the address bar: use run() with the key.
		}

		$this->load->model('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$this->model_extension_blokbay_subscriptions_payment_blokbay_subscriptions->run();
	}

	public function run(): void {
		$key = isset($this->request->get['key']) ? (string)$this->request->get['key'] : '';
		$secret = (string)$this->config->get('payment_blokbay_subscriptions_cron_key');

		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');

		if ($secret === '' || $key === '' || !hash_equals($secret, $key)) {
			http_response_code(403);

			$this->response->setOutput(json_encode(['error' => 'key']));

			return;
		}

		$this->load->model('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$this->response->setOutput(json_encode($this->model_extension_blokbay_subscriptions_payment_blokbay_subscriptions->run()));
	}
}
