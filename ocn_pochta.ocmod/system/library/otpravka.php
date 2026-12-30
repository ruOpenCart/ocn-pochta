<?php
namespace Opencart\System\Library\Extension\OcnPochta;

/** Contract API. The web server supplies credentials, never the browser. */
class Otpravka {
	public const POINT_PRODUCTS = ['ONLINE_PARCEL', 'DELIVERY_PLUS'];

	public function configured(): bool {
		foreach (['OCN_POCHTA_TOKEN', 'OCN_POCHTA_KEY'] as $key) {
			if (!preg_match('/^[!-~]{1,2048}$/D', (string)getenv($key))) {
				return false;
			}
		}

		return true;
	}

	protected function request(string $method, string $path, ?array $body = null, bool $pdf = false): array|string {
		if (!$this->configured()) {
			throw new \RuntimeException('credentials');
		}

		$curl = curl_init('https://otpravka-api.pochta.ru' . $path);
		$options = [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CONNECTTIMEOUT => 2,
			CURLOPT_TIMEOUT => str_starts_with($path, '/postoffice/') || $path === '/1.0/tariff' ? 3 : 12,
			CURLOPT_MAXFILESIZE => 8388608,
			CURLOPT_HTTPHEADER => [
				'Authorization: AccessToken ' . getenv('OCN_POCHTA_TOKEN'),
				'X-User-Authorization: Basic ' . getenv('OCN_POCHTA_KEY'),
				'Content-Type: application/json;charset=UTF-8',
				'Accept: ' . ($pdf ? 'application/pdf' : 'application/json')
			]
		];

		if ($body !== null) {
			$options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		}

		curl_setopt_array($curl, $options);
		$data = curl_exec($curl);
		$status = curl_getinfo($curl, CURLINFO_HTTP_CODE);

		if ($path === '/1.0/tariff' && in_array($status, [400, 422], true)) {
			return [];
		}

		if ($status !== 200 || !is_string($data) || strlen($data) > 8388608) {
			throw new \RuntimeException('service');
		}

		if ($pdf && str_starts_with($data, '%PDF-')) {
			return $data;
		}

		$result = json_decode($data, true);
		if ($pdf || !is_array($result)) {
			throw new \RuntimeException('response');
		}

		return $result;
	}

	private function office(array $row): ?array {
		foreach (['is-closed', 'is-private-category', 'is-temporary-closed'] as $flag) {
			if (($row[$flag] ?? false) !== false) {
				return null;
			}
		}

		$kind = match ($row['type-code'] ?? '') {
			'ГОПС', 'СОПС', 'GOPS', 'SOPS' => 'pickup',
			'ПВЗ', 'PVZ', 'DELIVERY_POINT' => 'pvz',
			'АПС', 'APS', 'ПОЧТОМАТ', 'ПОЧТАМАТ', 'ПОСТАМАТ', 'PICKUP_POINT' => 'locker',
			default => ''
		};
		if (!$kind || !is_string($row['postal-code'] ?? null) || !preg_match('/^[0-9]{6}$/D', $row['postal-code'])) {
			return null;
		}

		$result = ['postcode' => $row['postal-code']];
		if ($kind !== 'pickup') {
			$result['kind'] = $kind;
		}

		foreach (['address-source', 'region', 'settlement'] as $field) {
			if (!is_string($row[$field] ?? null) || !trim($row[$field]) || preg_match('/[<>&"\x00-\x1F]/', $row[$field]) || mb_strlen($row[$field]) > 200) {
				return null;
			}

			$result[$field] = trim($row[$field]);
		}

		return $result;
	}

	public function offices(string $index, bool $partners = false): array {
		if (!preg_match('/^[1-9][0-9]{5}$/D', $index)) {
			return [];
		}

		$origin = $this->request('GET', '/postoffice/1.0/' . $index . ($partners ? '?filter-by-office-type=false' : ''));
		if (($origin['postal-code'] ?? '') !== $index) {
			return [];
		}

		$rows = [$origin];
		$lat = $origin['latitude'] ?? null;
		$lon = $origin['longitude'] ?? null;

		if (is_numeric($lat) && is_numeric($lon) && abs($lat) <= 90 && abs($lon) <= 180) {
			$params = ['latitude' => $lat, 'longitude' => $lon, 'top' => 5, 'search-radius' => 5];
			if ($partners) {
				$params['top'] = 30;
				$params['filter-by-office-type'] = 'false';
			}

			try {
				$rows = array_merge($rows, $this->request('GET', '/postoffice/1.0/nearby?' . http_build_query($params)));
			} catch (\RuntimeException $e) {
				// Keep the office already found by postcode.
			}
		}

		$points = [];
		$remaining = ['pickup' => 3, 'pvz' => $partners ? 2 : 0, 'locker' => $partners ? 2 : 0];

		foreach ($rows as $row) {
			$office = is_array($row) ? $this->office($row) : null;

			if ($office && $office['region'] === ($origin['region'] ?? '') && $office['settlement'] === ($origin['settlement'] ?? '')) {
				$kind = $office['kind'] ?? 'pickup';
				$key = $kind === 'pickup' ? $office['postcode'] : $kind . $office['postcode'];
				if ($remaining[$kind] && !isset($points[$key])) {
					$points[$key] = $office;
					$remaining[$kind]--;
				}
			}
		}

		return $points;
	}

	public function verify(array $point): bool {
		$index = $point['postcode'] ?? '';

		if (!is_string($index) || !preg_match('/^[0-9]{6}$/D', $index)) {
			return false;
		}
		$current = $this->office($this->request('GET', '/postoffice/1.0/' . $index . (isset($point['kind']) ? '?filter-by-office-type=false' : '')));
		if (!$current) {
			return false;
		}
		// JSON object key order can change in storage. Keep strict field and type checks.
		ksort($current);
		ksort($point);
		return $point === $current;
	}

