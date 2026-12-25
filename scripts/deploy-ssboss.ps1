# Uploads changed site files to ssboss.shop.
# Never uploads .env, uploads, vendor, storage, or service-account files.
param(
    [string[]]$Paths,
    [string]$ListFile
)

$ErrorActionPreference = "Stop"
$Root = Split-Path -Parent $PSScriptRoot
$Local = Join-Path $Root "server_code"
$Remote = "/var/www/ssboss_shop_usr/data/www/ssboss.shop"
$HostName = "ssboss"

if ($ListFile) {
    $Paths = Get-Content -Path $ListFile | Where-Object { $_.Trim() -ne "" }
}

if (-not $Paths -or $Paths.Count -eq 0) {
    throw "Pass the site-relative files to upload, for example: -ListFile files.txt"
}

$blocked = @(".env", "service-account.json", "config/firebase-adminsdk.json")
$normalizedPaths = @()
foreach ($path in $Paths) {
    $normalized = $path.Replace("\", "/").Trim()
    if ($blocked -contains $normalized -or $normalized.StartsWith("uploads/") -or $normalized.StartsWith("vendor/") -or $normalized.StartsWith("storage/")) {
        throw "Refusing to upload $normalized"
    }
    $full = Join-Path $Local ($normalized.Replace("/", "\"))
    if (-not (Test-Path $full)) {
        throw "Missing local file $normalized"
    }
    $normalizedPaths += $normalized
}

$stamp = Get-Date -Format "yyyyMMdd-HHmmss"
$stage = Join-Path $env:TEMP "ssboss-deploy-$stamp"
New-Item -ItemType Directory -Path $stage | Out-Null
$listPath = Join-Path $stage "files.txt"
$utf8 = New-Object System.Text.UTF8Encoding $false
[System.IO.File]::WriteAllLines($listPath, $normalizedPaths, $utf8)

$tar = Join-Path $stage "payload.tar"
Push-Location $Local
try {
    & tar -cf $tar -T $listPath
    if ($LASTEXITCODE -ne 0) { throw "tar failed" }
}
finally {
    Pop-Location
}

$listed = & tar -tf $tar
if ($listed.Count -ne $normalizedPaths.Count) {
    throw "Archive contains $($listed.Count) files, expected $($normalizedPaths.Count)"
}

scp -o BatchMode=yes $tar "${HostName}:/tmp/ssboss-deploy-$stamp.tar"
if ($LASTEXITCODE -ne 0) { throw "scp failed" }

$remoteScript = @"
set -e
STAMP=$stamp
SITE=$Remote
BACKUP=/root/ssboss-backups/`$STAMP
mkdir -p "`$BACKUP"
tar -tf /tmp/ssboss-deploy-`$STAMP.tar > /tmp/ssboss-deploy-`$STAMP.list
while IFS= read -r file; do
  if [ -f "`$SITE/`$file" ]; then
    mkdir -p "`$BACKUP/`$(dirname "`$file")"
    cp -a "`$SITE/`$file" "`$BACKUP/`$file"
  fi
done < /tmp/ssboss-deploy-`$STAMP.list
tar -xf /tmp/ssboss-deploy-`$STAMP.tar -C "`$SITE"
while IFS= read -r file; do
  chown ssboss_shop_usr:ssboss_shop_usr "`$SITE/`$file"
  chmod 644 "`$SITE/`$file"
done < /tmp/ssboss-deploy-`$STAMP.list
cd "`$SITE"
php artisan optimize:clear
systemctl reload php8.3-fpm
rm -f /tmp/ssboss-deploy-`$STAMP.tar /tmp/ssboss-deploy-`$STAMP.list
echo DEPLOYED `$STAMP
echo BACKUP `$BACKUP
"@

$remotePath = Join-Path $stage "remote.sh"
[System.IO.File]::WriteAllText($remotePath, $remoteScript.Replace("`r`n", "`n"), $utf8)
scp -o BatchMode=yes $remotePath "${HostName}:/tmp/ssboss-deploy-$stamp.sh"
if ($LASTEXITCODE -ne 0) { throw "scp of remote script failed" }
ssh -o BatchMode=yes $HostName "bash /tmp/ssboss-deploy-$stamp.sh; status=`$?; rm -f /tmp/ssboss-deploy-$stamp.sh; exit `$status"
if ($LASTEXITCODE -ne 0) { throw "remote deploy failed" }
