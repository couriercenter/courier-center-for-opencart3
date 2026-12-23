<?php
/**
 * Delivery choice on the storefront checkout (OpenCart 3): BOX NOW locker, or pickup from a Courier Center
 * station (setting station_checkout). One session value (cc_boxnow, delivery_mode pick | auto | station). Port of courier_center_boxnow.php (OC4) with the
 * OpenCart 3 rules of spec 5.7: widget through the footer on checkout pages, the choice is written
 * into EVERY order created while it is selected, cleared on checkout/success.
 */
require_once DIR_SYSTEM . 'library/couriercenter/oc3/CCControllerTrait.php';

use Opencart\Extension\Couriercenter\Oc3\CCBoxnow;

class ControllerExtensionShippingCourierCenterBoxnow extends Controller {
    use \Opencart\Extension\Couriercenter\Oc3\CCControllerTrait;

    /** Event catalog/view/common/footer/after. Returns nothing (spec 5.4). */
    public function widget(&$route = '', &$data = array(), &$output = '') {
        if (!is_string($output) || $output === '' || !$this->ccPhpOk()) {
            return;
        }
        try {
            $boxnow_on = (string)$this->config->get('shipping_courier_center_boxnow_enabled') === '1';
            $station_on = (string)$this->config->get('shipping_courier_center_station_checkout') === '1';
            if (!$boxnow_on && !$station_on) {
                return;
            }
            $this->ccBoot();
            $page = isset($this->request->get['route']) ? (string)$this->request->get['route'] : '';
            if (!CCBoxnow::routeWantsWidget($page) || strpos($output, 'cc-boxnow-wrap') !== false) {
                return;
            }
            $sel = (isset($this->session->data['cc_boxnow']) && is_array($this->session->data['cc_boxnow'])) ? $this->session->data['cc_boxnow'] : array();
            $station = ($sel['delivery_mode'] ?? '') === 'station';
            $svc = $this->ccService();
            $html = $this->load->view('extension/shipping/courier_center/boxnow_widget', array(
                'partner_id'       => CCBoxnow::PARTNER_ID,
                'save_url'         => $this->ccCatalogLink('extension/shipping/courier_center/boxnow/saveSession'),
                'boxnow_on'        => $boxnow_on,
                'boxnow_countries' => $svc->checkoutOffers('boxnow', 'CY') ? array('', 'GR', 'CY') : array('', 'GR'),
                'allowed_shipping' => $svc->checkoutMethods('boxnow', ''),
                'station_on'       => $station_on,
                'handled_shipping' => $svc->handledMethods(),
                'sel_station'      => !empty($sel['selected']) && $station,
                'country'          => $this->sessionCountry(),
                'country_url'      => $this->ccCatalogLink('extension/shipping/courier_center/boxnow/country'),
                'default_selected' => (string)$this->config->get('shipping_courier_center_boxnow_default_selected') === '1',
                'sel_selected'     => !empty($sel['selected']) && !$station,
                'sel_mode'         => $station ? '' : (string)($sel['delivery_mode'] ?? ''),
                'sel_locker_id'    => (string)($sel['locker_id'] ?? ''),
                'sel_locker_code'  => (string)($sel['locker_code'] ?? ''),
                'sel_locker_name'  => (string)($sel['locker_name'] ?? ''),
                'sel_locker_country' => (string)($sel['locker_country'] ?? ''),
            ));
            $pos = strripos($output, '</body>');
            $output = $pos === false ? $output . $html : substr($output, 0, $pos) . $html . substr($output, $pos);
        } catch (\Throwable $e) {
            $this->log->write('Courier Center BOX NOW widget: ' . $e->getMessage());
        }
    }

