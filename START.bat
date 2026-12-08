@echo off
setlocal
set "GB_ROOT=%~dp0"
set "GB_SELF=%~f0"

set "IS_ZIP="
echo "%GB_ROOT%" | "%SystemRoot%\System32\findstr.exe" /I /C:".zip" >nul 2>&1 && (
    echo "%GB_ROOT%" | "%SystemRoot%\System32\findstr.exe" /I /C:"\Temp\" >nul 2>&1 && set "IS_ZIP=1"
)
if not exist "%GB_ROOT%app\config.php" set "IS_ZIP=1"
if defined IS_ZIP (
    echo.
    echo ============================================================
    echo  Extract the zip first!
    echo  Right-click the .zip archive and click "Extract All...",
    echo  then open the extracted folder and double-click START.bat.
    echo ============================================================
    echo.
    if not defined GB_BATCH pause
    exit /b 1
)

"%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -Command "$raw = [IO.File]::ReadAllText($env:GB_SELF); $m = '###' + 'PS_START###'; $code = ($raw -split $m, 2)[1]; Invoke-Expression $code"
set "RC=%ERRORLEVEL%"
if not "%RC%"=="0" (
    echo.
    echo Could not start Grade Book ^(exit code %RC%^).
    if not defined GB_BATCH pause
    exit /b %RC%
)

if not defined GB_BATCH (
    echo Press any key to close this window ^(Grade Book stays running in the background^)...
    pause >nul
)
exit /b 0

