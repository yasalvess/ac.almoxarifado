# CGA - deploy na Vercel com banco no Supabase

A aplicação roda na Vercel como **container** (`Dockerfile.vercel`: PHP 8.3 + Apache) e o banco é o **PostgreSQL do Supabase**.

## O que já está preparado

| Exigência | Como o CGA resolve |
|---|---|
| Vercel: cada requisição pode cair numa instância diferente | Sessões de login na tabela `php_sessions`; planilha em análise na tabela `import_pending` (nada depende de `/tmp`) |
| Supabase: conexão pelo pooler em modo transação (porta 6543), sem prepared statements | PDO com prepares emulados, trava de importação por transação (`pg_try_advisory_xact_lock`) e `RETURNING` no login |
| Supabase expõe tabelas pela API pública | Row Level Security ativado em todas as tabelas e permissões removidas de `anon`/`authenticated` |
| Proxy da Vercel | IP real do usuário lido de `x-real-ip`/`x-forwarded-for` (bloqueio de login por pessoa) |
| HTTPS | Cookie `__Host-` seguro + HSTS |
| Corpo da requisição até 4,5 MB | A planilha atual tem 2,7 MB; acima do limite a tela avisa |

Testado com PostgreSQL 16 atrás de PgBouncer em modo transação (mesmo comportamento do pooler do Supabase), com duas instâncias da aplicação alternando as requisições.

## 1. Criar o projeto no Supabase

1. Em supabase.com → **New project**. Região: **South America (São Paulo)**. Guarde a senha do banco.
2. Depois de criado, clique em **Connect** (topo da página). Você vai usar duas strings:
   - **Session pooler** (porta 5432) → para preparar o banco no passo 2.
   - **Transaction pooler** (porta 6543) → para a Vercel no passo 4.

   Nas duas, troque `[YOUR-PASSWORD]` pela senha do banco.

## 2. Preparar o banco (uma vez)

Com o Docker Desktop aberto, dê dois cliques em **`PREPARAR-BANCO-NUVEM.bat`** e cole a string do **Session pooler** (ela não aparece na tela). O script cria as tabelas, carrega PDE Sul e PDE Nordeste e cria o usuário administrador do sistema.

Alternativa sem Docker: no Supabase, **SQL Editor** → cole e execute `database/01-schema.sql` e depois `database/02-dados-iniciais.sql`. O usuário admin, nesse caso, é criado depois com `php tools/create_user.php` apontando `DATABASE_URL` para o banco.

## 3. Publicar na Vercel

Suba esta pasta para um repositório no GitHub (o `.gitignore` já impede o envio de senhas) e, em vercel.com → **Add New → Project**, importe o repositório. A Vercel detecta o `Dockerfile.vercel`.

## 4. Variáveis de ambiente (Project → Settings → Environment Variables)

| Variável | Valor |
|---|---|
| `DATABASE_URL` | string do **Transaction pooler** (porta 6543), com a senha e `?sslmode=require` no final. Marque como *Sensitive* |
| `APP_TIMEZONE` | `America/Sao_Paulo` |

Salve e faça **Redeploy**.

## 5. Conferir

Abra `https://<projeto>.vercel.app`, entre com o usuário criado no passo 2, importe a planilha e exporte o cadastro.

## Observações importantes

- **Plano gratuito do Supabase:** o projeto é pausado após 7 dias sem atividade no banco (restaura-se pelo painel, com os dados). Para uso diário isso não acontece; para evitar de vez, o plano Pro não pausa.
- **Backups:** o plano gratuito não tem backup automático. Exporte periodicamente (`pg_dump` com a string do Session pooler) ou use o plano Pro, que tem backups diários.
- Depois de alguns minutos sem acesso, o primeiro carregamento na Vercel pode levar alguns segundos.
- Domínio próprio: Vercel → Project → Settings → Domains.
- O Docker local (`INICIAR-LOCAL.bat`) usa PostgreSQL também, com os mesmos arquivos de `database/`.
