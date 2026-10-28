<?php
// Test de GWP_Ops::theme_to_activate (sans WordPress). Usage : php tests/theme-activation-test.php
define( 'ABSPATH', __DIR__ );
class WP_Error {}
require_once __DIR__ . '/../includes/class-gwp-ops.php';

$cas = array(
	// Enfant actif, parent mis à jour, WordPress n'a pas bougé : on ne touche à rien.
	'enfant actif conservé'                  => array( 'enfold', 'enfold', 'enfold-child', 'enfold-child', true, true, null ),
	// Enfant actif, WordPress a basculé pendant le remplacement : on remet l'enfant.
	'enfant remis après basculement'         => array( 'enfold', 'enfold', 'enfold-child', 'twentytwentyfive', true, true, 'enfold-child' ),
	// Même cas sans demande d'activation : l'enfant revient quand même.
	'enfant remis sans demande'              => array( 'enfold', 'enfold', 'enfold-child', 'enfold', false, true, 'enfold-child' ),
	// Basculement vers le PARENT (le défaut observé) : on remet l'enfant.
	'enfant remis alors que le parent actif' => array( 'enfold', 'enfold', 'enfold-child', 'enfold', true, true, 'enfold-child' ),
	// L'enfant n'existe plus : on ne peut pas le remettre.
	'enfant disparu'                         => array( 'enfold', 'enfold', 'enfold-child', 'twentytwentyfive', true, false, null ),
	// Pas d'enfant : le parent actif reste actif.
	'parent seul déjà actif'                 => array( 'enfold', 'enfold', 'enfold', 'enfold', true, true, null ),
	// Installation neuve avec demande d'activation.
	'installation neuve activée'             => array( 'enfold', 'twentytwentyfive', 'twentytwentyfive', 'twentytwentyfive', true, true, 'enfold' ),
	// Installation neuve sans demande.
	'installation neuve non activée'         => array( 'enfold', 'twentytwentyfive', 'twentytwentyfive', 'twentytwentyfive', false, true, null ),
	// Autre thème : un enfant d'un AUTRE parent n'est pas touché.
	'autre parent'                           => array( 'enfold', 'avada', 'avada-child', 'avada-child', false, true, null ),
);

$echecs = 0;
foreach ( $cas as $nom => $c ) {
	list( $slug, $pt, $ps, $cur, $act, $ex, $attendu ) = $c;
	$obtenu = GWP_Ops::theme_to_activate( $slug, $pt, $ps, $cur, $act, $ex );
	$ok     = $obtenu === $attendu;
	printf( "%s  %s\n", $ok ? 'OK    ' : 'ECHEC ', $nom );
	if ( ! $ok ) {
		$echecs++;
		printf( "        attendu %s, obtenu %s\n", var_export( $attendu, true ), var_export( $obtenu, true ) );
	}
}
exit( $echecs ? 1 : 0 );
