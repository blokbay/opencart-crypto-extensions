<?php
namespace Opencart\Catalog\Controller\Extension\BlokbayDonations\Event;
/**
 * Class BlokbayDonations
 *
 * Event "webhook" (catalog/controller/extension/blokbay/payment/blokbay.webhook/before): Blokbay sends every event of the account to
 * one webhook URL, the one of the Blokbay crypto payments extension. Signed events of a donation are passed to the donation webhook;
 * all the others stay with the payment extension.
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbayDonations extends \Opencart\System\Engine\Controller {
	/**
	 * @param string            $route
	 * @param array<int, mixed> $args
	 *
	 * @return \Opencart\System\Engine\Action|null OpenCart 4.0.2.x follows the returned action, 4.1 the changed route.
	 */
	public function webhook(string &$route, array &$args) {
		$raw = (string)file_get_contents('php://input');
		$sig = isset($this->request->server['HTTP_BLOKBAY_SIGNATURE']) ? (string)$this->request->server['HTTP_BLOKBAY_SIGNATURE'] : '';

		require_once DIR_EXTENSION . 'blokbay_donations/system/library/blokbay_api.php';

		if ($raw === '' || !\BlokbayApi::verifySignature($raw, $sig, (string)$this->config->get('payment_blokbay_webhook_secret'))) {
			return null;
		}

		$ev = json_decode($raw, true);
		$id = is_array($ev) && isset($ev['data']['id']) && is_string($ev['data']['id']) ? $ev['data']['id'] : '';

		if ($id === '') {
			return null;
		}

		$row = $this->db->query("SELECT `donation_id` FROM `" . DB_PREFIX . "blokbay_donation` WHERE `payment_id` = '" . $this->db->escape($id) . "'")->row;

		if (!$row) {
			return null;
		}

		$route = 'extension/blokbay_donations/module/blokbay_donations.webhook';

		return new \Opencart\System\Engine\Action($route);
	}
}
