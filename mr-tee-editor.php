<?php
/**
 * Plugin Name: Mr. Tee Editor – Live Product Customizer
 * Plugin URI:  https://github.com/rimkadiop/mr_tee_editor
 * Description: Multi-view live product customizer for WooCommerce with real-time SVG preview, lightweight 3D preview (oframe/ogl), OpenType-SVG color fonts, AI image generation fields, visual print-zone placement, and 300 DPI + NBDesigner print-ready export.
 * Version:     2.9.6
 * Author:      Rimka Diop
 * Text Domain: mr-tee-editor
 * Domain Path: /languages
 *
 * @package MrTeeEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin Constants
define( 'MR_TEE_EDITOR_VERSION', '2.9.6' );
define( 'MR_TEE_EDITOR_FILE', __FILE__ );
define( 'MR_TEE_EDITOR_DIR', plugin_dir_path( __FILE__ ) );

// Determine protocol-aware plugin URL
$mr_tee_url = plugin_dir_url( __FILE__ );
if ( isset( $_SERVER['HTTP_HOST'] ) ) {
	$mr_tee_proto = is_ssl() ? 'https://' : 'http://';
	$mr_tee_url   = preg_replace( '#^https?://#', $mr_tee_proto, $mr_tee_url );
}
define( 'MR_TEE_EDITOR_URL', $mr_tee_url );

// Backward-compatibility constants
if ( ! defined( 'MR_TEE_VERSION' ) ) {
	define( 'MR_TEE_VERSION', MR_TEE_EDITOR_VERSION );
}
if ( ! defined( 'MR_TEE_PLUGIN_FILE' ) ) {
	define( 'MR_TEE_PLUGIN_FILE', MR_TEE_EDITOR_FILE );
}
if ( ! defined( 'MR_TEE_PLUGIN_DIR' ) ) {
	define( 'MR_TEE_PLUGIN_DIR', MR_TEE_EDITOR_DIR );
}
if ( ! defined( 'MR_TEE_PLUGIN_URL' ) ) {
	define( 'MR_TEE_PLUGIN_URL', MR_TEE_EDITOR_URL );
}

// Declare WooCommerce HPOS (Custom Order Tables) and Cart/Checkout Blocks compatibility
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

// Unschedule all plugin WP-Cron events cleanly on deactivation
register_deactivation_hook(
	__FILE__,
	function () {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'mr_tee_ai_cleanup_cron' );
			wp_clear_scheduled_hook( 'mr_tee_uploads_cleanup_cron' );
			wp_clear_scheduled_hook( 'mr_tee_build_svg_font_packages' );
		}
	}
);

// Bootstrap PSR-4 autoloader and core plugin service container
require_once MR_TEE_EDITOR_DIR . 'includes/Core/Plugin.php';

add_action(
	'plugins_loaded',
	function () {
		\MrTeeEditor\Core\Plugin::instance();
	},
	5
);

/**
 * Backward compatibility helper: get product configuration.
 *
 * @param int $product_id Product ID.
 * @return array<string, mixed>
 */
function mr_tee_get_product_config( $product_id ) {
	return \MrTeeEditor\Domain\SceneGraphSchema::get_product_config( $product_id );
}

/**
 * Backward compatibility helper: get available fonts.
 *
 * @return array<string, array<string, mixed>>
 */
function mr_tee_get_available_fonts() {
	return \MrTeeEditor\Registry\FontRegistry::get_fonts();
}

/**
 * Backward compatibility helper: get available color palettes.
 *
 * @return array<string, array<string, mixed>>
 */
function mr_tee_get_color_palettes() {
	return \MrTeeEditor\Registry\ColorPaletteRegistry::get_color_sets();
}

/**
 * Backward compatibility helper: get available icons.
 *
 * @return array<string, array<string, string>>
 */
function mr_tee_get_available_icons() {
	return \MrTeeEditor\Registry\IconSetRegistry::get_mushroom_icons();
}
