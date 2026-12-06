# Deploy e configuração

## Supabase/PostgreSQL

1. Crie/abra o projeto Supabase `axlvtntjjsciqgtfitcv` no Dashboard (ou confirme que esse project-ref é o correto).
2. No SQL Editor, execute `supabase/migrations/202612060001_create_roulette_rounds.sql`.
3. Confirme a tabela `public.roulette_rounds`, a chave primária em `round_id`, os checks, os índices e RLS.
4. Em **Project Settings → API**, obtenha a URL do projeto e a chave `service_role`/secret. A chave tem privilégios elevados: não a coloque em `.env.example`, SQL público, logs, Git ou conversa.
5. Configure em ambiente privado:
   - `SUPABASE_URL=https://<project-ref>.supabase.co`
   - `SUPABASE_SERVICE_ROLE_KEY=<secret>`
6. Mantenha `COLLECTOR_ENABLED=false` até a migration, chave e acesso PostgREST estarem verificados. Depois habilite explicitamente.

O coletor usa a interface REST do Supabase/PostgREST; não precisa de conexão direta PDO nem persistência local. A migration é PostgreSQL/Supabase. A CLI Supabase não está instalada no WSL deste workspace, então `supabase login`, `supabase init` e `supabase link --project-ref axlvtntjjsciqgtfitcv` ainda não foram executados. A migration pode ser aplicada pelo SQL Editor; não declare a CLI linked antes de executar esses comandos com uma sessão autenticada.

Quando a CLI estiver instalada no WSL, o responsável deve autenticar-se no próprio terminal (o login do Opera não autentica a CLI; não compartilhar o token):

```sh
supabase login
supabase init
supabase link --project-ref axlvtntjjsciqgtfitcv
supabase db push
```

Revise a migration mostrada pela CLI antes de confirmar qualquer alteração remota. Como alternativa, aplique exatamente o arquivo versionado pelo SQL Editor do Supabase.

## Variáveis do coletor

`COLLECTOR_ENABLED`, `ROULETTE_API_URL`, `ROULETTE_TABLE_ID`, `COLLECTOR_INTERVAL_SECONDS`, `API_TIMEOUT_SECONDS`, `COLLECTOR_STALE_AFTER_SECONDS`, `COLLECTOR_GAP_THRESHOLD_SECONDS`, `SUPABASE_URL` e `SUPABASE_SERVICE_ROLE_KEY` estão listadas em `.env.example`. O intervalo padrão e mínimo aceito é 60 segundos; não foi encontrado limite público de chamadas do proxy, portanto ajuste de acordo com autorização/limites do provedor.

## Render

1. Publique a branch `main` e conecte o repositório via **New + → Blueprint**.
2. Revise `render.yaml`; o serviço mantém Docker Free, `healthCheckPath: /health` e `COLLECTOR_ENABLED=false`.
3. Defina `SUPABASE_URL` e `SUPABASE_SERVICE_ROLE_KEY` no ambiente privado do serviço. Não os inclua em commits nem imagens.
4. Aplique a migration no Supabase.
5. Valide o estado inicial e logs sem habilitar coleta. Quando banco e permissões estiverem prontos, altere `COLLECTOR_ENABLED=true` e faça deploy/restart.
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
