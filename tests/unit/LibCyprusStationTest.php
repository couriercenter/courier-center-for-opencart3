<?php
/** 1.2.0: BOX NOW Cyprus and pickup from a Courier Center station (shared library + OpenCart 3 checkout rules). */
require_once __DIR__ . '/Oc3VoucherServiceTest.php';
require_once __DIR__ . '/LibInternationalTest.php';
require_once CC_OC3 . '/CCBoxnow.php';

use Opencart\Extension\Couriercenter\Library\CCShipmentBuilder;
use Opencart\Extension\Couriercenter\Library\CCVoucherService;
use Opencart\Extension\Couriercenter\Oc3\CCBoxnow;

function cc_cy_order(array $o = array()) {
    return array_merge(cc_intl_order('CY', '1065'), array('telephone' => '99 123456'), $o);
}
function cc_cy_locker(array $o = array()) {
    return array_merge(array('boxnow' => true, 'locker_id' => '6028', 'locker_code' => '6028', 'locker_name' => 'Nicosia', 'locker_country' => 'CY'), $o);
}

function test_lib_cy_mobile_formats() {
    foreach (array('99123456', '99 123 456', '+357 99123456', '0035799123456', '35799123456') as $ok) {
        assert_same('35799123456', CCShipmentBuilder::cyprusMobile($ok), $ok);
    }
    foreach (array('', '6911111111', '22123456', '+306911111111', '9912345') as $bad) {
        assert_same('', CCShipmentBuilder::cyprusMobile($bad), $bad);
    }
}
function test_lib_cy_boxnow_voucher() {
    list($svc, , $api) = cc_service();
    $r = $svc->createForOrder(cc_cy_order(), cc_cy_locker());
    assert_true($r['success'], json_encode($r, JSON_UNESCAPED_UNICODE));
    $p = cc_sent_payload($api);
    assert_same(array('Prefix' => 'ATH', 'Code' => '6028'), $p['LockerDeliveryInfo']);
    assert_same(array('CY', '35799123456'), array($p['Consignee']['CountryCode'], $p['Consignee']['Mobile1']));
    assert_false(isset($p['IsDeliveryAtStation']));
}
function test_lib_cy_boxnow_refusals() {
    list($svc, , $api) = cc_service();
    $cases = array(
        array(cc_cy_order(), cc_cy_locker(array('locker_id' => '')), 'διάλεξε locker από τον χάρτη'),
        array(cc_cy_order(array('telephone' => '6911111111')), cc_cy_locker(), 'κυπριακό κινητό'),
        array(cc_cy_order(), cc_cy_locker(array('locker_country' => '')), 'δεν είναι στη χώρα παράδοσης (Cyprus)'),
        array(cc_oc3_order(array('payment_code' => 'bank_transfer')), cc_cy_locker(), 'δεν είναι στη χώρα παράδοσης'),
        array(cc_oc3_order(array('payment_code' => 'bank_transfer')), array('boxnow' => true, 'at_station' => true), 'Διάλεξε ένα από τα δύο'),
        array(cc_cy_order(), array('at_station' => true), 'μόνο εντός Ελλάδας'),
    );
    foreach ($cases as $c) {
        $r = $svc->createForOrder($c[0], $c[1]);
        assert_same(array(false, 'validation'), array($r['success'], $r['stage']), $c[2]);
        assert_contains($c[2], $r['error']);
    }
    assert_count(0, $api->calls);
}
function test_lib_station_voucher() {
    list($svc, $db, $api) = cc_service();
    $r = $svc->createForOrder(cc_oc3_order(), array('at_station' => true));
    assert_true($r['success'], json_encode($r, JSON_UNESCAPED_UNICODE));
    $p = cc_sent_payload($api);
    assert_same(true, $p['IsDeliveryAtStation']);
    assert_false(isset($p['LockerDeliveryInfo']));
    assert_count(1, $db->matching("/INSERT INTO `oc_cc_shipments`.*`is_station` = '1'/s"));
    assert_count(1, $db->matching('/oc_order_history.*Παραλαβή από κατάστημα/s'));
}
function test_lib_station_field_absent_without_the_choice() {
    list($svc, , $api) = cc_service();
    $svc->createForOrder(cc_oc3_order(), array());
    assert_false(array_key_exists('IsDeliveryAtStation', cc_sent_payload($api)));
}
function test_lib_delivery_for_order() {
    list($svc) = cc_service();
    $station = cc_oc3_order(array('custom_field' => array('cc_delivery_mode' => 'station')));
    assert_same(array('at_station' => true), $svc->deliveryForOrder($station, array()));
    assert_same(array(), $svc->deliveryForOrder(cc_oc3_order(), array()));
    // after a void the merchant's last voucher decides
    assert_same(array(), $svc->deliveryForOrder($station, array('voucher_number' => 'X', 'is_voided' => 1, 'is_station' => 0)));
    assert_same(array('at_station' => true), $svc->deliveryForOrder(cc_oc3_order(), array('voucher_number' => 'X', 'is_voided' => 1, 'is_station' => 1)));
    $bn = $svc->deliveryForOrder(cc_oc3_order(array('custom_field' => '{"cc_delivery_mode":"pick","cc_locker_id":"6028","cc_locker_country":"CY"}')), array());
    assert_same(array(true, '6028', 'CY'), array($bn['boxnow'], $bn['locker_id'], $bn['locker_country']));
}
function test_lib_checkout_offers_are_off_by_default() {
    list($off) = cc_service();
    assert_true($off->checkoutOffers('pick', '') && $off->checkoutOffers('auto', 'gr'));
    assert_false($off->checkoutOffers('pick', 'CY'));
    assert_false($off->checkoutOffers('station', 'GR'));
    list($on) = cc_service(array('shipping_courier_center_boxnow_cyprus' => '1', 'shipping_courier_center_station_checkout' => '1'));
    assert_true($on->checkoutOffers('pick', 'CY') && $on->checkoutOffers('station', 'GR') && $on->checkoutOffers('station', ''));
    assert_false($on->checkoutOffers('station', 'CY'));
    assert_false($on->checkoutOffers('pick', 'DE'));
}
function test_lib_checkout_methods() {
    list($all) = cc_service();
    assert_same(array('flat'), $all->checkoutMethods('station', 'flat.flat'), 'no list = every method');
    assert_same(array(), $all->checkoutMethods('station', 'pickup.pickup'), 'the shop\'s own pickup never');
    list($some) = cc_service(array('shipping_courier_center_handled_shipping_methods' => array('courier_center', 'pickup')));
    assert_same(array('courier_center'), $some->checkoutMethods('station', 'flat.flat'));
    assert_same(array('courier_center'), $all->checkoutMethods('pick', 'flat.flat'));
}
function test_lib_locked_boxnow_in_cyprus_only_with_the_setting() {
    $s = array('shipping_courier_center_boxnow_enabled' => '1', 'shipping_courier_center_boxnow_default_selected' => '1',
        'shipping_courier_center_boxnow_shipping_methods' => array('courier_center'));
    list($svc) = cc_service($s + array('shipping_courier_center_boxnow_cyprus' => '1'));
    assert_true($svc->boxnowForcedFor(cc_cy_order()));
    assert_false($svc->boxnowForcedFor(cc_oc3_order(array('custom_field' => array('cc_delivery_mode' => 'station')))));
}
function test_oc3_station_and_cyprus_choice_in_the_custom_field() {
    $st = CCBoxnow::sanitizeSelection(array('selected' => '1', 'delivery_mode' => 'station', 'locker_id' => '9'));
    assert_same(array('station', ''), array($st['delivery_mode'], $st['locker_id']));
    $cy = CCBoxnow::sanitizeSelection(array('selected' => '1', 'delivery_mode' => 'pick', 'locker_id' => '6028', 'locker_country' => 'CY'));
    assert_same('CY', $cy['locker_country']);
    $cf = CCBoxnow::applyToCustomField(array('5' => 'x'), $cy);
    assert_same('CY', $cf['cc_locker_country']);
    // the admin order edit keeps both kinds
    assert_same('CY', CCBoxnow::keepOnEdit($cf, array())['cc_locker_country']);
    assert_same('station', CCBoxnow::keepOnEdit(CCBoxnow::applyToCustomField(array(), $st), array())['cc_delivery_mode']);
    // changing the choice leaves nothing of the old one
    $gr = CCBoxnow::applyToCustomField($cf, CCBoxnow::sanitizeSelection(array('selected' => '1', 'delivery_mode' => 'pick', 'locker_id' => '1')));
    assert_false(isset($gr['cc_locker_country']));
    assert_same(array('5' => 'x'), CCBoxnow::onEdit('checkout/confirm', $cf, $cf, null, 'courier_center.courier_center', array('courier_center')));
}
