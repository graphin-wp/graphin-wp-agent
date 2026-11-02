# Graph'in WP Agent

Petite extension installée une fois sur chaque site WordPress. Elle relie le site à la
console de maintenance Graph'in, qui s'en sert pour :

- relever l'inventaire (versions de WordPress, PHP, extensions, thèmes, dernière sauvegarde) ;
- lancer une sauvegarde UpdraftPlus juste avant une mise à jour ;
- installer, mettre à jour, activer, désactiver ou supprimer thèmes et extensions ;
- remonter le bilan de « Santé du site » (bons, recommandés, critiques, OPcache).

## Santé du site

L'agent retire de « Outils > Santé du site » les tests publicitaires ajoutés par des extensions
gratuites pour vendre leur version payante. Liste actuelle : `webpc_avif_format` (Converter for
Media, format AVIF réservé au Pro) et `cookie_compliance_status` (Cookie Compliance, service
Hu-manity). Les tests de connexion à WordPress.com du paquet Jetpack Connection
(clés `test__*` et `jetpack_connection_test_suite`, embarqués par WooCommerce, WooPayments ou
Jetpack) sont retirés aussi : sans Jetpack, ils crient « non connecté » sans qu'il y ait quoi
que ce soit à réparer. Pour en ajouter : filtre `gwp_health_hidden_tests` ou clé `hidden_tests` dans la
configuration de l'agent. Les tests de sécurité et de version ne sont jamais masqués.

La suggestion de cache objet persistant est aussi retirée quand le serveur n'offre ni Redis, ni
Memcached, ni APCu, puisqu'elle ne peut pas être suivie (hébergement mutualisé).

## Sécurité

- La console signe chaque requête (HMAC-SHA256 sur méthode, route, horodatage, nonce et corps).
  Écart d'horloge toléré : 5 minutes. Un nonce ne sert qu'une fois.
- Seules les adresses IP du serveur de la console sont acceptées (constante
  `GWP_AGENT_SKIP_IP_CHECK` pour désactiver ce filtre derrière un proxy).
- Chaque paquet est signé en Ed25519 par la console et son empreinte SHA-256 est contrôlée
  avant installation. Le dossier racine du zip doit correspondre au nom attendu.
- L'agent refuse de se désactiver ou de se supprimer lui-même via l'API.

## Installation

1. Extensions > Ajouter > Téléverser le zip (téléchargeable depuis la console), activer.
2. Outils > Console Graph'in : coller le code d'appairage affiché par la console.

À l'activation, l'agent dépose `wp-content/mu-plugins/graphin-wp-agent-loader.php` pour
rester actif même si l'extension est désactivée depuis l'admin.
