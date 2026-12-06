# Deploy e configuração

## Supabase/PostgreSQL

1. Projeto Supabase production `axlvtntjjsciqgtfitcv` está vinculado à CLI via `npx`; `supabase/migrations/202612060001_create_roulette_rounds.sql` já foi aplicado com `db push --remote`.
2. `migration list --remote` confirmou a migration `202612060001` no ambiente remoto. A aplicação em PostgreSQL de teste validou checks e idempotência; não foi feito upsert de rodada real no Supabase.
4. Em **Project Settings → API Keys**, use a chave secreta `sb_secret_...` (recomendada) ou a chave legada `service_role`. Não use `sb_publishable_...`. A chave de servidor tem privilégios elevados: não a coloque em `.env.example`, SQL público, logs, Git ou conversa.
5. Configure em ambiente privado:
   - `SUPABASE_URL=https://<project-ref>.supabase.co`
   - `SUPABASE_SERVICE_ROLE_KEY=<secret>`
6. Mantenha `COLLECTOR_ENABLED=false` até a migration, chave e acesso PostgREST estarem verificados. Depois habilite explicitamente.

O coletor usa a interface REST do Supabase/PostgREST; não precisa de conexão direta PDO nem persistência local. A CLI foi executada via `npx --yes supabase@latest`; o `.temp` gerado pela CLI é ignorado pelo Git.

Para autenticar em uma máquina nova, execute no terminal local (não compartilhe link, código de verificação nem token):

```sh
supabase login
supabase init
supabase link --project-ref axlvtntjjsciqgtfitcv
supabase db push
```

Na máquina atual, a migration já está aplicada em production. Antes de futuras alterações remotas, revise o plano de `npx --yes supabase@latest db push --remote --dry-run`.

## Variáveis do coletor

`COLLECTOR_ENABLED`, `ROULETTE_API_URL`, `ROULETTE_TABLE_ID`, `COLLECTOR_INTERVAL_SECONDS`, `API_TIMEOUT_SECONDS`, `COLLECTOR_STALE_AFTER_SECONDS`, `COLLECTOR_GAP_THRESHOLD_SECONDS`, `SUPABASE_URL` e `SUPABASE_SERVICE_ROLE_KEY` estão listadas em `.env.example`. O intervalo padrão e mínimo aceito é 60 segundos; não foi encontrado limite público de chamadas do proxy, portanto ajuste de acordo com autorização/limites do provedor.

## Render

1. Publique a branch `main` e conecte o repositório via **New + → Blueprint**.
2. Revise `render.yaml`; o serviço mantém Docker Free, `healthCheckPath: /health` e `COLLECTOR_ENABLED=false`.
3. `SUPABASE_URL` está no Blueprint. Configure `SUPABASE_SERVICE_ROLE_KEY` no ambiente privado do serviço com `sb_secret_...` ou a chave legada `service_role`. A chave publishable `sb_publishable` não substitui a credencial de servidor; nunca coloque a chave secreta em commit/chat.
4. O commit `640134b` foi enviado à branch `main`; confirme no Dashboard Render se a nova revisão terminou o deploy. Render CLI não está disponível para validar a revisão de forma automatizada.
5. Mantenha `COLLECTOR_ENABLED=false` até inserir a chave secreta e validar acesso PostgREST. Só então habilite explicitamente, faça deploy/restart e confirme logs de coleta sem dados sensíveis.
6. Verifique `/health`, `/status` e os logs estruturados. A API de health não verifica Supabase e continua retornando sem dependências externas.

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
