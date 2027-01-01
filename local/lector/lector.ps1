# Arranca el lector local de feeds de Deltha (descarga desde este PC los feeds que la web de la fuente no deja leer al servidor).
# No usa el modelo de IA: no hace falta que llama-server este en marcha. No duplica un lector ya en marcha.
# Uso:  powershell -ExecutionPolicy Bypass -File .\lector.ps1                 (bucle)
#       powershell -ExecutionPolicy Bypass -File .\lector.ps1 --una-vez --todas   (una pasada leyendo todas ya)
#       powershell -ExecutionPolicy Bypass -File .\lector.ps1 --prueba "https://politico.es/feed/"
# Webs que solo aceptan navegadores (National Geographic): hace falta curl_cffi (pip install curl_cffi) en cualquiera de los Python
# candidatos; --prueba dice en su primera linea cual se esta usando y si lo tiene.
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$host.UI.RawUI.WindowTitle = "Deltha · lector de feeds (worker)"
$candidatos = @(
    (Join-Path $env:USERPROFILE "Bonsai-demo\.venv\Scripts\python.exe"),
    "py", "python"
)
# El lector no usa ningun modelo: le vale cualquier Python. Si alguno de los candidatos tiene curl_cffi (para las webs que solo
# aceptan navegadores), se usa ese; si ninguno lo tiene, el primero que exista, como siempre.
$py = $null
$primero = $null
foreach ($c in $candidatos) {
    if ($c -like "*.exe") { if (-not (Test-Path $c)) { continue } }
    elseif (-not (Get-Command $c -ErrorAction SilentlyContinue)) { continue }
    if (-not $primero) { $primero = $c }
    try { & $c -c "import curl_cffi" 2>$null | Out-Null; if ($LASTEXITCODE -eq 0) { $py = $c; break } } catch { }
}
if (-not $py) { $py = $primero }
if (-not $py) { Write-Host "[ERR] No encuentro Python (ni el del .venv de Bonsai-demo)." -ForegroundColor Red; exit 1 }
if (-not ($args -contains "--prueba") -and -not ($args -contains "--una-vez")) {
    $ya = @(Get-CimInstance Win32_Process -Filter "Name like 'python%'" -ErrorAction SilentlyContinue | Where-Object { $_.CommandLine -like '*lector.py*' -and $_.CommandLine -notlike '*--prueba*' -and $_.CommandLine -notlike '*--una-vez*' })
    if ($ya.Count -gt 0) { Write-Host "Ya hay un lector en marcha (PID $($ya[0].ProcessId)); no abro otro."; exit 0 }
}
$env:PYTHONIOENCODING = "utf-8"
& $py (Join-Path $here "lector.py") @args
exit $LASTEXITCODE
