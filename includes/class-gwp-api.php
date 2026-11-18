<?php
defined( 'ABSPATH' ) || exit;

/**
 * Routes REST appelées par la console (toutes signées).
 * La console passe par /?rest_route=/graphin-console/v1/... pour ne pas dépendre des permaliens.
 */
class GWP_API {

	public static function register_routes() {
		$auth = array( 'GWP_Auth', 'verify_request' );

		register_rest_route( GWP_AGENT_NS, '/ping', array(
			'methods'             => 'GET',
			'permission_callback' => $auth,
			'callback'            => function () {
				return array( 'pong' => true, 'agent_version' => GWP_AGENT_VERSION, 'server_time' => time() );
			},
		) );

		register_rest_route( GWP_AGENT_NS, '/status', array(
			'methods'             => 'GET',
			'permission_callback' => $auth,
			'callback'            => array( 'GWP_Ops', 'status' ),
		) );

		register_rest_route( GWP_AGENT_NS, '/backup', array(
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( 'GWP_Ops', 'backup_start' ),
			),
			array(
				'methods'             => 'GET',
				'permission_callback' => $auth,
				'callback'            => array( 'GWP_Ops', 'backup_info' ),
			),
		) );

		register_rest_route( GWP_AGENT_NS, '/install', array(
			'methods'             => 'POST',
			'permission_callback' => $auth,
			'callback'            => function ( WP_REST_Request $r ) {
				self::long_running();
				return GWP_Ops::install( (array) $r->get_json_params() );
			},
		) );

		register_rest_route( GWP_AGENT_NS, '/update', array(
			'methods'             => 'POST',
			'permission_callback' => $auth,
			'callback'            => function ( WP_REST_Request $r ) {
				self::long_running();
				return GWP_Ops::update_wporg( (array) $r->get_json_params() );
			},
		) );

		register_rest_route( GWP_AGENT_NS, '/db-maintenance', array(
			'methods'             => 'POST',
			'permission_callback' => $auth,
			'callback'            => function ( WP_REST_Request $r ) {
				self::long_running();
				return GWP_Maintenance::run( (array) $r->get_json_params() );
			},
		) );

		foreach ( array( 'activate', 'deactivate', 'delete' ) as $action ) {
			register_rest_route( GWP_AGENT_NS, '/' . $action, array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => function ( WP_REST_Request $r ) use ( $action ) {
					return GWP_Ops::set_state( (array) $r->get_json_params(), $action );
				},
			) );
		}

		register_rest_route( GWP_AGENT_NS, '/unpair', array(
			'methods'             => 'POST',
			'permission_callback' => $auth,
			'callback'            => function () {
				GWP_Loader::uninstall();
				GWP_Config::reset();
				return array( 'unpaired' => true );
			},
		) );
	}

	private static function long_running() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 );
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true );
		}
		if ( ! defined( 'WP_ADMIN' ) ) {
			// Certaines extensions ne chargent leurs routines de mise à jour qu'en contexte admin.
			require_once ABSPATH . 'wp-admin/includes/admin.php';
		}
	}
}
