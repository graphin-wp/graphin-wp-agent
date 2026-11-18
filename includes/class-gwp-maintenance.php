<?php
defined( 'ABSPATH' ) || exit;

/**
 * Entretien de la base de données, demandé par la console (route /db-maintenance).
 *
 * Ne touche qu'à des données jetables :
 * - transients expirés ;
 * - sessions WooCommerce expirées ;
 * - tâches terminées ou annulées d'Action Scheduler (WooCommerce, Meta, MailPoet…) et leurs journaux ;
 * - anciennes révisions d'articles, au-delà d'un nombre à garder par contenu (les sauvegardes
 *   automatiques « autosave » ne sont pas touchées) ;
 * - optimisation (OPTIMIZE TABLE) des seules tables qui viennent de perdre des lignes.
 *
 * Mode simulation par défaut : sans « apply » = true, rien n'est supprimé, on compte seulement.
 */
class GWP_Maintenance {

	const LOCK_OPTION = 'gwp_dbm_lock';
	const LOCK_TTL    = 900; // 15 minutes : au-delà, un verrou resté en place est ignoré.
	const BATCH       = 1000;

	/** Valeurs par défaut et bornes des paramètres envoyés par la console. */
	public static function args( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$int = function ( $key, $default, $min, $max ) use ( $in ) {
			$v = isset( $in[ $key ] ) && is_numeric( $in[ $key ] ) ? (int) $in[ $key ] : $default;
			return max( $min, min( $max, $v ) );
		};
		return array(
			'apply'           => isset( $in['apply'] ) && true === $in['apply'],
			'keep_revisions'  => $int( 'keep_revisions', 5, 1, 50 ),
			'action_days'     => $int( 'action_days', 7, 1, 365 ),
			'failed_days'     => $int( 'failed_days', 30, 1, 365 ),
			'optimize'        => ! isset( $in['optimize'] ) || false !== $in['optimize'],
			'budget_seconds'  => $int( 'budget_seconds', 45, 5, 240 ),
		);
	}

	/** Date limite (GMT, format MySQL) pour des tâches plus vieilles que $days jours. */
	public static function cutoff( $days, $now = null ) {
		return gmdate( 'Y-m-d H:i:s', ( null === $now ? time() : (int) $now ) - ( (int) $days * DAY_IN_SECONDS ) );
	}

	public static function run( $in ) {
		global $wpdb;
		$a = self::args( $in );

		if ( ! self::lock() ) {
			return new WP_Error( 'gwp_dbm_busy', 'Un entretien de la base est déjà en cours sur ce site.', array( 'status' => 409 ) );
		}
		$started  = microtime( true );
		$deadline = $started + $a['budget_seconds'];
		$partial  = false;
		$steps    = array();

		try {
			$steps['transients']       = self::step_transients( $a, $deadline, $partial );
			$steps['wc_sessions']      = self::step_wc_sessions( $a, $deadline, $partial );
			$steps['action_scheduler'] = self::step_action_scheduler( $a, $deadline, $partial );
			$steps['revisions']        = self::step_revisions( $a, $deadline, $partial );
			$steps['optimize']         = self::step_optimize( $a, $steps, $deadline, $partial );
		} finally {
			self::unlock();
		}

		if ( $a['apply'] ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}

		return array(
			'apply'   => $a['apply'],
			'partial' => $partial,
			'seconds' => round( microtime( true ) - $started, 1 ),
			'args'    => $a,
			'steps'   => $steps,
			'db'      => self::db_overview(),
		);
	}

	/* ── Verrou : une seule exécution à la fois par site ────────────── */

	private static function lock() {
		$now = time();
		if ( add_option( self::LOCK_OPTION, $now, '', 'no' ) ) {
			return true;
		}
		$since = (int) get_option( self::LOCK_OPTION, 0 );
		if ( $since && $now - $since > self::LOCK_TTL ) {
			delete_option( self::LOCK_OPTION );
			return (bool) add_option( self::LOCK_OPTION, $now, '', 'no' );
		}
		return false;
	}

