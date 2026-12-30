<?php
namespace Opencart\System\Engine {
	class Model {
		public object $db;
		public object $config;
	}

	class Controller {
		public object $request;
		public object $response;
		public object $session;
		public object $user;
		public object $load;
		public object $language;
	}
}

namespace Opencart\System\Library\Extension\OcnPochta {
	use Opencart\Admin\Model\Extension\OcnPochta\Shipping\Shipment;
	use Opencart\Admin\Controller\Extension\OcnPochta\Shipping\Pochta;

	define('DB_PREFIX', 'test_');
	require __DIR__ . '/../ocn_pochta.ocmod/system/library/otpravka.php';
	require __DIR__ . '/../ocn_pochta.ocmod/admin/model/shipping/shipment.php';
	require __DIR__ . '/../ocn_pochta.ocmod/admin/controller/shipping/pochta.php';

	function check(bool $ok): void {
		if (!$ok) {
			throw new \LogicException('Check failed');
		}
	}

	function denied(callable $callback): void {
		try {
			$callback();
		} catch (\RuntimeException $e) {
			return;
		}

		throw new \LogicException('Expected failure');
	}

	class Fake extends Otpravka {
		public array $queue = [];
		public array $calls = [];

		public function configured(): bool { return true; }
		protected function request(string $method, string $path, ?array $body = null, bool $pdf = false): array|string {
			$this->calls[] = [$method, $path, $body, $pdf];
			$result = array_shift($this->queue);

			if ($result === false) {
				throw new \RuntimeException('timeout');
			}

			return $result;
		}
	}

	class Storage {
		public array $row = [];
		public bool $race = false;
		public function get(string $key): string { return $key === 'shipping_pochta_from' ? '101000' : 'ONLINE_PARCEL'; }
		public function countAffected(): int { return $this->race ? 0 : 1; }
		public function escape(string $s): string { return $s; }
		public function query(string $sql): object {
			if (preg_match('/^(INSERT|UPDATE)/', $sql)) {
				preg_match_all("/([a-z_]+) = '([^']*)'/", explode(' WHERE ', $sql)[0], $matches);
				$this->row = array_combine($matches[1], $matches[2]) + $this->row + ['remote_id' => null];
			}
			return $this;
		}
	}

	putenv('OCN_POCHTA_PREFIX=fixture');
	$model = new Shipment();
	$model->config = $model->db = new Storage();
	$api = new Fake();
	$order = ['order_id' => 5, 'order_status_id' => 1, 'payment_method' => ['code' => 'prepaid.test'], 'store_id' => 0, 'telephone' => '',
		'shipping_firstname' => 'Test', 'shipping_lastname' => 'Fixture', 'shipping_iso_code_2' => 'RU',
		'shipping_postcode' => '123456', 'shipping_method' => ['code' => 'pochta.parcel',
			'pochta' => ['to' => '123456', 'from' => '101000', 'declared' => 10000,
				'package' => ['weight' => 1000, 'length' => 10, 'width' => 8, 'height' => 5]]]];
	$run = fn(string $action) => $model->run($api, $order, $action);
	$address = [['quality-code' => 'GOOD', 'validation-code' => 'VALIDATED', 'address-type' => 'DEFAULT',
		'index' => '123456', 'place' => 'T', 'region' => 'R', 'street' => 'S', 'house' => '1']];
	$row = ['id' => 22, 'order-num' => 'fixture-5', 'barcode' => '00000000000000'];

