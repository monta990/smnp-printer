param(
    [Parameter(Mandatory = $false)]
    [string]$PhpPath = ''
)

# Run from an elevated PowerShell session. The task runs as SYSTEM, every minute;
# the PHP worker applies the interval configured in the web UI (default 60 min).
$ErrorActionPreference = 'Stop'
$ProjectRoot = Split-Path -Parent $PSScriptRoot
if ([string]::IsNullOrWhiteSpace($PhpPath)) {
    $PhpCommand = Get-Command php.exe -ErrorAction SilentlyContinue
    if ($null -ne $PhpCommand) { $PhpPath = $PhpCommand.Source }
}
if ([string]::IsNullOrWhiteSpace($PhpPath) -or -not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) {
    throw 'No se encontró php.exe. Vuelve a ejecutar el script con -PhpPath "C:\\PHP\\php.exe".'
}
$PhpPath = (Resolve-Path -LiteralPath $PhpPath).Path
$Worker = Join-Path $ProjectRoot 'bin\glpi-auto-sync.php'
if (-not (Test-Path -LiteralPath $Worker)) { throw "No se encontró el ejecutor: $Worker" }

# Windows PowerShell 5.1 can turn any stderr text from a native executable
# into a terminating NativeCommandError when ErrorActionPreference is Stop.
# PHP's SNMP/Net-SNMP startup may write a harmless MIB search-path diagnostic
# to stderr, so capture it without aborting and trust the process exit code.
$PreviousErrorActionPreference = $ErrorActionPreference
try {
    $ErrorActionPreference = 'Continue'
    $ModuleOutput = @(& $PhpPath -m 2>&1)
    $PhpExitCode = $LASTEXITCODE
}
finally {
    $ErrorActionPreference = $PreviousErrorActionPreference
}
$ModuleDetails = ($ModuleOutput | ForEach-Object { [string]$_ }) -join [Environment]::NewLine
if ($null -eq $PhpExitCode -or $PhpExitCode -ne 0) {
    throw "No se pudo ejecutar PHP CLI (código $PhpExitCode): $ModuleDetails"
}
$Modules = @($ModuleOutput | ForEach-Object {
    $Line = ([string]$_).Trim()
    if ($Line -and $Line -notmatch '^MIB search path:') { $Line.ToLowerInvariant() }
})
$RequiredModules = @('pdo_sqlite', 'snmp', 'curl', 'mbstring')
$MissingModules = @($RequiredModules | Where-Object { $_ -notin $Modules })
if ($MissingModules.Count -gt 0) {
    throw ('Al PHP CLI le faltan extensiones requeridas: ' + ($MissingModules -join ', ') + '. Configura el php.ini de CLI antes de instalar la tarea.')
}

$LegacyTaskName = 'Printer IP Manager - GLPI Auto Sync'
$TaskName = 'SMNP Printer - GLPI Auto Sync'
Unregister-ScheduledTask -TaskName $LegacyTaskName -Confirm:$false -ErrorAction SilentlyContinue
$Action = New-ScheduledTaskAction -Execute $PhpPath -Argument ('-f "' + $Worker + '"') -WorkingDirectory $ProjectRoot
$Trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Days 3650)
$Principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$Settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 2) -MultipleInstances IgnoreNew
Register-ScheduledTask -TaskName $TaskName -Action $Action -Trigger $Trigger -Principal $Principal -Settings $Settings -Description 'Ejecuta el worker CLI de SMNP Printer. La frecuencia efectiva se controla desde la interfaz web.' -Force | Out-Null
Write-Host "Tarea '$TaskName' instalada. PHP CLI: $PhpPath"
Write-Host 'El worker se dispara cada minuto; la sincronización efectiva respeta el intervalo configurado en la aplicación.'
