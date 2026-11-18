<?php
// Test de GWP_Maintenance contre une vraie base MySQL/MariaDB (sans WordPress).
// Usage : GWP_TEST_DB=base GWP_TEST_USER=utilisateur GWP_TEST_PASS=mot_de_passe php tests/maintenance-test.php
// Les tables {prefix}options, posts, postmeta, woocommerce_sessions et actionscheduler_* sont recréées.
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DB_NAME', getenv( 'GWP_TEST_DB' ) ?: 'wpt' );

class WP_Error {
	public $code;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code = $code;
	}
}

class Fake_WPDB {
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $db;

	public function __construct( $db ) {
		$this->db = $db;
	}
	public function prepare( $q, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[ds]/',
			function ( $m ) use ( &$args, &$i ) {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->db->real_escape_string( (string) $v ) . "'";
			},
			$q
		);
	}
	public function esc_like( $s ) {
		return addcslashes( $s, '_%\\' );
	}
	public function query( $q ) {
		$r = $this->db->query( $q );
		if ( false === $r ) {
			throw new RuntimeException( $this->db->error . ' :: ' . $q );
		}
		return true === $r ? $this->db->affected_rows : ( is_object( $r ) ? $r->num_rows : 0 );
	}
	public function get_var( $q ) {
		$r = $this->db->query( $q );
		if ( false === $r ) {
			throw new RuntimeException( $this->db->error . ' :: ' . $q );
		}
		$row = $r->fetch_row();
		return $row ? $row[0] : null;
	}
	public function get_col( $q ) {
		$r = $this->db->query( $q );
		if ( false === $r ) {
			throw new RuntimeException( $this->db->error . ' :: ' . $q );
		}
		$out = array();
		while ( $row = $r->fetch_row() ) {
			$out[] = $row[0];
		}
		return $out;
	}
	public function get_results( $q, $mode = null ) {
		$r = $this->db->query( $q );
		if ( false === $r ) {
			throw new RuntimeException( $this->db->error . ' :: ' . $q );
		}
		return true === $r ? array() : $r->fetch_all( MYSQLI_ASSOC );
	}
	public function delete( $table, $where ) {
		$c = array();
		foreach ( $where as $k => $v ) {
			$c[] = "`$k` = " . (int) $v;
		}
		return $this->query( "DELETE FROM `$table` WHERE " . implode( ' AND ', $c ) );
	}
}

$mysqli = new mysqli( 'localhost', getenv( 'GWP_TEST_USER' ) ?: 'wpt', getenv( 'GWP_TEST_PASS' ) ?: 'wpt', DB_NAME );
$wpdb   = new Fake_WPDB( $mysqli );

function add_option( $name, $value, $dep = '', $autoload = 'yes' ) {
	global $wpdb;
	$r = $wpdb->db->query( $wpdb->prepare( "INSERT IGNORE INTO wp_options (option_name, option_value, autoload) VALUES (%s, %s, %s)", $name, $value, $autoload ) );
	return $wpdb->db->affected_rows > 0;
}
function get_option( $name, $default = false ) {
	global $wpdb;
	$v = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM wp_options WHERE option_name = %s', $name ) );
	return null === $v ? $default : $v;
}
function delete_option( $name ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DELETE FROM wp_options WHERE option_name = %s', $name ) );
	return true;
}
function absint( $n ) {
	return abs( (int) $n );
}
function wp_cache_delete( $k, $g = '' ) {
	return true;
}
function wp_delete_post_revision( $id ) {
	global $wpdb;
	$wpdb->query( 'DELETE FROM wp_postmeta WHERE post_id = ' . (int) $id );
	$wpdb->query( 'DELETE FROM wp_posts WHERE ID = ' . (int) $id );
	return true;
}

require_once __DIR__ . '/../includes/class-gwp-maintenance.php';

