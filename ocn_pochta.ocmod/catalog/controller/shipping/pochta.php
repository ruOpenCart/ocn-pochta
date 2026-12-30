<?php
namespace Opencart\Catalog\Controller\Extension\OcnPochta\Shipping;

class Pochta extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_pochta/shipping/pochta';
	private static string $warning = '';

	public function save(string &$route, array &$args): void {
		$code = $this->request->post['shipping_method'] ?? '';

		if (is_string($code) && str_starts_with($code, 'pochta.')) {
			$quote = $this->session->data['shipping_methods']['pochta']['quote'][substr($code, 7)] ?? [];

			if (!$this->valid($code, $quote)) {
				$route = self::ROUTE . '.error';
			}
		}
	}

	public function confirm(string &$route, array &$args): void {
		$quote = $this->session->data['shipping_method'] ?? [];

		if (str_starts_with($quote['code'] ?? '', 'pochta.')) {
			$this->valid($quote['code'], $quote);
		}
	}

	private function valid(string $code, array $previous): bool {
		$session = &$this->session->data;
		$address = $session['shipping_address'] ?? [];

		if ($address && $this->config->get('shipping_pochta_status') && ($previous['code'] ?? '') === $code) {
			$this->load->model(self::ROUTE);
			$kind = substr($code, 7);
			$current = $this->model_extension_ocn_pochta_shipping_pochta->getQuote($address, $kind);

			if (isset($current['quote'][$kind]) && $current['quote'][$kind] == $previous) {
				return true;
			}
		}

		unset($session['shipping_methods']['pochta']);

		if (str_starts_with($session['shipping_method']['code'] ?? '', 'pochta.')) {
			unset($session['shipping_method'], $session['payment_method'], $session['payment_methods']);
		}

		$this->load->language(self::ROUTE);
		self::$warning = $this->language->get('error_changed');

		return false;
	}

	public function warning(string &$route, array &$data, string &$output): void {
		if (self::$warning !== '') {
			$output = '<div class="alert alert-warning" role="alert">' . htmlspecialchars(self::$warning, ENT_QUOTES, 'UTF-8') . '</div>' . $output;
		}
	}

	public function error(): void {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(['error' => $this->language->get('error_changed')]));
	}
}
