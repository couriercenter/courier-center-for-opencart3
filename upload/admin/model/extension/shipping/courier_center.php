<?php
/**
 * Courier Center - admin model (OpenCart 3). Port of admin/model/shipping/courier_center.php (OC4)
 * without install()/uninstall(): the schema lives in oc3/CCSchema (spec 5.9).
 */
class ModelExtensionShippingCourierCenter extends Model {

    public function getShipment($order_id) {
        $q = $this->db->query("SELECT * FROM `" . DB_PREFIX . "cc_shipments` WHERE `order_id` = '" . (int)$order_id . "' LIMIT 1");
        return $q->num_rows ? $q->row : array();
    }

    /** @return array order_id => cc_shipments row */
    public function getShipmentsByOrderIds(array $order_ids) {
        $ids = $this->intList($order_ids);
        if ($ids === '') {
            return array();
        }
        $out = array();
        foreach ($this->db->query("SELECT * FROM `" . DB_PREFIX . "cc_shipments` WHERE `order_id` IN (" . $ids . ")")->rows as $row) {
            $out[(int)$row['order_id']] = $row;
        }
        return $out;
    }

    /** @return array order_id => ['shipping_method' => title, 'shipping_code' => code] */
    public function getOrderShippingRows(array $order_ids) {
        $ids = $this->intList($order_ids);
        if ($ids === '') {
            return array();
        }
        $out = array();
        foreach ($this->db->query("SELECT `order_id`, `shipping_method`, `shipping_code`, `custom_field` FROM `" . DB_PREFIX . "order` WHERE `order_id` IN (" . $ids . ")")->rows as $row) {
            $out[(int)$row['order_id']] = $row;
        }
        return $out;
    }

    public function getOrderCustomField($order_id) {
        $q = $this->db->query("SELECT `custom_field` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$order_id . "' LIMIT 1");
        $cf = $q->num_rows ? json_decode((string)$q->row['custom_field'], true) : array();
        return is_array($cf) ? $cf : array();
    }

    /**
     * Remove the customer's BOX NOW choice from the order (custom_field). cc_delivery_mode «none» remembers the
     * merchant's decision, so a BOX NOW method with the locked checkbox does not bring BOX NOW back (1.1.5).
     */
    public function clearOrderBoxnow($order_id) {
        $cf = $this->getOrderCustomField($order_id);
        foreach (array('cc_locker_id', 'cc_locker_name', 'cc_locker_code', 'cc_locker_country') as $key) {
            unset($cf[$key]);
        }
        $cf['cc_delivery_mode'] = 'none';
        $this->db->query("UPDATE `" . DB_PREFIX . "order` SET `custom_field` = '" . $this->db->escape(json_encode($cf)) . "' WHERE `order_id` = '" . (int)$order_id . "'");
    }

    /** Write a BOX NOW selection (CCBoxnow::sanitizeSelection format) into the order's custom_field. */
    public function setOrderBoxnow($order_id, array $sel) {
        $cf = \Opencart\Extension\Couriercenter\Oc3\CCBoxnow::applyToCustomField($this->getOrderCustomField($order_id), $sel);
        $this->db->query("UPDATE `" . DB_PREFIX . "order` SET `custom_field` = '" . $this->db->escape(json_encode($cf)) . "' WHERE `order_id` = '" . (int)$order_id . "'");
    }

    public function voidShipment($order_id) {
        $this->db->query("UPDATE `" . DB_PREFIX . "cc_shipments` SET `is_voided` = 1 WHERE `order_id` = '" . (int)$order_id . "'");
    }

    public function removeBoxNow($order_id) {
        $this->db->query("UPDATE `" . DB_PREFIX . "cc_shipments` SET `is_boxnow` = 0, `locker_id` = '', `locker_code` = '', `locker_name` = '' WHERE `order_id` = '" . (int)$order_id . "'");
    }

    /** Active vouchers of a day; with $point only that pickup point's (the main one also counts vouchers from before 1.1.0). */
    public function countShipmentsForDate($date, $point = '', $is_main = false) {
        $sql = "SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "cc_shipments` WHERE DATE(`created_at`) = '" . $this->db->escape($date) . "' AND `voucher_number` != '' AND `is_voided` = 0";
        if ($point !== '') {
            $p = $this->db->escape($point);
            $sql .= $is_main ? " AND (`pickup_point` = '" . $p . "' OR `pickup_point` = '' OR `pickup_point` IS NULL)" : " AND `pickup_point` = '" . $p . "'";
        }
        $q = $this->db->query($sql);
        return (int)($q->row['total'] ?? 0);
    }

    private function intList(array $ids) {
        $clean = array();
        foreach ($ids as $id) {
            if ((int)$id > 0) {
                $clean[(int)$id] = (int)$id;
            }
        }
        return implode(',', $clean);
    }
}
