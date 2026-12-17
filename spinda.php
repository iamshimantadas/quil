<?php
/**
 * Plugin Name: Spinda – Export & Import Posts, Post Meta, Products, Taxonomies, Users & User Meta
 * Plugin URI: https://wordpress.org/plugins/spinda-exportimport-data/
 * Description: JSON export and import of post types, WooCommerce products, users and taxonomies, with selectable meta (ACF / SCF aware) and target mapping.
 * Version: 2.0.3
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: microcodes
 * Author URI: https://microcodes.in
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: spinda-exportimport-data
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

define( 'SPINDA_VERSION', '2.0.3' );
define( 'SPINDA_DIR', plugin_dir_path( __FILE__ ) );
define( 'SPINDA_URL', plugin_dir_url( __FILE__ ) );

require_once SPINDA_DIR . 'includes/class-spinda-json.php';
require_once SPINDA_DIR . 'includes/class-spinda-media.php';
require_once SPINDA_DIR . 'includes/class-spinda-meta.php';
require_once SPINDA_DIR . 'includes/types/class-spinda-type.php';
require_once SPINDA_DIR . 'includes/types/class-spinda-type-post.php';
require_once SPINDA_DIR . 'includes/types/class-spinda-type-product.php';
require_once SPINDA_DIR . 'includes/types/class-spinda-type-user.php';
require_once SPINDA_DIR . 'includes/types/class-spinda-type-term.php';
require_once SPINDA_DIR . 'includes/types/class-spinda-type-meta.php';
require_once SPINDA_DIR . 'includes/types/class-spinda-type-order.php';
require_once SPINDA_DIR . 'includes/class-spinda-jobs.php';
require_once SPINDA_DIR . 'includes/class-spinda-admin.php';

if ( is_admin() ) {
	new Spinda_Admin();
	new Spinda_Jobs();
}

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);
