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
	'woocommerce/order-delete'                => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/OrderDelete.php:36' ),
	'woocommerce/payment-gateway-update'      => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/PaymentGatewayUpdate.php:106' ),
	'woocommerce/coupon-create'               => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/CouponCreate.php:86' ),
	'woocommerce/coupon-update'               => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/CouponUpdate.php:86' ),
	'woocommerce/tax-rate-create'             => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/TaxRateCreate.php:107' ),
	'woocommerce/tax-rate-update'             => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/TaxRateUpdate.php:113' ),
	'woocommerce/tax-rate-delete'             => array( 'category' => 'money', 'source' => 'woocommerce/src/Internal/Abilities/Domain/TaxRateDelete.php:90' ),
	// WooCommerce — email.
	'woocommerce/order-send-email'            => array( 'category' => 'email', 'source' => 'woocommerce/src/Internal/Abilities/Domain/OrderSendEmail.php:146' ),
	'woocommerce/order-add-note'              => array( 'callback' => 'bt_mcp_ability_category_order_add_note', 'source' => 'woocommerce/src/Internal/Abilities/Domain/OrderAddNote.php:93' ),
	// WooCommerce — settings (email groups -> email, tax groups -> money, others -> settings).
	// The screen row names the ability's own kind; risky keeps the Run confirm
	// that the email/tax groups need.
	'woocommerce/settings-update'             => array( 'callback' => 'bt_mcp_ability_category_wc_settings_update', 'screen' => 'settings', 'risky' => true, 'source' => 'woocommerce/src/Internal/Abilities/Domain/SettingsUpdate.php:94' ),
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
	// WPCode — site-wide header/body/footer code injection.
	'wpcode/update-headers-footers'           => array( 'category' => 'code', 'source' => 'insert-headers-and-footers/includes/abilities/class-wpcode-abilities-headers-footers.php:93' ),
	// Ninja Forms 3.16.4 — email when an action can reach a non-admin recipient, else content.
	'ninjaforms/add-action'                   => array( 'callback' => 'bt_mcp_ability_category_nf_add_action', 'source' => 'ninja-forms/includes/Abilities/Utils/ActionUtils.php:24' ),
	'ninjaforms/update-action'                => array( 'callback' => 'bt_mcp_ability_category_nf_update_action', 'source' => 'ninja-forms/includes/Abilities/Utils/ActionUtils.php:125' ),
	'ninjaforms/create-form'                  => array( 'callback' => 'bt_mcp_ability_category_nf_create_form', 'source' => 'ninja-forms/includes/Abilities/Utils/FormUtils.php:667' ),
	'ninjaforms/import-form'                  => array( 'callback' => 'bt_mcp_ability_category_nf_import_form', 'source' => 'ninja-forms/includes/Database/Models/Form.php:257' ),
	'ninjaforms/duplicate-form'               => array( 'callback' => 'bt_mcp_ability_category_nf_duplicate_form', 'source' => 'ninja-forms/includes/Database/Models/Form.php:464' ),
	'ninjaforms/process-submission'           => array( 'category' => 'email', 'source' => 'ninja-forms/includes/Abilities/Utils/SubmissionUtils.php:394' ),
	// Ninja Forms 3.16.4 — pure reads missing readOnlyHint.
	'ninjaforms/export-form-definition'       => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/FormUtils.php:1071' ),
	'ninjaforms/export-submissions'           => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/SubmissionUtils.php:308' ),
	'ninjaforms/get-form'                     => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/FormUtils.php:798' ),
	'ninjaforms/get-plugin-settings'          => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/PluginUtils.php:16' ),
	'ninjaforms/get-submission'               => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/SubmissionUtils.php:86' ),
	'ninjaforms/get-submission-fields'        => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/SubmissionUtils.php:130' ),
	'ninjaforms/get-submissions'              => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/SubmissionUtils.php:36' ),
	'ninjaforms/list-actions'                 => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/ActionUtils.php:312' ),
	'ninjaforms/list-calculations'            => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/CalculationUtils.php:252' ),
	'ninjaforms/list-field-types'             => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/FieldUtils.php:1409' ),
	'ninjaforms/list-forms'                   => array( 'category' => 'read', 'source' => 'ninja-forms/includes/Abilities/Utils/FormUtils.php:704' ),
);
