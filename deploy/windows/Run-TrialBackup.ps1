param(
    [string]$Backend = 'D:\wwwroot\gift-pickup-trial\backend',
    [string]$MysqlBin = 'D:\BtSoft\mysql\MySQL8.0\bin',
    [string]$BackupDirectory = 'D:\BtSoft\backup\gift-pickup-trial'
)

$ErrorActionPreference = 'Stop'
$settings = @{}
foreach ($line in [IO.File]::ReadAllLines((Join-Path $Backend '.env'))) {
    if ($line -match '^(DB_[A-Z_]+)=(.*)$') { $settings[$Matches[1]] = $Matches[2].Trim('"') }
}
if ($settings['DB_DATABASE'] -ne 'gift_pickup_dev' -or $settings['DB_PORT'] -ne '3307') {
    throw 'Backup only supports the isolated trial database on port 3307.'
}
New-Item -ItemType Directory -Path $BackupDirectory -Force | Out-Null
$acl = [Security.AccessControl.DirectorySecurity]::new()
$acl.SetAccessRuleProtection($true, $false)
foreach ($sid in @('S-1-5-18', 'S-1-5-32-544')) {
    $rule = [Security.AccessControl.FileSystemAccessRule]::new(
        [Security.Principal.SecurityIdentifier]::new($sid), 'FullControl',
        'ContainerInherit,ObjectInherit', 'None', 'Allow')
    $acl.AddAccessRule($rule)
}
Set-Acl -LiteralPath $BackupDirectory -AclObject $acl
$clientFile = Join-Path $BackupDirectory ('client-' + [Guid]::NewGuid().ToString('N') + '.ini')
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss-fff'
$partial = Join-Path $BackupDirectory ($stamp + '.partial')
$final = Join-Path $BackupDirectory ($stamp + '.sql')
$client = "[client]`r`nhost=127.0.0.1`r`nport=3307`r`nuser=$($settings['DB_USERNAME'])`r`npassword=$($settings['DB_PASSWORD'])`r`n"
try {
    [IO.File]::WriteAllText($clientFile, $client, [Text.UTF8Encoding]::new($false))
    & (Join-Path $MysqlBin 'mysqldump.exe') "--defaults-extra-file=$clientFile" `
        --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-lock-tables `
        --default-character-set=utf8mb4 "--result-file=$partial" $settings['DB_DATABASE']
    if ($LASTEXITCODE -ne 0) { throw "Trial backup failed with exit code $LASTEXITCODE." }
    if ((Get-Item -LiteralPath $partial).Length -eq 0) { throw 'Trial backup is empty.' }
    Move-Item -LiteralPath $partial -Destination $final
    $digest = (Get-FileHash -LiteralPath $final -Algorithm SHA256).Hash
    [IO.File]::WriteAllText($final + '.sha256', $digest + "`r`n", [Text.Encoding]::ASCII)
    Write-Output ('Trial database backup created: ' + [IO.Path]::GetFileName($final))
} finally {
    if (Test-Path -LiteralPath $clientFile) { Remove-Item -LiteralPath $clientFile }
    if (Test-Path -LiteralPath $partial) { Remove-Item -LiteralPath $partial }
}
