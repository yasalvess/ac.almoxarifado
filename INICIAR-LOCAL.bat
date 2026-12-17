@echo off
chcp 65001 >nul
cd /d "%~dp0"
title CGA - teste local
set LOG=%~dp0iniciar-local.log
set DC=docker compose -p cga-local -f compose.yaml -f compose.local.yaml
echo ==== %date% %time% ==== > "%LOG%"
echo === CGA - CONTROLE E GESTAO DE ALMOXARIFADO - teste local ===
docker info >nul 2>&1
if errorlevel 1 (
  echo [ERRO] Docker Desktop nao esta aberto. >> "%LOG%"
  echo O Docker Desktop nao esta aberto. Abra-o, espere ficar "running" e rode de novo.
  pause
  exit /b 1
)
if not exist "%~dp0docker-secrets\db_password.txt" (
  if not exist "%~dp0docker-secrets" mkdir "%~dp0docker-secrets"
  powershell -NoProfile -Command "$b=New-Object byte[] 27;[Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b);[IO.File]::WriteAllText('%~dp0docker-secrets\db_password.txt',[Convert]::ToBase64String($b))"
)
echo Liberando a porta 8080 (para containers antigos que estejam usando)...
for /f %%i in ('docker ps -q --filter "publish=8080"') do docker stop %%i >> "%LOG%" 2>&1
echo Subindo aplicacao e banco (a primeira vez leva alguns minutos)...
%DC% up --build -d --wait --remove-orphans >> "%LOG%" 2>&1
if errorlevel 1 (
  echo [ERRO] docker compose up falhou >> "%LOG%"
  echo Algo deu errado. Veja o arquivo iniciar-local.log
  %DC% logs --tail=60 >> "%LOG%" 2>&1
  pause
  exit /b 1
)
echo Criando usuario administrador de teste...
for /f %%p in ('powershell -NoProfile -Command "[guid]::NewGuid().ToString('N').Substring(0,12)"') do set PASS=Cga-%%p
(echo admin&echo admin@cga.local&echo Administrador Local&echo admin&echo %PASS%) | %DC% exec -T app php tools/create_user.php >> "%LOG%" 2>&1
if not errorlevel 1 (
  > "%~dp0ACESSO-LOCAL.txt" echo Teste local do CGA - http://localhost:8080
  >> "%~dp0ACESSO-LOCAL.txt" echo Usuario: admin
  >> "%~dp0ACESSO-LOCAL.txt" echo Senha: %PASS%
  >> "%~dp0ACESSO-LOCAL.txt" echo Somente para teste local. Nao use esta senha na hospedagem.
  echo [OK] usuario admin criado >> "%LOG%"
) else (
  echo [INFO] usuario admin ja existia >> "%LOG%"
)
echo [OK] sistema no ar >> "%LOG%"
echo.
echo Sistema no ar: http://localhost:8080
if exist "%~dp0ACESSO-LOCAL.txt" type "%~dp0ACESSO-LOCAL.txt"
start "" http://localhost:8080
echo.
pause
