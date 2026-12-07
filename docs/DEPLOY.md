# Deploy e configuração

## Supabase/PostgreSQL

1. Supabase production `axlvtntjjsciqgtfitcv` já tem a migration `202612060001_create_roulette_rounds.sql`; um ciclo real PostgREST foi confirmado anteriormente no Render.
2. Migrations `202612060002_add_column_no.sql` e `202612060003_create_simulation_runs.sql` foram aplicadas em production em 2026-12-06 após autorização explícita do responsável, incluindo waiver do backup prévio. `migration list --remote` confirmou 001–003.
3. Em **Project Settings → API Keys**, use a chave secreta `sb_secret_...` (recomendada) ou a chave legada `service_role`. Não use `sb_publishable_...`. A chave de servidor tem privilégios elevados: não a coloque em `.env.example`, SQL público, logs, Git ou conversa.
4. Configure em ambiente privado:
   - `SUPABASE_URL=https://<project-ref>.supabase.co`
   - `SUPABASE_SERVICE_ROLE_KEY=<secret>`
5. O Render foi configurado anteriormente com o coletor habilitado por autorização do responsável. `render.yaml` mantém default false. Não altere configuração de production como parte desta implementação.

O coletor usa a interface REST do Supabase/PostgREST; não precisa de conexão direta PDO nem persistência local. A CLI foi executada via `npx --yes supabase@latest`; o `.temp` gerado pela CLI é ignorado pelo Git.

Para autenticar em uma máquina nova, execute no terminal local (não compartilhe link, código de verificação nem token):

```sh
supabase login
supabase init
supabase link --project-ref axlvtntjjsciqgtfitcv
supabase db push
```

O responsável dispensou explicitamente backup prévio. No momento da aplicação não havia backup físico/PITR; `backups list --remote` estava vazio. Não aplique outras migrations production sem autorização específica.

## Variáveis do coletor

`COLLECTOR_ENABLED`, `ROULETTE_API_URL`, `ROULETTE_TABLE_ID`, `COLLECTOR_INTERVAL_SECONDS`, `API_TIMEOUT_SECONDS`, `COLLECTOR_STALE_AFTER_SECONDS`, `COLLECTOR_GAP_THRESHOLD_SECONDS`, `ANALYSIS_WINDOW_SIZE`, `SUPABASE_URL` e `SUPABASE_SERVICE_ROLE_KEY` estão listadas em `.env.example`. O intervalo padrão e mínimo aceito é 60 segundos; não foi encontrado limite público de chamadas do proxy, portanto ajuste de acordo com autorização/limites do provedor.

`TELEGRAM_REPORTS_ENABLED=false`, `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` e `ADMIN_DASHBOARD_TOKEN` são opcionais e estão no modelo. Nunca habilite/publice valores reais em arquivos versionados. O dashboard exige token privado forte (32+ caracteres).

## Render

1. Publique a branch `main` e conecte o repositório via **New + → Blueprint**.
2. Revise `render.yaml`; o serviço mantém Docker Free, `healthCheckPath: /health` e `COLLECTOR_ENABLED=false`.
3. `SUPABASE_URL` está no Blueprint. Configure `SUPABASE_SERVICE_ROLE_KEY` no ambiente privado do serviço com `sb_secret_...` ou a chave legada `service_role`. A chave publishable `sb_publishable` não substitui a credencial de servidor; nunca coloque a chave secreta em commit/chat.
4. Revisões anteriores confirmaram o deploy `6fc560f` e um ciclo PostgREST completo; validação automática da revisão não está disponível sem Render CLI.
5. Novas variáveis Telegram/admin permanecem opt-in e não foram configuradas no serviço. Não alterar secrets nem ativar relatórios sem ação privada do responsável.
6. `/health` aceita `GET` e `HEAD` sem autenticação; o `HEAD` retorna somente os cabeçalhos, para monitores como o UptimeRobot. `/health` e `/status` não consultam Supabase nem a fonte e, portanto, não comprovam a saúde do coletor. `/admin` exige `Authorization: Bearer <ADMIN_DASHBOARD_TOKEN>`.

Render Free pode suspender a aplicação e não garante frequência contínua. O worker não tenta impedir suspensão. Se a interrupção exceder a janela recente que a fonte fornece, a lacuna será sinalizada quando detectável, mas o endpoint observado não oferece paginação histórica confirmada.

## Execução e testes Docker

```sh
cp .env.example .env
# preencher apenas localmente; manter COLLECTOR_ENABLED=false até configurar Supabase
docker build -t roulette-engine .
docker run --rm --env-file .env -p 10000:10000 -e PORT=10000 roulette-engine
```

Testes:

```sh
docker run --rm --mount type=bind,source="$PWD",target=/workspace,readonly \
  --workdir /workspace roulette-engine php tests/run.php
```

O volume é somente leitura e serve apenas para fornecer os arquivos da suíte, que não são incluídos na imagem de produção. Não rode coletores concorrentes desnecessários em local e produção; o índice único evita duplicação, não chamadas redundantes à fonte.
