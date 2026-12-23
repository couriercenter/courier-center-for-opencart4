<?php
namespace Opencart\Catalog\Controller\Extension\Couriercenter\Shipping;

require_once DIR_EXTENSION . 'couriercenter/library/oc4/loader.php';

/**
 * Delivery choice at checkout (storefront): BOX NOW locker, or pickup from a Courier Center station
 * (setting station_checkout). One session value (cc_boxnow, delivery_mode pick | auto | station).
 *
 * - widget()      injects the locker-picker into the checkout page
 *                 (event: catalog/view/checkout/checkout/after)
 * - saveSession() persists the customer's choice in the catalog session (AJAX)
 * - saveToOrder() writes the chosen locker into oc_order.custom_field when the
 *                 order is created (event: catalog/model/checkout/order/addOrder/after)
 *                 using the same keys the admin order panel already reads.
 */
class CourierCenterBoxnow extends \Opencart\System\Engine\Controller {
    use \Opencart\Extension\Couriercenter\Library\Oc4\CCOc4Controller;

    const PARTNER_ID = 10853;
    /** The choice in the order's custom_field; cc_locker_country exists only for a locker outside Greece. */
    const KEYS = ['cc_delivery_mode', 'cc_locker_id', 'cc_locker_code', 'cc_locker_name', 'cc_locker_country'];

    public function widget(string &$route, array &$data, mixed &$output): void {
        $boxnow_on = (string)$this->config->get('shipping_courier_center_boxnow_enabled') === '1';
        $station_on = (string)$this->config->get('shipping_courier_center_station_checkout') === '1';
        if (!$boxnow_on && !$station_on) {
            return;
        }
        // Only on the checkout page output, and never twice.
        if (strpos((string)$output, 'id="checkout-checkout"') === false) {
            return;
        }
        if (strpos((string)$output, 'cc-boxnow-wrap') !== false) {
            return;
        }

        $sel = $this->session->data['cc_boxnow'] ?? [];
        $station = ($sel['delivery_mode'] ?? '') === 'station';
        $svc = $this->ccService();

        $widget_data = [
            'partner_id'           => self::PARTNER_ID,
            'save_url'             => $this->url->link('extension/couriercenter/shipping/courier_center_boxnow.saveSession', 'language=' . $this->config->get('config_language'), true),
            'sel_selected'         => !empty($sel['selected']) && !$station,
            'sel_station'          => !empty($sel['selected']) && $station,
            'sel_mode'             => $station ? '' : (string)($sel['delivery_mode'] ?? ''),
            'sel_locker_id'        => (string)($sel['locker_id'] ?? ''),
            'sel_locker_name'      => (string)($sel['locker_name'] ?? ''),
            'sel_locker_country'   => (string)($sel['locker_country'] ?? ''),
            'allowed_shipping_json'=> json_encode($svc->checkoutMethods('boxnow', '')),
            'boxnow_on'            => $boxnow_on,
            'boxnow_countries'     => $svc->checkoutOffers('boxnow', 'CY') ? ['', 'GR', 'CY'] : ['', 'GR'],
            'station_on'           => $station_on,
            'handled_shipping'     => $svc->handledMethods(),
            'country_json'         => json_encode($this->sessionCountry()),
            'country_url'          => $this->url->link('extension/couriercenter/shipping/courier_center_boxnow.country', 'language=' . $this->config->get('config_language'), true),
            'default_selected'     => ((string)$this->config->get('shipping_courier_center_boxnow_default_selected') === '1'),
        ];

        $html = $this->load->view('extension/couriercenter/shipping/boxnow_widget', $widget_data);

        // Inject just before </body> so the trailing script runs; the script
        // relocates the widget to sit under the shipping-method block.
        if (stripos((string)$output, '</body>') !== false) {
            $output = preg_replace('/<\/body>/i', $html . '</body>', (string)$output, 1);
        } else {
            $output .= $html;
        }
    }

