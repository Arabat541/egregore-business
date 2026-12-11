#!/usr/bin/env bash
# Exécuté SUR LE SERVEUR Hostinger par deploy.ps1 — ne pas lancer à la main.
# Arguments : dossier Laravel, commande php, commande composer, version, 1 = sans sauvegarde de la base,
#             dossier web séparé (ex. public_html) ou vide si le site est servi depuis public/
set -euo pipefail

APP="$1"
PHP="${2:-php}"
COMPOSER="${3:-composer}"
VERSION="${4:-?}"
SKIP_DB_BACKUP="${5:-0}"
WEB="${6:-}"

ARCHIVE="$HOME/egregore-release.tar.gz"
BACKUPS="$HOME/egregore-backups"
STAMP="$(date +%Y%m%d-%H%M%S)"
IN_MAINTENANCE=0
export LC_ALL=C

step() { echo; echo "==> $*"; }
fail() {
    echo
    echo "ÉCHEC : $*"
    if [ "$IN_MAINTENANCE" = 1 ]; then
        echo "Le site est resté en maintenance. Corrige le problème puis relance la mise à jour,"
        echo "ou remets-le en ligne tel quel :  cd \"$APP\" && $PHP artisan up"
    fi
    exit 1
}
trap 'fail "la commande de la ligne $LINENO a échoué (voir le message juste au-dessus)."' ERR

[ -f "$ARCHIVE" ] || fail "archive introuvable : $ARCHIVE"
[ -f "$APP/artisan" ] || fail "pas de site Laravel dans $APP (vérifie RemotePath dans deploy/config.ps1)"
[ -f "$APP/.env" ] || fail "fichier .env absent dans $APP"
if [ -n "$WEB" ]; then
    [ -f "$WEB/index.php" ] || fail "pas d'index.php dans $WEB (vérifie RemotePublic dans deploy/config.ps1)"
fi
cd "$APP"

step "Sauvegarde du code actuel ($BACKUPS/code-$STAMP.tar.gz)"
mkdir -p "$BACKUPS"
tar -czf "$BACKUPS/code-$STAMP.tar.gz" --exclude=./vendor --exclude=./storage --exclude=./node_modules --exclude=./.git .
if [ -n "$WEB" ]; then
    tar -czf "$BACKUPS/web-$STAMP.tar.gz" -C "$WEB" --exclude=./storage --exclude=./.trash .
fi
# On garde les 5 dernières de chaque.
ls -1t "$BACKUPS"/code-*.tar.gz | tail -n +6 | xargs -r rm -f
ls -1t "$BACKUPS"/web-*.tar.gz 2>/dev/null | tail -n +6 | xargs -r rm -f

if [ "$SKIP_DB_BACKUP" = 1 ]; then
    step "Sauvegarde de la base : SAUTÉE (option -SansSauvegardeBase)"
else
    step "Sauvegarde de la base de données"
    # mysqldump lancé directement : sur Hostinger, exec() est désactivé dans PHP, donc
    # la commande app:backup de l'application ne peut pas l'appeler.
    env_val() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
    if [ "$(env_val DB_CONNECTION)" = "mysql" ]; then
        DB_FILE="$BACKUPS/db-$STAMP.sql.gz"
        CNF="$(mktemp)"
        chmod 600 "$CNF"
        printf '[client]\nhost="%s"\nport="%s"\nuser="%s"\npassword="%s"\n' \
            "$(env_val DB_HOST)" "$(env_val DB_PORT)" "$(env_val DB_USERNAME)" "$(env_val DB_PASSWORD)" > "$CNF"
        if mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$(env_val DB_DATABASE)" | gzip > "$DB_FILE" \
            && gzip -t "$DB_FILE" && [ "$(gzip -dc "$DB_FILE" | head -c 1000 | wc -c)" -gt 100 ]; then
            rm -f "$CNF"
            echo "  $DB_FILE ($(du -h "$DB_FILE" | cut -f1))"
            ls -1t "$BACKUPS"/db-*.sql.gz | tail -n +11 | xargs -r rm -f   # on garde les 10 dernières
        else
            rm -f "$CNF" "$DB_FILE"
            fail "la sauvegarde de la base a échoué : rien n'a été modifié. Relance avec -SansSauvegardeBase pour passer outre."
        fi
    else
        "$PHP" artisan app:backup --type=database \
            || fail "la sauvegarde de la base a échoué : rien n'a été modifié. Relance avec -SansSauvegardeBase pour passer outre."
    fi