###PS_START###
$ErrorActionPreference = 'Stop'
$root      = [IO.Path]::GetFullPath($env:GB_ROOT).TrimEnd('\')
$prefix    = $root + '\'
$appDir    = Join-Path $root 'app'
$pubDir    = Join-Path $appDir 'public'
$router    = Join-Path $pubDir 'router.php'
$phpExe    = Join-Path $root 'runtime\php\php.exe'
$phpExt    = Join-Path $root 'runtime\php\ext'
$mariaDir  = Join-Path $root 'runtime\mariadb'
$mysqld    = Join-Path $mariaDir 'bin\mysqld.exe'
$mysqladm  = Join-Path $mariaDir 'bin\mysqladmin.exe'
$dataDir   = Join-Path $root 'runtime\data'
$errLog    = Join-Path $dataDir 'mariadb.err'
$outLog    = Join-Path $dataDir 'mariadb.out'

# Clear Mark-of-the-Web on extracted files so Windows Security Warning does not block bundled binaries
Get-ChildItem -LiteralPath $root -Recurse -File -ErrorAction SilentlyContinue | Unblock-File -ErrorAction SilentlyContinue

foreach ($req in @($phpExe, $mysqld, $mysqladm, $router, $dataDir)) {
    if (-not (Test-Path $req)) {
        Write-Host "Missing required runtime file: $req" -ForegroundColor Red
        exit 1
    }
}

$dbPort = 3407

function Test-PortInUse([int]$p) {
    $listeners = [System.Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners()
    foreach ($ep in $listeners) {
        if ($ep.Port -eq $p) { return $true }
    }
    return $false
}

function Test-MysqlAlive([int]$p) {
    $pinfo = New-Object System.Diagnostics.ProcessStartInfo
    $pinfo.FileName = $mysqladm
    $pinfo.Arguments = "--no-defaults --protocol=tcp --host=127.0.0.1 --port=$p --user=root ping"
    $pinfo.UseShellExecute = $false
    $pinfo.CreateNoWindow = $true
    $pinfo.RedirectStandardOutput = $true
    $pinfo.RedirectStandardError = $true
    $pr = [System.Diagnostics.Process]::Start($pinfo)
    $null = $pr.StandardOutput.ReadToEnd()
    $null = $pr.StandardError.ReadToEnd()
    $pr.WaitForExit(3000) | Out-Null
    return ($pr.ExitCode -eq 0)
}

function Start-DetachedHidden([string]$cmdLine, [string]$workDir) {
    $si = New-CimInstance -ClassName Win32_ProcessStartup -Property @{ ShowWindow = [uint16]0 } -ClientOnly
    $res = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{
        CommandLine = $cmdLine
        CurrentDirectory = $workDir
        ProcessStartupInformation = $si
    }
    if ($res.ReturnValue -ne 0) {
        throw "Failed to start detached process (Win32_Process.Create rc=$($res.ReturnValue)): $cmdLine"
    }
    return [int]$res.ProcessId
}

# 1. Start bundled MariaDB on 127.0.0.1:3407 if our own mysqld is not already serving it
$ourMysqld = @(Get-CimInstance Win32_Process -Filter "Name = 'mysqld.exe'" | Where-Object {
    $_.ExecutablePath -and [IO.Path]::GetFullPath($_.ExecutablePath).Equals($mysqld, [StringComparison]::OrdinalIgnoreCase)
})

$dbPid = $null
if ($ourMysqld.Count -gt 0 -and (Test-MysqlAlive $dbPort)) {
    $dbPid = [int]$ourMysqld[0].ProcessId
    Write-Host "Portable MariaDB is already running on 127.0.0.1:$dbPort (PID $dbPid)."
} else {
    if ($ourMysqld.Count -eq 0 -and (Test-PortInUse $dbPort)) {
        Write-Host "Error: Port $dbPort is already used by another program. Close it and try again." -ForegroundColor Red
        exit 1
    }
    Write-Host "Starting portable database on 127.0.0.1:$dbPort..."
    $dbInner = "`"$mysqld`" --no-defaults --console `"--basedir=$mariaDir`" `"--datadir=$dataDir`" --port=$dbPort --bind-address=127.0.0.1 --innodb-data-file-path=ibdata1:12M:autoextend --innodb-log-file-size=5M --innodb-buffer-pool-size=32M --skip-innodb-use-native-aio --skip-innodb-buffer-pool-load-at-startup --innodb-buffer-pool-dump-at-shutdown=0"
    $dbWrapperCmd = "`"$env:SystemRoot\system32\cmd.exe`" /c `"$dbInner > `"$outLog`" 2> `"$errLog`"`""
    $dbWrapperPid = Start-DetachedHidden $dbWrapperCmd $dataDir

    $dbReady = $false
    for ($i = 0; $i -lt 75; $i++) {
        $wrapAlive = Get-Process -Id $dbWrapperPid -ErrorAction SilentlyContinue
        if (-not $wrapAlive -and $i -gt 2) {
            Write-Host "Error: Portable MariaDB stopped unexpectedly." -ForegroundColor Red
            if (Test-Path $errLog) { Get-Content $errLog -Tail 25 }
            exit 1
        }
        if (Test-MysqlAlive $dbPort) {
            $dbReady = $true
            break
        }
        Start-Sleep -Milliseconds 400
    }
    if (-not $dbReady) {
        Write-Host "Error: Portable MariaDB did not accept connections within 30 seconds on 127.0.0.1:$dbPort." -ForegroundColor Red
        Get-CimInstance Win32_Process -Filter "Name = 'mysqld.exe'" | Where-Object {
            $_.ExecutablePath -and [IO.Path]::GetFullPath($_.ExecutablePath).Equals($mysqld, [StringComparison]::OrdinalIgnoreCase)
        } | ForEach-Object { Stop-Process -Id ([int]$_.ProcessId) -Force -ErrorAction SilentlyContinue }
        Stop-Process -Id $dbWrapperPid -Force -ErrorAction SilentlyContinue
        if (Test-Path $errLog) { Get-Content $errLog -Tail 25 }
        exit 1
    }
}

# 2. Reuse our own php.exe if running, else pick first free port from 8092 upward
$webPort = $null
$phpPid = $null
$ourPhp = @(Get-CimInstance Win32_Process -Filter "Name = 'php.exe'" | Where-Object {
    $_.ExecutablePath -and [IO.Path]::GetFullPath($_.ExecutablePath).Equals($phpExe, [StringComparison]::OrdinalIgnoreCase)
})

if ($ourPhp.Count -gt 0) {
    foreach ($p in $ourPhp) {
        if ($p.CommandLine -match '127\.0\.0\.1:(\d+)') {
            $candidate = [int]$matches[1]
            if (Test-PortInUse $candidate) {
                $webPort = $candidate
                $phpPid = [int]$p.ProcessId
                Write-Host "Portable PHP web server is already running on 127.0.0.1:$webPort (PID $phpPid)."
                break
            }
        }
    }
}

if (-not $webPort) {
    for ($cand = 8092; $cand -le 8250; $cand++) {
        if (Test-PortInUse $cand) { continue }
        try {
            $probe = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, $cand)
            $probe.Start()
            $probe.Stop()
            $webPort = $cand
            break
        } catch {
            continue
        }
    }
    if (-not $webPort) {
        Write-Host "Error: Could not find a free port from 8092 to 8250." -ForegroundColor Red
        exit 1
    }

    Write-Host "Starting Grade Book web server on 127.0.0.1:$webPort..."
    $phpCmd = "`"$phpExe`" -n -d `"extension_dir=$phpExt`" -d extension=php_pdo_mysql.dll -d extension=php_mbstring.dll -S 127.0.0.1:$webPort -t `"$pubDir`" `"$router`""
    $phpPid = Start-DetachedHidden $phpCmd $appDir

    $webReady = $false
    for ($j = 0; $j -lt 35; $j++) {
        $alivePhp = Get-Process -Id $phpPid -ErrorAction SilentlyContinue
        if (-not $alivePhp) {
            Write-Host "Error: Portable PHP server stopped unexpectedly (PID $phpPid)." -ForegroundColor Red
            exit 1
        }
        try {
            $resp = Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:$webPort/login" -TimeoutSec 2
            if ($resp.StatusCode -eq 200) { $webReady = $true; break }
        } catch {
            Start-Sleep -Milliseconds 300
        }
    }
    if (-not $webReady) {
        Write-Host "Error: Grade Book web server failed to answer on http://127.0.0.1:$webPort/login." -ForegroundColor Red
        Stop-Process -Id $phpPid -Force -ErrorAction SilentlyContinue
        exit 1
    }
}

$url = "http://127.0.0.1:$webPort/login"
Write-Host ""
Write-Host "============================================================"
Write-Host " Module 1 - Faculty Grade Book is ready!"
Write-Host " URL : $url"
Write-Host "------------------------------------------------------------"
Write-Host " Demo logins:"
Write-Host "   Registrar (Admin) : registrar@demo.edu  / Admin@12345"
Write-Host "   Faculty           : prof.cruz@demo.edu  / Faculty@12345"
Write-Host "   Student           : 2026-00001          / Student@12345"
Write-Host "------------------------------------------------------------"
Write-Host " Double-click STOP.bat when finished to shut down servers."
Write-Host "============================================================"
Write-Host ""

if (-not $env:GB_NO_BROWSER) { Start-Process $url }
exit 0
