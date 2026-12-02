<?php
namespace Opencart\Catalog\Controller\Extension\BlokbayDonations\Module;
/**
 * Class BlokbayDonations
 *
 * index:   the "Donate in crypto" box (layout module: suggested amounts, amount chosen by the donor, purpose).
 * donate:  checks the donation on the server (amount from the settings of the module, never from the browser) and opens the Blokbay
 *          payment page.
 * thanks:  return page after the payment (status asked to Blokbay).
 * webhook: signed events of the donations (reached through the webhook URL of the Blokbay crypto payments extension).
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbayDonations extends \Opencart\System\Engine\Controller {
	/** @param array<string, mixed> $setting */
	public function index(array $setting = []): string {
		$this->load->language('extension/blokbay_donations/module/blokbay_donations');
		$this->load->model('extension/blokbay_donations/module/blokbay_donations');

		$model = $this->model_extension_blokbay_donations_module_blokbay_donations;
		$module_id = isset($setting['module_id']) ? (int)$setting['module_id'] : 0;
		$s = $module_id ? $model->moduleSettings($module_id) : [];

		if (!$s || !$this->config->get('payment_blokbay_secret_key')) {
			return '';
		}

		if (empty($this->session->data['blokbay_donations_token'])) {
			$this->session->data['blokbay_donations_token'] = bin2hex(random_bytes(16));
		}

		$data['module_id'] = $module_id;
		$data['title'] = $s['title'] !== '' ? $s['title'] : $this->language->get('heading_title');
		$data['text'] = $s['text'] !== '' ? $s['text'] : $this->language->get('text_default');
		$data['currency'] = $s['currency'];
		$data['presets'] = [];

		foreach ($s['presets'] as $m) {
			$v = \BlokbayDonations::minorStr($m, $s['decimals']);
			$data['presets'][] = ['value' => $v, 'label' => $this->currency->format((float)$v, $s['currency'], 1.0)];
		}

		$data['custom'] = $s['custom'];
		$data['min'] = \BlokbayDonations::minorStr($s['min'], $s['decimals']);
		$data['max'] = \BlokbayDonations::minorStr($s['max'], $s['decimals']);
		$data['step'] = $s['decimals'] ? '0.' . str_repeat('0', $s['decimals'] - 1) . '1' : '1';
		$data['range'] = sprintf($this->language->get('text_range'), $this->currency->format((float)$data['min'], $s['currency'], 1.0), $this->currency->format((float)$data['max'], $s['currency'], 1.0));
		$data['purposes'] = $s['purposes'];
		$data['purpose_free'] = $s['purpose_free'];
		$data['token'] = $this->session->data['blokbay_donations_token'];
		$data['action'] = $this->url->link('extension/blokbay_donations/module/blokbay_donations.donate', 'language=' . $this->config->get('config_language'));

		foreach (['entry_amount', 'entry_custom', 'entry_purpose', 'entry_name', 'entry_email', 'text_choose', 'text_note', 'button_donate'] as $k) {
			$data[$k] = $this->language->get($k);
		}

		return $this->load->view('extension/blokbay_donations/module/blokbay_donations', $data);
	}

	public function donate(): void {
		$this->load->language('extension/blokbay_donations/module/blokbay_donations');
		$this->load->model('extension/blokbay_donations/module/blokbay_donations');

		$model = $this->model_extension_blokbay_donations_module_blokbay_donations;
		$model->lib();

		$post = $this->request->post;
		$json = [];
		$module_id = isset($post['module_id']) ? (int)$post['module_id'] : 0;
		$s = $module_id ? $model->moduleSettings($module_id) : [];
		$token = isset($post['token']) ? (string)$post['token'] : '';
		$language = (string)$this->config->get('config_language');

		if ($this->request->server['REQUEST_METHOD'] !== 'POST' || !$s || !$this->config->get('payment_blokbay_secret_key') || empty($this->session->data['blokbay_donations_token']) || !hash_equals((string)$this->session->data['blokbay_donations_token'], $token)) {
			$json['error'] = $this->language->get('error_form');
		}

		if (!$json) {
			$res = \BlokbayDonations::check($s, $post['amount'] ?? '', $post['custom_amount'] ?? '', $post['purpose'] ?? '');

			if (isset($res['error'])) {
				$min = $this->currency->format((float)\BlokbayDonations::minorStr($s['min'], $s['decimals']), $s['currency'], 1.0);
				$max = $this->currency->format((float)\BlokbayDonations::minorStr($s['max'], $s['decimals']), $s['currency'], 1.0);
				$json['error'] = sprintf($this->language->get('error_' . $res['error']), $min, $max);
			}
		}

		$email = trim((string)($post['email'] ?? ''));

		if (!$json && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$json['error'] = $this->language->get('error_email');
		}

		$ip = (string)\BlokbayDonations::clientIp((array)$this->request->server);

		if (!$json && !$model->allowDonation($ip)) {
			$json['error'] = $this->language->get('error_rate');
		}

		if (!$json) {
			$amount = \BlokbayDonations::minorStr($res['amount'], $s['decimals']);
			$name = \BlokbayDonations::cleanText($post['name'] ?? '', 80);
			$d = $model->addDonation($module_id, $amount, $s['currency'], $res['purpose'], $name, $email, $language, $ip);
			$key = \BlokbayDonations::key($d['donation_id'], $d['token'], $model->secret());
			$back = isset($this->request->server['HTTP_REFERER']) && strpos((string)$this->request->server['HTTP_REFERER'], (string)$this->config->get('config_url')) === 0 ? (string)$this->request->server['HTTP_REFERER'] : $this->url->link('common/home', 'language=' . $language);

			$fields = [
				'amount'      => $amount,
				'currency'    => $s['currency'],
				'reference'   => 'donation-' . $d['donation_id'],
				'description' => 'Donation' . ($res['purpose'] !== '' ? ': ' . $res['purpose'] : ''),
				'url_success' => str_replace('&amp;', '&', $this->url->link('extension/blokbay_donations/module/blokbay_donations.thanks', 'language=' . $language . '&donation_id=' . $d['donation_id'] . '&key=' . $key, true)),
				'url_cancel'  => str_replace('&amp;', '&', $back)
			];

			if ($email !== '') {
				$fields['customer_email'] = $email;
			}

			$shop = substr(hash('sha256', (defined('HTTP_SERVER') ? HTTP_SERVER : '') . '|' . DB_DATABASE . '|' . DB_PREFIX), 0, 10);
			$p = $model->api()->createPayment($fields, 'ocd-' . $shop . '-' . $d['donation_id'] . '-' . $d['token']);

			if (empty($p['id']) || empty($p['url']) || !is_string($p['id']) || !is_string($p['url']) || (isset($p['amount']) && (string)$p['amount'] !== $amount)) {
				$this->log->write('Blokbay donations: payment not created for donation ' . $d['donation_id'] . ' (' . (isset($p['error']) && is_string($p['error']) ? $p['error'] : 'error') . ')');

				$json['error'] = $this->language->get(isset($p['error']) && $p['error'] === 'amount' ? 'error_api_amount' : 'error_create');
			} else {
				$model->setPayment($d['donation_id'], $p['id']);

				$json['redirect'] = $p['url'];
			}
		}

		if (!empty($this->request->server['HTTP_X_REQUESTED_WITH'])) {
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
		} elseif (isset($json['redirect'])) {
			$this->response->redirect($json['redirect']);
		} else {
			$this->page($this->language->get('heading_title'), $json['error'], 'danger');
		}
	}

	public function thanks(): void {
		$this->load->language('extension/blokbay_donations/module/blokbay_donations');
		$this->load->model('extension/blokbay_donations/module/blokbay_donations');

		$model = $this->model_extension_blokbay_donations_module_blokbay_donations;
		$model->lib();

		$id = isset($this->request->get['donation_id']) ? (int)$this->request->get['donation_id'] : 0;
		$key = isset($this->request->get['key']) ? (string)$this->request->get['key'] : '';
		$row = $id ? $model->getDonation($id) : [];

		if (!$row || $key === '' || !hash_equals(\BlokbayDonations::key($id, (string)$row['token'], $model->secret()), $key)) {
			$this->page($this->language->get('heading_title'), $this->language->get('error_link'), 'danger');

			return;
		}

		if ($row['status'] !== 'paid' && $row['payment_id'] !== '') {
			$p = $model->api()->getPayment((string)$row['payment_id']);

			if (isset($p['id'], $p['status']) && $p['id'] === $row['payment_id']) {
				$model->apply($p);
				$row = $model->getDonation($id);

				if ($p['status'] === 'expired') {
					$this->page($this->language->get('heading_title'), $this->language->get('text_expired'), 'warning');

					return;
				}
			}
		}

		$amount = $this->currency->format((float)$row['amount'], (string)$row['currency'], 1.0);

		$this->page($this->language->get('text_thanks_title'), sprintf($this->language->get($row['status'] === 'paid' ? 'text_thanks_paid' : 'text_thanks_pending'), $amount), 'success');
	}

	public function webhook(): void {
		$raw = (string)file_get_contents('php://input');
		$sig = isset($this->request->server['HTTP_BLOKBAY_SIGNATURE']) ? (string)$this->request->server['HTTP_BLOKBAY_SIGNATURE'] : '';
		$code = 200;
		$msg = 'ok';

		$this->load->model('extension/blokbay_donations/module/blokbay_donations');

		$model = $this->model_extension_blokbay_donations_module_blokbay_donations;
		$model->lib();

		if (!\BlokbayApi::verifySignature($raw, $sig, (string)$this->config->get('payment_blokbay_webhook_secret'))) {
			$code = 400;
			$msg = 'bad signature';
		} else {
			$ev = json_decode($raw, true);
			$pk = trim((string)$this->config->get('payment_blokbay_public_key'));

			if (!is_array($ev) || empty($ev['type'])) {
				$code = 400;
				$msg = 'bad payload';
			} elseif ($pk !== '' && (!isset($ev['account']) || $ev['account'] !== $pk)) {
				$code = 400;
				$msg = 'other account';
			} elseif ($ev['type'] === 'ping') {
				$msg = 'pong';
			} elseif (isset($ev['data']['id']) && is_string($ev['data']['id']) && $model->getByPayment($ev['data']['id'])) {
				$msg = $model->apply($ev['data']);
			} elseif (is_file(DIR_EXTENSION . 'blokbay/catalog/controller/payment/blokbay.php')) {
				// Not a donation: the event belongs to the orders of the Blokbay crypto payments extension.
				$this->load->controller('extension/blokbay/payment/blokbay.webhook');

				return;
			} else {
				$msg = 'unknown payment';
			}
		}

		http_response_code($code);

		$this->response->addHeader('Content-Type: text/plain; charset=utf-8');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput($msg);
	}

	private function page(string $title, string $text, string $type): void {
		$this->document->setTitle($title);

		$data['heading_title'] = $title;
		$data['text'] = $text;
		$data['type'] = $type;
		$data['continue'] = $this->url->link('common/home', 'language=' . $this->config->get('config_language'));
		$data['button_continue'] = $this->language->get('button_continue');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->setOutput($this->load->view('extension/blokbay_donations/module/blokbay_donations_page', $data));
	}
}
