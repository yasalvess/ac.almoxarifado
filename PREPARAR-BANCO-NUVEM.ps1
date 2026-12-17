# CGA - prepara o banco no Supabase (PostgreSQL) para o deploy na Vercel.
# Usa o Docker deste computador (psql em container). Execute pelo PREPARAR-BANCO-NUVEM.bat.
$ErrorActionPreference = "Stop"
Set-Location $PSScriptRoot
Write-Host "=== CGA - preparar banco no Supabase ===" -ForegroundColor Cyan
docker info *> $null
if ($LASTEXITCODE -ne 0) { Write-Host "Abra o Docker Desktop e rode de novo." -ForegroundColor Red; exit 1 }

Write-Host ""
Write-Host "No Supabase: botao 'Connect' > 'Session pooler' (porta 5432). Copie a string de conexao"
Write-Host "e troque [YOUR-PASSWORD] pela senha do banco. Ela nao aparece na tela ao colar."
$sec = Read-Host "String de conexao (postgresql://...)" -AsSecureString
$url = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec)).Trim()
if ($url -notmatch '^postgres(ql)?://') { Write-Host "A string precisa comecar com postgresql://" -ForegroundColor Red; exit 1 }
if ($url -match '\[YOUR-PASSWORD\]') { Write-Host "Troque [YOUR-PASSWORD] pela senha do banco." -ForegroundColor Red; exit 1 }
if ($url -notmatch 'sslmode=') { $url += $(if ($url.Contains('?')) { '&' } else { '?' }) + 'sslmode=require' }
$mount = "${PSScriptRoot}:/sql:ro"

function Psql([string]$file) {
  docker run --rm -v $mount postgres:16-alpine psql $url -v ON_ERROR_STOP=1 -q -f $file
}

$exists = docker run --rm postgres:16-alpine psql $url -tAc "SELECT to_regclass('public.items') IS NOT NULL"
if ($LASTEXITCODE -ne 0) { Write-Host "Nao foi possivel conectar. Confira a string e a senha." -ForegroundColor Red; exit 1 }
if ("$exists".Trim() -eq 't') {
  Write-Host "As tabelas do CGA ja existem neste banco: estrutura e carga inicial ignoradas."
} else {
  Write-Host "`nCriando tabelas..."
  Psql "/sql/database/01-schema.sql"
  if ($LASTEXITCODE -ne 0) { throw "Falha ao criar as tabelas" }
  Write-Host "Carregando PDE Sul e PDE Nordeste (1-2 minutos)..."
  Psql "/sql/database/02-dados-iniciais.sql" | Out-Null
  if ($LASTEXITCODE -ne 0) { throw "Falha na carga inicial" }
}

Write-Host "`nCriando usuario do sistema (admin)..."
docker compose -p cga-local -f compose.yaml -f compose.local.yaml build app | Out-Null
docker run --rm -it -e "DATABASE_URL=$url" -e DB_PASSWORD_FILE=/nao-existe cga-local-app php tools/create_user.php

Write-Host "`nBanco pronto. Na Vercel, use a string do 'Transaction pooler' (porta 6543) em DATABASE_URL (veja README-VERCEL.md)." -ForegroundColor Green
Read-Host "Enter para fechar"
