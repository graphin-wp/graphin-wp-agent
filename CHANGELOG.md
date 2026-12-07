# Historique des versions de Graph'in WP Agent

## 0.4.1 (2026-12-07)

Mises à jour automatiques depuis les releases GitHub.

- Nouvelle classe `includes/class-graphin-gh-updater.php`, la même que dans Graph'in Code, Object Cache et Mailer : l'extension propose ses nouvelles versions à WordPress, vérifie l'empreinte SHA-256 du zip avant de l'installer, et l'installe seule 24 h après la publication de la release.
- Arrêt des installations automatiques : `define( 'GRAPHIN_AUTOUPDATE', false );` dans `wp-config.php`, ou le filtre `graphin_updater_auto`. Le bouton manuel reste disponible.
- Aucun changement des routes de la console.
- Tests : `php tests/test-updater.php` (sans WordPress).

## 0.4.0 (2026-11-18)

Entretien de la base de données, demandé par la console (nouvelle route « /db-maintenance »). Il retire seulement des données jetables : transients expirés, sessions WooCommerce expirées, tâches terminées ou annulées d'Action Scheduler de plus de 7 jours (échouées : 30 jours) avec leurs journaux, et les révisions d'articles au-delà des 5 plus récentes par contenu (les sauvegardes automatiques ne sont pas touchées). Il optimise ensuite les seules tables qui viennent de se vider (OPTIMIZE TABLE), ce qui rend la place au disque. Ce besoin est venu d'Oursopolis : 10 398 tâches Action Scheduler, surtout des journaux de Meta for WooCommerce, et 51 Mo de sessions.

Par défaut la route ne supprime rien : sans « apply » à vrai, elle compte et rend son rapport. Les durées (7 jours, 30 jours, 5 révisions) et un temps maximum par passage (45 s) se règlent dans la requête ; si le temps est atteint, le rapport indique « partial » et la console relance. Un verrou empêche deux entretiens en même temps sur un site (il tombe tout seul au bout de 15 minutes). Un site sans WooCommerce ni Action Scheduler passe ces étapes sans erreur. Test contre une vraie base : `tests/maintenance-test.php`.

## 0.3.0 (2026-11-09)

Mises à jour du cœur de WordPress et des traductions, demandées par la console. La route « /update » accepte les types « core » et « translations ». L'inventaire remonte « core_update » (version proposée, ou vide) et « translation_updates » (nombre de traductions en attente), pour que la console sache quoi mettre à jour. La console s'occupe de la sauvegarde avant et du contrôle du site après.

## 0.2.5 (2026-11-02)

Santé du site : correction du masquage des tests de connexion à WordPress.com de la 0.2.4, qui visait de mauvaises clés. Jetpack enregistre ses tests sous « test__… » (et « jetpack_connection_test_suite » pour le test asynchrone), le préfixe « jetpack_ » n'existe que dans le résultat affiché. « Wpcom Connection Test » ne remonte plus de problème critique sur les sites WooCommerce sans Jetpack.

## 0.2.4 (2026-11-02)

Santé du site : les tests de connexion à WordPress.com du paquet Jetpack Connection (« Wpcom Connection Test » et ses onze voisins) ne sont plus affichés. Ils remontaient un problème critique sur les sites WooCommerce sans Jetpack, comme Oursopolis après le retrait de Jetpack Boost, alors qu'il n'y a rien à reconnecter.

## 0.2.3 (2026-10-30)

Santé du site : quand le bilan compte des problèmes critiques, l'inventaire (`health.critical`) nomme maintenant ceux qui viennent des tests locaux de WordPress, pour savoir d'un coup d'œil s'il faut intervenir. Les tests asynchrones (appels HTTP du site vers lui-même) ne sont pas relancés : l'écart avec le compteur reste possible.

## 0.2.2 (2026-10-28)

Thème enfant par défaut. Après l'installation ou la mise à jour d'un thème parent (Enfold), si un thème enfant existe, c'est lui qui devient le thème actif, même s'il ne l'était pas avant (cas de Conseiller Investissement et de Burgers, passés sur le parent le 22/10). Sans enfant, le comportement ne change pas.

## 0.2.1 (2026-10-28)

Thème enfant : l'agent note le thème actif avant d'installer ou de mettre à jour un thème parent (Enfold), puis remet le thème enfant en place s'il n'est plus actif après le remplacement. Avant, le test se faisait après le remplacement : si WordPress avait déjà basculé seul pendant que le dossier du parent était remplacé, le parent était activé et le site perdait son thème enfant. Le test de décision est isolé et couvert par `tests/theme-activation-test.php`.

## 0.2.0 (2026-10-22)

Santé du site. L'agent retire de « Outils > Santé du site » les tests publicitaires des extensions gratuites qui poussent leur version payante (Converter for Media : format AVIF ; Cookie Compliance : service Hu-manity). La liste se complète par le filtre `gwp_health_hidden_tests` ou l'option `hidden_tests`. La suggestion de cache objet persistant est retirée quand le serveur n'offre ni Redis, ni Memcached, ni APCu. Le bilan (bons, recommandés, critiques, OPcache) remonte à la console dans l'inventaire (`health`).

## 0.1.2 (2026-10-22)

Installer ou mettre à jour un thème parent (Enfold) ne remplace plus un thème enfant actif. Avant, l'installation activait le parent, ce qui faisait perdre le thème enfant, son logo et sa page d'accueil.

## 0.1.1 (2026-10-16)

Remplacement d'un ancien dossier d'extension : la nouvelle version est activée dans une requête séparée, ce qui évite l'erreur 500 (double déclaration). Les messages d'erreur UpdraftPlus remontent enfin en clair dans la console.

## 0.1.0 (2026-10-15)

Première version. Appairage par code, requêtes signées (HMAC-SHA256, horodatage, nonce,
filtrage par IP), paquets vérifiés par signature Ed25519 et empreinte SHA-256.
Inventaire, sauvegarde UpdraftPlus à la demande, installation et mise à jour de thèmes
et d'extensions, remplacement des anciens dossiers, chargeur mu-plugin permanent.
