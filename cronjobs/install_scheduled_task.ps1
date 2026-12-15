<#
  Registers the Toner low-stock checker in Windows Task Scheduler.
  Run ONCE, from an *Administrator* PowerShell:

      Set-ExecutionPolicy -Scope Process Bypass
      .\install_scheduled_task.ps1                       # every 60 minutes
      .\install_scheduled_task.ps1 -EveryMinutes 30      # every 30 minutes

  The task runs as SYSTEM, so it works whether or not anyone is logged in.
  To remove it:  Unregister-ScheduledTask -TaskName "Toner Low-Stock Checker" -Confirm:$false
#>
param(
    [int]$EveryMinutes = 60,
    [string]$TaskName  = 'Toner Low-Stock Checker'
)

$ErrorActionPreference = 'Stop'

$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()
           ).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $isAdmin) { throw 'Please run this script from an Administrator PowerShell.' }

$bat = Join-Path $PSScriptRoot 'run_inventory_checker.bat'
if (-not (Test-Path $bat)) { throw "Not found: $bat" }

$action = New-ScheduledTaskAction -Execute $bat -WorkingDirectory $PSScriptRoot

$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) `
            -RepetitionInterval (New-TimeSpan -Minutes $EveryMinutes) `
            -RepetitionDuration (New-TimeSpan -Days 3650)

$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest

$settings = New-ScheduledTaskSettingsSet `
            -StartWhenAvailable `
            -MultipleInstances IgnoreNew `
            -ExecutionTimeLimit (New-TimeSpan -Minutes 10) `
            -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger `
    -Principal $principal -Settings $settings -Force `
    -Description "Checks toner inventory and emails admins when stock is low (every $EveryMinutes min)." | Out-Null

Write-Host "Task '$TaskName' registered (every $EveryMinutes minutes, runs as SYSTEM)." -ForegroundColor Green
Write-Host 'Running it once now as a test...'
Start-ScheduledTask -TaskName $TaskName
Start-Sleep -Seconds 8
Get-ScheduledTaskInfo -TaskName $TaskName | Select-Object LastRunTime, LastTaskResult | Format-List
Write-Host "LastTaskResult 0 = success. Details: $(Join-Path $PSScriptRoot 'inventory_checker.log')"
