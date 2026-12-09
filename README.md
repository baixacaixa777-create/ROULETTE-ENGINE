# ROULETTE-ENGINE

Plataforma modular de coleta e pesquisa estatística da Immersive Roulette, exclusivamente sobre colunas. Inclui análise descritiva, walk-forward por hipótese, projeções de colunas, avaliação virtual, relatórios Telegram opt-in e dashboard administrativo protegido.

## Requisitos

- PHP 8.3+ e Composer 2+
- Docker (alternativa recomendada para executar sem instalar PHP localmente)
- Projeto Supabase/PostgreSQL para persistência

## Rotas HTTP

- `GET /health`: liveness sem chamadas externas.
- `GET /status`: diagnóstico não sensível.
- `GET /admin`: dashboard mínimo protegido por `Authorization: Bearer <ADMIN_DASHBOARD_TOKEN>`; requer token forte (mínimo 32 caracteres). Não altera `/health` nem `/status`.
- `POST /admin/research`: executa sob demanda avaliação walk-forward e retorna projeções por hipótese/modo; exige o mesmo Bearer token e fonte atualizada.

No Windows, execute `Acessar-Painel.bat` e informe o `ADMIN_DASHBOARD_TOKEN` quando solicitado. O arquivo `Acessar-Painel.ps1` deve permanecer na mesma pasta. O token não é gravado em arquivo; a configuração do Render continua sendo feita separadamente.

## Ciclo operacional do CORVO

- O Adaptive Engine reavalia onze hipóteses sobre uma janela de 50 rodadas e ordena os candidatos separadamente em cada modo, usando desempenho histórico e recente.
- O ciclo operacional e as publicações usam apenas MODO DUPLO (duas colunas). A hipótese e a rodada-base continuam registradas; as decisões são virtuais e não possuem garantia ou certificação de vantagem.
- O ciclo acompanha os acertos, perdas, exposição e G1 do MODO DUPLO. Nenhum ciclo novo começa enquanto esse modo estiver pendente; após G1 não há cooldown fixo. O histórico anterior do MODO RISCO permanece separado no banco.
- A intenção é projetar em até dois resultados quando houver fonte saudável e persistência e publicação disponíveis; falhas ou lacunas impedem prometer essa cadência. No backlog não são criadas projeções retroativas.
- Os logs incluem idade da última rodada da API e duração do GET/parser (`latest_age_seconds` e `api_fetch_duration_ms`) para separar atraso da fonte de demora de consulta.
- Decisões e snapshots são gravados em `simulation_runs` antes dos resultados correspondentes; decisões sem confirmação temporal não são pontuadas. Reiniciar o worker não limpa contadores nem repete mensagens já reivindicadas.
- Frequência de projeção, ranking e aprovação em filtro exploratório não comprovam vantagem estatística nem prometem acerto.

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
4. Migrations 003 autoriza trilha de simulações e também as chaves duráveis de idempotência usadas no Telegram.
5. Confirme permissões e tabelas; só então defina `COLLECTOR_ENABLED=true`.

A migration `202612060002_add_column_no.sql` adiciona `column_no` como coluna gerada do número (1–3); zero não pertence a coluna e fica como `NULL`. Ela também preenche automaticamente os registros existentes.

## Módulos estatísticos e publicação

- `src/Roulette/Statistics/` contém mapeamento de coluna, estatísticas de padrões, risco, validação, backtest e simulação virtual.
- Backtest e simulação recebem callback explícito; `StrategyLab` avalia onze hipóteses separadas em dois modos. A hipótese de frequência mínima usa a ocorrência da coluna menos frequente como gatilho para excluí-la; empate na frequência mínima é inconclusivo e zero é separado.
- `202612060003_create_simulation_runs.sql` prepara armazenamento de relatórios virtuais auditáveis e ledger de idempotência. Migration 003 já está aplicada em production conforme registro do projeto.
- Relatórios Telegram são desligados por padrão. Para opt-in, configure `TELEGRAM_REPORTS_ENABLED=true`, `TELEGRAM_BOT_TOKEN` e `TELEGRAM_CHAT_ID` em ambiente privado. As publicações mostram somente o MODO DUPLO e dependem de fonte saudável; métricas e identificadores das hipóteses ficam no dashboard protegido.
- Formatter HTML usa a identidade CORVO DA ROLETA | FREE. Botões opcionais usam `TELEGRAM_STATISTICS_URL` e `TELEGRAM_METHODOLOGY_URL` (HTTPS). Resultados, projeções e startup usam ledger persistente dentro de `simulation_runs`, sem migration adicional.
- O `StrategyLab` compara cada hipótese em walk-forward, MODO RISCO, MODO DUPLO, G1 virtual, intervalos exploratórios, baseline aleatório e retorno teórico. Consulte `docs/ARCHITECTURE.md` para definições e limitações.
- `ADMIN_DASHBOARD_TOKEN` deve ser configurado como secret privado com pelo menos 32 caracteres; sem ele o dashboard falha fechado.

Projeções são outputs de regras explícitas avaliadas historicamente; desempenho passado, ROI e intervalos exploratórios não garantem resultados futuros. A fonte fornece resultados resolvidos, não o estado confirmado da janela de apostas.

Mais detalhes em [docs/DEPLOY.md](docs/DEPLOY.md). A CLI foi executada via `npx` e vinculada ao projeto-ref `axlvtntjjsciqgtfitcv`.

## Arquitetura e planejamento

- [Arquitetura](docs/ARCHITECTURE.md)
- [Roadmap](docs/ROADMAP.md)
- [Deploy](docs/DEPLOY.md)
- [Changelog](docs/CHANGELOG.md)
- [Regras de desenvolvimento](AGENTS.md)
