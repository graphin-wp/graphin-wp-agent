<?php
defined( 'ABSPATH' ) || exit;

/**
 * Configuration de l'appairage, stockée dans une option non chargée automatiquement.
 *
 * Le code d'appairage fourni par la console a la forme « GWP1.<base64url(json)> » avec :
 *   u : URL de la console
 *   s : identifiant du site côté console
 *   k : secret HMAC partagé (base64, 32 octets)
 *   p : clé publique Ed25519 de la console (base64, 32 octets)
 *   i : adresses IP autorisées (liste)
 */
class GWP_Config {

	public static function get() {
		$c = get_option( GWP_AGENT_OPTION, array() );
		return is_array( $c ) ? $c : array();
	}

	public static function is_paired() {
		$c = self::get();
		return ! empty( $c['secret'] ) && ! empty( $c['pubkey'] );
	}

	public static function set( array $c ) {
		if ( false === get_option( GWP_AGENT_OPTION, false ) ) {
			add_option( GWP_AGENT_OPTION, $c, '', 'no' );
		} else {
			update_option( GWP_AGENT_OPTION, $c, false );
		}
	}

	public static function reset() {
		delete_option( GWP_AGENT_OPTION );
	}

	public static function touch_contact() {
		$c = self::get();
		$c['last_contact'] = time();
		self::set( $c );
	}

	/**
	 * Décode et enregistre un code d'appairage.
	 *
	 * @return true|WP_Error
	 */
	public static function pair( $code ) {
		$code = trim( preg_replace( '/\s+/', '', (string) $code ) );
		if ( 0 !== strpos( $code, 'GWP1.' ) ) {
			return new WP_Error( 'gwp_code', 'Ce code ne vient pas de la console Graph\'in.' );
		}
		$raw  = self::b64url_decode( substr( $code, 5 ) );
		$data = json_decode( (string) $raw, true );
		if ( ! is_array( $data ) || empty( $data['u'] ) || empty( $data['s'] ) || empty( $data['k'] ) || empty( $data['p'] ) ) {
			return new WP_Error( 'gwp_code', 'Code incomplet ou abîmé. Recopie-le en entier depuis la console.' );
		}
		$secret = base64_decode( $data['k'], true );
		$pubkey = base64_decode( $data['p'], true );
		if ( false === $secret || strlen( $secret ) < 32 || false === $pubkey || 32 !== strlen( $pubkey ) ) {
			return new WP_Error( 'gwp_code', 'Clés invalides dans le code.' );
		}
		$ips = array();
		if ( ! empty( $data['i'] ) && is_array( $data['i'] ) ) {
			foreach ( $data['i'] as $ip ) {
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					$ips[] = $ip;
				}
			}
		}
		self::set(
			array(
				'console_url' => esc_url_raw( $data['u'] ),
				'site_id'     => sanitize_text_field( $data['s'] ),
				'secret'      => base64_encode( $secret ),
				'pubkey'      => base64_encode( $pubkey ),
				'ips'         => $ips,
				'paired_at'   => time(),
			)
		);
		return true;
	}

	public static function b64url_decode( $s ) {
		$s = strtr( $s, '-_', '+/' );
		$pad = strlen( $s ) % 4;
		if ( $pad ) {
			$s .= str_repeat( '=', 4 - $pad );
		}
		return base64_decode( $s, true );
	}
}
