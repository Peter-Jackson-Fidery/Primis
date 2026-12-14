# PRIMIS office attendance agent - one-click setup for the office PC.
# Started by setup-agent.bat (which asks for administrator rights). Safe to run again: it repairs or keeps what is there.
#   1. finds PHP and switches on what the agent needs (curl, openssl) in php.ini
#   2. copies the agent to C:\primis-agent
#   3. creates agent-config.php (asks for the key - paste it, it is not shown)
#   4. checks the PC clock against the server
#   5. runs the agent once (test)
#   6. creates the Windows scheduled task that runs it every minute, also when nobody is logged in
param(
  [string]$Target = 'C:\primis-agent',   # where the agent is installed
  [string]$PhpPath = '',                 # force a php.exe (normally found automatically)
  [switch]$NoTask,                       # test mode: do not create the scheduled task
  [switch]$NoPause,                      # test mode: do not wait for Enter at the end
  [string]$Server = 'https://tasksmis.pwani.go.tz',
  [string]$KeyForTest = '',              # test mode only: the key without the prompt (normally pasted at the prompt)
  [string]$NameForTest = ''
)
$ErrorActionPreference = 'Stop'
$TaskName = 'PRIMIS attendance agent'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$utf8 = New-Object System.Text.UTF8Encoding($false)
function Step($t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }
function Ok($t)   { Write-Host "   OK  $t" -ForegroundColor Green }
function Warn($t) { Write-Host "   !!  $t" -ForegroundColor Yellow }
function Stop-Setup($t) { Write-Host ''; Write-Host "   STOPPED: $t" -ForegroundColor Red; Write-Host ''; if (-not $NoPause) { Read-Host 'Press Enter to close' }; exit 1 }

Write-Host 'PRIMIS office attendance agent - setup' -ForegroundColor White
Write-Host '--------------------------------------'

# ---------- 1. PHP ----------
Step '1. PHP'
$phpExe = $null
if ($PhpPath -and (Test-Path $PhpPath)) { $phpExe = (Resolve-Path $PhpPath).Path }
if (-not $phpExe) { foreach ($p in 'C:\php\php.exe', 'C:\xampp\php\php.exe') { if (Test-Path $p) { $phpExe = $p; break } } }
if (-not $phpExe) { $cmd = Get-Command php.exe -ErrorAction SilentlyContinue; if ($cmd) { $phpExe = $cmd.Source } }
if (-not $phpExe) {
  Write-Host '   PHP is not installed on this PC. Please:'
  Write-Host '     a) open https://windows.php.net/download/'
  Write-Host '     b) download "VS16 x64 Non Thread Safe" (the Zip) of PHP 8.3'
  Write-Host '     c) unzip it so that C:\php\php.exe exists'
  Write-Host '     d) run this setup again'
  Stop-Setup 'PHP not found (looked in C:\php, C:\xampp\php and the PATH).'
}
$phpDir = Split-Path -Parent $phpExe
Ok "PHP found: $phpExe"
$ver = & $phpExe -r 'echo PHP_VERSION;' 2>&1
if ($LASTEXITCODE -ne 0 -or -not $ver) {
  Write-Host '   PHP does not start. This usually means the Microsoft Visual C++ Redistributable is missing.'
  Write-Host '   Install "vc_redist.x64.exe" from https://aka.ms/vs/17/release/vc_redist.x64.exe and run this setup again.'
  Stop-Setup 'php.exe could not run.'
}
Ok "PHP version $ver"

