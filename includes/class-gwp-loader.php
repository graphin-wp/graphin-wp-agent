<?php
defined( 'ABSPATH' ) || exit;

/**
 * Chargeur mu-plugin : garde l'agent actif même si quelqu'un le désactive depuis l'admin.
 */
class GWP_Loader {

	const FILE = 'graphin-wp-agent-loader.php';

	private static function path() {
		return WPMU_PLUGIN_DIR . '/' . self::FILE;
	}

	public static function is_installed() {
		return file_exists( self::path() );
	}

	public static function install() {
		if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
			wp_mkdir_p( WPMU_PLUGIN_DIR );
		}
		if ( ! is_writable( WPMU_PLUGIN_DIR ) ) {
			return false;
		}
		$code  = "<?php\n";
		$code .= "/**\n * Plugin Name: Graph'in WP Agent (chargeur)\n * Description: Garde l'agent de maintenance Graph'in actif. Ne pas supprimer.\n */\n";
		$code .= "defined( 'ABSPATH' ) || exit;\n";
		$code .= "\$gwp_agent = WP_PLUGIN_DIR . '/graphin-wp-agent/graphin-wp-agent.php';\n";
		$code .= "if ( file_exists( \$gwp_agent ) ) {\n\trequire_once \$gwp_agent;\n}\n";
		return false !== file_put_contents( self::path(), $code );
	}

	public static function uninstall() {
		if ( self::is_installed() ) {
			@unlink( self::path() );
		}
	}

	/** Réinstalle le chargeur s'il a disparu (vérifié une fois par jour). */
	public static function maybe_heal() {
		if ( ! GWP_Config::is_paired() || get_transient( 'gwp_loader_check' ) ) {
			return;
		}
		set_transient( 'gwp_loader_check', 1, DAY_IN_SECONDS );
		if ( ! self::is_installed() ) {
			self::install();
		}
	}
}