	denied(fn() => $model->run($api, ['store_id' => 2] + $order, 'create'));
	foreach (['cod.cod', 'cod', ''] as $method) {
		denied(fn() => $model->run($api, ['payment_method' => ['code' => $method]] + $order, 'create'));
	}
	check(!$api->calls);
	$api->queue = [[], $address, false];
	denied(fn() => $run('create'));
	check(!$model->db->row);
	denied(fn() => $run('create'));
	denied(fn() => $run('create'));
	check(count($api->calls) === 3 && $model->db->row['state'] === 'pending');
	$data = $api->calls[2][2][0];
	check($data['insr-value'] === 10000 && $data['mail-type'] === 'POSTAL_PARCEL' && $data['mass'] === 1000);
	$api->queue = [[$row], $row, $row, '%PDF-test', $row, ['result-ids' => [22]]];
	check($run('refresh')['remote_id'] === 22);
	check($run('label') === '%PDF-test' && end($api->calls)[3]);
	check($run('cancel')['state'] === 'cancelled');
	denied(fn() => $run('create'));
	denied(fn() => $run('cancel'));
	$model->db = new Storage();
	$model->db->race = true;
	$api->queue = [$address];
	denied(fn() => $run('create'));
	check(end($api->calls)[0] === 'POST');
	$model->db = new Storage();
	$api->queue = [$address, ['orders' => [['result-id' => 22, 'order-num' => 'fixture-5']]], $row,
		false, $row + ['last-oper-type' => 'DELIVERY'], false, $row, $row + []];
	check($run('create')['state'] === 'backlog');
	check($run('refresh')['operation'] === 'DELIVERY');
	denied(fn() => $run('cancel'));
	$api->queue = [['order-num' => 'other'] + $row];
	denied(fn() => $run('label'));

	foreach (['pvz' => 'ПВЗ', 'locker' => 'АПС'] as $kind => $type) {
		$model->db = new Storage();
		$location = ['region' => 'R', 'settlement' => 'T', 'address-source' => 'Office 2'];
		$card = ['postal-code' => '123457', 'type-code' => $type] + $location;
		$test = $order;
		$test['shipping_method']['code'] = 'pochta.' . $kind . '123457';
		$test['shipping_method']['pochta'] += ['point' => ['postcode' => '123457', 'kind' => $kind] + $location,
			'product' => 'ONLINE_PARCEL', 'rate_kopecks' => 12000];
		denied(fn() => $model->run($api, $test, 'create'));
		$test['telephone'] = '70000000000';
		$api->queue = [['type-code' => 'ГОПС'] + $card, $card, ['total-rate' => 11000, 'total-vat' => 2000]];
		denied(fn() => $model->run($api, $test, 'create'));
		denied(fn() => $model->run($api, $test, 'create'));
		check(!$api->queue && !$model->db->row);
		$api->queue = [$card, ['total-rate' => 10000, 'total-vat' => 2000],
			['orders' => [['result-id' => 22, 'order-num' => 'fixture-5']]], $row];
		check($model->run($api, $test, 'create')['remote_id'] === 22);
		$tariff = $api->calls[count($api->calls)-3][2];
		$payload = $api->calls[count($api->calls)-2][2][0];
		check($tariff['declared-value'] === 10000 && $tariff['delivery-point-index'] === '123457');
		check($payload['delivery-data']['delivery-point-index'] === '123457' && !isset($payload['index-to'])
			&& $payload['mail-type'] === $tariff['mail-type'] && $payload['tel-address'] === 70000000000);
		denied(fn() => $model->run($api, $test, 'create'));
	}

	$controller = new Pochta();
	$controller->session = (object)['data' => ['user_token' => 'fixture']];
	$controller->request = (object)['post' => ['action' => 'create', 'order_id' => '5'],
		'server' => ['REQUEST_METHOD' => 'POST'], 'get' => ['user_token' => 'fixture']];
	$controller->response = $controller->language = $controller->user = $controller->load = new class {
		public bool $allowed = true;
		public function hasPermission(string $mode, string $route): bool { return $this->allowed || $route !== 'sale/order'; }
		public function language(string $name): void {}
		public function get(string $key): string { return $key; }
		public function addHeader(string $header): void {}
		public function setOutput(string $output): void { check(json_decode($output, true)['message'] === 'error_permission'); }
	};
	$controller->shipment();
	$controller->request->post['confirmed'] = '1';
	$controller->user->allowed = false;
	$controller->shipment();
	$controller->user->allowed = true;
	$controller->request->get = [];
	$controller->shipment();
	echo "Shipment checks passed.\n";
}