# php.ini: full path to the extensions (a relative "ext" breaks under Task Scheduler) + curl and openssl
$ini = Join-Path $phpDir 'php.ini'
if (-not (Test-Path $ini)) {
  $tpl = Join-Path $phpDir 'php.ini-production'
  if (-not (Test-Path $tpl)) { Stop-Setup "Neither php.ini nor php.ini-production found in $phpDir." }
  Copy-Item $tpl $ini; Ok 'php.ini created from php.ini-production'
}
$latin1 = [Text.Encoding]::GetEncoding(28591)   # byte-for-byte: php.ini keeps exactly its own characters
$text = $latin1.GetString([IO.File]::ReadAllBytes($ini)); $orig = $text
$extDir = (Join-Path $phpDir 'ext')
$lineExt = 'extension_dir = "' + $extDir + '"'
$repl = $lineExt.Replace('$', '$$')   # a .NET replacement string: only $ is special
$cur = [regex]::Match($text, '(?m)^[ \t]*extension_dir[ \t]*=[ \t]*"?([^"\r\n]*)"?')
if ($cur.Success -and ([IO.Path]::GetFullPath($cur.Groups[1].Value.Trim()) -eq [IO.Path]::GetFullPath($extDir) -or $cur.Groups[1].Value.Trim() -eq $extDir)) { }   # already the full path: leave it as it is
elseif ($cur.Success) { $text = [regex]::Replace($text, '(?m)^[ \t]*extension_dir[ \t]*=[^\r\n]*', $repl) }
elseif ($text -match '(?m)^[ \t]*;[ \t]*extension_dir[ \t]*=[ \t]*"ext"[ \t]*\r?$') { $text = [regex]::Replace($text, '(?m)^[ \t]*;[ \t]*extension_dir[ \t]*=[ \t]*"ext"[ \t]*(?=\r?$)', $repl) }
else { $text += "`r`n$lineExt`r`n" }
foreach ($e in 'curl', 'openssl') {
  if ($text -match "(?m)^[ \t]*extension[ \t]*=[ \t]*(php_)?$e(\.dll)?[ \t]*\r?$") { continue }
  if ($text -match "(?m)^[ \t]*;[ \t]*extension[ \t]*=[ \t]*(php_)?$e(\.dll)?[ \t]*\r?$") { $text = [regex]::Replace($text, "(?m)^[ \t]*;[ \t]*(extension[ \t]*=[ \t]*(php_)?$e(\.dll)?)[ \t]*(?=\r?$)", '$1') }
  else { $text += "`r`nextension=$e`r`n" }
}
if ($text -ne $orig) {
  $bak = "$ini.before-primis-agent"; if (-not (Test-Path $bak)) { [IO.File]::WriteAllBytes($bak, $latin1.GetBytes($orig)); Ok "backup of php.ini saved as $bak" }
  [IO.File]::WriteAllBytes($ini, $latin1.GetBytes($text))
} else { Ok 'php.ini already had everything (not changed)' }
Push-Location $env:windir   # test from another folder, as Task Scheduler does
$mods = & $phpExe -m 2>&1
Pop-Location
foreach ($e in 'curl', 'openssl') { if ($mods -notcontains $e) { Stop-Setup "PHP extension '$e' does not load. Check that $extDir\php_$e.dll exists." } }
Ok "php.ini: extensions folder $extDir, curl and openssl switched on"

