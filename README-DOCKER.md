# CGA - CONTROLE E GESTÃO DE ALMOXARIFADO (Docker)

Aplicação PHP 8.3 + Apache com banco **PostgreSQL 16**. Em produção o banco é o **Supabase** e a aplicação roda na **Vercel** (veja `README-VERCEL.md`). Este arquivo cobre o uso com Docker (teste local ou servidor próprio): o PostgreSQL fica na rede interna do Compose, sem porta publicada, e os dados persistem no volume `pg_data`.

## Conteúdo

- `Dockerfile` / `Dockerfile.vercel`: aplicação web (PHP 8.3 + Apache + PDO PostgreSQL), para Docker e para a Vercel.
- `compose.yaml`: aplicação + PostgreSQL 16, redes privadas, segredo e volume persistente.
- `database/01-schema.sql`: estrutura das tabelas (com Row Level Security para o Supabase).
- `database/02-dados-iniciais.sql`: carga inicial — PDE Sul (1.415 itens, 1.407 já vinculados ao código do ERP) e PDE Nordeste (249 itens e 254 entradas).
- `docker/php-cga.ini`: limites de upload/memória para a importação.
- `api/`: login/sessão e API (itens, movimentações, importação de planilha).
- `tools/create_user.php`: criação de usuários pelo terminal, sem gravar senha em arquivo.
- `PREPARAR-BANCO-NUVEM.bat`: prepara o banco no Supabase (tabelas, carga inicial e usuário admin).

## Teste local

Com o Docker Desktop aberto, dê dois cliques em `INICIAR-LOCAL.bat` (ou rode `testar-local.ps1` / `testar-local.sh`). O script cria a senha local, sobe app + banco, cria o usuário admin e abre `http://localhost:8080`. Usa o projeto Docker `cga-local` e o `compose.local.yaml` (cookie sem HTTPS).

- Parar: `docker compose -p cga-local -f compose.yaml -f compose.local.yaml down`
- Recomeçar do zero (apaga o banco local): `RECOMECAR-LOCAL-DO-ZERO.bat`

## Servidor próprio (Linux)

Requisitos: Docker Engine + Docker Compose e um proxy reverso com HTTPS encaminhando para `127.0.0.1:8080`.

```sh
mkdir -p docker-secrets
openssl rand -base64 36 > docker-secrets/db_password.txt
chmod 600 docker-secrets/*.txt
docker compose up --build -d
docker compose exec -it app php tools/create_user.php
```

No primeiro início o PostgreSQL executa `database/01-schema.sql` e `database/02-dados-iniciais.sql` (somente com o volume vazio). Crie usuários de consulta pelo mesmo comando, com o perfil `viewer`.

## Importar planilha (menu lateral → Importar planilha)

Disponível só para o perfil `admin`. Use sempre o arquivo de movimentação do ERP com as abas `estoque`, `entradas` e `saídas` (as colunas são localizadas pelo nome do cabeçalho).

1. Escolha o arquivo `.xlsx`. O projeto é identificado pelo endereço da planilha (ex.: "ESTOQUE CANAA DOS CARAJAS" → PDE Sul), mas pode ser escolhido manualmente.
2. Clique em **Analisar planilha**. Nada é gravado nessa etapa; o sistema mostra quantos itens são novos, atualizados, iguais ou saíram do estoque, e quantas movimentações são novas, corrigidas ou já existentes.
3. Confira e clique em **Confirmar importação**. Tudo é gravado numa única transação: se algo falhar, nada é alterado.

Como a duplicidade é evitada:

| O que chega | Como é reconhecido | O que acontece |
|---|---|---|
| Produto da aba estoque | Código do produto dentro do projeto | Novo → cadastrado; existente → saldo, valor, descrição e datas atualizados |
| Linha de entrada/saída | Projeto + tipo + nº do documento + código (`source_ref`, chave única no banco) | Nova → inserida; igual → ignorada; mesmo documento com quantidade/custo/data diferentes → corrigida |
| Linha idêntica repetida dentro da planilha | Mesma chave e mesmos valores | Contada uma vez |
| Mesmo arquivo enviado de novo | Hash SHA-256 do arquivo | Aviso "já importado em…"; nenhuma alteração |
| Planilha mais antiga que a última importada | Data mais recente da planilha | Exige confirmação explícita para não voltar saldos |
| Produto que saiu da aba estoque | Item do ERP sem linha na aba estoque | Saldo zerado (opção marcada por padrão), histórico mantido |

Observações:
- A aba `estoque` é a posição oficial: edições manuais de saldo em itens do ERP são substituídas na próxima importação (o resumo avisa quantos itens serão afetados). Itens cadastrados manualmente no sistema (sem código) não são alterados.
- Linhas de serviço/mão de obra (ex.: `MANUTENCAO`, `MOD1005`) e movimentações de produtos sem saldo e não cadastrados são ignoradas.
- "Dias parado" passa a ser calculado a partir da data mais recente da última planilha importada de cada projeto.
- O histórico das importações fica na tabela `import_batches` e no `audit_log` (`import.committed`).

## Exportar planilha (Cadastro de itens → Exportar planilha)

Disponível para todos os perfis. Gera um `.xlsx` com os itens **exatamente como estão listados na tela** (projeto selecionado e filtros das colunas): código, descrição, projeto, grupo, saldo, valor total, custo médio, data e tipo da última movimentação, dias parado, faixa e situação. A aba "Informações" registra data da exportação, filtros, totais e a data-base dos dias parado. O arquivo é gerado no próprio navegador, sem enviar dados a terceiros.

## Exportar planilha (Cadastro de itens → Exportar planilha)

Disponível para todos os perfis. Gera um `.xlsx` com os itens exatamente como estão listados na tela (projeto e filtros): código, descrição, projeto, grupo, saldo, valor total, custo médio, data e tipo da última movimentação, dias parado, faixa e situação. A aba "Informações" registra data, filtros e totais. O arquivo é gerado no navegador.

## Operações

- Subir/atualizar: `docker compose up --build -d`
- Logs: `docker compose logs -f app db`
- Parar sem apagar os dados: `docker compose down` (nunca remova o volume `pg_data` para atualizar)
- Backup: `docker compose exec -T db pg_dump -U almox_app -Fc gestao_almoxarifado_cks > backup.dump` — guarde fora do servidor e teste a restauração (`pg_restore`).

## Segurança e permissões

- O perfil vem do banco (`users.role`): `viewer` só lê; `admin` + token CSRF para gravar.
- Senhas nunca ficam no HTML, nos SQL ou na imagem; são guardadas como hash.
- Atrás de HTTPS, `APP_HTTPS_ONLY=1` deixa o cookie Secure, HttpOnly e SameSite Strict.
- Tabelas com Row Level Security: no Supabase, a API pública (chaves anon/authenticated) não acessa nenhum dado.
