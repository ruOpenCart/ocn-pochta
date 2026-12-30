<?php
namespace Opencart\Admin\Model\Extension\OcnPochta\Shipping;

use Opencart\System\Library\Extension\OcnPochta\Otpravka;

class Shipment extends \Opencart\System\Engine\Model {
	private const TYPES = [
		'pochta.parcel' => 'POSTAL_PARCEL',
		'pochta.first' => 'PARCEL_CLASS_1',
		'pochta.ems' => 'EMS',
		'pochta.online' => 'ONLINE_PARCEL'
	];

	public function ensure(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "ocn_pochta_shipment` (
			id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			number VARCHAR(191) NULL DEFAULT NULL,
			remote_id VARCHAR(191) NULL DEFAULT NULL,
			state VARCHAR(191) NULL DEFAULT NULL,
			barcode VARCHAR(191) NULL DEFAULT NULL,
			operation VARCHAR(191) NULL DEFAULT NULL
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	private function payload(Otpravka $api, array $order, string $number): array {
		$method = $order['shipping_method'];
		$meta = $method['pochta'] ?? [];
		$parcel = $meta['package'] ?? [];
		$point = $meta['point'] ?? [];
		$type = self::TYPES[$method['code']] ?? '';
		$phone = preg_replace('/[^0-9]/', '', $order['telephone']);
		$phone = preg_replace('/^8(?=[0-9]{10}$)/', '7', $phone);

		if (($meta['to'] ?? '') !== trim($order['shipping_postcode']) || $order['shipping_iso_code_2'] !== 'RU'
			|| !preg_match('/^[1-9][0-9]{5}$/D', $meta['from'] ?? '') || !preg_match('/^[1-9][0-9]{5}$/D', $meta['to'] ?? '')
			|| $meta['from'] !== (string)$this->config->get('shipping_pochta_from')
			|| !is_int($meta['declared'] ?? null) || $meta['declared'] < 0
			|| !trim($order['shipping_firstname']) || !trim($order['shipping_lastname'])
			|| ($phone && !preg_match('/^7[0-9]{10}$/D', $phone))) {
			throw new \RuntimeException('order');
		}

		foreach (['weight', 'length', 'width', 'height'] as $key) {
			if (!is_int($parcel[$key] ?? null) || $parcel[$key] < 1) {
				throw new \RuntimeException('parcel');
			}
		}

		if (isset($point['kind'])) {
			$kind = $point['kind'];
			$type = $meta['product'] ?? '';
			if (!in_array($kind, ['pvz', 'locker'], true) || !$phone
				|| $method['code'] !== 'pochta.' . $kind . ($point['postcode'] ?? '')
				|| !in_array($type, Otpravka::POINT_PRODUCTS, true)
				|| $type !== $this->config->get('shipping_pochta_' . $kind)
				|| !$api->verify($point)) {
				throw new \RuntimeException('office');
			}
			$rate = $api->pointRate($type, $meta['from'], $point['postcode'], $parcel, $meta['declared']);
			if (!$rate || (int)round($rate['price'] * 100) !== ($meta['rate_kopecks'] ?? null)) {
				throw new \RuntimeException('tariff');
			}
			$address = ['delivery-data' => ['delivery-point-index' => $point['postcode']]];
		} elseif ($point) {
			if ($method['code'] !== 'pochta.pickup' . ($point['postcode'] ?? '') || !$api->verify($point)) {
				throw new \RuntimeException('office');
			}

			$type = 'POSTAL_PARCEL';
			$address = ['address-type-to' => 'DEMAND', 'index-to' => (int)$point['postcode'],
				'region-to' => $point['region'], 'place-to' => $point['settlement']];
		} elseif ($type) {
			$address = $api->address($order);
		} else {
			throw new \RuntimeException('method');
		}

		$data = $address + [
			'order-num' => $number,
			'postoffice-code' => $meta['from'],
			'mail-direct' => 643,
			'mail-type' => $type,
			'mail-category' => $meta['declared'] ? 'WITH_DECLARED_VALUE' : 'ORDINARY',
			'mass' => $parcel['weight'],
			'dimension' => array_intersect_key($parcel, array_flip(['length', 'width', 'height'])),
			'recipient-name' => html_entity_decode(trim($order['shipping_lastname'] . ' ' . $order['shipping_firstname']), ENT_QUOTES, 'UTF-8')
		];

		if ($phone) {
			$data['tel-address'] = (int)$phone;
		}

		if ($meta['declared']) {
			$data['insr-value'] = $meta['declared'];
		}

		return $data;
	}

	public function run(Otpravka $api, array $order, string $action): array|string {
		$id = (int)$order['order_id'];
		$table = '`' . DB_PREFIX . 'ocn_pochta_shipment`';

		if (!$api->configured() || $id <= 0 || (int)$order['store_id'] !== 0 || !$order['order_status_id']
			|| !str_starts_with($order['shipping_method']['code'] ?? '', 'pochta.')) {
			throw new \RuntimeException('order');
		}

		$this->ensure();
		$row = $this->db->query("SELECT * FROM $table WHERE id = $id")->row;

		if ($action === 'create') {
			$payment = $order['payment_method']['code'] ?? '';

			if (!is_string($payment) || !trim($payment) || explode('.', strtolower(trim($payment)))[0] === 'cod') {
				throw new \RuntimeException('payment');
			}

			$prefix = (string)getenv('OCN_POCHTA_PREFIX');

			if ($row || !preg_match('/^[A-Za-z0-9]{1,12}$/D', $prefix)) {
				throw new \RuntimeException('duplicate');
			}

			$number = $prefix . '-' . $id;
			$data = $this->payload($api, $order, $number);

			// Commit the order ID before any mutating HTTP call. A timeout leaves the claim in place.
			$this->db->query("INSERT IGNORE INTO $table SET id = $id, number = '$number', state = 'pending'");

			if ($this->db->countAffected() !== 1) {
				throw new \RuntimeException('duplicate');
			}

			$remote = $api->register($data);
			$this->db->query("UPDATE $table SET remote_id = '$remote', state = 'backlog' WHERE id = $id AND state = 'pending'");
			$row = ['number' => $number, 'remote_id' => $remote, 'state' => 'backlog'];
		}

		if (!$row || !in_array($action, ['refresh', 'create', 'label', 'cancel'], true)) {
			throw new \RuntimeException('missing');
		}

		if ($row['state'] === 'cancelled') {
			if ($action === 'refresh') {
				return ['state' => 'cancelled', 'barcode' => '', 'operation' => ''];
			}

			throw new \RuntimeException('cancelled');
		}

		$current = $api->lookup($row['number'], (int)$row['remote_id']);
		$remote = $current['remote_id'];
		$state = $current['state'];
		$barcode = $this->db->escape($current['barcode']);
		$operation = $this->db->escape($current['operation']);
		$this->db->query("UPDATE $table SET remote_id = '$remote', state = '$state', barcode = '$barcode', operation = '$operation' WHERE id = $id AND state <> 'cancelled'");

		if ($action === 'label' && $state !== 'cancelled') {
			return $api->label($remote, $state === 'batch');
		}

		if ($action === 'cancel') {
			if ($state !== 'backlog') {
				throw new \RuntimeException('batch');
			}

			$api->cancel($remote);
			$this->db->query("UPDATE $table SET state = 'cancelled' WHERE id = $id");
			$current['state'] = 'cancelled';
		}

		return $current;
	}
}
