[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidateRange(1,2147483647)][int]$Sequence,
    [Parameter(Mandatory)][ValidatePattern('^[A-Za-z0-9_.-]{1,100}$')][string]$ButtonId,
    [Parameter(Mandatory)][ValidatePattern('^[a-z0-9-]{1,48}$')][string]$FontSlug,
    [Parameter(Mandatory)][string]$BlockRunner,
    [string]$Node = 'node'
)
$ErrorActionPreference = 'Stop'
$OutputEncoding = [Text.UTF8Encoding]::new($false)
$php = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'gutenberg-second-opinion.php'))
$body = $php.Substring(5)
$header = '<?php $sequence=' + $Sequence + '; $buttonId=''' + $ButtonId + '''; $fontSlug=''' + $FontSlug + ''';'
Push-Location (Join-Path $PSScriptRoot '..')
try {
    $packet = ($header + $body) | docker compose exec -T wordpress php
    if ($LASTEXITCODE -ne 0 -or !$packet) { throw 'Local archive export failed.' }
    $probe = $packet | & $Node (Join-Path $PSScriptRoot 'gutenberg-second-opinion.mjs') $BlockRunner '-' $ButtonId $FontSlug
    if ($LASTEXITCODE -ne 0 -or !$probe) { throw 'Block Runner probe failed.' }
    $b64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes(($probe -join "`n")))
    ($header + ' $probeB64=''' + $b64 + ''';' + $body) | docker compose exec -T wordpress php
    if ($LASTEXITCODE -ne 0) { throw 'Local renderer could not verify the diagnostic.' }
} finally {
    Pop-Location
}
