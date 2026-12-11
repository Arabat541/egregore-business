<#
  Met à jour le site hébergé sur Hostinger avec la dernière version COMMITÉE du projet.

  Usage (dans le terminal, depuis le dossier du projet) :
    .\deploy\deploy.ps1                      mise à jour normale (tests, puis envoi)
    .\deploy\deploy.ps1 -Verifier            teste seulement la connexion et le serveur
    .\deploy\deploy.ps1 -InstallerCle        une seule fois : plus de mot de passe SSH à taper
    .\deploy\deploy.ps1 -SansTests           saute les tests (déconseillé)
    .\deploy\deploy.ps1 -SansSauvegardeBase  si la sauvegarde de la base échoue sur le serveur
  Ou double-clic sur deploy\mettre-en-ligne.bat
#>
param(
    [switch]$Verifier,
    [switch]$InstallerCle,
    [switch]$SansTests,
    [switch]$SansSauvegardeBase,
    [switch]$Oui   # ne pas demander de confirmation
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

function Stop-Deploy([string]$message) {
    Write-Host ""
    Write-Host "ARRÊT : $message" -ForegroundColor Red
    exit 1
}
function Write-Step([string]$message) {
    Write-Host ""
    Write-Host "==> $message" -ForegroundColor Cyan
}

# ── Configuration ────────────────────────────────────────────────────────────
$configFile = Join-Path $PSScriptRoot 'config.ps1'
if (-not (Test-Path $configFile)) {
    Copy-Item (Join-Path $PSScriptRoot 'config.example.ps1') $configFile
    Stop-Deploy "j'ai créé deploy\config.ps1 : ouvre-le, remplis tes accès Hostinger, puis relance."
}
. $configFile
if (-not (Get-Variable RemotePublic -ErrorAction SilentlyContinue)) { $RemotePublic = '' }
if ($SshUser -eq 'u123456789' -or $RemotePath -like '*mon-domaine.com*') {
    Stop-Deploy "deploy\config.ps1 contient encore les valeurs d'exemple : remplis-le avec tes accès Hostinger."
}
$target  = "$SshUser@$SshHost"
$sshOpts = @('-p', "$SshPort", '-o', 'ServerAliveInterval=30')
$scpOpts = @('-P', "$SshPort")

function Invoke-Remote([string]$command) {
    # Out-Host : sinon PowerShell avale la sortie du serveur dans la valeur de retour.
    & ssh @sshOpts $target $command | Out-Host
    return $LASTEXITCODE
}

# ── Clé SSH (une seule fois) ────────────────────────────────────────────────
if ($InstallerCle) {
    $key = Join-Path $HOME '.ssh\id_ed25519'
    if (-not (Test-Path $key)) {
        Write-Step "Création d'une clé SSH sur ce PC"
        New-Item -ItemType Directory -Force (Split-Path $key) | Out-Null
        & ssh-keygen -t ed25519 -f $key -N '""' -C "egregore-deploy"
        if ($LASTEXITCODE -ne 0) { Stop-Deploy "la création de la clé a échoué." }
    }
    $pub = (Get-Content "$key.pub" -Raw).Trim()
    Write-Step "Installation de la clé sur le serveur (tape ton mot de passe SSH une dernière fois)"
    $code = Invoke-Remote "mkdir -p ~/.ssh && chmod 700 ~/.ssh && touch ~/.ssh/authorized_keys && grep -qxF '$pub' ~/.ssh/authorized_keys || echo '$pub' >> ~/.ssh/authorized_keys; chmod 600 ~/.ssh/authorized_keys"
    if ($code -ne 0) { Stop-Deploy "impossible d'installer la clé sur le serveur." }
    Write-Host "Clé installée : les prochaines mises à jour ne demanderont plus le mot de passe." -ForegroundColor Green
    exit 0
}

# ── Vérification du serveur ─────────────────────────────────────────────────
if ($Verifier) {
    Write-Step "Connexion à $target (port $SshPort)"
    $check = @'
APP="$1"; WEB="$2"; PHP="$3"; COMPOSER="$4"; ok=1
echo "Dossier Laravel : $APP"
if [ -f "$APP/artisan" ] && [ -f "$APP/.env" ]; then echo "  artisan et .env : OK"; else echo "  PROBLÈME : artisan ou .env introuvable"; ok=0; fi
echo "PHP      : $($PHP -v 2>/dev/null | head -1 || true)"
if command -v ${COMPOSER%% *} >/dev/null 2>&1; then echo "Composer : $($COMPOSER --version 2>/dev/null | head -1)"; else echo "Composer : INTROUVABLE (utile seulement si les bibliothèques changent)"; fi
if [ "$ok" = 1 ]; then echo "Laravel  : $(cd "$APP" && $PHP artisan --version 2>&1 | head -1)"; fi
echo "Version mise en ligne par ce script : $(cat "$APP/.deploy-version" 2>/dev/null || echo aucune)"
if [ -n "$WEB" ]; then
    echo; echo "Dossier web : $WEB"
    if [ -f "$WEB/index.php" ]; then
        echo "  index.php charge :"; grep -nE "maintenance\.php|autoload\.php|bootstrap/app\.php" "$WEB/index.php" | sed 's/^/    /'
    else echo "  PROBLÈME : index.php introuvable"; ok=0; fi
    if [ -L "$WEB/storage" ]; then echo "  lien storage -> $(readlink "$WEB/storage")"; else echo "  lien storage : absent (il sera créé)"; fi
fi
if [ -d "$APP/.git" ] && command -v git >/dev/null 2>&1; then
    echo; echo "Copie git sur le serveur : $(cd "$APP" && git log -1 --format='%h %s (%cr)' 2>/dev/null)"
    changed=$(cd "$APP" && git status --short --untracked-files=no 2>/dev/null | head -40)
    extra=$(cd "$APP" && git status --short 2>/dev/null | grep '^??' | head -20)
    if [ -n "$changed" ]; then echo "  Fichiers MODIFIÉS directement sur le serveur (la mise à jour les remplacera) :"; echo "$changed" | sed 's/^/    /'
    else echo "  Aucun fichier du projet modifié directement sur le serveur."; fi
    if [ -n "$extra" ]; then echo "  Fichiers présents seulement sur le serveur (gardés) :"; echo "$extra" | sed 's/^/    /'; fi
fi
[ "$ok" = 1 ]
'@
    $OutputEncoding = New-Object System.Text.UTF8Encoding($false)   # PowerShell 5.1 ajoute quand même un BOM : retiré côté serveur
    $check | & ssh @sshOpts $target "tr -d '\r' | sed '1s/^\xEF\xBB\xBF//' > ~/egregore-check.sh; bash ~/egregore-check.sh '$RemotePath' '$RemotePublic' '$RemotePhp' '$RemoteComposer'; rc=`$?; rm -f ~/egregore-check.sh; exit `$rc"
    if ($LASTEXITCODE -ne 0) { Stop-Deploy "le serveur ne répond pas comme prévu (accès, RemotePath, RemotePublic ou php à vérifier)." }
    Write-Host ""
    Write-Host "Connexion et dossiers OK. Relis les lignes ci-dessus avant la première mise à jour." -ForegroundColor Green
    exit 0
}

# ── Contrôles sur ce PC ─────────────────────────────────────────────────────
Write-Step "Contrôles avant envoi"
$dirty = & git status --porcelain
if ($dirty) {
    Write-Host "Attention : des modifications ne sont pas commitées. Elles ne seront PAS envoyées :" -ForegroundColor Yellow
    $dirty | Select-Object -First 15 | ForEach-Object { Write-Host "   $_" }
    if (-not $Oui -and (Read-Host "Envoyer quand même la dernière version commitée ? (o/N)") -notmatch '^[oO]') {
        Stop-Deploy "rien n'a été envoyé. Commite tes changements puis relance."
    }
}
$version = (& git log -1 --format='%h %s').Trim()
$hash    = (& git rev-parse --short HEAD).Trim()

if (-not $SansTests) {
    Write-Step "Tests (environ 1 minute)"
    & $LocalPhp vendor/bin/phpunit --colors=never | Select-Object -Last 3
    if ($LASTEXITCODE -ne 0) { Stop-Deploy "des tests échouent : rien n'a été envoyé." }
}

Write-Host ""
Write-Host "Version à mettre en ligne : $version"
Write-Host "Serveur                   : ${target}:$RemotePath"
if (-not $Oui -and (Read-Host "Lancer la mise à jour ? (o/N)") -notmatch '^[oO]') {
    Stop-Deploy "mise à jour annulée."
}

# ── Préparation et envoi ────────────────────────────────────────────────────
$tmp = Join-Path $env:TEMP "egregore-deploy-$hash"
New-Item -ItemType Directory -Force $tmp | Out-Null
try {
    Write-Step "Préparation de l'archive"
    $archive = Join-Path $tmp 'egregore-release.tar.gz'
    & git archive --format=tar.gz -o $archive HEAD
    if ($LASTEXITCODE -ne 0) { Stop-Deploy "impossible de créer l'archive." }
    # Script serveur avec fins de ligne Unix (bash refuse les retours Windows).
    $remoteScript = Join-Path $tmp 'egregore-remote-update.sh'
    $content = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'remote-update.sh')) -replace "`r`n", "`n"
    [IO.File]::WriteAllText($remoteScript, $content, (New-Object System.Text.UTF8Encoding($false)))
    Write-Host ("Archive : {0:N1} Mo" -f ((Get-Item $archive).Length / 1MB))

    Write-Step "Envoi vers le serveur"
    & scp @scpOpts $archive $remoteScript "${target}:"
    if ($LASTEXITCODE -ne 0) { Stop-Deploy "l'envoi a échoué : le site n'a pas été modifié." }

    Write-Step "Mise à jour sur le serveur"
    $skip = if ($SansSauvegardeBase) { '1' } else { '0' }
    $code = Invoke-Remote "bash ~/egregore-remote-update.sh '$RemotePath' '$RemotePhp' '$RemoteComposer' '$hash' '$skip' '$RemotePublic'"
    if ($code -ne 0) { Stop-Deploy "la mise à jour sur le serveur a échoué (voir les messages au-dessus)." }
}
finally {
    Remove-Item -Recurse -Force $tmp -ErrorAction SilentlyContinue
}

Write-Host ""
Write-Host "Site à jour avec : $version" -ForegroundColor Green