fi

step "Mise en maintenance"
"$PHP" artisan down --retry=30 || true
IN_MAINTENANCE=1

step "Copie des nouveaux fichiers"
OLD_LOCK="$(sha1sum composer.lock 2>/dev/null | cut -d' ' -f1 || true)"
tar -tzf "$ARCHIVE" | grep -v '/$' | sort > "$HOME/egregore-manifest.new"
tar -xzf "$ARCHIVE" -C "$APP"

# Fichiers retirés du projet depuis la dernière mise à jour : on les supprime aussi en ligne.
# (Jamais .env, storage, vendor ni les fichiers envoyés par les utilisateurs.)
if [ -f .deploy-manifest ]; then
    comm -23 .deploy-manifest "$HOME/egregore-manifest.new" | while IFS= read -r f; do
        case "$f" in
            .env|storage/*|vendor/*|public/storage*) continue ;;
        esac
        if [ -f "$f" ]; then
            rm -f -- "$f"
            echo "  supprimé : $f"
        fi
        # Même fichier dans le dossier web séparé (sauf index.php et .htaccess, propres au serveur).
        case "$f" in
            public/index.php|public/.htaccess) ;;
            public/*)
                if [ -n "$WEB" ] && [ -f "$WEB/${f#public/}" ]; then
                    rm -f -- "$WEB/${f#public/}"
                    echo "  supprimé : $WEB/${f#public/}"
                fi
                ;;
        esac
    done
fi
mv "$HOME/egregore-manifest.new" .deploy-manifest

# Dossier web séparé : on y recopie public/ (images, sons, robots.txt…), sauf index.php et
# .htaccess, adaptés à ce serveur, et le lien storage.
if [ -n "$WEB" ]; then
    step "Copie de public/ vers $WEB"
    (cd public && tar -cf - --exclude=./index.php --exclude=./.htaccess --exclude=./storage .) | (cd "$WEB" && tar -xf -)
fi

NEW_LOCK="$(sha1sum composer.lock | cut -d' ' -f1)"
if [ ! -f vendor/autoload.php ] || [ "$OLD_LOCK" != "$NEW_LOCK" ]; then
    step "Mise à jour des bibliothèques (composer install)"
    $COMPOSER install --no-dev --optimize-autoloader --no-interaction --no-progress
elif command -v ${COMPOSER%% *} >/dev/null 2>&1; then
    step "Bibliothèques inchangées : simple mise à jour du chargement des classes"
    $COMPOSER dump-autoload --optimize --no-dev --no-interaction
else
    step "Bibliothèques inchangées (composer introuvable, étape sautée)"
fi

step "Base de données (migrations)"
"$PHP" artisan migrate --force

step "Caches"
"$PHP" artisan optimize:clear
"$PHP" artisan config:cache
"$PHP" artisan route:cache
"$PHP" artisan view:cache
if [ -n "$WEB" ]; then
    if [ ! -e "$WEB/storage" ]; then
        ln -s "$APP/storage/app/public" "$WEB/storage" && echo "  lien $WEB/storage créé"
    fi
elif [ ! -e public/storage ]; then
    "$PHP" artisan storage:link || echo "  (lien public/storage non créé : les images envoyées pourraient ne pas s'afficher)"
fi

step "Remise en ligne"
"$PHP" artisan up
IN_MAINTENANCE=0
echo "$VERSION" > .deploy-version

rm -f "$ARCHIVE" "$0"
echo
echo "Mise à jour terminée : $VERSION"
