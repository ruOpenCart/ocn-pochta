<?php
// php tests/tariff.php — local responses only, no OpenCart installation required.
namespace Opencart\System\Library {
	class Cache {
		private array $data = [];

		public function get(string $key): mixed {
			return $this->data[$key] ?? [];
		}

		public function set(string $key, mixed $value, int $ttl): void {
			$this->data[$key] = $value;
		}
	}
}

namespace Opencart\System\Library\Extension\OcnPochta {
	use Opencart\System\Library\Cache;

	require dirname(__DIR__) . '/ocn_pochta.ocmod/system/library/tariff.php';

	function curl_exec(\CurlHandle $handle): string|false {
		global $response;

		return $response;
	}

	function curl_getinfo(\CurlHandle $handle, int $option): int {
		global $status;

		return $status;
	}

	$client = new Tariff(new Cache());

	foreach ([
		[0, false],
		[503, '{"paynds":12345}'],
		[400, '{"paynds":12345}'],
		[200, '{"paynds":"N/A"}'],
		[200, '{"paynds":-1}'],
		[200, '{"paynds":0}'],
		[200, 'invalid']
	] as [$status, $response]) {
		if ($client->calculate(1, '123456', '123457', 1000) !== null) {
			throw new \RuntimeException('Invalid tariff accepted');
		}
	}

	$status = 200;
	$response = '{"paynds":12345}';

	if (($client->calculate(1, '123456', '123457', 1000)['price'] ?? null) !== 123.45) {
		throw new \RuntimeException('Valid tariff rejected or error cached');
	}

	echo "Tariff validation passed.\n";
}
