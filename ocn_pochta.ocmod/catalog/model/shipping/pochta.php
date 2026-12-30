<?php
namespace Opencart\Catalog\Model\Extension\OcnPochta\Shipping;

use Opencart\System\Library\Extension\OcnPochta\Otpravka;
/**
 * Class Pochta
 *
 * Russian Post delivery in the checkout: parcel, first class parcel, EMS and online parcel, by
 * the public tariff calculator for the postal code of the shipping address and the weight and
 * size of the cart.
 *
 * @package Opencart\Catalog\Model\Extension\OcnPochta\Shipping
 */
class Pochta extends \Opencart\System\Engine\Model {
	/**
	 * Quotes for an address.
	 *
	 * @param array<string, mixed> $address
	 *
	 * @return array<string, mixed>
	 */
	public function getQuote(array $address, ?string $selection = null): array {
		$this->load->language('extension/ocn_pochta/shipping/pochta');

		// Russian Post inside Russia only.
		if (strtoupper((string)($address['iso_code_2'] ?? '')) != 'RU') {
			return [];
		}

		if ($this->config->get('shipping_pochta_geo_zone_id')) {
			$this->load->model('localisation/geo_zone');

			if (!$this->model_localisation_geo_zone->getGeoZone((int)$this->config->get('shipping_pochta_geo_zone_id'), (int)$address['country_id'], (int)$address['zone_id'])) {
				return [];
			}
		}

		$method = [
			'code'       => 'pochta',
			'name'       => $this->language->get('heading_title'),
			'quote'      => [],
			'sort_order' => (int)$this->config->get('shipping_pochta_sort_order'),
			'error'      => false
		];

		$to = trim(html_entity_decode((string)($address['postcode'] ?? ''), ENT_QUOTES, 'UTF-8'));

		// Without the postal code there is nothing to calculate: the buyer is asked for it.
		if (!preg_match('/^[1-9][0-9]{5}$/D', $to)) {
			$method['error'] = $this->language->get('error_postcode');

			return $method;
		}

		$kinds = $this->getPackageConfig()['ocn_pochta_kinds'];

		$tariff = new \Opencart\System\Library\Extension\OcnPochta\Tariff($this->cache);

		$from = (string)$this->config->get('shipping_pochta_from');
		if (!preg_match('/^[1-9][0-9]{5}$/D', $from)) {
			return [];
		}

		foreach (array_unique(['RUB', $this->config->get('config_currency'), $this->session->data['currency']]) as $code) {
			if (!$this->currency->has($code) || !is_finite($rate = $this->currency->getValue($code)) || $rate <= 0) {
				$this->log->write('Russian Post: missing or invalid exchange rate');

				return [];
			}
		}

		$package = $this->getPackage();
		$declared = $this->config->get('shipping_pochta_declared') ? $this->getDeclared() : 0;
		if ($declared === null) {
			return [];
		}

		$tax_class_id = (int)$this->config->get('shipping_pochta_tax_class_id');

		$api = new Otpravka();
		$publicDown = $contractDown = false;
		foreach ($this->destinations($kinds, $to, $selection, $api) as [$kind, $objects, $destination, $point]) {
			$meta = ['from' => $from, 'to' => $to, 'package' => $package, 'declared' => $declared, 'point' => $point];
			if (isset($point['kind'])) {
				if ($contractDown) {
					continue;
				}
				$product = $objects['product'];
				try {
					$result = $api->pointRate($product, $from, $destination, $package, $declared);
				} catch (\RuntimeException $e) {
					$contractDown = true;
					$this->log->write('Russian Post: contract tariff unavailable');
					continue;
				}
				$meta['product'] = $product;
				$meta['rate_kopecks'] = (int)round(($result['price'] ?? 0) * 100);
			} else {
				if ($publicDown) {
					continue;
				}
				$object = $declared > 0 ? $objects['declared'] : $objects['plain'];
				$result = $tariff->calculate($object, $from, $destination, $package['weight'], [$package['length'], $package['width'], $package['height']], $declared, $selection !== null);
				if ($result === null && $tariff->getErrorCode() === 'connection') {
					$publicDown = true;
					$this->log->write('Russian Post: tariff service unavailable');
				}
			}
			if ($result === null) {
				continue;
			}
			$name = $point ? sprintf($this->language->get('text_' . ($point['kind'] ?? 'pickup')), $destination, $point['address-source']) : $this->language->get('text_' . $kind);

			if ($this->config->get('shipping_pochta_period') && $result['max'] > 0) {
				$period = $result['min'] && $result['min'] != $result['max'] ? $result['min'] . '–' . $result['max'] : (string)$result['max'];

				$name .= sprintf($this->language->get('text_period'), $period);
			}

			$cost = $this->getCost($result['price']);

			if ($cost === null) {
				continue;
			}

			$method['quote'][$kind] = [
				'code'         => 'pochta.' . $kind,
				'pochta'       => $meta,
				'name'         => $name,
				'cost'         => $cost,
				'tax_class_id' => $tax_class_id,
				'text'         => $cost > 0 ? $this->currency->format($this->tax->calculate($cost, $tax_class_id, (bool)$this->config->get('config_tax')), (string)$this->session->data['currency']) : $this->language->get('text_free')
			];
		}

		return $method['quote'] ? $method : [];
	}

