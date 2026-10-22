# Historique des versions de Graph'in WP Agent

## 0.1.2 (2026-10-22)

Installer ou mettre à jour un thème parent (Enfold) ne remplace plus un thème enfant actif. Avant, l'installation activait le parent, ce qui faisait perdre le thème enfant, son logo et sa page d'accueil.

## 0.1.1 (2026-10-16)

Remplacement d'un ancien dossier d'extension : la nouvelle version est activée dans une requête séparée, ce qui évite l'erreur 500 (double déclaration). Les messages d'erreur UpdraftPlus remontent enfin en clair dans la console.

## 0.1.0 (2026-10-15)

Première version. Appairage par code, requêtes signées (HMAC-SHA256, horodatage, nonce,
filtrage par IP), paquets vérifiés par signature Ed25519 et empreinte SHA-256.
Inventaire, sauvegarde UpdraftPlus à la demande, installation et mise à jour de thèmes
et d'extensions, remplacement des anciens dossiers, chargeur mu-plugin permanent.
