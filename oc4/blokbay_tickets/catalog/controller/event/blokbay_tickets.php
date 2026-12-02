<?php
namespace Opencart\Catalog\Controller\Extension\BlokbayTickets\Event;
use Opencart\Catalog\Model\Extension\BlokbayTickets\Module\BlokbayTickets as TM;
/**
 * Class BlokbayTickets
 *
 * Events registered when the module is installed:
 * - confirm (catalog/controller/extension/blokbay/payment/blokbay.confirm/before): orders with tickets of an event with shares are
 *   paid through checkout/blokbay_tickets.confirm (split payment); all the other orders keep the normal Blokbay payment.
 * - verify (catalog/model/extension/blokbay/payment/blokbay.apply/before): a paid split payment marks the order paid only when its
 *   recipients are exactly those sent for the order.
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbayTickets extends \Opencart\System\Engine\Controller {
	/**
	 * @param string            $route
	 * @param array<int, mixed> $args
	 *
	 * @return \Opencart\System\Engine\Action|null OpenCart 4.0.2.x follows the returned action, 4.1 the changed route.
	 */
	public function confirm(string &$route, array &$args) {
		if (empty($this->session->data['order_id']) || !$this->config->get('module_blokbay_tickets_status')) {
			return null;
		}

		$this->load->model('checkout/order');

		$order_info = $this->model_checkout_order->getOrder((int)$this->session->data['order_id']);

		if (!$order_info) {
			return null;
		}

		$this->load->model('extension/blokbay_tickets/module/blokbay_tickets');

		if (!$this->model_extension_blokbay_tickets_module_blokbay_tickets->hasEvents($order_info)) {
			return null;
		}

		$route = 'extension/blokbay_tickets/checkout/blokbay_tickets.confirm';

		return new \Opencart\System\Engine\Action($route);
	}

	/**
	 * @param string            $route
	 * @param array<int, mixed> $args  [0] = Blokbay payment (webhook data or API answer)
	 */
	public function verify(string &$route, array &$args): void {
		$p = isset($args[0]) && is_array($args[0]) ? $args[0] : [];

		if (empty($p['id']) || !is_string($p['id']) || !isset($p['status']) || $p['status'] !== 'paid') {
			return;
		}

		$row = $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_ticket_order` WHERE `payment_id` = '" . $this->db->escape($p['id']) . "'")->row;

		if (!$row) {
			return;
		}

		$this->load->model('extension/blokbay_tickets/module/blokbay_tickets');

		$model = $this->model_extension_blokbay_tickets_module_blokbay_tickets;
		$model->lib();

		$stored = json_decode((string)$row['plan'], true);
		$got = TM::paymentRecipients($p);

		if ($row['mode'] === 'split') {
			$want = TM::sentRecipients(is_array($stored) && isset($stored['recipients']) ? $stored['recipients'] : []);

			if (is_array($got)) {
				ksort($got);
			}

			ksort($want);
			$ok = $got === $want;
		} else {
			$ok = $got === null;
		}

		if (!$ok) {
			// Not the payment that was sent for this order: the order is not marked paid.
			$this->log->write('Blokbay tickets: payment ' . $p['id'] . ' does not match the split of order ' . (int)$row['order_id'] . ', order not marked paid');

			$args[0]['status'] = 'split_mismatch';
		}
	}
}
