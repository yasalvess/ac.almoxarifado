#!/bin/sh
# CGA - teste local no Linux/macOS. Requer Docker. Execute: sh testar-local.sh
set -e
cd "$(dirname "$0")"
mkdir -p docker-secrets
[ -f docker-secrets/db_password.txt ] || openssl rand -base64 27 > docker-secrets/db_password.txt
DC="docker compose -p cga-local -f compose.yaml -f compose.local.yaml"
$DC up --build -d
echo "Aguardando o banco ficar pronto (primeira vez leva ~1 minuto)..."
until [ "$($DC ps db --format '{{.Health}}')" = "healthy" ]; do sleep 5; done
N=$($DC exec -T db psql -U almox_app -d gestao_almoxarifado_cks -tAc "SELECT COUNT(*) FROM users")
[ "$N" = "0" ] && { echo "Crie o usuário admin para o teste:"; $DC exec -it app php tools/create_user.php; }
echo "Pronto! Abra http://localhost:8080"
