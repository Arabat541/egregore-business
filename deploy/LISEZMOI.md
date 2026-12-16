# Mettre à jour le site sur Hostinger

Le script envoie la **dernière version commitée** du projet sur le serveur, par SSH.

## Une seule fois

1. Ouvre `deploy/config.ps1` (créé au premier lancement) et remplis-le avec les informations de hPanel > Avancé > Accès SSH :
   - IP ;
   - port (65002) ;
   - nom d'utilisateur ;
   - dossier Laravel (`$RemotePath`, celui qui contient `artisan` et `.env`) ;
   - dossier web (`$RemotePublic`), si `public/` a été mis à part, par exemple dans `public_html`.
2. Dans le terminal de VS Code, depuis le dossier du projet :
   - `.\deploy\deploy.ps1 -InstallerCle` : installe une clé SSH. Tu tapes ton mot de passe une dernière fois, ensuite plus jamais.
   - `.\deploy\deploy.ps1 -Verifier` : vérifie la connexion, le dossier, PHP et composer.

Si `-Verifier` affiche une version de PHP inférieure à 8.2, mets le chemin complet dans `$RemotePhp`, par exemple `/opt/alt/php83/usr/bin/php`.

## À chaque mise à jour

1. Commite tes changements (le script n'envoie que ce qui est commité).
2. Lance `.\deploy\deploy.ps1`, ou double-clique sur `deploy\mettre-en-ligne.bat`.

Le script fait, dans l'ordre :

| Où | Étape |
|----|-------|
| Ce PC | Lance les tests. S'ils échouent, rien n'est envoyé. |
| Serveur | Sauvegarde le code actuel dans `~/egregore-backups/` (5 dernières gardées). |
| Serveur | Sauvegarde la base dans `storage/backups/`. |
| Serveur | Met le site en maintenance. |
| Serveur | Copie les nouveaux fichiers et supprime ceux retirés du projet. `.env`, `storage` et `vendor` ne sont jamais touchés. |
| Serveur | Recopie `public/` dans `public_html` (images, sons…). `index.php` et `.htaccess`, adaptés au serveur, ne sont jamais remplacés. |
| Serveur | Lance `composer install`, seulement si `composer.lock` a changé. |
| Serveur | Lance les migrations. |
| Serveur | Reconstruit les caches. |
| Serveur | Remet le site en ligne. |

## Si quelque chose échoue

- **Le message `ÉCHEC` indique l'étape.** Si l'échec survient avant la mise en maintenance, rien n'a changé en ligne.
- **Le site est resté en maintenance :** corrige, puis relance. Ou remets le site en ligne tel quel, en SSH : `cd <dossier du site> && php artisan up`.
- **Revenir au code d'avant :** en SSH, `cd <dossier Laravel> && tar -xzf ~/egregore-backups/code-AAAAMMJJ-HHMMSS.tar.gz`, puis `php artisan optimize:clear`. Pour `public_html`, fais de même avec `web-AAAAMMJJ-HHMMSS.tar.gz`.

Options :

| Option | Effet |
|--------|-------|
| `-SansTests` | Saute les tests. |
| `-SansSauvegardeBase` | Passe outre une sauvegarde de base impossible. |
| `-Oui` | Ne pose aucune question. |

## Sauvegarde hors serveur (Backblaze B2)

Chaque nuit à 2 h, la sauvegarde est aussi envoyée dans un bucket Backblaze B2. Si la sauvegarde ou l'envoi échoue, les admins reçoivent une notification dans l'application.

Réglage, une seule fois :

1. **Créer le bucket** : Buckets › Create a Bucket. Mettez-le en **Private**.
2. **Effacer les vieilles copies** : dans le bucket, Lifecycle Settings › *Use custom lifecycle rules*. Laissez le préfixe vide, mettez *Days till hide* à `30` et *Days till delete* à `1`. Les copies sont alors gardées 30 jours.
3. **Créer la clé** : Application Keys › Add a New Application Key.
   - *Allow access to Bucket(s)* : choisissez **ce bucket seulement** (obligatoire).
   - *Type of Access* : **Write Only**. La clé peut déposer des fichiers mais pas les supprimer : même un pirate qui prendrait le serveur ne pourrait pas effacer les copies.
4. **Mettre la clé sur le serveur** : dans le `.env` du dossier Laravel, ajoutez :
   ```
   B2_KEY_ID=<keyID affiché>
   B2_APPLICATION_KEY=<applicationKey affichée une seule fois>
   ```
   Puis `php artisan config:cache`.
5. **Essayer** : `php artisan app:backup --type=full`. La ligne « Envoyé vers Backblaze B2 » doit apparaître, et le fichier doit être visible dans le bucket.