/* ── Jeu de données ───────────────────────────────────────────────── */
foreach ( array( 'wp_options', 'wp_posts', 'wp_postmeta', 'wp_woocommerce_sessions', 'wp_actionscheduler_actions', 'wp_actionscheduler_logs' ) as $t ) {
	$mysqli->query( "DROP TABLE IF EXISTS `$t`" );
}
$mysqli->query( 'CREATE TABLE wp_options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) UNIQUE, option_value LONGTEXT, autoload VARCHAR(20)) ENGINE=InnoDB' );
$mysqli->query( 'CREATE TABLE wp_posts (ID BIGINT AUTO_INCREMENT PRIMARY KEY, post_parent BIGINT DEFAULT 0, post_type VARCHAR(20), post_name VARCHAR(200), post_date_gmt DATETIME, KEY post_parent (post_parent)) ENGINE=InnoDB' );
$mysqli->query( 'CREATE TABLE wp_postmeta (meta_id BIGINT AUTO_INCREMENT PRIMARY KEY, post_id BIGINT, meta_key VARCHAR(255), meta_value LONGTEXT, KEY post_id (post_id)) ENGINE=InnoDB' );
$mysqli->query( 'CREATE TABLE wp_woocommerce_sessions (session_id BIGINT AUTO_INCREMENT PRIMARY KEY, session_key CHAR(32), session_value LONGTEXT, session_expiry BIGINT) ENGINE=InnoDB' );
$mysqli->query( 'CREATE TABLE wp_actionscheduler_actions (action_id BIGINT AUTO_INCREMENT PRIMARY KEY, hook VARCHAR(191), status VARCHAR(20), scheduled_date_gmt DATETIME, KEY status (status)) ENGINE=InnoDB' );
$mysqli->query( 'CREATE TABLE wp_actionscheduler_logs (log_id BIGINT AUTO_INCREMENT PRIMARY KEY, action_id BIGINT, message TEXT, KEY action_id (action_id)) ENGINE=InnoDB' );

$now = time();
$q   = function ( $sql ) use ( $mysqli ) {
	if ( false === $mysqli->query( $sql ) ) {
		throw new RuntimeException( $mysqli->error . ' :: ' . $sql );
	}
};
$ago = function ( $days ) {
	return gmdate( 'Y-m-d H:i:s', time() - $days * 86400 );
};

