<?php
namespace Opencart\Catalog\Model\Extension\BlokbayDonations\Module;
/**
 * Class BlokbayDonations
 *
 * Donations paid with Blokbay: one row per donation (oc_blokbay_donation), paid once, amount and currency checked against the row.
 *
 * @author  Blokbay
 * @license MIT
 */
class BlokbayDonations extends \Opencart\System\Engine\Model {
	public function lib(): void {
		require_once DIR_EXTENSION . 'blokbay_donations/system/library/blokbay_api.php';
		require_once DIR_EXTENSION . 'blokbay_donations/system/library/blokbay_donations_lib.php';
	}

	public function api(): \BlokbayApi {
		$this->lib();

		return new \BlokbayApi((string)$this->config->get('payment_blokbay_secret_key'), (string)$this->config->get('payment_blokbay_api_base'));
	}

	/** Clean settings of a donation module (oc_module), or [] when it does not exist or is disabled. @return array<string, mixed> */
	public function moduleSettings(int $module_id): array {
		$this->lib();

		$row = $this->db->query("SELECT `setting` FROM `" . DB_PREFIX . "module` WHERE `module_id` = '" . (int)$module_id . "' AND `code` LIKE 'blokbay_donations%'")->row;
		$s = $row ? json_decode((string)$row['setting'], true) : null;

		if (!is_array($s) || empty($s['status'])) {
			return [];
		}

		return \BlokbayDonations::settings($s, \BlokbayApi::$currencies) + ['title' => (string)($s['title'] ?? ''), 'text' => (string)($s['text'] ?? ''), 'module_id' => (int)$module_id];
	}

	public function secret(): string {
		$s = (string)$this->config->get('module_blokbay_donations_secret');

		return $s !== '' ? $s : (string)$this->config->get('payment_blokbay_webhook_secret');
	}

	/** @return array<string, mixed> */
	public function getDonation(int $donation_id): array {
		return $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_donation` WHERE `donation_id` = '" . (int)$donation_id . "'")->row;
	}

	/** @return array<string, mixed> */
	public function getByPayment(string $payment_id): array {
		return $this->db->query("SELECT * FROM `" . DB_PREFIX . "blokbay_donation` WHERE `payment_id` = '" . $this->db->escape($payment_id) . "'")->row;
	}

	/** Adds the ip_hash column on installations made before it existed. */
	private function ensureIpColumn(): void {
		if (!$this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "blokbay_donation` LIKE 'ip_hash'")->num_rows) {
			$this->db->query("ALTER TABLE `" . DB_PREFIX . "blokbay_donation` ADD `ip_hash` VARCHAR(64) NOT NULL DEFAULT '', ADD KEY `ip_hash` (`ip_hash`, `date_added`)");
		}
	}

	private function ipHash(string $ip): string {
		return hash_hmac('sha256', $ip, $this->secret());
	}

	/**
	 * Light limit: at most 5 donations started from one address every 10 minutes. Also cleans the rows waiting for more than 24
	 * hours: those without a payment are deleted, those with a payment are marked expired (a late payment is still recorded).
	 */
	public function allowDonation(string $ip): bool {
		$this->ensureIpColumn();
		$this->db->query("DELETE FROM `" . DB_PREFIX . "blokbay_donation` WHERE `status` = 'new' AND `date_added` < DATE_SUB(NOW(), INTERVAL 24 HOUR)");
		$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_donation` SET `status` = 'expired' WHERE `status` = 'pending' AND `date_added` < DATE_SUB(NOW(), INTERVAL 24 HOUR)");

		$row = $this->db->query("SELECT COUNT(*) AS `total` FROM `" . DB_PREFIX . "blokbay_donation` WHERE `ip_hash` = '" . $this->db->escape($this->ipHash($ip)) . "' AND `date_added` >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)")->row;

		return (int)($row['total'] ?? 0) < 5;
	}

	public function addDonation(int $module_id, string $amount, string $currency, string $purpose, string $name, string $email, string $language, string $ip = ''): array {
		$this->ensureIpColumn();
		$token = bin2hex(random_bytes(12));

		$this->db->query("INSERT INTO `" . DB_PREFIX . "blokbay_donation` SET `module_id` = '" . (int)$module_id . "', `amount` = '" . $this->db->escape($amount) . "', `currency` = '" . $this->db->escape($currency) . "', `purpose` = '" . $this->db->escape($purpose) . "', `name` = '" . $this->db->escape($name) . "', `email` = '" . $this->db->escape($email) . "', `language_code` = '" . $this->db->escape($language) . "', `token` = '" . $token . "', `payment_id` = '', `status` = 'new', `date_added` = NOW(), `ip_hash` = '" . $this->db->escape($this->ipHash($ip)) . "'");

		return ['donation_id' => (int)$this->db->getLastId(), 'token' => $token];
	}

	public function setPayment(int $donation_id, string $payment_id): void {
		$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_donation` SET `payment_id` = '" . $this->db->escape($payment_id) . "', `status` = 'pending' WHERE `donation_id` = '" . (int)$donation_id . "'");
	}

	/**
	 * Applies a Blokbay payment object (webhook "data" or API answer) to its donation: paid once, with the same amount and currency;
	 * expired only while still waiting.
	 *
	 * @param array<string, mixed> $p
	 */
	public function apply(array $p): string {
		$id = isset($p['id']) && is_string($p['id']) ? $p['id'] : '';
		$row = $id !== '' ? $this->getByPayment($id) : [];

		if (!$row) {
			return 'unknown payment';
		}

		$status = isset($p['status']) ? (string)$p['status'] : '';

		if ($status === 'paid') {
			if ((string)$row['amount'] !== (isset($p['amount']) ? (string)$p['amount'] : '') || (isset($p['currency']) ? (string)$p['currency'] : '') !== (string)$row['currency']) {
				return 'amount mismatch';
			}

			$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_donation` SET `status` = 'paid', `coin` = '" . $this->db->escape(substr((string)($p['coin'] ?? ''), 0, 16)) . "', `network` = '" . $this->db->escape(substr((string)($p['network'] ?? ''), 0, 32)) . "', `tx` = '" . $this->db->escape(substr((string)($p['tx'] ?? ''), 0, 120)) . "', `paid_at` = NOW() WHERE `donation_id` = '" . (int)$row['donation_id'] . "' AND `status` <> 'paid'");

			return $this->db->countAffected() > 0 ? 'paid' : 'already paid';
		}

		if ($status === 'expired') {
			$this->db->query("UPDATE `" . DB_PREFIX . "blokbay_donation` SET `status` = 'expired' WHERE `donation_id` = '" . (int)$row['donation_id'] . "' AND `status` = 'pending'");

			return $this->db->countAffected() > 0 ? 'expired' : 'ok';
		}

		return 'ok';
	}
}
