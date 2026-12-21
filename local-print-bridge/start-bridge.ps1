$ErrorActionPreference = 'Continue'
$node = Join-Path $env:LOCALAPPDATA 'GiftPickupTrial\runtime\node.exe'
if (-not (Test-Path -LiteralPath $node)) {
    throw 'Node.js runtime was not found in the GiftPickupTrial runtime directory.'
}

$logDirectory = Join-Path $env:LOCALAPPDATA 'GiftPickupTrial'
New-Item -ItemType Directory -Path $logDirectory -Force | Out-Null
$logFile = Join-Path $logDirectory 'local-print-bridge.log'
Set-Location -LiteralPath $PSScriptRoot

while ($true) {
    Add-Content -LiteralPath $logFile -Value "$(Get-Date -Format o) Starting local print bridge."
    try {
        & $node --env-file=.env src/server.mjs *>> $logFile
        $exitCode = $LASTEXITCODE
        Add-Content -LiteralPath $logFile -Value "$(Get-Date -Format o) Bridge exited with code $exitCode; restarting in five seconds."
    } catch {
        Add-Content -LiteralPath $logFile -Value "$(Get-Date -Format o) Bridge launcher error: $($_.Exception.Message)"
    }
    Start-Sleep -Seconds 5
}
