<?php
namespace Opencart\Catalog\Controller\Extension\BlokbaySubscriptions\Event;
/**
 * Class BlokbaySubscriptions
 *
 * Events registered when the payment method is installed:
 * - orderHistory (catalog/model/checkout/order.addHistory/after): a paid order starts or renews the crypto subscription;
 * - hideFromCoreCron (catalog/model/checkout/subscription.getSubscriptions/after): the OpenCart subscription cron never charges a
 *   Blokbay subscription (there is nothing to charge: the customer pays each renewal from the link);
 * - accountLink (catalog/view/account/account/after): "Crypto subscriptions" link in the customer account.
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbaySubscriptions extends \Opencart\System\Engine\Controller {
	/**
	 * @param string            $route
	 * @param array<int, mixed> $args  order_id, order_status_id, comment, notify, override
	 * @param mixed             $output
	 */
	public function orderHistory(string &$route, array &$args, &$output): void {
		$order_id = isset($args[0]) ? (int)$args[0] : 0;

		if ($order_id > 0) {
			$this->load->model('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

			$this->model_extension_blokbay_subscriptions_payment_blokbay_subscriptions->orderPaid($order_id);
		}
	}

	/**
	 * @param string            $route
	 * @param array<int, mixed> $args
	 * @param mixed             $output list of subscriptions
	 */
	public function hideFromCoreCron(string &$route, array &$args, &$output): void {
		if (!is_array($output)) {
			return;
		}

		foreach ($output as $key => $row) {
			$method = isset($row['payment_method']) ? $row['payment_method'] : '';

			if (is_string($method)) {
				$method = json_decode($method, true);
			}

			$code = is_array($method) && isset($method['code']) ? (string)$method['code'] : (isset($row['payment_code']) ? (string)$row['payment_code'] : '');

			if (strpos($code, 'blokbay_subscriptions') === 0) {
				unset($output[$key]);
			}
		}

		$output = array_values($output);
	}

	/**
	 * @param string               $route
	 * @param array<string, mixed> $data
	 * @param mixed                $output HTML of the account page
	 */
	public function accountLink(string &$route, array &$data, &$output): void {
		if (!is_string($output) || strpos($output, 'blokbay_subscriptions/account/subscription') !== false) {
			return;
		}

		$this->load->language('extension/blokbay_subscriptions/payment/blokbay_subscriptions');

		$link = '<li><a href="' . $this->url->link('extension/blokbay_subscriptions/account/subscription', 'language=' . $this->config->get('config_language')) . '">' . htmlspecialchars($this->language->get('heading_account'), ENT_QUOTES, 'UTF-8') . '</a></li>';

		// After the OpenCart "Subscriptions" link when the theme has it, otherwise after the orders link.
		$new = preg_replace('#(<li>\s*<a href="[^"]*route=account/subscription[^"]*"[^>]*>.*?</a>\s*</li>)#s', '$1' . $link, $output, 1, $count);

		if (!$count) {
			$new = preg_replace('#(<li>\s*<a href="[^"]*route=account/order[^"]*"[^>]*>.*?</a>\s*</li>)#s', '$1' . $link, $output, 1, $count);
		}

		if ($count) {
			$output = $new;
		}
	}
}