# ---------- 2. agent files ----------
Step "2. Agent files -> $Target"
$files = 'primis-agent.php', 'zk_client.php', 'agent-config.example.php', 'run-agent.bat', 'README.txt', 'setup-agent.ps1', 'setup-agent.bat'
foreach ($f in 'primis-agent.php', 'zk_client.php', 'run-agent.bat') { if (-not (Test-Path (Join-Path $here $f))) { Stop-Setup "$f is missing next to this setup. Unzip the whole primis-agent folder first." } }
if (-not (Test-Path $Target)) { New-Item -ItemType Directory $Target | Out-Null }
if ((Resolve-Path $here).Path.TrimEnd('\') -ne $Target) {
  foreach ($f in $files) { $s = Join-Path $here $f; if (Test-Path $s) { Copy-Item $s (Join-Path $Target $f) -Force } }
  Ok "files copied to $Target"
} else { Ok "already running from $Target" }
# run-agent.bat with this PC's PHP path, starting in its own folder
$bat = "@echo off`r`nrem PRIMIS office attendance agent: run by Windows Task Scheduler every minute.`r`nrem Change the PHP line if PHP is installed somewhere else.`r`ncd /d `"%~dp0`"`r`nset PHP=$phpExe`r`n`"%PHP%`" `"%~dp0primis-agent.php`"`r`n"
[IO.File]::WriteAllText((Join-Path $Target 'run-agent.bat'), $bat, (New-Object System.Text.ASCIIEncoding))
Ok "run-agent.bat uses $phpExe"

# ---------- 3. settings (agent-config.php) ----------
Step '3. Settings (agent-config.php)'
$cfgFile = Join-Path $Target 'agent-config.php'
$write = $true
if ((Test-Path $cfgFile) -and -not $KeyForTest) {
  $a = Read-Host '   agent-config.php already exists. Keep it? (Y = keep, N = enter the key again)'
  if ($a -notmatch '^[Nn]') { $write = $false; Ok 'kept the existing agent-config.php' }
}
if ($write) {
  if ($KeyForTest) { $agentKey = $KeyForTest.Trim() } else {
    Write-Host '   Paste the agent key from the server (64 letters/numbers). It is not shown while you paste; press Enter.'
    $sec = Read-Host '   Agent key' -AsSecureString
    $agentKey = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec)).Trim()
  }
  if ($agentKey -notmatch '^[A-Za-z0-9]{32,128}$') { Stop-Setup 'That does not look like the agent key (expected 64 letters and numbers, no spaces).' }
  $pcName = $NameForTest; if (-not $pcName -and -not $KeyForTest) { $pcName = Read-Host "   Name for this PC in PRIMIS (Enter = $env:COMPUTERNAME)" }
  if (-not $pcName) { $pcName = $env:COMPUTERNAME }
  $pcName = ($pcName -replace "[^A-Za-z0-9 ._-]", '').Trim(); if (-not $pcName) { $pcName = 'OFFICE-PC' }
  $php_cfg = "<?php`r`n// PRIMIS office attendance agent settings - created by setup-agent. Keep this file private.`r`nreturn [`r`n    'server' => '$Server',`r`n    'key'    => '$agentKey',`r`n    'name'   => '$pcName',`r`n    'full_sync_minutes' => 5,`r`n    'overlap_days'      => 2,`r`n    'verify_ssl'        => true,`r`n];`r`n"
  [IO.File]::WriteAllText($cfgFile, $php_cfg, $utf8)
  $agentKey = $null; $php_cfg = $null
  Ok "agent-config.php created (server $Server, name '$pcName')"
}
$lint = & $phpExe -l $cfgFile 2>&1; if ($LASTEXITCODE -ne 0) { Stop-Setup "agent-config.php has an error: $lint" }

# ---------- 4. clock ----------
Step '4. PC clock'
try {
  [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
  $r = Invoke-WebRequest -Uri "$Server/login" -Method Head -UseBasicParsing -TimeoutSec 20
  $srv = [DateTime]::Parse($r.Headers['Date']).ToUniversalTime(); $diff = [math]::Round(([DateTime]::UtcNow - $srv).TotalSeconds)
  if ([math]::Abs($diff) -gt 120) { Warn "this PC's clock is $diff seconds off. Set it to automatic time (Settings > Time & language), or PRIMIS refuses the agent when it is more than 5 minutes off." }
  else { Ok "clock correct (difference $diff s) and the server is reachable" }
} catch { Warn "could not reach $Server to compare the clock: $($_.Exception.Message). Check this PC's internet connection." }

# ---------- 5. test run ----------
Step '5. Test run of the agent'
Push-Location $env:windir
& (Join-Path $Target 'run-agent.bat')
Pop-Location
$log = Join-Path $Target 'agent.log'
if (Test-Path $log) { Write-Host '   last lines of agent.log:'; Get-Content $log -Tail 8 | ForEach-Object { Write-Host "     $_" } }
Write-Host '   (Errors? See "IF SOMETHING IS WRONG" in README.txt. A device error is normal until the device is added in PRIMIS.)'

# ---------- 6. scheduled task ----------
Step '6. Run it every minute (Windows Task Scheduler)'
if ($NoTask) { Warn 'test mode: scheduled task NOT created' }
else {
  $out = & schtasks.exe /Create /TN $TaskName /TR "`"$Target\run-agent.bat`"" /SC MINUTE /MO 1 /RU SYSTEM /RL HIGHEST /F 2>&1
  if ($LASTEXITCODE -ne 0) { Warn "could not create the task: $out" } else { Ok "task '$TaskName' runs every minute, also after a restart and when nobody is logged in" }
}

Write-Host ''
Write-Host 'Setup finished. In PRIMIS: Attendance > Configuration > Devices should show "Office PC: Online" within a minute.' -ForegroundColor Green
Write-Host ''
if (-not $NoPause) { Read-Host 'Press Enter to close' }
