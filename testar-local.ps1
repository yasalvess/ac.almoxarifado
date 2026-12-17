# CGA - teste local no Windows (PowerShell). Requer Docker Desktop aberto.
# Execute na pasta do projeto:  powershell -ExecutionPolicy Bypass -File .\testar-local.ps1
$ErrorActionPreference = "Stop"
Set-Location $PSScriptRoot
New-Item -ItemType Directory -Force -Path docker-secrets | Out-Null
function New-Secret($file) {
  if (-not (Test-Path $file)) {
    $b = New-Object byte[] 27; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b)
    [IO.File]::WriteAllText((Join-Path $PWD $file), [Convert]::ToBase64String($b))
  }
}
New-Secret "docker-secrets/db_password.txt"
$dc = @("compose","-p","cga-local","-f","compose.yaml","-f","compose.local.yaml")
docker @dc up --build -d
Write-Host "Aguardando o banco ficar pronto (primeira vez leva ~1 minuto)..."
do { Start-Sleep 5; $s = docker @dc ps db --format "{{.Health}}" } until ($s -eq "healthy")
$has = docker @dc exec -T db psql -U almox_app -d gestao_almoxarifado_cks -tAc "SELECT COUNT(*) FROM users"
if ($has.Trim() -eq "0") {
  Write-Host "`nCrie o usuário admin para o teste:"
  docker @dc exec -it app php tools/create_user.php
}
Write-Host "`nPronto! Abra http://localhost:8080"
Start-Process "http://localhost:8080"