	// Partner quotes must come from the authenticated contract, never the public parcel rate.
	public function pointRate(string $product, string $from, string $index, array $package, int $declared): ?array {
		if (!in_array($product, self::POINT_PRODUCTS, true) || !preg_match('/^[0-9]{6}$/D', $index)) {
			return null;
		}
		$body = [
			'index-from' => $from, 'delivery-point-index' => $index,
			'mail-type' => $product, 'mail-direct' => 643,
			'mail-category' => $declared ? 'WITH_DECLARED_VALUE' : 'ORDINARY',
			'mass' => $package['weight'],
			'dimension' => array_intersect_key($package, array_flip(['length', 'width', 'height'])),
			'inventory' => false, 'with-order-of-notice' => false, 'with-simple-notice' => false
		];
		if ($declared) {
			$body['declared-value'] = $declared;
		}
		$reply = $this->request('POST', '/1.0/tariff', $body);
		$rate = $reply['total-rate'] ?? null;
		$vat = $reply['total-vat'] ?? null;
		if (!empty($reply['errors']) || !is_int($rate) || $rate <= 0 || !is_int($vat) || $vat < 0 || $rate > PHP_INT_MAX - $vat) {
			return null;
		}
		$days = $reply['delivery-time'] ?? [];
		return ['price' => ($rate + $vat) / 100, 'min' => max(0, (int)($days['min-days'] ?? 0)),
			'max' => max(0, (int)($days['max-days'] ?? 0))];
	}

	public function address(array $order): array {
		$raw = implode(', ', array_filter(array_map(static fn(string $key): string =>
			trim(html_entity_decode($order['shipping_' . $key] ?? '', ENT_QUOTES, 'UTF-8')),
			['postcode', 'zone', 'city', 'address_1', 'address_2'])));
		$rows = $this->request('POST', '/1.0/clean/address', [['id' => '1', 'original-address' => $raw]]);
		$row = $rows[0] ?? [];

		if (count($rows) !== 1 || ($row['quality-code'] ?? '') !== 'GOOD'
			|| !in_array($row['validation-code'] ?? '', ['VALIDATED', 'CONFIRMED_MANUALLY', 'OVERRIDDEN'], true)
			|| ($row['index'] ?? '') !== trim($order['shipping_postcode'])
			|| ($row['address-type'] ?? '') !== 'DEFAULT' || empty($row['region']) || empty($row['place'])
			|| empty($row['street']) || empty($row['house'])) {
			throw new \RuntimeException('address');
		}

		$address = ['address-type-to' => 'DEFAULT', 'index-to' => (int)$row['index']];

		foreach (['region', 'area', 'place', 'location', 'street', 'house', 'corpus', 'building', 'room', 'letter', 'slash', 'vladenie', 'office'] as $part) {
			if (!empty($row[$part])) {
				$address[$part . '-to'] = $row[$part];
			}
		}

		return $address;
	}

	public function register(array $data): int {
		$result = $this->request('PUT', '/2.0/user/backlog', [$data]);
		$row = $result['orders'][0] ?? [];

		if (!empty($result['errors']) || count($result['orders'] ?? []) !== 1
			|| ($row['order-num'] ?? '') !== $data['order-num'] || !is_int($row['result-id'] ?? null) || $row['result-id'] <= 0) {
			throw new \RuntimeException('registration');
		}

		return $row['result-id'];
	}

	public function lookup(string $number, int $id): array {
		if (!$id) {
			$rows = $this->request('GET', '/1.0/backlog/search?query=' . rawurlencode($number));
			$matches = array_filter($rows, static fn($row): bool => ($row['order-num'] ?? '') === $number);

			if (count($matches) !== 1) {
				throw new \RuntimeException('unknown');
			}

			$id = (int)(reset($matches)['id'] ?? 0);
		}

		if ($id <= 0) {
			throw new \RuntimeException('unknown');
		}

		$batch = false;

		try {
			$row = $this->request('GET', '/1.0/backlog/' . $id);
		} catch (\RuntimeException $e) {
			$row = [];
		}

		if (!$row || !isset($row['id'])) {
			$row = $this->request('GET', '/1.0/shipment/' . $id);
			$batch = true;
		}

		if (($row['order-num'] ?? '') !== $number || ($row['id'] ?? 0) !== $id) {
			throw new \RuntimeException('mismatch');
		}

		$barcode = (string)($row['barcode'] ?? '');
		$status = trim(($row['last-oper-type'] ?? '') . ' ' . ($row['last-oper-attr'] ?? '') . ' ' . ($row['last-oper-date'] ?? ''));

		if (!preg_match('/^[A-Z0-9]{0,32}$/D', $barcode) || !preg_match('/^[A-Za-z0-9._ +:-]{0,191}$/D', $status)) {
			throw new \RuntimeException('malformed');
		}

		return ['remote_id' => $id, 'state' => !empty($row['is-deleted']) ? 'cancelled' : ($batch ? 'batch' : 'backlog'),
			'barcode' => $barcode, 'operation' => $status];
	}

	public function label(int $id, bool $batch): string {
		$path = $batch ? '/1.0/forms/' . $id . '/forms' : '/1.0/forms/backlog/' . $id . '/forms?sending-date=' . date('Y-m-d');

		return $this->request('GET', $path, null, true);
	}

	public function cancel(int $id): void {
		$result = $this->request('DELETE', '/1.0/backlog', [$id]);

		if (!empty($result['errors']) || ($result['result-ids'] ?? []) !== [$id]) {
			throw new \RuntimeException('cancel');
		}
	}
}