    /**
     * AJAX from the widget: the delivery country of the checkout (ISO, '' = not chosen yet). The widget asks
     * whenever the shipping methods are (re)drawn, i.e. after the address step: the choices depend on it.
     */
    public function country(): void {
        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode(['iso' => $this->sessionCountry()]));
    }

    /** ISO code of the checkout's delivery country from the session (shipping address, else payment), or ''. */
    private function sessionCountry(): string {
        foreach (['shipping_address', 'payment_address'] as $key) {
            $iso = strtoupper(trim((string)($this->session->data[$key]['iso_code_2'] ?? '')));
            if ($iso !== '') {
                return $iso;
            }
        }
        return '';
    }

    public function saveSession(): void {
        $this->response->addHeader('Content-Type: application/json');

        $selected    = !empty($this->request->post['selected']);
        $mode        = (string)($this->request->post['delivery_mode'] ?? '');
        $locker_id   = trim((string)($this->request->post['locker_id']   ?? ''));
        $locker_code = trim((string)($this->request->post['locker_code'] ?? ''));
        // The BOX NOW map SDK returns the address HTML-encoded (e.g. "&amp;").
        // Decode it once so the stored/displayed locker name reads cleanly.
        $locker_name = trim(html_entity_decode((string)($this->request->post['locker_name'] ?? ''), ENT_QUOTES, 'UTF-8'));

        if (!$selected) {
            unset($this->session->data['cc_boxnow']);
        } else {
            $this->session->data['cc_boxnow'] = [
                'selected'      => true,
                'delivery_mode' => in_array($mode, ['auto', 'pick', 'station'], true) ? $mode : '',
                'locker_id'     => $locker_id,
                'locker_code'   => $locker_code !== '' ? $locker_code : $locker_id,
                'locker_name'   => $locker_name,
                'locker_country' => (string)($this->request->post['locker_country'] ?? '') === 'CY' ? 'CY' : '',
            ];
        }
        try {
            $this->syncSessionOrder();
        } catch (\Throwable $e) {
            $this->log->write('Courier Center BOX NOW session order: ' . $e->getMessage());
        }

        $this->response->setOutput(json_encode(['success' => true]));
    }

    /**
     * One-page checkouts write the order when the shipping method changes, often BEFORE this AJAX arrives,
     * and card payments confirm the order from the bank's callback without the customer's session: the order
     * would stay without the choice. So the choice also goes straight into the session's order while it is
     * not confirmed yet (order_status_id 0), with the same rules as a checkout editOrder (1.1.5).
     */
    private function syncSessionOrder(): void {
        $order_id = (int)($this->session->data['order_id'] ?? 0);
        if ($order_id <= 0) {
            return;
        }
        $q = $this->db->query("SELECT `order_status_id`, `custom_field`, `shipping_method` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $order_id . "' LIMIT 1");
        if (!$q->num_rows || (int)$q->row['order_status_id'] !== 0) {
            return;
        }
        $old = json_decode((string)$q->row['custom_field'], true);
        $old = is_array($old) ? $old : [];
        $custom = $old;
        foreach (self::KEYS as $k) {
            unset($custom[$k]);
        }
        $sm = json_decode((string)$q->row['shipping_method'], true);
        $custom = array_merge($custom, $this->selectionFields(['shipping_method' => is_array($sm) ? $sm : []]));
        if ($custom !== $old) {
            $this->db->query("UPDATE `" . DB_PREFIX . "order` SET `custom_field` = '" . $this->db->escape(json_encode($custom)) . "' WHERE `order_id` = '" . $order_id . "'");
        }
    }

    public function saveToOrder(string &$route, array &$args, mixed &$output): void {
        $order_id = (int)$output;
        if ($order_id <= 0) {
            return;
        }

        $fields = $this->selectionFields($args[0] ?? []);
        if (!$fields) {
            return;
        }

        $q = $this->db->query("SELECT `custom_field` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$order_id . "' LIMIT 1");
        if (!$q->num_rows) {
            return;
        }

        $custom = json_decode($q->row['custom_field'] ?? '{}', true);
        if (!is_array($custom)) {
            $custom = [];
        }

        $this->db->query(
            "UPDATE `" . DB_PREFIX . "order` SET `custom_field` = '" . $this->db->escape(json_encode(array_merge($custom, $fields))) . "'
             WHERE `order_id` = '" . (int)$order_id . "'"
        );
        // NOT cleared here: OpenCart 4 rewrites the same order (editOrder) whenever the customer changes
        // something before "Confirm" and keepOnEdit() needs the choice. clearSession() runs on checkout/success.
    }

    /**
     * Event catalog/model/checkout/order/editOrder/before: $args[0] = order_id, $args[1] = order data.
     * editOrder resets custom_field from the customer data. Checkout: write the current choice (it may have
     * been ticked or unticked meanwhile). Admin edit (api/...): keep the stored choice.
     */
    public function keepOnEdit(string &$route, array &$args): void {
        $order_id = (int)($args[0] ?? 0);
        if ($order_id <= 0 || !isset($args[1]) || !is_array($args[1])) {
            return;
        }
        $custom = $args[1]['custom_field'] ?? [];
        if (!is_array($custom)) {
            $custom = json_decode((string)$custom, true) ?: [];
        }

        if (str_starts_with((string)($this->request->get['route'] ?? ''), 'api/')) {
            if (isset($custom['cc_delivery_mode'])) {
                return;
            }
            $q = $this->db->query("SELECT `custom_field` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $order_id . "' LIMIT 1");
            $old = $q->num_rows ? json_decode((string)$q->row['custom_field'], true) : null;
            if (!is_array($old) || !isset($old['cc_delivery_mode'])) {
                return;
            }
            foreach (self::KEYS as $k) {
                if ($k !== 'cc_locker_country' || !empty($old[$k])) {
                    $custom[$k] = (string)($old[$k] ?? '');
                }
            }
        } else {
            foreach (self::KEYS as $k) {
                unset($custom[$k]);
            }
            $custom = array_merge($custom, $this->selectionFields($args[1]));
        }
        $args[1]['custom_field'] = $custom;
    }

    /**
     * Event catalog/model/checkout/order/addHistory/before: $args[0] = order_id, $args[1] = order_status_id.
     * Safety net for any checkout (some write the order their own way): on the FIRST confirmation of the
     * customer's own order (status 0 → >0, the session's order_id) write the session's current choice.
     */
    public function onConfirm(string &$route, array &$args): void {
        $order_id = (int)($args[0] ?? 0);
        if ($order_id <= 0 || (int)($args[1] ?? 0) <= 0 || $order_id !== (int)($this->session->data['order_id'] ?? 0)) {
            return;
        }
        $q = $this->db->query("SELECT `order_status_id`, `custom_field`, `shipping_method` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $order_id . "' LIMIT 1");
        if (!$q->num_rows || (int)$q->row['order_status_id'] !== 0) {
            return;
        }
        $sm = json_decode((string)$q->row['shipping_method'], true);
        $fields = $this->selectionFields(['shipping_method' => is_array($sm) ? $sm : []]);
        if (!$fields) {
            return;
        }
        $custom = json_decode((string)$q->row['custom_field'], true);
        if (!is_array($custom)) {
            $custom = [];
        }
        $new = array_merge(array_diff_key($custom, array_flip(self::KEYS)), $fields);
        if ($new != $custom) {
            $this->db->query("UPDATE `" . DB_PREFIX . "order` SET `custom_field` = '" . $this->db->escape(json_encode($new)) . "' WHERE `order_id` = '" . $order_id . "'");
        }
    }

    /** Event catalog/controller/checkout/success/before: a new order starts without a stale choice. */
    public function clearSession(string &$route, array &$args): void {
        unset($this->session->data['cc_boxnow']);
    }

    /** The session's choice as custom_field keys, or [] (none, or not offered for this country / shipping method). */
    private function selectionFields(array $order_data): array {
        $sel = $this->session->data['cc_boxnow'] ?? [];
        if (empty($sel['selected'])) {
            return [];
        }
        $mode = (string)($sel['delivery_mode'] ?? '');
        $svc = $this->ccService();
        if (!$svc->checkoutOffers($mode, $this->sessionCountry())) {
            return [];
        }
        // Only for an order with a shipping method that offers it (the choice may be left from another method).
        $sm = $order_data['shipping_method'] ?? [];
        $code = is_array($sm) ? (string)($sm['code'] ?? '') : (string)($order_data['shipping_code'] ?? '');
        if (!in_array(explode('.', $code)[0], $svc->checkoutMethods($mode, $code), true)) {
            return [];
        }
        if ($mode === 'station') {
            return ['cc_delivery_mode' => 'station', 'cc_locker_id' => '', 'cc_locker_code' => '', 'cc_locker_name' => ''];
        }
        // Server-side check: "pick" without a locker becomes "auto" (nearest locker), like OpenCart 3.
        $locker_id = trim((string)($sel['locker_id'] ?? ''));
        $pick = $mode === 'pick' && $locker_id !== '';
        return [
            'cc_delivery_mode' => $pick ? 'pick' : 'auto',
            'cc_locker_id'     => $pick ? $locker_id : '',
            'cc_locker_code'   => $pick ? (string)($sel['locker_code'] ?? '') : '',
            'cc_locker_name'   => $pick ? (string)($sel['locker_name'] ?? '') : '',
        ] + ($pick && ($sel['locker_country'] ?? '') === 'CY' ? ['cc_locker_country' => 'CY'] : []);
    }
}
