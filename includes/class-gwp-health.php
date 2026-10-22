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

	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'filter_tests' ), 999 );
		add_filter( 'site_status_should_suggest_persistent_object_cache', array( __CLASS__, 'object_cache_suggestion' ), 999 );
	}

	/** Clés des tests à masquer. */
	public static function hidden_tests() {
		$c     = GWP_Config::get();
		$extra = isset( $c['hidden_tests'] ) && is_array( $c['hidden_tests'] ) ? $c['hidden_tests'] : array();
		$keys  = array_merge( array_keys( self::UPSELL_TESTS ), array_map( 'sanitize_key', $extra ) );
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

	/** Bilan pour la console : dernier résultat calculé par WordPress et tests masqués. */
	public static function summary() {
		$raw    = get_transient( 'health-check-site-status-result' );
		$result = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return array(
			'counts'       => is_array( $result ) ? array(
				'good'        => (int) ( $result['good'] ?? 0 ),
				'recommended' => (int) ( $result['recommended'] ?? 0 ),
				'critical'    => (int) ( $result['critical'] ?? 0 ),
			) : null,
			'hidden_tests' => self::hidden_tests(),
			'opcache'      => function_exists( 'opcache_get_status' ) && is_array( @opcache_get_status( false ) ),
		);
	}
}
