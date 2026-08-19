<#
.SYNOPSIS
    Idempotently provisions the medlink_test MySQL database and its dedicated
    user inside the project's Docker MySQL service, without ever touching the
    runtime `medlink` database.

.DESCRIPTION
    The PHPUnit suite (backend/phpunit.xml) expects a database named exactly
    `medlink_test`, owned by a user of the same name. Nothing in
    docker-compose.yaml provisions this automatically — it has only ever
    existed because someone created it by hand once, which is why it doesn't
    survive a fresh clone or a volume reset. This script makes that step
    reproducible and safe to re-run at any time.

.NOTES
    - The target database name is a hardcoded constant, not a parameter —
      this script can never be pointed at `medlink` by a bad argument.
    - Uses the MySQL root credentials already committed in docker-compose.yaml
      (MYSQL_ROOT_PASSWORD: root) and the test user/password already declared
      in backend/phpunit.xml (medlink_test / medlink_test). No new secrets
      are introduced; override via environment variables if your local setup
      differs.
    - Never prints a resolved password.
    - Never runs migrate:fresh, drops any database, or touches `medlink`.

.EXAMPLE
    pwsh scripts/provision-test-database.ps1
#>

[CmdletBinding()]
param(
    [string]$RootPassword = $(if ($env:MEDLINK_MYSQL_ROOT_PASSWORD) { $env:MEDLINK_MYSQL_ROOT_PASSWORD } else { 'root' }),
    [string]$TestDbPassword = $(if ($env:MEDLINK_TEST_DB_PASSWORD) { $env:MEDLINK_TEST_DB_PASSWORD } else { 'medlink_test' })
)

$ErrorActionPreference = 'Stop'

# Hardcoded on purpose: this script provisions exactly one database and
# refuses to be parameterised into targeting anything else.
$TestDatabase = 'medlink_test'
$TestUser = 'medlink_test'
$MysqlService = 'mysql'

$RepoRoot = Split-Path -Parent $PSScriptRoot
$EnvFile = Join-Path $RepoRoot 'backend\.env'
$PhpUnitFile = Join-Path $RepoRoot 'backend\phpunit.xml'

function Write-Step {
    param([string]$Message)
    Write-Host "==> $Message" -ForegroundColor Cyan
}

Write-Step "Target database is hardcoded to '$TestDatabase' — no override accepted."

Write-Step 'Ensuring Docker services are running (safe no-op if already up)...'
docker compose up -d
if ($LASTEXITCODE -ne 0) {
    throw 'docker compose up -d failed.'
}

Write-Step 'Waiting for MySQL to accept connections...'
# Note: deliberately not redirecting stderr here. In Windows PowerShell 5.1,
# redirecting a native command's stderr (e.g. `2>$null`) wraps each line in a
# NativeCommandError and corrupts $LASTEXITCODE even on success — mysqladmin's
# harmless "using a password on the command line" warning would otherwise
# make this loop always report failure. $LASTEXITCODE is reliable as long as
# stderr is left alone.
$ready = $false
for ($i = 0; $i -lt 30; $i++) {
    docker compose exec -T $MysqlService mysqladmin ping -uroot "-p$RootPassword" --silent | Out-Null
    if ($LASTEXITCODE -eq 0) {
        $ready = $true
        break
    }
    Start-Sleep -Seconds 2
}
if (-not $ready) {
    throw 'MySQL did not become ready in time.'
}

Write-Step "Creating '$TestDatabase' and its dedicated user if they do not already exist..."
$sql = @"
CREATE DATABASE IF NOT EXISTS ``$TestDatabase``;
CREATE USER IF NOT EXISTS '$TestUser'@'%' IDENTIFIED BY '$TestDbPassword';
GRANT ALL PRIVILEGES ON ``$TestDatabase``.* TO '$TestUser'@'%';
FLUSH PRIVILEGES;
"@
$sql | docker compose exec -T $MysqlService mysql -uroot "-p$RootPassword"
if ($LASTEXITCODE -ne 0) {
    throw 'Provisioning SQL failed — see MySQL output above.'
}

Write-Step 'Verifying isolation between runtime and test databases...'

$runtimeDb = $null
if (Test-Path $EnvFile) {
    $line = Get-Content $EnvFile | Where-Object { $_ -match '^DB_DATABASE=' } | Select-Object -First 1
    if ($line) { $runtimeDb = ($line -split '=', 2)[1].Trim() }
}

$configuredTestDb = $null
if (Test-Path $PhpUnitFile) {
    [xml]$xml = Get-Content $PhpUnitFile -Raw
    $node = $xml.phpunit.php.env | Where-Object { $_.name -eq 'DB_DATABASE' }
    if ($node) { $configuredTestDb = $node.value }
}

Write-Host "Runtime database    (backend/.env):        $runtimeDb"
Write-Host "Test database       (backend/phpunit.xml): $configuredTestDb"

if ($runtimeDb -eq 'medlink' -and $configuredTestDb -eq $TestDatabase -and $runtimeDb -ne $configuredTestDb) {
    Write-Host ''
    Write-Host 'medlink_test is provisioned and isolated from medlink. medlink was not modified.' -ForegroundColor Green
} else {
    Write-Warning 'Could not fully confirm isolation from the config files above — verify manually before trusting test runs.'
}

Write-Host 'Done. No passwords were printed by this script.'
