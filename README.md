# Graph'in WP Agent

Petite extension installée une fois sur chaque site WordPress. Elle relie le site à la
console de maintenance Graph'in, qui s'en sert pour :

- relever l'inventaire (versions de WordPress, PHP, extensions, thèmes, dernière sauvegarde) ;
- lancer une sauvegarde UpdraftPlus juste avant une mise à jour ;
- installer, mettre à jour, activer, désactiver ou supprimer thèmes et extensions.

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
