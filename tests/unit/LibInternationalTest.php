<?php
// 1.1.6: αποστολές εξωτερικού (ΤΚ ανά χώρα, 211 χωρίς πίνακα ελληνικών ΤΚ, BOX NOW / αυθημερόν μόνο Ελλάδα).
require_once CC_REPO . '/tests/support/FakeDb.php';
require_once CC_REPO . '/tests/support/FakeConfig.php';
require_once CC_REPO . '/tests/support/FakeApi.php';
foreach (array('CCCityScope', 'CCOrderAdapter', 'CCShipmentBuilder', 'CCOrderHistory', 'CCStatusTracker') as $cc_class) {
    require_once CC_LIB . "/$cc_class.php";
}
require_once CC_LIB . '/CCVoucherService.php';
require_once CC_REPO . '/tests/unit/Oc3VoucherServiceTest.php';

use Opencart\Extension\Couriercenter\Library\CCCityScope;
use Opencart\Extension\Couriercenter\Library\CCOrderAdapter;
use Opencart\Extension\Couriercenter\Library\CCShipmentBuilder;

function cc_intl_order($iso, $postcode, $country = 'Cyprus', array $o = array()) {
    return cc_oc3_order(array_merge(array(
        'shipping_address_1' => 'Makariou Avenue 10', 'shipping_city' => 'Nicosia', 'shipping_postcode' => $postcode,
        'shipping_iso_code_2' => $iso, 'shipping_country' => $country, 'payment_postcode' => $postcode, 'payment_iso_code_2' => $iso,
        'payment_country' => $country, 'payment_code' => 'bank_transfer', 'payment_method' => 'Τράπεζα',
    ), $o));
}
function cc_intl_builder(array $order) {
    list($svc) = cc_service();
    return new CCShipmentBuilder(new CCOrderAdapter($order), array_merge($svc->builderSettings(), array('shipper_station' => CCCityScope::get_station_for_postcode('10431'))));
}

function test_lib_intl_postcode_is_checked_per_country() {
    assert_true(cc_intl_builder(cc_intl_order('CY', '1065'))->validate_order(), 'Κύπρος 1065');
    assert_true(cc_intl_builder(cc_intl_order('GB', 'SW1A 2AA', 'United Kingdom'))->validate_order(), 'Αγγλία SW1A 2AA');
    assert_true(cc_intl_builder(cc_intl_order('PT', '1000-001', 'Portugal'))->validate_order(), 'Πορτογαλία 1000-001');
    assert_contains('Μη έγκυρος ΤΚ παραλήπτη για Cyprus', (string)cc_intl_builder(cc_intl_order('CY', '10$5'))->validate_order());
    assert_contains('5 ψηφία', (string)cc_intl_builder(cc_intl_order('GR', '1065', 'Greece'))->validate_order(), 'Ελλάδα όπως πριν');
    assert_true(cc_intl_builder(cc_oc3_order(array('payment_code' => 'bank_transfer')))->validate_order(), 'Ελλάδα 10671');
}
function test_lib_intl_service_is_211_without_the_greek_postcode_table() {
    assert_true(CCCityScope::get_station_for_postcode('10557') !== null, '10557 is a Greek postcode too');
    $de = cc_intl_builder(cc_intl_order('DE', '10557', 'Germany'))->build_payload('next_day', false, 'none');
    assert_same('211', $de['BasicService'], 'Βερολίνο 10557 ≠ Αθήνα 105 57');
    assert_same('DE', $de['Consignee']['CountryCode']);
    $gr = cc_intl_builder(cc_oc3_order(array('shipping_postcode' => '10557', 'payment_postcode' => '10557')))->build_payload('next_day', false, 'none');
    assert_same('111', $gr['BasicService'], 'Ελλάδα εντός πόλης όπως πριν');
}
function test_lib_intl_options_only_in_greece() {
    $cy = cc_intl_builder(cc_intl_order('CY', '1065'));
    assert_contains('BOX NOW δεν είναι διαθέσιμο για αποστολές εξωτερικού (Cyprus)', (string)$cy->validate_options('next_day', true));
    assert_same('Η αυθημερόν παράδοση ισχύει μόνο εντός Ελλάδας.', $cy->validate_options('same_day_3h', false));
    assert_true($cy->validate_options('next_day', false));
    assert_true(cc_intl_builder(cc_oc3_order())->validate_options('same_day_3h', true), 'Ελλάδα: όλα όπως πριν');
}
function test_lib_intl_preview_shows_the_country() {
    assert_same('Makariou Avenue 10, Nicosia 1065, Cyprus', cc_intl_builder(cc_intl_order('CY', '1065'))->get_consignee_address_preview());
    assert_same('Σόλωνος 5, Αθήνα 10671', cc_intl_builder(cc_oc3_order())->get_consignee_address_preview());
}
function test_lib_intl_country_helpers() {
    assert_true(CCShipmentBuilder::boxnowCountry(''), 'unknown yet = Greece');
    assert_true(CCShipmentBuilder::boxnowCountry('gr'));
    assert_false(CCShipmentBuilder::boxnowCountry('CY'));
    assert_same('Cyprus', (new CCOrderAdapter(cc_intl_order('CY', '1065')))->get_country_name());
}
function test_lib_intl_service_refuses_boxnow_and_creates_a_normal_voucher() {
    list($svc, , $api) = cc_service();
    $r = $svc->createForOrder(cc_intl_order('CY', '1065'), array('boxnow' => true));
    assert_same(array(false, 'validation'), array($r['success'], $r['stage']));
    assert_contains('Αφαίρεση BOX NOW', $r['error']);
    assert_count(0, $api->calls);
    $r = $svc->createForOrder(cc_intl_order('CY', '1065'), array());
    assert_true($r['success'], json_encode($r, JSON_UNESCAPED_UNICODE));
    $p = cc_sent_payload($api);
    assert_same(array('211', 'CY', '1065'), array($p['BasicService'], $p['Consignee']['CountryCode'], $p['Consignee']['ZipCode']));
}
function test_lib_intl_locked_boxnow_is_not_forced_abroad() {
    list($svc) = cc_service(array('shipping_courier_center_boxnow_enabled' => '1', 'shipping_courier_center_boxnow_default_selected' => '1',
        'shipping_courier_center_boxnow_shipping_methods' => array('courier_center')));
    assert_true($svc->boxnowForcedFor(cc_oc3_order()), 'Ελλάδα: όπως πριν');
    assert_false($svc->boxnowForcedFor(cc_intl_order('CY', '1065')), 'Κύπρος σε μέθοδο BOX NOW: κανονικό');
    assert_same(array(), $svc->boxnowForOrder(cc_intl_order('CY', '1065')));
}
