<?php
// php tests/checkout.php — simulate the checkout without network or a database.
namespace Opencart\System\Engine {
	class Controller extends Model {}

	class Model {
		public array $services = [];

		public function __get(string $name): object {
			return $this->services[$name];
		}
	}
}

namespace Opencart\System\Library {
	class Cache {
		public array $rows = [];

		public function delete(string $key): void { unset($this->rows[$key]); }

		public function get(string $key): mixed {
			return $this->rows[$key] ?? [];
		}

		public function set(string $key, mixed $data, int $ttl): void {
			$this->rows[$key] = $data;
		}
	}
}

namespace Opencart\System\Library\Extension\OcnPochta {
	use Opencart\Catalog\Model\Extension\OcnPochta\Shipping\Pochta;
	use Opencart\System\Library\Cache;

	define('DB_PREFIX', 'test_');
	require __DIR__ . '/../ocn_pochta.ocmod/system/library/tariff.php';
	require __DIR__ . '/../ocn_pochta.ocmod/system/library/otpravka.php';
	require __DIR__ . '/../ocn_pochta.ocmod/system/config/pochta.php';
	require __DIR__ . '/../ocn_pochta.ocmod/catalog/model/shipping/pochta.php';

	function curl_exec(\CurlHandle $curl): string|false {
		global $queue, $calls, $status;

		parse_str((string)parse_url(\curl_getinfo($curl, CURLINFO_EFFECTIVE_URL), PHP_URL_QUERY), $params);
		$calls[] = $params;
		[$status, $body] = array_shift($queue) ?? [200, ['paynds' => 12345]];

		return $body === false ? false : json_encode($body);
	}

	function curl_getinfo(\CurlHandle $handle, int $option): int {
		global $status;
		return $status;
	}

	function check(bool $ok, string $case): void {
		if (!$ok) {
			throw new \RuntimeException($case);
		}
	}

	class Shop {
		public array $settings;
		public array $rates = ['USD' => 1, 'RUB' => 100];
		public array $data = ['currency' => 'USD'];
		public array $logs = [];
		public float $weight = 0;
		public function model(string $path): void {}
		public function language(string $path): void {}
		public function get(string $key): mixed { return $this->settings[$key] ?? $key; }
		public function write(string $s): void { $this->logs[] = $s; }
		public function query(string $s): object { return (object)['row' => ['id' => 1]]; }
		public function escape(string $s): string { return $s; }
		public function has(string $code): bool { return isset($this->rates[$code]); }
		public function getValue(string $code): float { return $this->rates[$code]; }
		public function convert(float $n, string $a, string $b): float {
			return is_numeric($a) ? $n : $n * $this->rates[$b] / $this->rates[$a];
		}
		public function calculate(float $n, int $class, bool $tax): float { return $class && $tax ? $n * 1.2 : $n; }
		public function format(float $n, string $code): string { return sprintf('%.2f %s', $n, $code); }
		public function getSubTotal(): float { return 10.0; }
		public function getProducts(): array {
			return [['shipping' => true, 'weight' => $this->weight, 'quantity' => 2, 'weight_class_id' => 1], ['shipping' => false]];
		}
	}

	$model = new Pochta();
	$shop = new Shop();
	$shop->settings = $_['ocn_pochta_settings'] + ['config_currency' => 'USD', 'config_tax' => true];
	$shop->settings['shipping_pochta_tax_class_id'] = 5;
	$model->services = array_fill_keys(['config','load','cart','tax','language','currency','session','log','db','weight'], $shop);
	$model->services['cache'] = new Cache();
	$quote = fn(string $to = '123456') => $model->getQuote(['iso_code_2' => 'RU', 'postcode' => $to]);
	$calls = $queue = [];

	foreach (['', '000000', '12a3456', '12345', '1234567'] as $bad) {
		check($quote($bad)['error'] === 'error_postcode', 'index');
	}

