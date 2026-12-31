#Requires -Version 5.1
#Requires -RunAsAdministrator

[CmdletBinding(SupportsShouldProcess)]
param(
    [Parameter(Mandatory)]
    [string]$PhpExe,

    [string]$RutaPalWeb = (Split-Path -Parent $PSScriptRoot),

    [string]$PhpIni,

    [ValidateNotNullOrEmpty()]
    [string]$NombreTarea = 'PalWeb-Sync-LAN'
)

$ErrorActionPreference = 'Stop'

$php = (Resolve-Path -LiteralPath $PhpExe).ProviderPath
$carpeta = (Resolve-Path -LiteralPath $RutaPalWeb).ProviderPath
$job = Join-Path $carpeta 'pos_sync_job.php'
if (-not (Test-Path -LiteralPath $php -PathType Leaf) -or [IO.Path]::GetFileName($php) -ine 'php.exe') {
    throw 'PhpExe debe apuntar a php.exe de la instalacion de PalWeb.'
}
if (-not (Test-Path -LiteralPath $job -PathType Leaf)) {
    throw 'No se encontro pos_sync_job.php en RutaPalWeb.'
}

$opcionesPhp = @()
$argumentos = '"{0}" --programado' -f $job
if ($PhpIni) {
    $ini = (Resolve-Path -LiteralPath $PhpIni).ProviderPath
    if (-not (Test-Path -LiteralPath $ini -PathType Leaf)) {
        throw 'PhpIni debe apuntar al archivo php.ini de PalWeb.'
    }
    $opcionesPhp = @('-c', $ini)
    $argumentos = '-c "{0}" {1}' -f $ini, $argumentos
}

$modulos = & $php @opcionesPhp -m
if ($LASTEXITCODE -ne 0) {
    throw 'No se pudo ejecutar PHP CLI. Revisa PhpExe y PhpIni.'
}
$faltantes = @(@('pdo_mysql', 'openssl', 'mbstring') | Where-Object { $_ -notin $modulos })
if ($faltantes.Count -gt 0) {
    throw ('Activa estas extensiones en el PHP de la tarea: ' + ($faltantes -join ', '))
}

$accion = New-ScheduledTaskAction -Execute $php -Argument $argumentos -WorkingDirectory $carpeta
$inicio = (Get-Date).AddMinutes(1)
$repeticion = New-ScheduledTaskTrigger -Once -At $inicio -RepetitionInterval (New-TimeSpan -Minutes 1)
$cuenta = New-ScheduledTaskPrincipal -UserId 'S-1-5-19' -LogonType ServiceAccount -RunLevel Limited
$ajustes = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 20)

if ($PSCmdlet.ShouldProcess($NombreTarea, 'Registrar la tarea de sincronizacion de PalWeb')) {
    Register-ScheduledTask -TaskName $NombreTarea -Action $accion -Trigger $repeticion -Principal $cuenta `
        -Settings $ajustes -Description 'Comprueba la cola LAN y ejecuta el ciclo con pos_sync_job.php.' -Force | Out-Null
    Write-Output "Tarea registrada: $NombreTarea"
    Get-ScheduledTaskInfo -TaskName $NombreTarea
}
