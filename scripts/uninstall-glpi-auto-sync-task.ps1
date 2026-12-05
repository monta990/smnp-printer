$ErrorActionPreference = 'Stop'
$TaskNames = @('SMNP Printer - GLPI Auto Sync', 'Printer IP Manager - GLPI Auto Sync')
foreach ($TaskName in $TaskNames) {
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction SilentlyContinue
    Write-Host "Tarea '$TaskName' eliminada (si existía)."
}
