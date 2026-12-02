<?php
namespace Opencart\Catalog\Controller\Extension\BlokbaySubscriptions\Payment;
/**
 * Class BlokbaySubscriptions
 *
 * confirm: first payment of a subscription at checkout (Blokbay payment page, return through the "Blokbay crypto payments" extension).
 * pay:     the "Pay now" link of the renewal emails and of the account page: always opens a valid Blokbay payment for the renewal order.
 * callback: return from the Blokbay payment page after a renewal payment.
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbaySubscriptions extends \Opencart\System\Engine\Controller {
	public function index(): string {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$data['language'] = $this->config->get('config_language');

		return $this->load->view('extension/blokbay_subscriptions/payment/blokbay_subscriptions', $data);
	}

	public function confirm(): void {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$json = [];
		$order_info = [];

		if (isset($this->session->data['order_id'])) {
			$this->load->model('checkout/order');

			$order_info = $this->model_checkout_order->getOrder((int)$this->session->data['order_id']);
		}

		if (!$order_info) {
			$json['error'] = $this->language->get('error_order');
		} elseif (!isset($this->session->data['payment_method']['code']) || $this->session->data['payment_method']['code'] != 'blokbay_subscriptions.blokbay_subscriptions') {
			$json['error'] = $this->language->get('error_payment_method');
		} elseif (!(int)$order_info['customer_id']) {
			$json['error'] = $this->language->get('error_login');
		}

		if (!$json) {
			$this->load->model('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

			$model = $this->model_extension_blokbay_subscriptions_payment_blokbay_subscriptions;
			$language = 'language=' . $this->config->get('config_language');
			$order_id = (int)$order_info['order_id'];

			if (!$model->gateway()) {
				$json['error'] = $this->language->get('error_gateway');
			} else {
				$res = $model->startPayment(
					$order_info,
					str_replace('&amp;', '&', $this->url->link('extension/blokbay/payment/blokbay.callback', $language . '&order_id=' . $order_id, true)),
					str_replace('&amp;', '&', $this->url->link('checkout/checkout', $language, true)),
					'Subscription, order ' . $order_id
				);

				if (isset($res['url'])) {
					$json['redirect'] = $res['url'];
				} elseif (isset($res['error']) && $res['error'] === 'currency') {
					$json['error'] = $this->language->get('error_currency');
				} else {
					$json['error'] = $this->language->get('error_create');
				}
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/** "Pay now": checks the key of the link, then sends the customer to an open Blokbay payment of the renewal order. */
	public function pay(): void {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');
		$this->load->model('extension/blokbay_subscriptions/payment/blokbay_subscriptions');
		$this->load->model('checkout/order');

		$model = $this->model_extension_blokbay_subscriptions_payment_blokbay_subscriptions;
		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;
		$key = isset($this->request->get['key']) ? (string)$this->request->get['key'] : '';
		$order_info = $order_id ? $this->model_checkout_order->getOrder($order_id) : [];
		$language = (string)$this->config->get('config_language');

		if (!$order_info || $key === '' || !hash_equals($model->linkKey($order_id, (int)$order_info['customer_id']), $key)) {
			$this->message($this->language->get('error_link'), 404);

			return;
		}

		$renewal = $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_sub_renewal` WHERE `order_id` = '" . (int)$order_id . "'")->row;

		if (!$renewal || $renewal['status'] === 'paid' || $model->isPaidStatus((int)$order_info['order_status_id'])) {
			$this->session->data['blokbay_subs_success'] = $this->language->get('text_paid');
			$this->response->redirect($model->accountUrl($language));

			return;
		}

		if ($renewal['status'] !== 'open') {
			$this->message($this->language->get('error_not_due'), 410);

			return;
		}

		// An open payment that is still valid is reused; an expired one (or none) is replaced by a new payment.
		$row = $model->latestPayment($order_id);

		if ($row && $row['status'] === 'pending') {
			$p = $model->api()->getPayment((string)$row['payment_id']);

			if (isset($p['id'], $p['status']) && $p['id'] === $row['payment_id']) {
				if ($p['status'] === 'paid') {
					$model->gateway()->apply($p);
					$this->session->data['blokbay_subs_success'] = $this->language->get('text_paid');
					$this->response->redirect($model->accountUrl($language));

					return;
				}

				if ($p['status'] === 'pending' && !empty($p['url']) && is_string($p['url'])) {
					$this->response->redirect($p['url']);

					return;
				}
			}
		}

		$back = 'language=' . $language . '&order_id=' . $order_id . '&key=' . $key;
		$res = $model->startPayment(
			$order_info,
			str_replace('&amp;', '&', $this->url->link('extension/blokbay_subscriptions/payment/blokbay_subscriptions.callback', $back, true)),
			$model->accountUrl($language),
			'Subscription renewal, order ' . $order_id
		);

		if (empty($res['url'])) {
			$this->message($this->language->get('error_create'), 503);

			return;
		}

		$this->response->redirect($res['url']);
	}

	/** Return from the Blokbay payment page after a renewal: status asked to Blokbay (the webhook may arrive later). */
	public function callback(): void {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');
		$this->load->model('extension/blokbay_subscriptions/payment/blokbay_subscriptions');
		$this->load->model('checkout/order');

		$model = $this->model_extension_blokbay_subscriptions_payment_blokbay_subscriptions;
		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;
		$key = isset($this->request->get['key']) ? (string)$this->request->get['key'] : '';
		$id = isset($this->request->get['blokbay_payment']) ? (string)$this->request->get['blokbay_payment'] : '';
		$order_info = $order_id ? $this->model_checkout_order->getOrder($order_id) : [];
		$language = (string)$this->config->get('config_language');

		if ($order_info && $key !== '' && hash_equals($model->linkKey($order_id, (int)$order_info['customer_id']), $key) && $id !== '' && $model->gateway()) {
			$row = $model->gateway()->getPayment($id);

			if ($row && (int)$row['order_id'] === $order_id) {
				$p = $model->api()->getPayment($id);

				if (isset($p['id'], $p['status']) && $p['id'] === $id) {
					if ($p['status'] === 'paid') {
						$model->gateway()->apply($p);
					}

					$this->session->data['blokbay_subs_success'] = $this->language->get($p['status'] === 'paid' ? 'text_paid' : 'text_confirming');
				}
			}
		}

		$this->response->redirect($model->accountUrl($language));
	}

	private function message(string $text, int $code): void {
		http_response_code($code);

		$data['heading_title'] = $this->language->get('heading_account');
		$data['text'] = $text;
		$data['account'] = $this->url->link('extension/blokbay_subscriptions/account/subscription', 'language=' . $this->config->get('config_language'));
		$data['button_account'] = $this->language->get('heading_account');
		$data['header'] = $this->load->controller('common/header');
		$data['footer'] = $this->load->controller('common/footer');
		$data['column_left'] = '';
		$data['column_right'] = '';
		$data['content_top'] = '';
		$data['content_bottom'] = '';

		$this->response->setOutput($this->load->view('extension/blokbay_subscriptions/payment/blokbay_subscriptions_message', $data));
	}
}
