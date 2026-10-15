<?php
defined( 'ABSPATH' ) || exit;

/**
 * Vérification des requêtes de la console et des paquets qu'elle envoie.
 *
 * Chaque requête porte quatre en-têtes :
 *   X-GWP-Site       identifiant du site
 *   X-GWP-Timestamp  horodatage Unix (écart toléré : 5 minutes)
 *   X-GWP-Nonce      valeur aléatoire à usage unique
 *   X-GWP-Signature  HMAC-SHA256 hexadécimal de :
 *                    METHODE \n ROUTE \n TIMESTAMP \n NONCE \n sha256(corps)
 */
class GWP_Auth {

	const MAX_SKEW = 300;

	/**
	 * @return true|WP_Error
	 */
	public static function verify_request( WP_REST_Request $request ) {
		if ( ! GWP_Config::is_paired() ) {
			return self::fail( 'gwp_not_paired', 'Agent non appairé.' );
		}
		$c = GWP_Config::get();

		if ( ! empty( $c['ips'] ) && ! ( defined( 'GWP_AGENT_SKIP_IP_CHECK' ) && GWP_AGENT_SKIP_IP_CHECK ) ) {
			$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
			if ( ! in_array( $ip, $c['ips'], true ) ) {
				return self::fail( 'gwp_ip', 'Adresse refusée : ' . $ip );
			}
		}

		$site  = (string) $request->get_header( 'x_gwp_site' );
		$ts    = (string) $request->get_header( 'x_gwp_timestamp' );
		$nonce = (string) $request->get_header( 'x_gwp_nonce' );
		$sig   = strtolower( (string) $request->get_header( 'x_gwp_signature' ) );

		if ( '' === $site || '' === $ts || '' === $nonce || '' === $sig ) {
			return self::fail( 'gwp_headers', 'En-têtes de signature manquants.' );
		}
		if ( ! hash_equals( (string) $c['site_id'], $site ) ) {
			return self::fail( 'gwp_site', 'Identifiant de site inattendu.' );
		}
		if ( ! ctype_digit( $ts ) || abs( time() - (int) $ts ) > self::MAX_SKEW ) {
			return self::fail( 'gwp_time', 'Horodatage hors délai. Vérifie l\'heure du serveur.' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $nonce ) ) {
			return self::fail( 'gwp_nonce', 'Nonce invalide.' );
		}
		$nonce_key = 'gwp_n_' . md5( $nonce );
		if ( get_transient( $nonce_key ) ) {
			return self::fail( 'gwp_replay', 'Requête déjà reçue.' );
		}

		$payload  = strtoupper( $request->get_method() ) . "\n" . $request->get_route() . "\n" . $ts . "\n" . $nonce . "\n" . hash( 'sha256', (string) $request->get_body() );
		$expected = hash_hmac( 'sha256', $payload, base64_decode( $c['secret'] ) );
		if ( ! hash_equals( $expected, $sig ) ) {
			return self::fail( 'gwp_sig', 'Signature invalide.' );
		}

		set_transient( $nonce_key, 1, 2 * self::MAX_SKEW );
		GWP_Config::touch_contact();
		return true;
	}

	/**
	 * Vérifie la signature Ed25519 d'un paquet.
	 * Message signé : gwp-pkg:v1:<type>:<slug>:<version>:<sha256 hex>
	 */
	public static function verify_package( $type, $slug, $version, $sha256, $signature_b64 ) {
		$c   = GWP_Config::get();
		$pub = base64_decode( (string) $c['pubkey'], true );
		$sig = base64_decode( (string) $signature_b64, true );
		if ( false === $pub || false === $sig || 64 !== strlen( $sig ) ) {
			return false;
		}
		$message = 'gwp-pkg:v1:' . $type . ':' . $slug . ':' . $version . ':' . strtolower( $sha256 );
		try {
			return sodium_crypto_sign_verify_detached( $sig, $message, $pub );
		} catch ( Exception $e ) {
			return false;
		}
	}

	private static function fail( $code, $message ) {
		update_option( 'gwp_agent_last_refusal', array( 'time' => time(), 'reason' => $message ), false );
		return new WP_Error( $code, $message, array( 'status' => 401 ) );
	}
}