	foreach ([null, 0, -1, INF, NAN] as $bad) {
		$shop->rates['RUB'] = $bad;
		check(!$quote(), 'invalid RUB');
		$shop->settings['shipping_pochta_declared'] = 0;
		check(!$quote(), 'invalid RUB, plain');
		$shop->settings['shipping_pochta_declared'] = 1;
	}

	check(!$calls, 'invalid inputs called tariff');
	$shop->rates['RUB'] = 100;
	$queue = [[200, ['paynds' => 12345]], [400, []], [200, ['paynds' => 20000]]];
	$rows = $quote()['quote'];
	check(array_keys($rows) === ['parcel', 'ems'], 'partial failure');
	check($rows['parcel']['cost'] === 1.24 && $rows['parcel']['text'] === '1.49 USD', 'VAT and price');
	check($calls[0]['weight'] === '1000' && $calls[0]['sumoc'] === '100000', 'fallback weight and declared');
	$queue = [[200, ['paynds' => 100]], [0, false]];
	$rows = $quote('654321')['quote'];
	check(array_keys($rows) === ['parcel'] && count($calls) === 5 && $calls[3]['to'] === '654321', 'timeout and postcode');
	$shop->weight = 2100.2;
	$quote();
	check($calls[5]['weight'] === '2101', 'cart weight is already multiplied');
	$shop->settings['shipping_pochta_markup_fixed'] = -200;
	check(!$quote(), 'implicit free');
	$shop->settings['shipping_pochta_free_total'] = 10;
	check($quote()['quote']['parcel']['cost'] === 0.0, 'explicit threshold');
	$shop->settings['shipping_pochta_free_total'] = 11;
	$shop->settings['shipping_pochta_markup_fixed'] = 0;
	$shop->settings['config_currency'] = $shop->data['currency'] = 'RUB';
	$shop->rates['RUB'] = 1;
	check($quote()['quote']['parcel']['cost'] === 124.0 && end($calls)['sumoc'] === '1000', 'RUB subtotal');
	putenv('OCN_POCHTA_TOKEN=fixture');
	putenv('OCN_POCHTA_KEY=fixture');
	$shop->settings['shipping_pochta_pickup'] = 1;
	$shop->settings['text_pickup'] = 'Office %s, %s';
	$origin = ['type-code' => 'ГОПС', 'postal-code' => '123456', 'region' => 'A', 'settlement' => 'B',
		'latitude' => 50, 'longitude' => 37, 'address-source' => 'Office 1'];
	$other = array_replace($origin, ['postal-code' => '123457', 'address-source' => 'Office 2']);
	$queue = [[200, $origin], [200, [
		array_replace($other, ['postal-code' => '123458', 'is-closed' => true]),
		array_replace($other, ['postal-code' => '123459', 'is-temporary-closed' => true]),
		array_replace($other, ['postal-code' => '123460', 'is-private-category' => true]),
		array_replace($other, ['postal-code' => '123461', 'type-code' => 'ПВЗ']),
		array_replace($other, ['postal-code' => '123462', 'settlement' => 'C']),
		array_replace($other, ['postal-code' => '123463', 'address-source' => '<b>']),
		$other, $other
	]]];
	$rows = $quote()['quote'];
	check(count($rows) === 5 && $rows['pickup123457']['name'] === 'Office 123457, Office 2', 'office selection');
	check(end($calls)['to'] === '123457', 'destination tariff');
	$api = new Otpravka();
	$point = $rows['pickup123457']['pochta']['point'];
	$queue = [[200, $other], [200, $origin], [200, $other + ['is-closed' => true]]];
	check($api->verify($point) && !$api->verify($point) && !$api->verify($point), 'stale office');
	$model->services['cache']->rows['ocn_pochta.offices.123456'] = [];
	$queue = [[0, false]];
	check(count($quote()['quote']) === 3, 'office outage');
	require __DIR__ . '/../ocn_pochta.ocmod/catalog/controller/shipping/pochta.php';
	$events = new \Opencart\Catalog\Controller\Extension\OcnPochta\Shipping\Pochta();
	$code = 'pochta.pickup123457';
	$events->services = $model->services + [
		'request' => (object)['post' => ['shipping_method' => $code]],
		'model_extension_ocn_pochta_shipping_pochta' => $model
	];
	$shop->settings['shipping_pochta_status'] = 1;
	$shop->data['shipping_address'] = ['iso_code_2' => 'RU', 'postcode' => '123456'];
	$shop->data['shipping_methods']['pochta']['quote'] = $rows;
	$route = 'checkout/shipping_method.save';
	$args = [];
	$queue = [[200, $origin], [200, [$other]], [200, ['paynds' => 12345]]];
	$events->save($route, $args);
	check(!$queue && $route === 'checkout/shipping_method.save', 'save fresh');
	$shop->data['shipping_method'] = $rows['pickup123457'];
	$shop->data['payment_method'] = ['code' => 'test'];
	$queue = [[200, $origin], [200, [$other + ['is-closed' => true]]]];
	$events->confirm($route, $args);
	check(!isset($shop->data['payment_method']) && !isset($shop->data['shipping_method']), 'closed before confirm');
	$shop->data['shipping_methods']['pochta']['quote'] = $rows;
	$queue = [[200, $origin], [200, [$other]], [200, ['paynds' => 20000]]];
	$events->save($route, $args);
	check(str_ends_with($route, '.error') && !isset($shop->data['shipping_methods']['pochta']), 'stale price');
	$shop->data['shipping_method'] = $rows['parcel'];
	$queue = [[0, false]];
	$events->confirm($route, $args);
	check(!isset($shop->data['shipping_method']), 'network error before confirmation');
	$shop->settings['shipping_pochta_pvz'] = 'ONLINE_PARCEL';
	$shop->settings['shipping_pochta_locker'] = 'DELIVERY_PLUS';
	$shop->settings['text_pvz'] = 'Partner %s, %s';
	$shop->settings['text_locker'] = 'Locker %s, %s';
	$pvz = ['type-code' => 'ПВЗ', 'postal-code' => '123458'] + $other;
	$locker = ['type-code' => 'ПОЧТОМАТ', 'postal-code' => '123459'] + $other;
	$rate = ['total-rate' => 10001, 'total-vat' => 2000, 'delivery-time' => ['min-days' => 1, 'max-days' => 3]];
	$selected = fn($name) => $model->getQuote($shop->data['shipping_address'], $name)['quote'][$name] ?? [];
	foreach (['pvz123458' => $pvz, 'locker123459' => $locker] as $kind => $office) {
		$directory = [[200, $origin], [200, [$pvz, $locker]]];
		$queue = [...$directory, [200, $rate]];
		$item = $selected($kind);
		check(!$queue && $item['cost'] === 121.0 && $item['pochta']['rate_kopecks'] === 12001, 'contract price and VAT');
		check($item['pochta']['point']['postcode'] === $office['postal-code'] && $calls[count($calls)-2]['filter-by-office-type'] === 'false', 'partner directory');
		foreach ([[0, false], [422, []], [200, []], [200, ['total-vat' => -1] + $rate], [200, ['total-rate' => 0] + $rate]] as $bad) {
			$queue = [...$directory, $bad];
			check(!$selected($kind) && !$queue, 'no public fallback for a rejected partner tariff');
		}
		$shop->data['shipping_method'] = $item;
		$queue = [...$directory, [200, ['total-rate' => 10002] + $rate]];
		$events->confirm($route, $args);
		check(!isset($shop->data['shipping_method']), 'changed contract rate even within rounded ruble');
		$queue = [[200, $origin], [200, [['is-closed' => true] + $office]]];
		check(!$selected($kind) && !$queue, 'closed partner point');
	}
	$shop->settings['shipping_pochta_pvz'] = '';
	$queue = [[200, $origin], [200, [$pvz, $locker]]];
	check(!$selected('pvz123458') && !$queue, 'disabled partner option');
	putenv('OCN_POCHTA_TOKEN');
	check(!$selected('locker123459'), 'no credentials');
	echo "Checkout passed.\n";
}
