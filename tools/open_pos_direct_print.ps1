# ============================================================
#  V215 — Restaurant POS with DIRECT PRINT (no Ctrl+P window).
#  Opens Edge (or Chrome) with --kiosk-printing in its own profile:
#  every print from the POS goes straight to the WINDOWS DEFAULT
#  printer, with no print dialog. Restaurant only.
#  The software must already be running (START_OFFLINE.bat).
# ============================================================
$ErrorActionPreference = 'SilentlyContinue'
function Say($t, $c = 'Gray') { Write-Host $t -ForegroundColor $c }

# 1) find the running software (port 8080 - 8119)
$base = $null
foreach ($p in 8080..8119) {
  try {
    $r = Invoke-WebRequest -Uri "http://localhost:$p/login.html" -UseBasicParsing -TimeoutSec 1
    if ($r.StatusCode -eq 200) { $base = "http://localhost:$p"; break }
  } catch { }
}
if (-not $base) {
  Say 'The software is not running. Start it first with START_OFFLINE.bat, then run this again.' 'Yellow'
  Read-Host 'Press Enter to close'; exit 1
}
$url = "$base/restaurant_pos.html"

# 2) browser: Edge first (always on Windows 10/11), then Chrome
$browser = @(
  "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe",
  "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe",
  "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
  "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
  "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe") | Where-Object { Test-Path $_ } | Select-Object -First 1
if (-not $browser) {
  Say 'Edge or Chrome was not found. Install one of them, then run this again.' 'Yellow'
  Read-Host 'Press Enter to close'; exit 1
}

# 3) its own profile, so the setting always applies (even if the browser is already open)
$prof = Join-Path $env:LOCALAPPDATA 'AioPOS\direct-print-browser'
New-Item -ItemType Directory -Force -Path $prof | Out-Null
$bargs = @("--user-data-dir=`"$prof`"", '--kiosk-printing', '--no-first-run', '--disable-print-preview', "--app=$url", '--start-maximized')
Start-Process -FilePath $browser -ArgumentList $bargs

$def = (Get-CimInstance -ClassName Win32_Printer | Where-Object { $_.Default } | Select-Object -First 1).Name
Say ''
Say "POS opened: $url" 'Green'
Say "Prints go straight to the Windows default printer: $def" 'Green'
Say 'To change it: Windows Settings > Bluetooth & devices > Printers & scanners.' 'Gray'
Say 'First time only: log in once in this window.' 'Gray'
Start-Sleep -Seconds 4

# build: V215 build 2026-11-29
