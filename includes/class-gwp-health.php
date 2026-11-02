<?php
defined( 'ABSPATH' ) || exit;

/**
 * Santé du site : retire de « Outils > Santé du site » les tests publicitaires ajoutés par
 * des extensions gratuites pour vendre leur version payante, et remonte le bilan à la console.
 *
 * Seuls des tests connus et sans enjeu de sécurité sont retirés. La liste peut être complétée
 * par le filtre « gwp_health_hidden_tests » ou par l'option « hidden_tests » de l'agent.
 */
class GWP_Health {

	/** Tests publicitaires connus : clé du test => extension qui l'ajoute. */
	const UPSELL_TESTS = array(
		'webpc_avif_format'        => 'Converter for Media (format AVIF réservé à la version Pro)',
		'cookie_compliance_status' => 'Cookie Compliance (service payant Hu-manity)',
	);

	/**
	 * Tests de connexion à WordPress.com, ajoutés par le paquet Jetpack Connection que
	 * WooCommerce, WooPayments ou Jetpack embarquent. Sur un site sans Jetpack, ils signalent
	 * un « problème critique » qu'il n'y a pas à résoudre : on ne reconnecte rien.
	 * Clés d'enregistrement du paquet (class-site-health.php de Jetpack) : « test__… » pour les
	 * tests directs, « jetpack_connection_test_suite » pour le test asynchrone. Le préfixe
	 * « jetpack_ » n'existe que dans le résultat affiché, pas dans la clé à retirer.
	 */
	const CONNECTION_TESTS = array(
		'test__blog_token_if_exists',
		'test__check_if_connected',
		'test__master_user_exists_on_site',
		'test__master_user_can_manage_options',
		'test__outbound_http',
		'test__outbound_https',
		'test__identity_crisis',
		'test__connection_token_health',
		'test__wpcom_connection_test',
		'test__server_port_value',
		'test__xml_parser_available',
		'jetpack_connection_test_suite',
	);

	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'filter_tests' ), 999 );
		add_filter( 'site_status_should_suggest_persistent_object_cache', array( __CLASS__, 'object_cache_suggestion' ), 999 );
	}

	/** Clés des tests à masquer. */
	public static function hidden_tests() {
		$c     = GWP_Config::get();
		$extra = isset( $c['hidden_tests'] ) && is_array( $c['hidden_tests'] ) ? $c['hidden_tests'] : array();
		$keys  = array_merge( array_keys( self::UPSELL_TESTS ), self::CONNECTION_TESTS, array_map( 'sanitize_key', $extra ) );
		return array_values( array_unique( (array) apply_filters( 'gwp_health_hidden_tests', $keys ) ) );
	}

	public static function filter_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		foreach ( self::hidden_tests() as $key ) {
			unset( $tests['direct'][ $key ], $tests['async'][ $key ] );
		}
		return $tests;
	}

	/**
	 * Ne suggère pas de cache objet persistant quand le serveur n'offre aucun moyen d'en
	 * installer un (ni Redis, ni Memcached, ni APCu) : la recommandation ne peut pas être suivie.
	 */
	public static function object_cache_suggestion( $suggest ) {
		if ( class_exists( 'Redis' ) || class_exists( 'Memcached' ) || class_exists( 'Memcache' ) || function_exists( 'apcu_fetch' ) ) {
			return $suggest;
		}
		return false;
	}

	/** Bilan pour la console : dernier résultat calculé par WordPress, tests critiques nommés et tests masqués. */
	public static function summary() {
		$raw    = get_transient( 'health-check-site-status-result' );
		$result = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$counts = is_array( $result ) ? array(
			'good'        => (int) ( $result['good'] ?? 0 ),
			'recommended' => (int) ( $result['recommended'] ?? 0 ),
			'critical'    => (int) ( $result['critical'] ?? 0 ),
		) : null;
		return array(
			'counts'       => $counts,
			'critical'     => $counts && $counts['critical'] > 0 ? self::critical_tests() : array(),
			'hidden_tests' => self::hidden_tests(),
			'opcache'      => function_exists( 'opcache_get_status' ) && is_array( @opcache_get_status( false ) ),
		);
	}

	/**
	 * Libellés des tests « direct » de Santé du site qui sortent en critique.
	 * WordPress ne garde que les compteurs : on relance les tests locaux pour retrouver leur nom.
	 * Les tests asynchrones (appels HTTP vers le site lui-même) ne sont pas relancés.
	 */
	public static function critical_tests() {
		if ( ! class_exists( 'WP_Site_Health' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
		}
		if ( ! class_exists( 'WP_Site_Health' ) || ! method_exists( 'WP_Site_Health', 'get_instance' ) ) {
			return array();
		}
		$health = WP_Site_Health::get_instance();
		$tests  = WP_Site_Health::get_tests();
		$out    = array();
		foreach ( (array) ( $tests['direct'] ?? array() ) as $key => $test ) {
			$callback = $test['test'] ?? null;
			if ( is_string( $callback ) && method_exists( $health, 'get_test_' . $callback ) ) {
				$callback = array( $health, 'get_test_' . $callback );
			}
			if ( ! is_callable( $callback ) ) {
				continue;
			}
			try {
				$res = apply_filters( 'site_status_test_result', call_user_func( $callback ) );
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( is_array( $res ) && 'critical' === ( $res['status'] ?? '' ) ) {
				$out[] = array(
					'key'   => sanitize_key( (string) $key ),
					'label' => wp_strip_all_tags( (string) ( $res['label'] ?? $key ) ),
				);
			}
		}
		return $out;
	}
}
