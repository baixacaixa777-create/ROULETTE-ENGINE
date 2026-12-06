# ROULETTE-ENGINE

Plataforma de coleta e monitoramento estatístico da Immersive Roulette. O coletor usa a URL de dados configurada e persiste somente resultados de rodadas finalizadas da mesa selecionada. Telegram e estratégias de apostas não fazem parte desta etapa.

## Requisitos

- PHP 8.3+ e Composer 2+
- Docker (alternativa recomendada para executar sem instalar PHP localmente)
- Projeto Supabase/PostgreSQL para persistência

## Rotas HTTP

- `GET /health`: liveness sem chamadas externas.
- `GET /status`: diagnóstico não sensível.

## Execução local

```sh
cp .env.example .env
composer install
composer serve
```

O servidor local escuta em `0.0.0.0:8080`. O arquivo `.env` é um modelo e não é carregado automaticamente sem uma ferramenta de ambiente; para Docker use `--env-file .env`. Em execução local manual, exporte as variáveis no shell.

O coletor vem **desativado** (`COLLECTOR_ENABLED=false`). Ele só consulta a fonte e o Supabase após configurar ambos os endpoints/credenciais e habilitá-lo explicitamente.

## Testes

```sh
composer test
# ou
php tests/run.php
```

Os testes de parsing usam fixtures sintéticas identificadas como testes, não como resultados reais. Os testes de persistência verificam o contrato do repositório com transporte/repositorio de teste; a conexão real ao Supabase exige credenciais e não é simulada como validada.

Para executar os testes usando PHP da imagem (a suíte não é copiada para a imagem de produção):

```sh
docker run --rm --mount type=bind,source="$PWD",target=/workspace,readonly \
  --workdir /workspace roulette-engine php tests/run.php
```

## Docker

```sh
docker build -t roulette-engine .
docker run --rm --env-file .env -p 10000:10000 -e PORT=10000 roulette-engine
```

Supervisor gerencia HTTP, worker de diagnóstico e worker coletor. O coletor permanece ocioso por padrão. Logs não incluem payload bruto, nomes de jogadores nem credenciais.

## Supabase

1. Configure um projeto Supabase. No projeto production atual, a migration `202612060001` já foi aplicada pela CLI.
2. Para outro projeto, aplique `supabase/migrations/202612060001_create_roulette_rounds.sql` via CLI ou SQL Editor.
3. Configure `SUPABASE_URL` e `SUPABASE_SERVICE_ROLE_KEY` apenas em ambiente privado (Render Environment ou `.env` local ignorado pelo Git). Aceita chave `sb_secret_...` ou a legada `service_role`; nunca use `sb_publishable`.
4. Confirme permissões e tabela; só então defina `COLLECTOR_ENABLED=true`.

Mais detalhes em [docs/DEPLOY.md](docs/DEPLOY.md). A CLI foi executada via `npx` e vinculada ao projeto-ref `axlvtntjjsciqgtfitcv`.

## Arquitetura e planejamento

- [Arquitetura](docs/ARCHITECTURE.md)
- [Roadmap](docs/ROADMAP.md)
- [Deploy](docs/DEPLOY.md)
- [Changelog](docs/CHANGELOG.md)
- [Regras de desenvolvimento](AGENTS.md)
