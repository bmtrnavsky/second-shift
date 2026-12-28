<?php
/**
 * Shipped action-category table for abilities we have read in code.
 *
 * Each entry names the category and the file and line that prove it (paths
 * are relative to the plugin that registers the ability). Abilities not
 * listed here fall back to their own label and keyword check.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	// WooCommerce 11.4.1 — money.
	'woocommerce/order-refund-create'         => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/OrderRefundCreate.php:307' ),
	'woocommerce/order-update'                => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/OrderUpdate.php:126' ),
	'woocommerce/order-update-status'         => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/OrderUpdateStatus.php:99' ),
	'woocommerce/order-create'                => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/OrderCreate.php:131' ),
	'woocommerce/payment-gateway-update'      => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/PaymentGatewayUpdate.php:106' ),
	'woocommerce/coupon-create'               => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/CouponCreate.php:86' ),
	'woocommerce/coupon-update'               => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/CouponUpdate.php:86' ),
	'woocommerce/tax-rate-create'             => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/TaxRateCreate.php:107' ),
	'woocommerce/tax-rate-update'             => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/TaxRateUpdate.php:113' ),
	'woocommerce/tax-rate-delete'             => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/TaxRateDelete.php:90' ),
	// WooCommerce — email.
	'woocommerce/order-send-email'            => array( 'category' => 'email', 'source' => 'woocommerce/src/Internal/Abilities/Domain/OrderSendEmail.php:146' ),
	'woocommerce/order-add-note'              => array( 'callback' => 'bt_mcp_ability_category_order_add_note', 'source' => 'woocommerce/src/Internal/Abilities/Domain/OrderAddNote.php:93' ),
	// WooCommerce — settings.
	'woocommerce/settings-update'             => array( 'category' => 'settings', 'source' => 'woocommerce/src/Internal/Abilities/Domain/SettingsUpdate.php:440' ),
	'woocommerce/shipping-zone-create'        => array( 'category' => 'settings', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ShippingZoneCreate.php:150' ),
	'woocommerce/shipping-zone-method-create' => array( 'category' => 'settings', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ShippingZoneMethodCreate.php:92' ),
	'woocommerce/shipping-zone-method-update' => array( 'category' => 'settings', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ShippingZoneMethodUpdate.php:85' ),
	'woocommerce/system-status-tool-run'      => array( 'category' => 'settings', 'source' => 'woocommerce/src/Internal/Abilities/Domain/SystemStatusToolRun.php:87' ),
	// WooCommerce — content.
	'woocommerce/product-create'              => array( 'category' => 'content', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ProductCreate.php:141' ),
	'woocommerce/product-update'              => array( 'category' => 'content', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ProductUpdate.php:165' ),
	'woocommerce/product-delete'              => array( 'category' => 'content', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ProductDelete.php:193' ),
	'woocommerce/product-review-update'       => array( 'category' => 'content', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ProductReviewUpdate.php:93' ),
	'woocommerce/product-review-reply'        => array( 'category' => 'content', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ProductReviewReply.php:88' ),
	'woocommerce/product-term-create'         => array( 'category' => 'content', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ProductTermCreate.php:81' ),
	'woocommerce/product-term-update'         => array( 'category' => 'content', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ProductTermUpdate.php:81' ),
	'woocommerce/product-attribute-create'    => array( 'category' => 'content', 'source' => 'woocommerce/src/Internal/Abilities/Domain/ProductAttributeCreate.php:90' ),
	'woocommerce/customer-update'             => array( 'category' => 'content', 'source' => 'woocommerce/src/Internal/Abilities/Domain/CustomerUpdate.php:203' ),
);