	private static function unlock() {
		delete_option( self::LOCK_OPTION );
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	private static function out_of_time( $deadline, &$partial ) {
		if ( microtime( true ) >= $deadline ) {
			$partial = true;
			return true;
		}
		return false;
	}

	/* ── Transients expirés ─────────────────────────────────────────── */

	private static function step_transients( $a, $deadline, &$partial ) {
		global $wpdb;
		$now      = time();
		$patterns = array( '_transient_timeout_', '_site_transient_timeout_' );
		$where    = array();
		foreach ( $patterns as $p ) {
			$where[] = $wpdb->prepare( '( option_name LIKE %s AND option_value < %d )', $wpdb->esc_like( $p ) . '%', $now );
		}
		$cond  = implode( ' OR ', $where );
		$found = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE {$cond}" );
		$res   = array( 'found' => $found, 'deleted' => 0 );
		if ( ! $a['apply'] || ! $found ) {
			return $res;
		}
		while ( ! self::out_of_time( $deadline, $partial ) ) {
			$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE {$cond} LIMIT " . self::BATCH );
			if ( ! $names ) {
				break;
			}
			foreach ( $names as $timeout_name ) {
				$value_name = preg_replace( '/^(_site)?_transient_timeout_/', '$1_transient_', $timeout_name );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ( %s, %s )", $timeout_name, $value_name ) );
				$res['deleted']++;
			}
		}
		return $res;
	}

	/* ── Sessions WooCommerce expirées ──────────────────────────────── */

	private static function step_wc_sessions( $a, $deadline, &$partial ) {
		global $wpdb;
		$table = $wpdb->prefix . 'woocommerce_sessions';
		$res   = array( 'present' => false, 'found' => 0, 'deleted' => 0 );
		if ( ! self::table_exists( $table ) ) {
			return $res;
		}
		$res['present'] = true;
		$now            = time();
		$res['found']   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE session_expiry < %d", $now ) );
		if ( ! $a['apply'] || ! $res['found'] ) {
			return $res;
		}
		while ( ! self::out_of_time( $deadline, $partial ) ) {
			$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE session_expiry < %d LIMIT %d", $now, self::BATCH * 5 ) );
			if ( $n < 1 ) {
				break;
			}
			$res['deleted'] += $n;
		}
		return $res;
	}

	/* ── Action Scheduler ───────────────────────────────────────────── */

	private static function step_action_scheduler( $a, $deadline, &$partial ) {
		global $wpdb;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$logs    = $wpdb->prefix . 'actionscheduler_logs';
		$res     = array( 'present' => false, 'found' => 0, 'deleted' => 0, 'logs_deleted' => 0 );
		if ( ! self::table_exists( $actions ) ) {
			return $res;
		}
		$res['present'] = true;
		$done_before    = self::cutoff( $a['action_days'] );
		$failed_before  = self::cutoff( $a['failed_days'] );
		$cond           = $wpdb->prepare(
			"( ( status IN ( 'complete', 'canceled' ) AND scheduled_date_gmt < %s ) OR ( status = 'failed' AND scheduled_date_gmt < %s ) )",
			$done_before,
			$failed_before
		);
		$res['found'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$actions}` WHERE {$cond}" );
		if ( ! $a['apply'] ) {
			return $res;
		}
		while ( $res['found'] && ! self::out_of_time( $deadline, $partial ) ) {
			$ids = $wpdb->get_col( "SELECT action_id FROM `{$actions}` WHERE {$cond} LIMIT " . self::BATCH );
			if ( ! $ids ) {
				break;
			}
			$in = implode( ',', array_map( 'absint', $ids ) );
			if ( self::table_exists( $logs ) ) {
				$res['logs_deleted'] += (int) $wpdb->query( "DELETE FROM `{$logs}` WHERE action_id IN ( {$in} )" );
			}
			$res['deleted'] += (int) $wpdb->query( "DELETE FROM `{$actions}` WHERE action_id IN ( {$in} )" );
		}
		// Journaux orphelins (tâche déjà supprimée par ailleurs).
		if ( self::table_exists( $logs ) && ! self::out_of_time( $deadline, $partial ) ) {
			$res['logs_deleted'] += (int) $wpdb->query( "DELETE l FROM `{$logs}` l LEFT JOIN `{$actions}` a ON a.action_id = l.action_id WHERE a.action_id IS NULL" );
		}
		return $res;
	}

	/* ── Révisions ──────────────────────────────────────────────────── */

	private static function step_revisions( $a, $deadline, &$partial ) {
		global $wpdb;
		$keep  = $a['keep_revisions'];
		$auto  = '%-autosave-v1';
		$res   = array( 'found' => 0, 'deleted' => 0 );
		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( c - %d ), 0 ) FROM ( SELECT COUNT(*) c FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_name NOT LIKE %s GROUP BY post_parent HAVING c > %d ) t",
				$keep,
				$auto,
				$keep
			)
		);
		$res['found'] = (int) $total;
		if ( ! $a['apply'] || ! $res['found'] ) {
			return $res;
		}
		while ( ! self::out_of_time( $deadline, $partial ) ) {
			$parents = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_parent FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_name NOT LIKE %s GROUP BY post_parent HAVING COUNT(*) > %d ORDER BY post_parent LIMIT 25",
					$auto,
					$keep
				)
			);
			if ( ! $parents ) {
				break;
			}
			foreach ( $parents as $parent ) {
				$old = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = %d AND post_name NOT LIKE %s ORDER BY post_date_gmt DESC, ID DESC LIMIT 1000 OFFSET %d",
						(int) $parent,
						$auto,
						$keep
					)
				);
				foreach ( $old as $id ) {
					if ( function_exists( 'wp_delete_post_revision' ) ) {
						wp_delete_post_revision( (int) $id );
					} else {
						$wpdb->delete( $wpdb->postmeta, array( 'post_id' => (int) $id ) );
						$wpdb->delete( $wpdb->posts, array( 'ID' => (int) $id ) );
					}
					$res['deleted']++;
				}
				if ( self::out_of_time( $deadline, $partial ) ) {
					break 2;
				}
			}
		}
		return $res;
	}

	/* ── OPTIMIZE TABLE sur les tables qui viennent de se vider ─────── */

	/** Tables à optimiser d'après ce qui vient d'être supprimé. */
	public static function tables_to_optimize( $steps ) {
		global $wpdb;
		$t = array();
		if ( ! empty( $steps['wc_sessions']['deleted'] ) ) {
			$t[] = $wpdb->prefix . 'woocommerce_sessions';
		}
		if ( ! empty( $steps['action_scheduler']['deleted'] ) ) {
			$t[] = $wpdb->prefix . 'actionscheduler_actions';
			$t[] = $wpdb->prefix . 'actionscheduler_logs';
		}
		if ( ! empty( $steps['revisions']['deleted'] ) && $steps['revisions']['deleted'] >= 200 ) {
			$t[] = $wpdb->posts;
			$t[] = $wpdb->postmeta;
		}
		return array_values( array_unique( $t ) );
	}

	private static function step_optimize( $a, $steps, $deadline, &$partial ) {
		global $wpdb;
		$res = array( 'tables' => array(), 'done' => array(), 'skipped' => '' );
		if ( ! $a['apply'] ) {
			return $res;
		}
		if ( ! $a['optimize'] ) {
			$res['skipped'] = 'désactivée';
			return $res;
		}
		$res['tables'] = self::tables_to_optimize( $steps );
		foreach ( $res['tables'] as $table ) {
			if ( microtime( true ) + 20 >= $deadline ) {
				$partial         = true;
				$res['skipped'] = 'temps imparti atteint';
				break;
			}
			if ( self::table_exists( $table ) ) {
				$wpdb->get_results( "OPTIMIZE TABLE `{$table}`" );
				$res['done'][] = $table;
			}
		}
		return $res;
	}

	/* ── Taille de la base (les statistiques MySQL se rafraîchissent ~1 fois par jour) ── */

	private static function db_overview() {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT table_name AS name, ( data_length + index_length ) AS bytes FROM information_schema.tables WHERE table_schema = %s AND table_name LIKE %s ORDER BY bytes DESC',
				DB_NAME,
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			),
			ARRAY_A
		);
		$total = 0;
		$top   = array();
		foreach ( (array) $rows as $i => $r ) {
			$total += (int) $r['bytes'];
			if ( $i < 6 ) {
				$top[] = array( 'table' => $r['name'], 'bytes' => (int) $r['bytes'] );
			}
		}
		return array( 'total_bytes' => $total, 'top' => $top, 'stats_may_be_stale' => true );
	}
}