	// Resolve extra offices only after ordinary quotes, so directory failures never hide them.
	private function destinations(array $kinds, string $to, ?string $selection, Otpravka $api): \Generator {
		foreach ($kinds as $kind => $objects) {
			if (($selection === null || $selection === $kind) && $this->config->get('shipping_pochta_kind_' . $kind)) {
				yield [$kind, $objects, $to, []];
			}
		}

		$enabled = [];
		if ($this->config->get('shipping_pochta_pickup') && $this->config->get('shipping_pochta_kind_parcel')) {
			$enabled['pickup'] = $kinds['parcel'];
		}
		foreach (['pvz', 'locker'] as $kind) {
			$product = $this->config->get('shipping_pochta_' . $kind);
			if (in_array($product, Otpravka::POINT_PRODUCTS, true)) {
				$enabled[$kind] = ['product' => $product];
			}
		}
		if (!$enabled || !$api->configured() || ($selection !== null && !preg_match('/^(pickup|pvz|locker)[0-9]{6}$/D', $selection))) {
			return;
		}

		$partners = isset($enabled['pvz']) || isset($enabled['locker']);
		$key = ($partners ? 'ocn_pochta.points.' : 'ocn_pochta.offices.') . $to;
		$cached = $selection === null ? $this->cache->get($key) : [];

		if (isset($cached['points'])) {
			$points = $cached['points'];
		} else {
			try {
				$points = $api->offices($to, $partners);
			} catch (\RuntimeException $e) {
				$points = [];
			}

			$this->cache->set($key, ['points' => $points], $points ? 600 : 60);
		}

		foreach ($points as $point) {
			$type = $point['kind'] ?? 'pickup';
			$code = $type . $point['postcode'];
			if (isset($enabled[$type]) && ($selection === null || $selection === $code)) {
				yield [$code, $enabled[$type], $point['postcode'], $point];
			}
		}
	}

