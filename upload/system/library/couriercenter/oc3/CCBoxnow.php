<?php
namespace Opencart\Extension\Couriercenter\Oc3;

/**
 * Checkout delivery choice for OpenCart 3 (pure functions, spec 5.7): BOX NOW («pick» / «auto») or pickup from a
 * Courier Center station («station»). One choice at a time, in the order's custom_field (cc_delivery_mode …).
 */
class CCBoxnow {
    const PARTNER_ID = 10853;
    /** cc_locker_country exists only for a locker outside Greece. */
    const KEYS = array('cc_delivery_mode', 'cc_locker_id', 'cc_locker_code', 'cc_locker_name', 'cc_locker_country');

    /** Checkout pages get the widget; the cart (shipping estimate), success, failure and voucher pages do not. */
    public static function routeWantsWidget($route) {
        $route = strtolower(trim((string)$route));
        if ($route === '' || strpos($route, 'checkout') === false) {
            return false;
        }
        foreach (array('checkout/cart', 'checkout/success', 'checkout/failure', 'checkout/voucher') as $skip) {
            if (strpos($route, $skip) === 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * Normalise a saveSession POST (or the stored session value). null = no choice.
     * A choice without a complete mode becomes "auto" (nearest locker): OpenCart 3 writes
     * the order when the confirm step LOADS, before any "Confirm" click could complete it.
     */
    public static function sanitizeSelection(array $in) {
        if (empty($in['selected'])) {
            return null;
        }
        if ((string)($in['delivery_mode'] ?? '') === 'station') {
            return array('selected' => true, 'delivery_mode' => 'station', 'locker_id' => '', 'locker_code' => '', 'locker_name' => '');
        }
        $id = self::clip(trim((string)($in['locker_id'] ?? '')), 64);
        if ((string)($in['delivery_mode'] ?? '') !== 'pick' || $id === '') {
            return array('selected' => true, 'delivery_mode' => 'auto', 'locker_id' => '', 'locker_code' => '', 'locker_name' => '');
        }
        $code = self::clip(trim((string)($in['locker_code'] ?? '')), 64);
        // OpenCart HTML-escapes POST data and the BOX NOW SDK sends entities too: store plain text.
        $name = self::clip(trim(html_entity_decode((string)($in['locker_name'] ?? ''), ENT_QUOTES, 'UTF-8')), 255);
        $sel = array('selected' => true, 'delivery_mode' => 'pick', 'locker_id' => $id, 'locker_code' => $code !== '' ? $code : $id, 'locker_name' => $name);
        if ((string)($in['locker_country'] ?? '') === 'CY') {
            $sel['locker_country'] = 'CY';
        }
        return $sel;
    }

    /** The locker the merchant picked on the admin map (POST locker_id/code/name) as a "pick" selection, or null. */
    public static function adminPick(array $post) {
        $sel = self::sanitizeSelection(array_merge($post, array('selected' => '1', 'delivery_mode' => 'pick')));
        return $sel['delivery_mode'] === 'pick' ? $sel : null;
    }

    /** The order's current BOX NOW choice for an order history note. */
    public static function choiceLabel(array $cf) {
        $name = trim((string)($cf['cc_locker_name'] ?? ''));
        $id = trim((string)($cf['cc_locker_id'] ?? ''));
        if ($name !== '' || $id !== '') {
            return $name !== '' ? $name : $id;
        }
        return (string)($cf['cc_delivery_mode'] ?? '') === 'auto' ? 'Αυτόματη εύρεση' : '—';
    }

    /** Merge a selection into an order's custom_field (array or JSON string). */
    public static function applyToCustomField($custom_field, array $sel) {
        $cf = is_array($custom_field) ? $custom_field : json_decode((string)$custom_field, true);
        if (!is_array($cf)) {
            $cf = array();
        }
        $cf['cc_delivery_mode'] = (string)$sel['delivery_mode'];
        $cf['cc_locker_id'] = (string)$sel['locker_id'];
        $cf['cc_locker_code'] = (string)$sel['locker_code'];
        $cf['cc_locker_name'] = (string)$sel['locker_name'];
        unset($cf['cc_locker_country']);
        if (!empty($sel['locker_country'])) {
            $cf['cc_locker_country'] = (string)$sel['locker_country'];
        }
        return $cf;
    }

    /**
     * The admin order edit (api/order/edit → editOrder) rewrites custom_field from the customer data and
     * would drop the BOX NOW choice: copy it from the stored custom_field unless the new data has one.
     */
    public static function keepOnEdit($old_custom_field, $new_custom_field) {
        $old = is_array($old_custom_field) ? $old_custom_field : json_decode((string)$old_custom_field, true);
        $new = is_array($new_custom_field) ? $new_custom_field : json_decode((string)$new_custom_field, true);
        if (!is_array($new)) {
            $new = array();
        }
        if (!is_array($old) || !isset($old['cc_delivery_mode']) || isset($new['cc_delivery_mode'])) {
            return $new;
        }
        foreach (self::KEYS as $k) {
            if ($k !== 'cc_locker_country' || !empty($old[$k])) {
                $new[$k] = (string)($old[$k] ?? '');
            }
        }
        return $new;
    }

    /**
     * custom_field for an editOrder call. Admin edit (api/...): keep the stored choice. Storefront rewrite
     * (one-page checkouts such as Journal 3 rewrite the order on every change): the CURRENT session choice,
     * none when it was unticked or the shipping method has no BOX NOW.
     */
    public static function onEdit($route, $old_custom_field, $new_custom_field, $session_sel, $shipping_code, array $allowed) {
        if (strpos((string)$route, 'api/') === 0) {
            return self::keepOnEdit($old_custom_field, $new_custom_field);
        }
        $cf = is_array($new_custom_field) ? $new_custom_field : json_decode((string)$new_custom_field, true);
        if (!is_array($cf)) {
            $cf = array();
        }
        foreach (self::KEYS as $k) {
            unset($cf[$k]);
        }
        $sel = is_array($session_sel) ? self::sanitizeSelection($session_sel) : null;
        if ($sel === null || !self::methodAllowed($shipping_code, $allowed)) {
            return $cf;
        }
        return self::applyToCustomField($cf, $sel);
    }

    /**
     * Safety net for any checkout (some write the order their own way): on the FIRST confirmation of the
     * customer's own order (status 0 → >0, the session's order_id) write the session's current choice.
     * @return array|null the new custom_field, null = leave the order alone
     */
    public static function onConfirm($order_id, $session_order_id, $old_status, $new_status, $old_custom_field, $session_sel, $shipping_code, array $allowed) {
        if ((int)$order_id <= 0 || (int)$order_id !== (int)$session_order_id || (int)$old_status !== 0 || (int)$new_status <= 0) {
            return null;
        }
        $sel = is_array($session_sel) ? self::sanitizeSelection($session_sel) : null;
        if ($sel === null || !self::methodAllowed($shipping_code, $allowed)) {
            return null;
        }
        $old = is_array($old_custom_field) ? $old_custom_field : json_decode((string)$old_custom_field, true);
        if (!is_array($old)) {
            $old = array();
        }
        $new = self::applyToCustomField($old, $sel);
        return $new === $old ? null : $new;
    }

    /** Is the choice offered for this shipping code ("courier_center.courier_center")? */
    public static function methodAllowed($shipping_code, array $allowed) {
        $code = (string)$shipping_code;
        $dot = strpos($code, '.');
        $prefix = $dot === false ? $code : substr($code, 0, $dot);
        return $prefix !== '' && in_array($prefix, array_map('strval', $allowed), true);
    }

    private static function clip($s, $max) {
        return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }
}
