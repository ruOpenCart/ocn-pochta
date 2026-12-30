<?php
namespace Opencart\System\Library\Extension\OcnPochta;

/** Contract API. The web server supplies credentials, never the browser. */
class Otpravka {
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
			CURLOPT_TIMEOUT => str_starts_with($path, '/postoffice/') ? 3 : 12,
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

		if (!in_array($row['type-code'] ?? '', ['ГОПС', 'СОПС', 'GOPS', 'SOPS'], true)
			|| !preg_match('/^[1-9][0-9]{5}$/D', (string)($row['postal-code'] ?? ''))) {
			return null;
		}

		$result = ['postcode' => (string)$row['postal-code']];

		foreach (['address-source', 'region', 'settlement'] as $field) {
			if (!is_string($row[$field] ?? null) || !trim($row[$field]) || preg_match('/[<>&"\x00-\x1F]/', $row[$field]) || mb_strlen($row[$field]) > 200) {
				return null;
			}

			$result[$field] = trim($row[$field]);
		}

		return $result;
	}

	public function offices(string $index): array {
		if (!preg_match('/^[1-9][0-9]{5}$/D', $index)) {
			return [];
		}

		$origin = $this->request('GET', '/postoffice/1.0/' . $index);
		if (($origin['postal-code'] ?? '') !== $index) {
			return [];
		}

		$rows = [$origin];
		$lat = $origin['latitude'] ?? null;
		$lon = $origin['longitude'] ?? null;

		if (is_numeric($lat) && is_numeric($lon) && abs($lat) <= 90 && abs($lon) <= 180) {
			$params = ['latitude' => $lat, 'longitude' => $lon, 'top' => 5, 'search-radius' => 5];

			try {
				$rows = array_merge($rows, $this->request('GET', '/postoffice/1.0/nearby?' . http_build_query($params)));
			} catch (\RuntimeException $e) {
				// Keep the office already found by postcode.
			}
		}

		$points = [];

		foreach ($rows as $row) {
			$office = is_array($row) ? $this->office($row) : null;

			if ($office && $office['region'] === ($origin['region'] ?? '') && $office['settlement'] === ($origin['settlement'] ?? '')) {
				$points[$office['postcode']] = $office;
			}

			if (count($points) >= 3) {
				break;
			}
		}

		return $points;
	}

	public function verify(array $point): bool {
		$index = $point['postcode'] ?? '';

		return is_string($index) && preg_match('/^[1-9][0-9]{5}$/D', $index)
			&& $point === $this->office($this->request('GET', '/postoffice/1.0/' . $index));
	}
}
