<?php
/**
 * Plugin Name:       YoLogistico para WooCommerce
 * Plugin URI:        https://yologistico.com
 * Description:       Muestra el avance de envíos de YoLogistico y permite marcar la ubicación exacta de entrega en el checkout (OpenStreetMap).
 * Version:           1.7.10
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            YoLogistico
 * Text Domain:       yologistico
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/giankocr/yologistico-woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   9.4
 *
 * Los textos están en español (idioma por defecto) y envueltos en __() para traducirse.
 */

defined( 'ABSPATH' ) || exit;

define( 'YOLOGISTICO_WC_VERSION', '1.7.10' );
define( 'YOLOGISTICO_WC_FILE', __FILE__ );
define( 'YOLOGISTICO_WC_DIR', plugin_dir_path( __FILE__ ) );

require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-signature.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-snapshot.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-locations.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-settings.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-webhooks.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-rest.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-admin-order.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-dispatch.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-customer.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-checkout-map.php';
require_once YOLOGISTICO_WC_DIR . 'includes/class-yl-updater.php';

register_deactivation_hook(
	YOLOGISTICO_WC_FILE,
	static function () {
		if ( class_exists( 'YL_Webhooks' ) ) {
			YL_Webhooks::disable_all();
		}
	}
);

/*
 * Compatibilidad declarada con:
 * - HPOS (tablas propias de pedidos): el plugin solo usa la API de pedidos de WooCommerce
 *   (wc_get_order, $order->get_meta / update_meta_data), nunca get_post_meta.
 * - Checkout por bloques: mapa vía Store API extensions.yologistico + UI inyectada.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', YOLOGISTICO_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', YOLOGISTICO_WC_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		load_plugin_textdomain( 'yologistico', false, dirname( plugin_basename( YOLOGISTICO_WC_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-warning"><p>' . esc_html__( 'YoLogistico necesita WooCommerce activo.', 'yologistico' ) . '</p></div>';
				}
			);
			return;
		}

		YL_Settings::init();
		YL_Webhooks::init();
		YL_Rest::init();
		YL_Admin_Order::init();
		YL_Dispatch::init();
		YL_Customer::init();
		YL_Checkout_Map::init();
		YL_Updater::init();
	}
);
