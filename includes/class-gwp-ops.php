<?php
defined( 'ABSPATH' ) || exit;

/**
 * Opérations exécutées sur demande de la console.
 */
class GWP_Ops {

	private static function load_admin_api() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! class_exists( 'WP_Ajax_Upgrader_Skin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';
		}
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			require_once ABSPATH . 'wp-includes/update.php';
		}
	}

	/* ── Inventaire ─────────────────────────────────────────────────── */

	public static function status() {
		self::load_admin_api();
		global $wp_version;

		$plugin_updates = get_site_transient( 'update_plugins' );
		$theme_updates  = get_site_transient( 'update_themes' );
		$auto_plugins   = (array) get_option( 'auto_update_plugins', array() );
		$auto_themes    = (array) get_option( 'auto_update_themes', array() );

		$plugins = array();
		foreach ( get_plugins() as $file => $p ) {
			$slug      = false === strpos( $file, '/' ) ? preg_replace( '/\.php$/', '', $file ) : dirname( $file );
			$plugins[] = array(
				'slug'        => $slug,
				'file'        => $file,
				'name'        => $p['Name'],
				'version'     => $p['Version'],
				'author'      => wp_strip_all_tags( $p['Author'] ),
				'active'      => is_plugin_active( $file ),
				'auto_update' => in_array( $file, $auto_plugins, true ),
				'update'      => isset( $plugin_updates->response[ $file ] ) ? $plugin_updates->response[ $file ]->new_version : null,
				'wporg'       => isset( $plugin_updates->response[ $file ] ) || isset( $plugin_updates->no_update[ $file ] ),
			);
		}

		$mu = array();
		foreach ( get_mu_plugins() as $file => $p ) {
			$mu[] = array( 'file' => $file, 'name' => $p['Name'], 'version' => $p['Version'] );
		}

		$current = get_stylesheet();
		$themes  = array();
		foreach ( wp_get_themes() as $stylesheet => $t ) {
			$themes[] = array(
				'slug'        => $stylesheet,
				'name'        => $t->get( 'Name' ),
				'version'     => $t->get( 'Version' ),
				'parent'      => $t->parent() ? $t->get_template() : null,
				'active'      => $stylesheet === $current || ( get_template() === $stylesheet ),
				'auto_update' => in_array( $stylesheet, $auto_themes, true ),
				'update'      => isset( $theme_updates->response[ $stylesheet ] ) ? $theme_updates->response[ $stylesheet ]['new_version'] : null,
			);
		}

		// Mise à jour du cœur proposée (version complète, ex. 6.9.1) et nombre de traductions en attente.
		$core_update   = null;
		$core_offers   = get_site_transient( 'update_core' );
		if ( $core_offers && ! empty( $core_offers->updates[0]->response ) && 'upgrade' === $core_offers->updates[0]->response ) {
			$core_update = (string) $core_offers->updates[0]->current;
		}
		$translation_updates = 0;
		if ( ! function_exists( 'wp_get_translation_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		if ( function_exists( 'wp_get_translation_updates' ) ) {
			$translation_updates = count( (array) wp_get_translation_updates() );
		}

		return array(
			'agent_version'  => GWP_AGENT_VERSION,
			'core_update'    => $core_update,
			'translation_updates' => $translation_updates,
			'mu_loader'      => GWP_Loader::is_installed(),
			'site_url'       => home_url( '/' ),
			'admin_email'    => get_option( 'admin_email' ),
			'wp_version'     => $wp_version,
			'php_version'    => PHP_VERSION,
			'multisite'      => is_multisite(),
			'fs_method'      => get_filesystem_method(),
			'wp_cron'        => ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
			'auto_core'      => get_site_option( 'auto_update_core_major', 'unset' ),
			'plugins'        => $plugins,
			'mu_plugins'     => $mu,
			'themes'         => $themes,
			'backup'         => self::backup_info(),
			'health'         => GWP_Health::summary(),
			'server_time'    => time(),
		);
	}

	/* ── Sauvegardes UpdraftPlus ────────────────────────────────────── */

	public static function backup_info() {
		$installed = class_exists( 'UpdraftPlus' ) || defined( 'UPDRAFTPLUS_DIR' );
		$last      = get_option( 'updraft_last_backup', array() );
		return array(
			'updraft'      => $installed,
			'last_time'    => is_array( $last ) && ! empty( $last['backup_time'] ) ? (int) $last['backup_time'] : null,
			'last_success' => is_array( $last ) && isset( $last['success'] ) ? (bool) $last['success'] : null,
			'last_errors'  => is_array( $last ) && ! empty( $last['errors'] ) ? array_slice( array_values( array_filter( array_map( array( __CLASS__, 'error_text' ), (array) $last['errors'] ) ) ), 0, 5 ) : array(),
		);
	}

	/** UpdraftPlus range ses erreurs sous forme de texte ou de tableau (message, code). */
	public static function error_text( $e ) {
		if ( is_array( $e ) ) {
			$e = isset( $e['message'] ) ? $e['message'] : ( isset( $e['code'] ) ? $e['code'] : '' );
		}
		return is_scalar( $e ) ? trim( wp_strip_all_tags( (string) $e ) ) : '';
	}

	/**
	 * Lance une sauvegarde complète (fichiers + base) vers le stockage réglé dans UpdraftPlus.
	 * La sauvegarde tourne en tâche de fond ; la console suit l'avancement via backup_info().
	 */
	public static function backup_start() {
		if ( ! class_exists( 'UpdraftPlus' ) && ! defined( 'UPDRAFTPLUS_DIR' ) ) {
			return new WP_Error( 'gwp_no_updraft', 'UpdraftPlus n\'est pas installé sur ce site.', array( 'status' => 409 ) );
		}
		$before = self::backup_info();
		wp_schedule_single_event( time(), 'updraft_backupnow_backup_all', array( array() ) );
		spawn_cron();
		return array(
			'scheduled'      => true,
			'previous_time'  => $before['last_time'],
			'wp_cron'        => ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
		);
	}

	/* ── Installation d'un paquet signé ─────────────────────────────── */

	/**
	 * @param array $a type, slug, version, url, sha256, signature, activate, replace
	 */
	public static function install( array $a ) {
		self::load_admin_api();

		$type    = isset( $a['type'] ) && 'theme' === $a['type'] ? 'theme' : 'plugin';
		$slug    = isset( $a['slug'] ) ? sanitize_key( $a['slug'] ) : '';
		$version = isset( $a['version'] ) ? (string) $a['version'] : '';
		$url     = isset( $a['url'] ) ? esc_url_raw( $a['url'] ) : '';
		$sha256  = isset( $a['sha256'] ) ? strtolower( (string) $a['sha256'] ) : '';
		$sig     = isset( $a['signature'] ) ? (string) $a['signature'] : '';
		$replace = isset( $a['replace'] ) && is_array( $a['replace'] ) ? array_map( 'sanitize_text_field', $a['replace'] ) : array();

		if ( '' === $slug || '' === $url || ! preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) {
			return new WP_Error( 'gwp_args', 'Paramètres d\'installation incomplets.', array( 'status' => 400 ) );
		}
		if ( ! GWP_Auth::verify_package( $type, $slug, $version, $sha256, $sig ) ) {
			return new WP_Error( 'gwp_pkg_sig', 'Signature du paquet invalide : installation refusée.', array( 'status' => 403 ) );
		}
		$fs = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$tmp = download_url( $url, 600 );
		if ( is_wp_error( $tmp ) ) {
			return new WP_Error( 'gwp_download', 'Téléchargement impossible : ' . $tmp->get_error_message(), array( 'status' => 502 ) );
		}
		if ( ! hash_equals( $sha256, hash_file( 'sha256', $tmp ) ) ) {
			@unlink( $tmp );
			return new WP_Error( 'gwp_pkg_hash', 'Empreinte du paquet différente : installation refusée.', array( 'status' => 403 ) );
		}
		$root = self::zip_root( $tmp );
		if ( null !== $root && $root !== $slug ) {
			@unlink( $tmp );
			return new WP_Error( 'gwp_pkg_root', 'Le paquet contient le dossier « ' . $root . ' » au lieu de « ' . $slug . ' ».', array( 'status' => 422 ) );
		}

		// État avant installation.
		$was_active = false;
		$old_files  = array();
		if ( 'plugin' === $type ) {
			foreach ( array_merge( array( $slug ), $replace ) as $folder ) {
				foreach ( self::plugin_files_in( $folder ) as $f ) {
					if ( is_plugin_active( $f ) ) {
						$was_active = true;
					}
					if ( $folder !== $slug ) {
						$old_files[] = $f;
					}
				}
			}
		}

		// Thème actif avant le remplacement : sert à remettre un thème enfant en place ensuite.
		$prev_template   = 'theme' === $type ? get_template() : '';
		$prev_stylesheet = 'theme' === $type ? get_stylesheet() : '';

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = 'plugin' === $type ? new Plugin_Upgrader( $skin ) : new Theme_Upgrader( $skin );
		$result   = $upgrader->install( $tmp, array( 'overwrite_package' => true, 'clear_update_cache' => true ) );
		@unlink( $tmp );

		if ( is_wp_error( $result ) || ! $result ) {
			$msg = is_wp_error( $result ) ? $result->get_error_message() : implode( ' | ', $skin->get_error_messages() );
			return new WP_Error( 'gwp_install', 'Échec de l\'installation : ' . ( $msg ? $msg : 'erreur inconnue' ), array( 'status' => 500 ) );
		}

		$out = array( 'installed' => $slug, 'version' => $version, 'replaced' => array() );

		if ( 'plugin' === $type ) {
			wp_clean_plugins_cache();
			$new_file = $upgrader->plugin_info();
			if ( ! $new_file ) {
				$files    = self::plugin_files_in( $slug );
				$new_file = $files ? $files[0] : '';
			}
			if ( $old_files ) {
				deactivate_plugins( $old_files, true );
				$del = delete_plugins( $old_files );
				$out['replaced'] = is_wp_error( $del ) ? array( 'error' => $del->get_error_message() ) : $old_files;
			}
			$activate = ! empty( $a['activate'] ) || $was_active;
			// L'ancienne version est encore chargée dans cette requête : activer la nouvelle
			// ici provoquerait une double déclaration (erreur 500). On active au prochain
			// chargement de WordPress (appel /activate de la console, ou repli sur init).
			if ( $activate && $new_file && $old_files && ! is_plugin_active( $new_file ) ) {
				update_option( 'gwp_pending_activate', $new_file, false );
				$out['activation_pending'] = true;
				$activate                  = false;
			}
			if ( $activate && $new_file && ! is_plugin_active( $new_file ) ) {
				$act = activate_plugin( $new_file, '', false, true );
				if ( is_wp_error( $act ) ) {
					$out['activation_error'] = $act->get_error_message();
				}
			}
			$out['file']   = $new_file;
			$out['active'] = $new_file ? is_plugin_active( $new_file ) : false;
		} else {
			wp_clean_themes_cache();
			$target = self::theme_to_activate(
				$slug,
				$prev_template,
				$prev_stylesheet,
				get_stylesheet(),
				! empty( $a['activate'] ),
				'' !== $prev_stylesheet && wp_get_theme( $prev_stylesheet )->exists(),
				self::child_themes_of( $slug )
			);
			if ( null !== $target ) {
				switch_theme( $target );
			}
			$out['active'] = get_stylesheet() === $slug || get_template() === $slug;
		}
		return $out;
	}

	/**
	 * Thèmes enfants installés de $slug, le « $slug-child » en premier s'il existe.
	 *
	 * @param string $slug Thème parent.
	 * @return string[] Identifiants (dossiers) des thèmes enfants.
	 */
	public static function child_themes_of( $slug ) {
		$children = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			if ( $stylesheet !== $slug && $theme->get_template() === $slug ) {
				$children[] = $stylesheet;
			}
		}
		sort( $children );
		$preferred = $slug . '-child';
		if ( in_array( $preferred, $children, true ) ) {
			$children = array_merge( array( $preferred ), array_diff( $children, array( $preferred ) ) );
		}
		return $children;
	}

	/**
	 * Thème à activer après l'installation d'un thème $slug, ou null pour ne rien changer.
	 *
	 * Règle : quand un thème enfant de $slug existe, c'est lui le thème actif, pour ne
	 * rien perdre (logo, page d'accueil, réglages). Si un enfant était actif avant, on le
	 * remet en place. Si le parent était actif et qu'un enfant existe, on active l'enfant.
	 * Sans enfant, $slug n'est activé que si la console l'a demandé.
	 *
	 * @param string   $slug            Thème installé.
	 * @param string   $prev_template   get_template() avant l'installation.
	 * @param string   $prev_stylesheet get_stylesheet() avant l'installation.
	 * @param string   $current         get_stylesheet() après l'installation.
	 * @param bool     $activate        La console demande l'activation.
	 * @param bool     $prev_exists     Le thème actif d'avant existe encore sur le disque.
	 * @param string[] $children        Thèmes enfants installés de $slug (child_themes_of).
	 * @return string|null
	 */
	public static function theme_to_activate( $slug, $prev_template, $prev_stylesheet, $current, $activate, $prev_exists, array $children = array() ) {
		// Un enfant était actif : on le garde, ou on le remet si WordPress a basculé.
		if ( '' !== $prev_stylesheet && $prev_template === $slug && $prev_stylesheet !== $slug ) {
			return ( $current !== $prev_stylesheet && $prev_exists ) ? $prev_stylesheet : null;
		}
		// Le parent était actif et un enfant existe : l'enfant devient le thème actif.
		// Un site qui tourne sur un autre thème (enfant d'un autre parent) n'est pas touché.
		if ( $children && $prev_template === $slug ) {
			return in_array( $current, $children, true ) ? null : $children[0];
		}
		return ( $activate && $current !== $slug ) ? $slug : null;
	}

	/* ── Mise à jour depuis wordpress.org ───────────────────────────── */

	public static function update_wporg( array $a ) {
		self::load_admin_api();
		$raw  = isset( $a['type'] ) ? $a['type'] : '';
		$type = in_array( $raw, array( 'theme', 'core', 'translations' ), true ) ? $raw : 'plugin';
		$slug = isset( $a['slug'] ) ? sanitize_text_field( $a['slug'] ) : '';
		$fs   = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		$skin = new WP_Ajax_Upgrader_Skin();
		if ( 'core' === $type ) {
			return self::update_core( $skin );
		}
		if ( 'translations' === $type ) {
			return self::update_translations( $skin );
		}
		if ( 'plugin' === $type ) {
			wp_update_plugins();
			$files = self::plugin_files_in( $slug );
			if ( ! $files ) {
				return new WP_Error( 'gwp_missing', 'Extension introuvable : ' . $slug, array( 'status' => 404 ) );
			}
			$current = get_site_transient( 'update_plugins' );
			if ( ! isset( $current->response[ $files[0] ] ) ) {
				return array( 'updated' => $slug, 'noop' => true );
			}
			$upgrader = new Plugin_Upgrader( $skin );
			$result   = $upgrader->upgrade( $files[0] );
		} else {
			wp_update_themes();
			$current = get_site_transient( 'update_themes' );
			if ( ! isset( $current->response[ $slug ] ) ) {
				return array( 'updated' => $slug, 'noop' => true );
			}
			$upgrader = new Theme_Upgrader( $skin );
			$result   = $upgrader->upgrade( $slug );
		}
		if ( is_wp_error( $result ) || false === $result ) {
			$msg = is_wp_error( $result ) ? $result->get_error_message() : implode( ' | ', $skin->get_error_messages() );
			return new WP_Error( 'gwp_update', 'Échec de la mise à jour : ' . ( $msg ? $msg : 'erreur inconnue' ), array( 'status' => 500 ) );
		}
		return array( 'updated' => $slug, 'noop' => false );
	}

	/** Met à jour le cœur de WordPress vers la version proposée par wordpress.org. */
	private static function update_core( $skin ) {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		wp_version_check( array(), true );
		$offer = null;
		foreach ( (array) get_core_updates( array( 'dismissed' => false ) ) as $u ) {
			if ( isset( $u->response ) && 'upgrade' === $u->response ) {
				$offer = $u;
				break;
			}
		}
		if ( ! $offer ) {
			return array( 'updated' => 'core', 'noop' => true );
		}
		$upgrader = new Core_Upgrader( $skin );
		$result   = $upgrader->upgrade( $offer );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'gwp_update', 'Échec de la mise à jour du cœur : ' . $result->get_error_message(), array( 'status' => 500 ) );
		}
		if ( false === $result ) {
			return new WP_Error( 'gwp_update', 'Échec de la mise à jour du cœur : ' . ( implode( ' | ', $skin->get_error_messages() ) ? implode( ' | ', $skin->get_error_messages() ) : 'erreur inconnue' ), array( 'status' => 500 ) );
		}
		return array( 'updated' => 'core', 'noop' => false, 'version' => is_string( $result ) ? $result : $offer->current );
	}

	/** Met à jour les traductions en attente (cœur, extensions, thèmes). */
	private static function update_translations( $skin ) {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		wp_version_check( array(), true );
		wp_update_plugins();
		wp_update_themes();
		$updates = wp_get_translation_updates();
		if ( empty( $updates ) ) {
			return array( 'updated' => 'translations', 'noop' => true );
		}
		$upgrader = new Language_Pack_Upgrader( $skin );
		$result   = $upgrader->bulk_upgrade( $updates );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'gwp_update', 'Échec de la mise à jour des traductions : ' . $result->get_error_message(), array( 'status' => 500 ) );
		}
		return array( 'updated' => 'translations', 'noop' => false, 'count' => count( $updates ) );
	}

	/* ── Activation différée après remplacement d'un ancien dossier ─── */

	public static function maybe_activate_pending() {
		$file = get_option( 'gwp_pending_activate' );
		if ( ! $file ) {
			return;
		}
		delete_option( 'gwp_pending_activate' );
		self::load_admin_api();
		if ( file_exists( WP_PLUGIN_DIR . '/' . $file ) && ! is_plugin_active( $file ) ) {
			activate_plugin( $file, '', false, true );
		}
	}

	/* ── Activation, désactivation, suppression ─────────────────────── */

	public static function set_state( array $a, $action ) {
		self::load_admin_api();
		$type = isset( $a['type'] ) && 'theme' === $a['type'] ? 'theme' : 'plugin';
		$slug = isset( $a['slug'] ) ? sanitize_text_field( $a['slug'] ) : '';

		if ( GWP_AGENT_SLUG === $slug && 'activate' !== $action ) {
			return new WP_Error( 'gwp_self', 'L\'agent ne se désactive pas lui-même par cette voie.', array( 'status' => 400 ) );
		}

		if ( 'theme' === $type ) {
			$theme = wp_get_theme( $slug );
			if ( ! $theme->exists() ) {
				return new WP_Error( 'gwp_missing', 'Thème introuvable : ' . $slug, array( 'status' => 404 ) );
			}
			if ( 'activate' === $action ) {
				switch_theme( $slug );
				return array( 'active' => $slug );
			}
			if ( 'delete' === $action ) {
				if ( get_stylesheet() === $slug || get_template() === $slug ) {
					return new WP_Error( 'gwp_active_theme', 'Impossible de supprimer le thème actif.', array( 'status' => 409 ) );
				}
				$fs = self::filesystem();
				if ( is_wp_error( $fs ) ) {
					return $fs;
				}
				$del = delete_theme( $slug );
				return is_wp_error( $del ) ? $del : array( 'deleted' => $slug );
			}
			return new WP_Error( 'gwp_action', 'Action non prise en charge pour un thème.', array( 'status' => 400 ) );
		}

		$files = self::plugin_files_in( $slug );
		if ( ! $files ) {
			return new WP_Error( 'gwp_missing', 'Extension introuvable : ' . $slug, array( 'status' => 404 ) );
		}
		switch ( $action ) {
			case 'activate':
				$r = activate_plugins( $files, '', false, true );
				return is_wp_error( $r ) ? $r : array( 'active' => $files );
			case 'deactivate':
				deactivate_plugins( $files, true );
				return array( 'inactive' => $files );
			case 'delete':
				$fs = self::filesystem();
				if ( is_wp_error( $fs ) ) {
					return $fs;
				}
				deactivate_plugins( $files, true );
				$r = delete_plugins( $files );
				return is_wp_error( $r ) ? $r : array( 'deleted' => $files );
		}
		return new WP_Error( 'gwp_action', 'Action inconnue.', array( 'status' => 400 ) );
	}

	/* ── Outils ─────────────────────────────────────────────────────── */

	private static function filesystem() {
		if ( 'direct' !== get_filesystem_method() ) {
			return new WP_Error( 'gwp_fs', 'WordPress n\'a pas d\'accès direct aux fichiers sur cet hébergement (méthode : ' . get_filesystem_method() . ').', array( 'status' => 500 ) );
		}
		if ( ! WP_Filesystem() ) {
			return new WP_Error( 'gwp_fs', 'Initialisation du système de fichiers impossible.', array( 'status' => 500 ) );
		}
		return true;
	}

	private static function plugin_files_in( $folder ) {
		$out = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( dirname( $file ) === $folder || preg_replace( '/\.php$/', '', $file ) === $folder ) {
				$out[] = $file;
			}
		}
		return $out;
	}

	/** Dossier racine unique d'un zip, ou null si indéterminable. */
	private static function zip_root( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return null;
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return null;
		}
		$roots = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( 0 === strpos( $name, '__MACOSX/' ) ) {
				continue;
			}
			$parts = explode( '/', $name );
			if ( count( $parts ) > 1 ) {
				$roots[ $parts[0] ] = true;
			}
		}
		$zip->close();
		return 1 === count( $roots ) ? key( $roots ) : null;
	}
}