// Transients : 3 expirés (avec valeur), 2 valides, 1 transient de site expiré, 1 option ordinaire.
for ( $i = 1; $i <= 3; $i++ ) {
	$q( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('_transient_timeout_old$i', " . ( $now - 100 ) . ", 'no'), ('_transient_old$i', 'x', 'no')" );
}
for ( $i = 1; $i <= 2; $i++ ) {
	$q( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('_transient_timeout_ok$i', " . ( $now + 3600 ) . ", 'no'), ('_transient_ok$i', 'x', 'no')" );
}
$q( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('_site_transient_timeout_siteold', " . ( $now - 5 ) . ", 'no'), ('_site_transient_siteold', 'x', 'no'), ('blogname', 'Test', 'yes')" );

// Sessions : 5 expirées, 2 valides.
for ( $i = 1; $i <= 5; $i++ ) {
	$q( "INSERT INTO wp_woocommerce_sessions (session_key, session_value, session_expiry) VALUES ('old$i', 'a', " . ( $now - 3600 ) . ')' );
}
for ( $i = 1; $i <= 2; $i++ ) {
	$q( "INSERT INTO wp_woocommerce_sessions (session_key, session_value, session_expiry) VALUES ('ok$i', 'a', " . ( $now + 3600 ) . ')' );
}

// Action Scheduler.
$add = function ( $status, $days, $n, $logs = 1 ) use ( $q, $ago, $mysqli ) {
	for ( $i = 0; $i < $n; $i++ ) {
		$q( "INSERT INTO wp_actionscheduler_actions (hook, status, scheduled_date_gmt) VALUES ('h', '$status', '" . $ago( $days ) . "')" );
		$id = $mysqli->insert_id;
		for ( $l = 0; $l < $logs; $l++ ) {
			$q( "INSERT INTO wp_actionscheduler_logs (action_id, message) VALUES ($id, 'm')" );
		}
	}
};
$add( 'complete', 10, 10 );   // à supprimer
$add( 'complete', 3, 3 );     // trop récentes
$add( 'canceled', 9, 2 );     // à supprimer
$add( 'failed', 40, 2 );      // à supprimer (> 30 j)
$add( 'failed', 10, 1 );      // gardée (< 30 j)
$add( 'pending', 60, 1 );     // jamais touchée
$add( 'in-progress', 60, 1 ); // jamais touchée
$q( "INSERT INTO wp_actionscheduler_logs (action_id, message) VALUES (999999, 'orphelin')" );

// Révisions : article 1 = 8 (+2 autosave), article 2 = 4, article 3 = 6.
$rev = function ( $parent, $n, $suffix = 'revision-v1' ) use ( $q, $mysqli ) {
	$ids = array();
	for ( $i = 1; $i <= $n; $i++ ) {
		$d = gmdate( 'Y-m-d H:i:s', 1700000000 + $i * 60 );
		$q( "INSERT INTO wp_posts (post_parent, post_type, post_name, post_date_gmt) VALUES ($parent, 'revision', '$parent-$suffix', '$d')" );
		$ids[] = $mysqli->insert_id;
		$q( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (' . $mysqli->insert_id . ", 'k', 'v')" );
	}
	return $ids;
};
$q( "INSERT INTO wp_posts (ID, post_parent, post_type, post_name, post_date_gmt) VALUES (1, 0, 'post', 'a', NOW()), (2, 0, 'post', 'b', NOW()), (3, 0, 'page', 'c', NOW())" );
$r1 = $rev( 1, 8 );
$rev( 1, 2, 'autosave-v1' );
$r2 = $rev( 2, 4 );
$r3 = $rev( 3, 6 );

/* ── Vérifications ────────────────────────────────────────────────── */
$echecs = 0;
$check  = function ( $nom, $ok, $detail = '' ) use ( &$echecs ) {
	printf( "%s  %s%s\n", $ok ? 'OK    ' : 'ECHEC ', $nom, $ok || '' === $detail ? '' : "\n        $detail" );
	if ( ! $ok ) {
		$echecs++;
	}
};
$count = function ( $sql ) use ( $wpdb ) {
	return (int) $wpdb->get_var( $sql );
};

// Paramètres.
$a = GWP_Maintenance::args( array( 'apply' => 'true', 'keep_revisions' => 0, 'action_days' => 9999, 'budget_seconds' => 1 ) );
$check( 'apply doit valoir true (booléen strict)', false === $a['apply'] );
$check( 'bornes des paramètres', 1 === $a['keep_revisions'] && 365 === $a['action_days'] && 5 === $a['budget_seconds'] );
$d = GWP_Maintenance::args( array() );
$check( 'valeurs par défaut', false === $d['apply'] && 5 === $d['keep_revisions'] && 7 === $d['action_days'] && 30 === $d['failed_days'] && true === $d['optimize'] );

// Simulation : on compte, on ne supprime rien.
$before = array(
	'options'  => $count( 'SELECT COUNT(*) FROM wp_options' ),
	'sessions' => $count( 'SELECT COUNT(*) FROM wp_woocommerce_sessions' ),
	'actions'  => $count( 'SELECT COUNT(*) FROM wp_actionscheduler_actions' ),
	'logs'     => $count( 'SELECT COUNT(*) FROM wp_actionscheduler_logs' ),
	'posts'    => $count( 'SELECT COUNT(*) FROM wp_posts' ),
);
$sim = GWP_Maintenance::run( array() );
$s   = $sim['steps'];
$check( 'simulation : transients comptés', 4 === $s['transients']['found'] && 0 === $s['transients']['deleted'], json_encode( $s['transients'] ) );
$check( 'simulation : sessions comptées', 5 === $s['wc_sessions']['found'] && 0 === $s['wc_sessions']['deleted'], json_encode( $s['wc_sessions'] ) );
$check( 'simulation : tâches comptées (10 + 2 + 2)', 14 === $s['action_scheduler']['found'], json_encode( $s['action_scheduler'] ) );
$check( 'simulation : révisions comptées (3 + 1)', 4 === $s['revisions']['found'], json_encode( $s['revisions'] ) );
$check(
	'simulation : rien de supprimé',
	$before['options'] === $count( 'SELECT COUNT(*) FROM wp_options WHERE option_name <> \'gwp_dbm_lock\'' )
	&& $before['sessions'] === $count( 'SELECT COUNT(*) FROM wp_woocommerce_sessions' )
	&& $before['actions'] === $count( 'SELECT COUNT(*) FROM wp_actionscheduler_actions' )
	&& $before['logs'] === $count( 'SELECT COUNT(*) FROM wp_actionscheduler_logs' )
	&& $before['posts'] === $count( 'SELECT COUNT(*) FROM wp_posts' )
);
$check( 'le verrou est libéré après la simulation', 0 === $count( "SELECT COUNT(*) FROM wp_options WHERE option_name = 'gwp_dbm_lock'" ) );

// Verrou posé : refus.
add_option( 'gwp_dbm_lock', time(), '', 'no' );
$busy = GWP_Maintenance::run( array( 'apply' => true ) );
$check( 'verrou récent : exécution refusée', $busy instanceof WP_Error && 'gwp_dbm_busy' === $busy->code );
$check( 'verrou récent : rien supprimé', 10 === $count( "SELECT COUNT(*) FROM wp_actionscheduler_actions WHERE status = 'complete' AND scheduled_date_gmt < '" . gmdate( 'Y-m-d H:i:s', time() - 7 * 86400 ) . "'" ) );
// Verrou périmé : ignoré.
$mysqli->query( "UPDATE wp_options SET option_value = " . ( time() - 3600 ) . " WHERE option_name = 'gwp_dbm_lock'" );

// Exécution réelle.
$run = GWP_Maintenance::run( array( 'apply' => true ) );
$s   = $run['steps'];
$check( 'verrou périmé ignoré, exécution réelle', is_array( $run ) && true === $run['apply'] );
$check( 'pas partiel', false === $run['partial'] );
$check( 'transients : 4 supprimés', 4 === $s['transients']['deleted'], json_encode( $s['transients'] ) );
$check( 'transients : valeurs et délais supprimés ensemble, valides et option ordinaire gardés',
	0 === $count( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '%old%' OR option_name LIKE '%siteold%'" )
	&& 4 === $count( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '_transient_%ok%'" )
	&& 1 === $count( "SELECT COUNT(*) FROM wp_options WHERE option_name = 'blogname'" )
);
$check( 'sessions : 5 supprimées, 2 gardées', 5 === $s['wc_sessions']['deleted'] && 2 === $count( 'SELECT COUNT(*) FROM wp_woocommerce_sessions' ), json_encode( $s['wc_sessions'] ) );
$check( 'Action Scheduler : 14 tâches supprimées', 14 === $s['action_scheduler']['deleted'], json_encode( $s['action_scheduler'] ) );
$check( 'Action Scheduler : restent 3 récentes + 1 échec récent + pending + in-progress',
	6 === $count( 'SELECT COUNT(*) FROM wp_actionscheduler_actions' )
	&& 1 === $count( "SELECT COUNT(*) FROM wp_actionscheduler_actions WHERE status = 'pending'" )
	&& 1 === $count( "SELECT COUNT(*) FROM wp_actionscheduler_actions WHERE status = 'in-progress'" )
	&& 1 === $count( "SELECT COUNT(*) FROM wp_actionscheduler_actions WHERE status = 'failed'" )
);
$check( 'Action Scheduler : journaux des tâches supprimées et orphelins retirés, les autres gardés',
	6 === $count( 'SELECT COUNT(*) FROM wp_actionscheduler_logs' )
	&& 0 === $count( 'SELECT COUNT(*) FROM wp_actionscheduler_logs WHERE action_id = 999999' ),
	'journaux restants : ' . $count( 'SELECT COUNT(*) FROM wp_actionscheduler_logs' )
);
$check( 'révisions : 4 supprimées', 4 === $s['revisions']['deleted'], json_encode( $s['revisions'] ) );
$restantes = function ( $parent ) use ( $wpdb ) {
	return array_map( 'intval', $wpdb->get_col( "SELECT ID FROM wp_posts WHERE post_type = 'revision' AND post_parent = $parent AND post_name NOT LIKE '%-autosave-v1' ORDER BY ID" ) );
};
$check( 'révisions : article 1 garde les 5 plus récentes', $restantes( 1 ) === array_slice( $r1, 3 ), json_encode( $restantes( 1 ) ) );
$check( 'révisions : article 2 intact (4 < 5)', $restantes( 2 ) === $r2 );
$check( 'révisions : article 3 garde les 5 plus récentes', $restantes( 3 ) === array_slice( $r3, 1 ) );
$check( 'révisions : autosave et articles non touchés', 2 === $count( "SELECT COUNT(*) FROM wp_posts WHERE post_name LIKE '%-autosave-v1'" ) && 3 === $count( "SELECT COUNT(*) FROM wp_posts WHERE post_type <> 'revision'" ) );
$check( 'révisions : métadonnées des révisions supprimées avec elles', $count( 'SELECT COUNT(*) FROM wp_postmeta' ) === $count( "SELECT COUNT(*) FROM wp_postmeta m JOIN wp_posts p ON p.ID = m.post_id" ) );
$check( 'optimisation : sessions et Action Scheduler, pas les articles (< 200 révisions)',
	array( 'wp_woocommerce_sessions', 'wp_actionscheduler_actions', 'wp_actionscheduler_logs' ) === $s['optimize']['done'],
	json_encode( $s['optimize'] )
);
$check( 'aperçu de la base présent', is_array( $run['db']['top'] ) && $run['db']['total_bytes'] > 0 );
$check( 'verrou libéré à la fin', 0 === $count( "SELECT COUNT(*) FROM wp_options WHERE option_name = 'gwp_dbm_lock'" ) );

// Deuxième passage : plus rien à faire.
$again = GWP_Maintenance::run( array( 'apply' => true ) );
$s2    = $again['steps'];
$check( 'deuxième passage : rien à supprimer', 0 === $s2['transients']['found'] && 0 === $s2['wc_sessions']['found'] && 0 === $s2['action_scheduler']['found'] && 0 === $s2['revisions']['found'] );

// Optimisation désactivée.
$mysqli->query( "INSERT INTO wp_woocommerce_sessions (session_key, session_value, session_expiry) VALUES ('x', 'a', 1)" );
$no = GWP_Maintenance::run( array( 'apply' => true, 'optimize' => false ) );
$check( 'optimisation désactivée respectée', 1 === $no['steps']['wc_sessions']['deleted'] && array() === $no['steps']['optimize']['done'] && 'désactivée' === $no['steps']['optimize']['skipped'] );

// Sans WooCommerce ni Action Scheduler.
$mysqli->query( 'DROP TABLE wp_woocommerce_sessions' );
$mysqli->query( 'DROP TABLE wp_actionscheduler_actions' );
$mysqli->query( 'DROP TABLE wp_actionscheduler_logs' );
$bare = GWP_Maintenance::run( array( 'apply' => true ) );
$check( 'sites sans WooCommerce ni Action Scheduler : étapes ignorées sans erreur', false === $bare['steps']['wc_sessions']['present'] && false === $bare['steps']['action_scheduler']['present'] );

exit( $echecs ? 1 : 0 );
