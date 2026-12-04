<?php
/**
 * Plugin Name: Rankmath AI SEO - Meta Title, Description, Alt Text, Description Updater
 * Description: Bulk-generates Rank Math meta titles, descriptions, slugs, focus keywords and featured image title / alt text / description with Gemini, OpenAI or DeepSeek, via AJAX, with a full history log.
 * Version:     2.0.0
 * Requires at least: 5.6
 * Requires PHP: 7.4
 * Text Domain: rankmath-ai-seo
 * Author: Shimanta Das(microcodes.in)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The plugin was renamed from "rankmath-gemini-seo". If the old copy is still active, don't load twice.
if ( defined( 'RMGS_VERSION' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p><strong>Rankmath AI SEO:</strong> an older copy of this plugin (<code>rankmath-gemini-seo</code>) is still active. Deactivate and delete it, then activate this one. Your settings and history are kept.</p></div>';
		}
	);
	return;
}

define( 'RMGS_VERSION', '2.0.0' );
define( 'RMGS_FILE', __FILE__ );
define( 'RMGS_DIR', plugin_dir_path( __FILE__ ) );

require_once RMGS_DIR . 'includes/class-rmgs-settings.php';
require_once RMGS_DIR . 'includes/class-rmgs-ai.php';
require_once RMGS_DIR . 'includes/class-rmgs-metabox.php';
require_once RMGS_DIR . 'includes/class-rmgs-plugin.php';

register_activation_hook( __FILE__, array( 'RMGS_Plugin', 'install' ) );

RMGS_Plugin::instance();
