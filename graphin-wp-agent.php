<?php
/**
 * Plugin Name:       Graph'in WP Agent
 * Description:       Relie ce site à la console de maintenance Graph'in : inventaire, santé du site, sauvegardes UpdraftPlus avant mise à jour, installation et mise à jour des thèmes et extensions, entretien de la base de données. Toutes les requêtes sont signées, tous les paquets sont vérifiés.
 * Version:           0.4.1
 * Author:            Graph'in
 * Author URI:        https://www.graph-in.fr/
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       graphin-wp-agent
 * Update URI:        https://github.com/graphin-wp/graphin-wp-agent
 */

defined( 'ABSPATH' ) || exit;

// Le chargeur mu-plugin inclut ce fichier avant les extensions classiques.
if ( defined( 'GWP_AGENT_VERSION' ) ) {
	return;
}

define( 'GWP_AGENT_VERSION', '0.4.1' );
define( 'GWP_AGENT_FILE', __FILE__ );
define( 'GWP_AGENT_DIR', __DIR__ );
define( 'GWP_AGENT_SLUG', 'graphin-wp-agent' );
define( 'GWP_AGENT_OPTION', 'gwp_agent' );
define( 'GWP_AGENT_NS', 'graphin-console/v1' );

require_once GWP_AGENT_DIR . '/includes/class-gwp-config.php';
require_once GWP_AGENT_DIR . '/includes/class-gwp-auth.php';
require_once GWP_AGENT_DIR . '/includes/class-gwp-ops.php';
require_once GWP_AGENT_DIR . '/includes/class-gwp-maintenance.php';
require_once GWP_AGENT_DIR . '/includes/class-gwp-health.php';
require_once GWP_AGENT_DIR . '/includes/class-gwp-api.php';
require_once GWP_AGENT_DIR . '/includes/class-gwp-loader.php';
require_once GWP_AGENT_DIR . '/includes/class-graphin-gh-updater.php';

Graphin_GH_Updater_V1::boot( array(
	'repo'         => 'graphin-wp/graphin-wp-agent',
	'slug'         => 'graphin-wp-agent',
	'basename'     => 'graphin-wp-agent/graphin-wp-agent.php',
	'version'      => GWP_AGENT_VERSION,
	'name'         => "Graph'in WP Agent",
	'description'  => "Relie ce site à la console de maintenance Graph'in.",
	'requires_php' => '7.4',
	'requires_wp'  => '5.8',
) );

if ( is_admin() ) {
	require_once GWP_AGENT_DIR . '/includes/class-gwp-admin.php';
	GWP_Admin::init();
}

GWP_Health::init();

add_action( 'rest_api_init', array( 'GWP_API', 'register_routes' ) );
add_action( 'init', array( 'GWP_Loader', 'maybe_heal' ) );
add_action( 'init', array( 'GWP_Ops', 'maybe_activate_pending' ), 1 );

register_activation_hook( __FILE__, array( 'GWP_Loader', 'install' ) );
