@echo off
chcp 65001 >nul
cd /d "%~dp0"
echo Este comando APAGA o banco de TESTE LOCAL (projeto cga-local) e sobe tudo do zero.
echo Nao afeta a hospedagem.
set /p OK=Confirmar? (S/N): 
if /i not "%OK%"=="S" exit /b 0
docker compose -p cga-local -f compose.yaml -f compose.local.yaml down -v
if exist "%~dp0ACESSO-LOCAL.txt" del "%~dp0ACESSO-LOCAL.txt"
call "%~dp0INICIAR-LOCAL.bat"