    /**
     * AJAX from the widget: the delivery country of the checkout (ISO, '' = not chosen yet). The widget asks
     * whenever the shipping methods are (re)drawn, i.e. after the address step: the choices depend on it.
     */
    public function country() {
        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode(array('iso' => $this->sessionCountry())));
    }

    /** ISO code of the checkout's delivery country from the session (shipping address, else payment), or ''. */
    private function sessionCountry() {
        foreach (array('shipping_address', 'payment_address') as $key) {
            $iso = isset($this->session->data[$key]['iso_code_2']) ? strtoupper(trim((string)$this->session->data[$key]['iso_code_2'])) : '';
            if ($iso !== '') {
                return $iso;
            }
        }
        return '';
    }

    /** The session's choice, or null when there is none or it is not offered for the delivery country. */
    private function sessionSelection() {
        $stored = (isset($this->session->data['cc_boxnow']) && is_array($this->session->data['cc_boxnow'])) ? $this->session->data['cc_boxnow'] : null;
        return ($stored !== null && $this->ccService()->checkoutOffers($stored['delivery_mode'] ?? '', $this->sessionCountry())) ? $stored : null;
    }

    /** AJAX from the widget: store / clear the choice in the session. */
    public function saveSession() {
        $this->response->addHeader('Content-Type: application/json');
        if (!$this->ccPhpOk()) {
            $this->response->setOutput(json_encode(array('success' => false)));
            return;
        }
        $this->ccBoot();
        $sel = CCBoxnow::sanitizeSelection($this->request->post);
        if ($sel === null) {
            unset($this->session->data['cc_boxnow']);
        } else {
            $this->session->data['cc_boxnow'] = $sel;
        }
        try {
            $this->syncSessionOrder($this->sessionSelection());
        } catch (\Throwable $e) {
            $this->log->write('Courier Center BOX NOW session order: ' . $e->getMessage());
        }
        $this->response->setOutput(json_encode(array('success' => true, 'selection' => $sel)));
    }

    /**
     * One-page checkouts (Journal 3 …) write the order when the shipping method changes, often BEFORE this AJAX
     * arrives, and card payments (Viva …) confirm the order from the bank's callback without the customer's
     * session: the order would stay without the choice. So the choice also goes straight into the session's
     * order while it is not confirmed yet (order_status_id 0), with the same rules as a storefront editOrder.
     */
    private function syncSessionOrder($sel) {
        $order_id = isset($this->session->data['order_id']) ? (int)$this->session->data['order_id'] : 0;
        if ($order_id <= 0) {
            return;
        }
        $q = $this->db->query("SELECT `order_status_id`, `custom_field`, `shipping_code` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $order_id . "' LIMIT 1");
        if (!$q->num_rows || (int)$q->row['order_status_id'] !== 0) {
            return;
        }
        $old = json_decode((string)$q->row['custom_field'], true);
        $old = is_array($old) ? $old : array();
        $cf = CCBoxnow::onEdit('', $old, $old, $sel, (string)$q->row['shipping_code'], $this->allowedMethods($sel, $q->row['shipping_code']));
        if ($cf !== $old) {
            $this->db->query("UPDATE `" . DB_PREFIX . "order` SET `custom_field` = '" . $this->db->escape(json_encode($cf)) . "' WHERE `order_id` = '" . $order_id . "'");
        }
    }

    /** Event catalog/model/checkout/order/addOrder/after: $args[0] = order data, $output = new order_id. */
    public function saveToOrder(&$route = '', &$args = array(), &$output = null) {
        if (!$this->ccPhpOk()) {
            return;
        }
        try {
            $order_id = (int)$output;
            $this->ccBoot();
            $stored = $this->sessionSelection(); // null when not offered in the delivery country
            if ($order_id <= 0 || empty($stored['selected'])) {
                return;
            }
            $shipping_code = isset($args[0]['shipping_code']) ? (string)$args[0]['shipping_code'] : '';
            if (!CCBoxnow::methodAllowed($shipping_code, $this->allowedMethods($stored, $shipping_code))) {
                return; // choice made for another shipping method
            }
            $q = $this->db->query("SELECT `custom_field` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $order_id . "' LIMIT 1");
            if (!$q->num_rows) {
                return;
            }
            $cf = CCBoxnow::applyToCustomField($q->row['custom_field'], CCBoxnow::sanitizeSelection($stored));
            $this->db->query("UPDATE `" . DB_PREFIX . "order` SET `custom_field` = '" . $this->db->escape(json_encode($cf)) . "' WHERE `order_id` = '" . $order_id . "'");
            // NOT cleared here: OpenCart 3 creates a new order every time the confirm step loads (spec 4.9).
        } catch (\Throwable $e) {
            $this->log->write('Courier Center BOX NOW order: ' . $e->getMessage());
        }
    }

    /** Event catalog/model/checkout/order/editOrder/before: $args[0] = order_id, $args[1] = order data. */
    public function keepOnEdit(&$route = '', &$args = array()) {
        if (!$this->ccPhpOk()) {
            return;
        }
        try {
            $order_id = isset($args[0]) ? (int)$args[0] : 0;
            if ($order_id <= 0 || !isset($args[1]) || !is_array($args[1])) {
                return;
            }
            $this->ccBoot();
            $q = $this->db->query("SELECT `custom_field` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $order_id . "' LIMIT 1");
            if ($q->num_rows) {
                $route_now = isset($this->request->get['route']) ? (string)$this->request->get['route'] : '';
                $stored = $this->sessionSelection();
                $shipping_code = isset($args[1]['shipping_code']) ? (string)$args[1]['shipping_code'] : '';
                $args[1]['custom_field'] = CCBoxnow::onEdit($route_now, $q->row['custom_field'], $args[1]['custom_field'] ?? array(),
                    $stored, $shipping_code, $this->allowedMethods($stored, $shipping_code));
            }
        } catch (\Throwable $e) {
            $this->log->write('Courier Center BOX NOW edit: ' . $e->getMessage());
        }
    }

    /** Event catalog/model/checkout/order/addOrderHistory/before: $args[0] = order_id, $args[1] = order_status_id. */
    public function onConfirm(&$route = '', &$args = array()) {
        if (!$this->ccPhpOk()) {
            return;
        }
        try {
            $order_id = isset($args[0]) ? (int)$args[0] : 0;
            $this->ccBoot();
            $stored = $this->sessionSelection();
            $session_order = isset($this->session->data['order_id']) ? (int)$this->session->data['order_id'] : 0;
            if ($order_id <= 0 || $stored === null || $session_order !== $order_id) {
                return;
            }
            $q = $this->db->query("SELECT `order_status_id`, `custom_field`, `shipping_code` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $order_id . "' LIMIT 1");
            if (!$q->num_rows) {
                return;
            }
            $cf = CCBoxnow::onConfirm($order_id, $session_order, $q->row['order_status_id'], isset($args[1]) ? $args[1] : 0,
                $q->row['custom_field'], $stored, (string)$q->row['shipping_code'], $this->allowedMethods($stored, $q->row['shipping_code']));
            if ($cf !== null) {
                $this->db->query("UPDATE `" . DB_PREFIX . "order` SET `custom_field` = '" . $this->db->escape(json_encode($cf)) . "' WHERE `order_id` = '" . $order_id . "'");
            }
        } catch (\Throwable $e) {
            $this->log->write('Courier Center BOX NOW confirm: ' . $e->getMessage());
        }
    }

    /** Event catalog/controller/checkout/success/before. */
    public function clearSession(&$route = '', &$data = array()) {
        unset($this->session->data['cc_boxnow']);
    }

    /** The shipping methods that offer the choice $sel (null = none). */
    private function allowedMethods($sel, $shipping_code) {
        return $this->ccService()->checkoutMethods(is_array($sel) ? ($sel['delivery_mode'] ?? '') : '', $shipping_code);
    }
}
