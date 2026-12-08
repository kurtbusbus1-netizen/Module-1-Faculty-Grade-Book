@echo off
setlocal
set "GB_ROOT=%~dp0"
set "GB_SELF=%~f0"

"%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -Command "$raw = [IO.File]::ReadAllText($env:GB_SELF); $m = '###' + 'PS_START###'; $code = ($raw -split $m, 2)[1]; Invoke-Expression $code"
exit /b %ERRORLEVEL%

###PS_START###
$ErrorActionPreference = 'Continue'
$root     = [IO.Path]::GetFullPath($env:GB_ROOT).TrimEnd('\')
$prefix   = $root + '\'
$mysqladm = Join-Path $root 'runtime\mariadb\bin\mysqladmin.exe'

$procs = @(Get-CimInstance Win32_Process | Where-Object {
    ($_.Name -ieq 'php.exe' -or $_.Name -ieq 'mysqld.exe') -and
    $_.ExecutablePath -and
    [IO.Path]::GetFullPath($_.ExecutablePath).StartsWith($prefix, [StringComparison]::OrdinalIgnoreCase)
})

$phpProcs   = @($procs | Where-Object { $_.Name -ieq 'php.exe' })
$mariaProcs = @($procs | Where-Object { $_.Name -ieq 'mysqld.exe' })

foreach ($p in $phpProcs) {
    Write-Host "Stopping portable php.exe (PID $($p.ProcessId))..."
    Stop-Process -Id $p.ProcessId -Force -ErrorAction SilentlyContinue
}

if ($mariaProcs.Count -gt 0) {
    Write-Host "Shutting down portable mysqld.exe cleanly..."
    $targetIds = @($mariaProcs | ForEach-Object { [int]$_.ProcessId })

    if (Test-Path $mysqladm) {
        # Retry briefly in case STOP is called <2s after START while mysqld is finishing startup
        for ($try = 0; $try -lt 20; $try++) {
            $stillBoot = @(Get-Process -Id $targetIds -ErrorAction SilentlyContinue)
            if ($stillBoot.Count -eq 0) { break }

            $pinfo = New-Object System.Diagnostics.ProcessStartInfo
            $pinfo.FileName = $mysqladm
            $pinfo.Arguments = '--no-defaults --protocol=tcp --host=127.0.0.1 --port=3407 --user=root shutdown'
            $pinfo.UseShellExecute = $false
            $pinfo.CreateNoWindow = $true
            $pinfo.RedirectStandardOutput = $true
            $pinfo.RedirectStandardError = $true
            $pr = [System.Diagnostics.Process]::Start($pinfo)
            $null = $pr.StandardOutput.ReadToEnd()
            $sdErr = $pr.StandardError.ReadToEnd()
            $pr.WaitForExit(10000) | Out-Null
            if ($pr.ExitCode -eq 0) { break }
            Start-Sleep -Milliseconds 300
        }
    }

    for ($i = 0; $i -lt 50; $i++) {
        $still = @(Get-Process -Id $targetIds -ErrorAction SilentlyContinue)
        if ($still.Count -eq 0) { break }
        Start-Sleep -Milliseconds 500
    }

    foreach ($m in $mariaProcs) {
        if (Get-Process -Id $m.ProcessId -ErrorAction SilentlyContinue) {
            Write-Host "Fallback force-stopping mysqld.exe (PID $($m.ProcessId))..."
            Stop-Process -Id $m.ProcessId -Force -ErrorAction SilentlyContinue
        }
    }
}

if ($phpProcs.Count -eq 0 -and $mariaProcs.Count -eq 0) {
    Write-Host "No portable Grade Book servers are currently running from this folder."
} else {
    Write-Host "Portable Grade Book servers stopped cleanly."
}
if (-not $env:GB_BATCH) { Start-Sleep -Seconds 2 }
exit 0
