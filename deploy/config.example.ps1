# Copie ce fichier en "config.ps1" (même dossier) et remplis-le.
# config.ps1 n'est pas envoyé sur GitHub (il est dans .gitignore).
#
# Où trouver ces informations : hPanel Hostinger > Avancé > Accès SSH.

$SshHost = '123.45.67.89'          # « IP » affichée dans hPanel
$SshPort = 65002                   # « Port » (65002 chez Hostinger)
$SshUser = 'u123456789'            # « Nom d'utilisateur »

# Dossier du site sur le serveur : celui qui contient artisan et .env.
# Pour le trouver : connecte-toi en SSH, va dans le dossier, tape  pwd
$RemotePath = '/home/u123456789/domains/mon-domaine.com/app_laravel'

# Dossier web, si le contenu de public/ a été mis à part (cas courant chez Hostinger :
# Laravel dans app_laravel, et public/ copié dans public_html). Laisse '' sinon.
# index.php et .htaccess de ce dossier ne sont jamais remplacés.
$RemotePublic = '/home/u123456789/domains/mon-domaine.com/public_html'

# Commandes sur le serveur. Si « php -v » en SSH n'affiche pas PHP 8.2 ou plus,
# mets le chemin complet, par exemple '/opt/alt/php83/usr/bin/php'.
$RemotePhp      = 'php'
$RemoteComposer = 'composer'

# PHP de ce PC (pour lancer les tests avant l'envoi).
$LocalPhp = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
