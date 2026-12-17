<?php
/**
 * Plugin Name: Bespoke Atelier
 * Plugin URI: https://example.com/bespoke-atelier
 * Description: Couture-style AI atelier workflow for WordPress powered by Replicate conversations and image generation.
 * Version: 2.5.0
 * Author: Sarkar
 * License: GPL-2.0-or-later
 * Text Domain: bespoke-atelier
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BA_PLUGIN_VERSION', '2.5.0' );
define( 'BA_PLUGIN_FILE', __FILE__ );
define( 'BA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once BA_PLUGIN_DIR . 'includes/class-ba-replicate-client.php';
require_once BA_PLUGIN_DIR . 'includes/class-ba-plugin.php';

BA_Plugin::instance();

register_activation_hook( __FILE__, array( 'BA_Plugin', 'activate' ) );
