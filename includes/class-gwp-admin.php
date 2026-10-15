<?php
defined( 'ABSPATH' ) || exit;

/**
 * Page Outils > Console Graph'in : appairage et état.
 */
class GWP_Admin {

	const PAGE = 'graphin-wp-agent';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_gwp_pair', array( __CLASS__, 'handle_pair' ) );
		add_action( 'admin_post_gwp_reset', array( __CLASS__, 'handle_reset' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GWP_AGENT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_management_page( 'Console Graph\'in', 'Console Graph\'in', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function action_links( $links ) {
		unset( $links['deactivate'] );
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::PAGE ) ) . '">Appairage</a>' );
		return $links;
	}

	public static function handle_pair() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Accès refusé.' );
		}
		check_admin_referer( 'gwp_pair' );
		$code = isset( $_POST['gwp_code'] ) ? wp_unslash( $_POST['gwp_code'] ) : '';
		$r    = GWP_Config::pair( $code );
		if ( true === $r ) {
			GWP_Loader::install();
		}
		$msg = true === $r ? 'paired' : rawurlencode( $r->get_error_message() );
		wp_safe_redirect( admin_url( 'tools.php?page=' . self::PAGE . '&gwp=' . $msg ) );
		exit;
	}

	public static function handle_reset() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Accès refusé.' );
		}
		check_admin_referer( 'gwp_reset' );
		GWP_Config::reset();
		wp_safe_redirect( admin_url( 'tools.php?page=' . self::PAGE . '&gwp=reset' ) );
		exit;
	}

	public static function render() {
		$c      = GWP_Config::get();
		$paired = GWP_Config::is_paired();
		$notice = isset( $_GET['gwp'] ) ? sanitize_text_field( wp_unslash( $_GET['gwp'] ) ) : '';
		$refuse = get_option( 'gwp_agent_last_refusal' );
		?>
		<div class="wrap">
			<h1>Console Graph'in</h1>
			<?php if ( 'paired' === $notice ) : ?>
				<div class="notice notice-success"><p>Site appairé. Retourne dans la console et clique sur « Vérifier la connexion ».</p></div>
			<?php elseif ( 'reset' === $notice ) : ?>
				<div class="notice notice-warning"><p>Appairage supprimé. La console ne peut plus agir sur ce site.</p></div>
			<?php elseif ( '' !== $notice ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>

			<?php if ( $paired ) : ?>
				<table class="form-table" role="presentation">
					<tr><th>Console</th><td><?php echo esc_html( $c['console_url'] ); ?></td></tr>
					<tr><th>Identifiant du site</th><td><code><?php echo esc_html( $c['site_id'] ); ?></code></td></tr>
					<tr><th>Appairé le</th><td><?php echo esc_html( wp_date( 'd/m/Y H:i', (int) $c['paired_at'] ) ); ?></td></tr>
					<tr><th>Dernier contact</th><td><?php echo ! empty( $c['last_contact'] ) ? esc_html( wp_date( 'd/m/Y H:i', (int) $c['last_contact'] ) ) : 'jamais'; ?></td></tr>
					<tr><th>Chargeur permanent</th><td><?php echo GWP_Loader::is_installed() ? 'en place' : 'absent (dossier mu-plugins non accessible en écriture)'; ?></td></tr>
					<?php if ( is_array( $refuse ) && ! empty( $refuse['time'] ) ) : ?>
						<tr><th>Dernier refus</th><td><?php echo esc_html( wp_date( 'd/m/Y H:i', (int) $refuse['time'] ) . ' : ' . $refuse['reason'] ); ?></td></tr>
					<?php endif; ?>
				</table>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Supprimer l\'appairage ? La console ne pourra plus gérer ce site.');">
					<?php wp_nonce_field( 'gwp_reset' ); ?>
					<input type="hidden" name="action" value="gwp_reset">
					<?php submit_button( 'Supprimer l\'appairage', 'delete' ); ?>
				</form>
			<?php else : ?>
				<p>Colle ici le code d'appairage affiché par la console pour ce site.</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'gwp_pair' ); ?>
					<input type="hidden" name="action" value="gwp_pair">
					<textarea name="gwp_code" rows="4" class="large-text code" required placeholder="GWP1...."></textarea>
					<?php submit_button( 'Appairer ce site' ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
