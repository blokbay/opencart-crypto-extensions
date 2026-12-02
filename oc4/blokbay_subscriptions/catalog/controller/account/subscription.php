<?php
namespace Opencart\Catalog\Controller\Extension\BlokbaySubscriptions\Account;
/**
 * Class Subscription
 *
 * "Crypto subscriptions" page of the customer account: status, next payment, "Pay now" for an open renewal, cancel.
 * URL: index.php?route=extension/blokbay_subscriptions/account/subscription
 *
 * @author  Blokbay
 * @license MIT
 */
class Subscription extends \Opencart\System\Engine\Controller {
	public function index(): void {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$language = (string)$this->config->get('config_language');

		if (!$this->customer->isLogged()) {
			$this->session->data['redirect'] = $this->url->link('extension/blokbay_subscriptions/account/subscription', 'language=' . $language);

			$this->response->redirect($this->url->link('account/login', 'language=' . $language));

			return;
		}

		$this->load->model('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$model = $this->model_extension_blokbay_subscriptions_payment_blokbay_subscriptions;
		$model->lib();

		$this->document->setTitle($this->language->get('heading_account'));

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/home', 'language=' . $language)],
			['text' => $this->language->get('text_account'), 'href' => $this->url->link('account/account', 'language=' . $language . (isset($this->session->data['customer_token']) ? '&customer_token=' . $this->session->data['customer_token'] : ''))],
			['text' => $this->language->get('heading_account'), 'href' => $this->url->link('extension/blokbay_subscriptions/account/subscription', 'language=' . $language)]
		];

		if (empty($this->session->data['blokbay_subs_token'])) {
			$this->session->data['blokbay_subs_token'] = bin2hex(random_bytes(16));
		}

		$t = $model->texts($language);
		$cfg = $model->renewalConfig();
		$data['subscriptions'] = [];

		foreach ($model->getCustomerSubs((int)$this->customer->getId()) as $sub) {
			$open = $model->openRenewal($sub);
			list($amount) = \BlokbaySubsSchedule::term($sub, (int)$sub['payments'] + 1);

			if ($sub['status'] === 'active' && $open) {
				$next = sprintf($t['text_due'], gmdate('Y-m-d', (int)$sub['next']), gmdate('Y-m-d', \BlokbaySubsSchedule::payBy($sub, $cfg)));
			} elseif ($sub['status'] === 'active') {
				$next = gmdate('Y-m-d', (int)$sub['next']);
			} elseif ($sub['status'] === 'suspended') {
				$next = sprintf($t['text_expires'], gmdate('Y-m-d', \BlokbaySubsSchedule::expiresAt($sub, $cfg)));
			} elseif ($sub['status'] === 'pending-cancel') {
				$next = sprintf($t['text_until'], gmdate('Y-m-d', (int)$sub['next']));
			} else {
				$next = '';
			}

			$data['subscriptions'][] = [
				'sub_id'      => (int)$sub['sub_id'],
				'name'        => $sub['name'],
				'amount'      => $model->money((string)$amount, (string)$sub['currency_code']),
				'period'      => $model->periodText($sub, $t),
				'status_code' => $sub['status'],
				'status'      => isset($t['status_' . str_replace('-', '_', $sub['status'])]) ? $t['status_' . str_replace('-', '_', $sub['status'])] : $sub['status'],
				'next'        => $next,
				'pay'         => $open ? $model->payUrl($open, (int)$sub['customer_id'], $language) : '',
				'can_cancel'  => in_array($sub['status'], ['active', 'suspended'], true)
			];
		}

		$data['success'] = '';

		if (isset($this->session->data['blokbay_subs_success'])) {
			$data['success'] = $this->session->data['blokbay_subs_success'];

			unset($this->session->data['blokbay_subs_success']);
		}

		$data['cancel'] = $this->url->link('extension/blokbay_subscriptions/account/subscription.cancel', 'language=' . $language);
		$data['token'] = $this->session->data['blokbay_subs_token'];
		$data['continue'] = $this->url->link('account/account', 'language=' . $language . (isset($this->session->data['customer_token']) ? '&customer_token=' . $this->session->data['customer_token'] : ''));

		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		foreach (['heading_account', 'text_intro', 'text_empty', 'text_confirm_cancel', 'column_product', 'column_amount', 'column_status', 'column_next', 'button_pay_now', 'button_cancel', 'button_continue'] as $k) {
			$data[$k] = $this->language->get($k);
		}

		$data['heading_title'] = $data['heading_account'];

		$this->response->setOutput($this->load->view('extension/blokbay_subscriptions/account/subscription', $data));
	}

	/** Cancel (form of the page, POST with the token of the session, only the customer's own subscriptions). */
	public function cancel(): void {
		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$language = (string)$this->config->get('config_language');
		$back = $this->url->link('extension/blokbay_subscriptions/account/subscription', 'language=' . $language);
		$sub_id = isset($this->request->post['sub_id']) ? (int)$this->request->post['sub_id'] : 0;
		$token = isset($this->request->post['token']) ? (string)$this->request->post['token'] : '';

		if ($this->customer->isLogged() && $this->request->server['REQUEST_METHOD'] === 'POST' && !empty($this->session->data['blokbay_subs_token']) && hash_equals((string)$this->session->data['blokbay_subs_token'], $token)) {
			$this->load->model('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

			$model = $this->model_extension_blokbay_subscriptions_payment_blokbay_subscriptions;
			$sub = $model->getSub($sub_id);

			if ($sub && (int)$sub['customer_id'] === (int)$this->customer->getId()) {
				$status = $model->cancel($sub_id);

				if ($status === 'pending-cancel') {
					$this->session->data['blokbay_subs_success'] = sprintf($this->language->get('text_cancel_end'), gmdate('Y-m-d', (int)$sub['next']));
				} elseif ($status === 'cancelled') {
					$this->session->data['blokbay_subs_success'] = $this->language->get('text_cancelled');
				}
			}
		}

		$this->response->redirect($back);
	}
}
