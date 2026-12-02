<?php
namespace Opencart\Catalog\Controller\Extension\BlokbayTickets\Checkout;
use Opencart\Catalog\Model\Extension\BlokbayTickets\Module\BlokbayTickets as TM;
/**
 * Class BlokbayTickets
 *
 * Takes the place of the "Pay with crypto" button of the Blokbay crypto payments extension when the order contains tickets of an event
 * with shares (event "confirm" of this extension): same checks, same payments table, same return page and webhook, plus the "split"
 * field. Orders without shares never come here.
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbayTickets extends \Opencart\System\Engine\Controller {
	public function confirm(): void {
		$this->load->language('extension/blokbay/payment/blokbay');

		$json = [];
		$order_info = [];

		if (isset($this->session->data['order_id'])) {
			$this->load->model('checkout/order');

			$order_info = $this->model_checkout_order->getOrder((int)$this->session->data['order_id']);
		}

		if (!$order_info) {
			$json['error'] = $this->language->get('error_order');
		} elseif (!isset($this->session->data['payment_method']['code']) || $this->session->data['payment_method']['code'] != 'blokbay.blokbay') {
			$json['error'] = $this->language->get('error_payment_method');
		}

		$this->load->model('extension/blokbay_tickets/module/blokbay_tickets');

		$model = $this->model_extension_blokbay_tickets_module_blokbay_tickets;
		$model->lib();

		$currency = $order_info ? strtoupper((string)$order_info['currency_code']) : '';

		if (!$json && !\BlokbayApi::supported($currency)) {
			$json['error'] = $this->language->get('error_currency');
		}

		if (!$json) {
			$this->load->model('extension/blokbay/payment/blokbay');

			$gw = $this->model_extension_blokbay_payment_blokbay;
			$order_id = (int)$order_info['order_id'];
			$dec = \BlokbayApi::$currencies[$currency];
			$amount = \BlokbayApi::amount((float)$order_info['total'] * (float)$order_info['currency_value'], $currency);
			$total = \BlokbayTicketsShares::to_minor($amount, $dec);
			$attempt = $gw->countPayments($order_id);
			$language = 'language=' . $this->config->get('config_language');
			$main = \BlokbayTicketsWallet::normalize((string)$this->config->get('module_blokbay_tickets_main_wallet'));

			$plan = $model->plan($order_info);
			$reason = $plan['mode'] === 'manual' ? (string)$plan['error'] : '';

			if ($plan['mode'] === 'split' && $model->splitOff()) {
				$reason = 'split_unavailable';
			}

			$fields = [
				'amount'         => $amount,
				'currency'       => $currency,
				'reference'      => (string)$order_id,
				'description'    => 'Tickets, order ' . $order_id,
				'customer_email' => (string)$order_info['email'],
				'url_success'    => str_replace('&amp;', '&', $this->url->link('extension/blokbay/payment/blokbay.callback', $language . '&order_id=' . $order_id, true)),
				'url_cancel'     => str_replace('&amp;', '&', $this->url->link('checkout/checkout', $language, true))
			];

			$shop = substr(hash('sha256', (defined('HTTP_SERVER') ? HTTP_SERVER : '') . '|' . DB_DATABASE . '|' . DB_PREFIX), 0, 10);
			$base = 'oct-' . $shop . '-' . $order_id . '-' . (int)strtotime((string)$order_info['date_added']) . '-' . $amount . ($currency === 'USD' ? '' : '-' . $currency) . '-' . $attempt;
			$res = [];
			$split = false;

			if ($plan['mode'] === 'split' && $reason === '') {
				$fields['split'] = TM::apiSplit($plan, $dec);
				$res = $this->create($fields, $base . '-' . substr(md5(json_encode($fields['split'])), 0, 10));

				if (!empty($res['id'])) {
					$split = true;
					$model->setSplitState('on');
				} else {
					$reason = $res['error'];

					if ($reason === 'split_unavailable') {
						$model->setSplitState('off');
					}

					$this->log->write('Blokbay tickets: order ' . $order_id . ' not split (' . $reason . ')');

					unset($fields['split']);

					if (!in_array($reason, TM::$fallback, true)) {
						$json['error'] = $this->language->get('error_create');
					}
				}
			}

			if (!$json && !$split) {
				$res = $this->create($fields, $base);

				if (empty($res['id'])) {
					$this->log->write('Blokbay tickets: payment not created for order ' . $order_id . ' (' . $res['error'] . ')');

					$json['error'] = $this->language->get('error_create');
				}
			}

			if (!$json) {
				$gw->addPayment($res['id'], $order_id, $amount);

				$stored = TM::storedPlan($plan, $dec, $split, $reason, $main);

				$model->saveTicketOrder($order_id, $res['id'], $stored, $currency, $total);

				$pending = (int)$this->config->get('payment_blokbay_pending_status_id');

				if ((int)$order_info['order_status_id'] !== $pending) {
					$this->model_checkout_order->addHistory($order_id, $pending, 'Blokbay: ' . $res['id'] . ($split ? ' (split)' : ''));
				}

				if ($reason !== '' && $stored['recipients']) {
					$this->load->language('extension/blokbay_tickets/module/blokbay_tickets');

					$this->db->query("INSERT INTO `" . DB_PREFIX . "order_history` SET `order_id` = '" . $order_id . "', `order_status_id` = '" . $pending . "', `notify` = '0', `comment` = '" . $this->db->escape(sprintf($this->language->get('text_manual_note'), $model->reasonText($reason), $model->partsText($stored, $currency))) . "', `date_added` = NOW()");
				}

				$json['redirect'] = $res['url'];
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Calls the API; when the answer for the same key does not match the order (or has expired), creates a new payment.
	 *
	 * @param array<string, mixed> $fields
	 *
	 * @return array<string, string> id and url, or error
	 */
	private function create(array $fields, string $key): array {
		$model = $this->model_extension_blokbay_tickets_module_blokbay_tickets;
		$api = new \BlokbayApi((string)$this->config->get('payment_blokbay_secret_key'), (string)$this->config->get('payment_blokbay_api_base'));

		$res = $api->createPayment($fields, $key);

		if (!empty($res['id']) && (!TM::matches($res, $fields) || (isset($res['status']) && $res['status'] === 'expired'))) {
			$res = $api->createPayment($fields, $key . '-' . time());
		}

		if (empty($res['id']) || empty($res['url']) || !is_string($res['id']) || !is_string($res['url']) || !preg_match('/^gp_[a-z0-9]+$/', $res['id']) || !TM::matches($res, $fields)) {
			return ['error' => isset($res['error']) && is_string($res['error']) ? preg_replace('/[^a-z0-9_]/', '', $res['error']) : 'error'];
		}

		return ['id' => $res['id'], 'url' => $res['url']];
	}
}