	/**
	 * Parcel of the cart: weight in grams, size in cm.
	 *
	 * Products without a weight weigh the grams of the settings each. If every product has its
	 * dimensions, the parcel is as long and as wide as the largest of them and as high as all of
	 * them laid flat on each other, else it has the size of the settings.
	 *
	 * @return array{weight: int, length: int, width: int, height: int}
	 */
	public function getPackage(): array {
		$gram = $this->getClassId('weight_class', ['g', 'г']);
		$kilogram = $gram ? 0 : $this->getClassId('weight_class', ['kg', 'кг']);
		$centimetre = $this->getClassId('length_class', ['cm', 'см']);

		$weight = 0.0;
		$length = 0.0;
		$width = 0.0;
		$height = 0.0;
		$sized = (bool)$centimetre;

		foreach ($this->cart->getProducts() as $product) {
			if (!$product['shipping']) {
				continue;
			}

			$grams = 0.0;

			if ((float)$product['weight'] > 0) {
				if ($gram) {
					$grams = $this->weight->convert((float)$product['weight'], (int)$product['weight_class_id'], $gram);
				} elseif ($kilogram) {
					$grams = $this->weight->convert((float)$product['weight'], (int)$product['weight_class_id'], $kilogram) * 1000;
				}
			}

			$weight += $grams > 0 ? $grams : (float)$this->config->get('shipping_pochta_weight') * (int)$product['quantity'];

			$sides = [(float)($product['length'] ?? 0), (float)($product['width'] ?? 0), (float)($product['height'] ?? 0)];

			if ($sized && min($sides) > 0) {
				$sides = array_map(fn(float $side): float => $this->length->convert($side, (int)$product['length_class_id'], $centimetre), $sides);

				rsort($sides);

				$length = max($length, $sides[0]);
				$width = max($width, $sides[1]);
				$height += $sides[2] * (int)$product['quantity'];
			} else {
				$sized = false;
			}
		}

		if (!$sized || $length <= 0) {
			$length = (float)$this->config->get('shipping_pochta_length');
			$width = (float)$this->config->get('shipping_pochta_width');
			$height = (float)$this->config->get('shipping_pochta_height');
		}

		return [
			'weight' => max(1, (int)ceil($weight)),
			'length' => max(1, (int)ceil($length)),
			'width'  => max(1, (int)ceil($width)),
			'height' => max(1, (int)ceil($height))
		];
	}

	/**
	 * Declared value: the subtotal of the cart in kopecks.
	 *
	 * @return ?int
	 */
	private function getDeclared(): ?int {
		$total = $this->cart->getSubTotal();

		$currency = (string)$this->config->get('config_currency');

		if ($currency != 'RUB') {
			$total = $this->currency->convert($total, $currency, 'RUB');
		}

		$kopecks = round($total * 100);

		return is_finite($kopecks) && $kopecks < PHP_INT_MAX && ($kopecks > 0 || $this->cart->getSubTotal() == 0) ? (int)$kopecks : null;
	}

	/**
	 * Price for the buyer in the currency of the store: the price of Russian Post in rubles with
	 * the markup, rounded up to a ruble; 0 from the subtotal of free delivery.
	 *
	 * @param float $sum
	 *
	 * @return ?float
	 */
	private function getCost(float $sum): ?float {
		$free = (float)$this->config->get('shipping_pochta_free_total');

		if ($free > 0 && $this->cart->getSubTotal() >= $free) {
			return 0.0;
		}

		$sum = ceil($sum * (1 + (float)$this->config->get('shipping_pochta_markup_percent') / 100) + (float)$this->config->get('shipping_pochta_markup_fixed'));

		$currency = (string)$this->config->get('config_currency');

		if ($currency != 'RUB') {
			$sum = $this->currency->convert($sum, 'RUB', $currency);
		}

		return is_finite($sum) && $sum > 0 ? $sum : null;
	}

	/**
	 * Id of the weight or length class of a unit.
	 *
	 * @param string             $table  weight_class or length_class
	 * @param array<int, string> $units
	 *
	 * @return int 0 if the store has none
	 */
	private function getClassId(string $table, array $units): int {
		$table = $table == 'length_class' ? 'length_class' : 'weight_class';

		$query = $this->db->query("SELECT `" . $table . "_id` AS `id` FROM `" . DB_PREFIX . $table . "_description` WHERE LOWER(`unit`) IN ('" . implode("', '", array_map([$this->db, 'escape'], $units)) . "') LIMIT 1");

		return (int)($query->row['id'] ?? 0);
	}

	/**
	 * Kinds and settings of the package.
	 *
	 * @return array<string, mixed>
	 */
	private function getPackageConfig(): array {
		$_ = [];

		require dirname(__DIR__, 3) . '/system/config/pochta.php';

		return $_;
	}
}
