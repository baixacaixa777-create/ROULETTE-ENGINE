# Roadmap

Escopo autorizado pelo responsável: plataforma estatística modular, backtests, projeções por hipótese, simulações virtuais, relatórios Telegram e dashboard administrativo protegido. Preservar serviços existentes. Não executar apostas reais nem alterar Supabase production sem autorização específica. Este documento é a memória persistente do estado/pendências.

## Etapa 01 — infraestrutura

- [x] Aplicação PHP 8.3, Docker, Supervisor e logs estruturados
- [x] `/health`, `/status`, testes HTTP e Blueprint Render Free
- [x] Build, execução, SIGTERM e testes no Docker via Ubuntu WSL
- [x] Repositório GitHub publicado na branch `main`

## Etapa 02 — coletor e persistência

- [x] Validar diretamente a URL fornecida e documentar o contrato observado e limites
- [x] Cliente HTTP com timeout, erros HTTP, JSON inválido e retries com backoff exponencial
- [x] Filtro de status/table, validação número/cor/paridade e ordenação cronológica UTC
- [x] Cliente Supabase PostgREST com upsert idempotente por `round_id`
- [x] Migration PostgreSQL em `supabase/migrations/`, com chave, checks, índices e RLS
- [x] Coletor configurável e desativado por padrão no código/Blueprint
- [x] Testes locais com fixtures explicitamente sintéticas e adaptadores fake
- [x] Migration aplicada em container de teste PostgreSQL 16 isolado; checks, conflito único e dado sintético após restart validados
- [x] Build Docker e smoke test com coletor desativado; `/health` e `/status` sem regressão
- [x] Autenticar CLI via `npx`, inicializar Supabase local e vincular `axlvtntjjsciqgtfitcv`
- [x] Aplicar migration `202612060001` ao projeto Supabase production e confirmar versão com `migration list --remote`
- [x] Commitar e enviar Etapa 02 à branch `main` (commit `640134b`)
- [x] Confirmar no Render Dashboard que a revisão `9497315` foi implantada
- [x] Configurar `SUPABASE_SERVICE_ROLE_KEY` privada no Render com `sb_secret` (valor não compartilhado)
- [x] Publicar correção do label real `type: "None"` para resultado zero (commit `48c2125`)
- [x] Confirmar que o Render terminou o deploy da correção (`48c2125`, incluída em `6fc560f`)
- [x] Validar uma consulta/upsert PostgREST real com o coletor
- [x] Habilitar `COLLECTOR_ENABLED=true` e observar um ciclo real, por autorização do responsável
- [ ] Verificar recuperação após reinício da aplicação com Supabase
- [x] Implementar e aplicar migration `column_no` em production (autorização específica registrada abaixo)

## Observações da fonte — 2026-12-06

- Duas consultas diretas retornaram HTTP 200 e array com 20 eventos, mais recente primeiro. A rodada mais nova mudou entre consultas.
- Uma verificação de tamanho/status via WSL retornou HTTP 200 (11.356 bytes); o corpo não foi salvo nem registrado em logs.
- Foram observados status `Resolved`, mesa `7x0b1tgh7agmf6hv` e campos de timestamps/outcome descritos em `docs/ARCHITECTURE.md`.
- O payload contém um ramo `winners`; a aplicação o descarta integralmente.
- A janela de 20 eventos foi observada, não é um limite contratual confirmado. Foi observada uma lacuna temporal de aproximadamente 115 segundos; não há confirmação de paginação, histórico ilimitado, SLA ou rate limit público.
- Snapshot posterior mostrou número zero com cor `Green` e tipo `None`; a regra foi confirmada e normalizada para `green`/`zero` somente quando número = 0.
- Os testes automatizados do repositório usam transporte e persistência de teste, além de uma validação separada de um ciclo real no Render/PostgREST.
- O conjunto automatizado executado no container PHP 8.3 reportou 21 testes aprovados. O PostgreSQL 16 foi isolado para a validação SQL; isso não substitui o teste de Supabase/PostgREST.
- Com o coletor desligado, o parser atual aceitou 20 rodadas resolvidas da resposta atual do endpoint; payload bruto não foi salvo nem exibido. Isso não comprova persistência.
- A CLI confirmou que a migration local e remota `202612060001` estão sincronizadas em production.
- A primeira ativação do worker falhou na validação de outcome com `type: "None"`; não alcançou consulta ou gravação PostgREST. A correção foi publicada e implantada, e o responsável reativou a coleta.
- Log de produção confirmou um ciclo completo: `fetched_count=20`, `submitted_count=20`, `latest_age_seconds=48`, `possible_gap_count=0`, `source_behind_checkpoint=false`. Por `ignore-duplicates`, o contador enviado não equivale a novas linhas.
- O Render implantou o commit `6fc560f`; coleta estava ativa após o deploy confirmado.

## Plataforma estatística autorizada

- [x] ColumnMapper, ColumnEngine e PatternAnalyzer: colunas, frequências observadas, streaks, alternâncias, ausências finais e transições.
- [x] RiskEngine: retorno líquido virtual, perdas/ganhos, variância e drawdown; zero tratado como perda em coluna.
- [x] ValidationEngine: split cronológico, intervalo Wilson e baseline teórico `12/37`, não preditivo.
- [x] BacktestingEngine: walk-forward cronológico com treino inicial e validação expansiva; callback vê apenas histórico anterior, sem hipótese padrão.
- [x] SimulationEngine/PerformanceTracker: exclusivamente virtual, com perdas e registro de rodadas sem decisão.
- [x] RoundMonitor: IDs repetidos, checkpoint temporal e gaps heurísticos.
- [x] Telegram: relatório observacional opt-in no worker; desativado por padrão.
- [x] AdminDashboard mínimo protegido por Bearer token forte; `/health` e `/status` inalterados.
- [x] Migration local de `column_no` e migration 003 para trilha de simulação virtual.
- [x] Aplicar exclusivamente migrations 002/003 no Supabase production — autorização explícita, incluindo waiver do backup prévio.
- [x] Mostrar análise da janela configurável e resumos das últimas 50 simulações no dashboard, quando a migration 003 existir.
- [x] Consultar sob demanda a API de resultados configurada no dashboard protegido; sem polling adicional e sem adicionar endpoint de origem.
- [ ] Configurar Telegram e token do dashboard no Render, somente por ação privada do responsável.
- [ ] Testar entrega Telegram real após configuração privada; a suíte usa transporte falso e nenhum token foi fornecido/configurado.
- Validação local desta implementação: 30 casos automatizados aprovados em PHP 8.3; migrations 001–003 aplicadas em PostgreSQL 16 descartável; build Docker e smoke `/health`, `/status`, `/admin` autorizado/401 passaram via WSL.

## CORVO IA — evolução V2 (validada; deploy Render autorizado)

- [x] `StrategyLab` avalia separadamente dez hipóteses e dois modos de exposição: MODO RISCO (uma coluna) e MODO DUPLO (duas colunas).
- [x] Walk-forward expansivo: cada decisão recebe somente observações anteriores; treinamento inicial separado da cauda fora da amostra.
- [x] Métricas diretas/G1 contabilizam stakes, acertos, perdas, ROI, drawdown e intervalos exploratórios; G1 fica exclusivamente virtual e registra ciclos/rodadas usados.
- [x] Referência de roleta europeia (`12/37` por coluna; ROI teórico `-1/37`) e Monte Carlo de escolhas aleatórias uniformes na mesma amostra OOS. Comparações não são previsões nem demonstram vantagem.
- [x] TelegramFormatter produz mensagens HTML profissionais em português, com identidade CORVO, templates descritivos/virtuais e botões opcionais de estatísticas/metodologia.
- [x] TelegramNotificationGate limita frequência em processo; SupabaseDeliveryLedger persiste chaves idempotentes entre reinícios.
- [x] Validar a implementação V2 com testes automatizados e build/smoke Docker local.
- [x] V2 commitada na `main` no commit `7f388e4`; nenhuma variável ou secret do Render foi alterada.
- Hipóteses são operacionalizações pesquisáveis dos ebooks, não promessas dos autores: alternância com interruptor = padrão A-B-A-X; camuflados usa grupos numéricos transcritos e interseção nos três resultados anteriores; exclusão avalia a coluna omitida. Definições e limitações estão em `docs/ARCHITECTURE.md`.
- Destino confirmado: projeto `axlvtntjjsciqgtfitcv`, production. Antes da execução: migration 001 presente e 98 linhas em `roulette_rounds`. Aplicadas exclusivamente 002/003; `migration list --remote` confirmou 001, 002 e 003.
- Após aplicação: 99 linhas em `roulette_rounds` (uma nova linha durante a janela de coleta), `column_mismatch_count=0`, 3 zeros com coluna NULL, 96 resultados 1–36 com coluna válida; coluna gerada STORED, constraint validada e índice presente.
- `simulation_runs` existe, está com RLS ativado, possui 4 constraints validadas e índice. A tabela está vazia no momento da verificação.
- Backup físico/PITR não existia (`backups: []`, `pitr_enabled=false`); responsável dispensou explicitamente a condição de backup, ciente do risco.
- Não há policies RLS. `service_role` bypassa RLS e ACL efetiva permite SELECT/INSERT/UPDATE/DELETE em ambas as tabelas por defaults Supabase. As migrations concedem explicitamente SELECT/INSERT, mas não revogam privilégios default; não foi feita mutação adicional de grants.
- Commit `eda2e5a` enviado à `main` para deploy Render. Após o push, `/health` e `/status` responderam HTTP 200; isso não comprova qual revisão está ativa. Render CLI indisponível e Dashboard sem sessão autenticada.
- O usuário confirmou a rotação da credencial temporária exibida pelo comando dry-run. Não repetir nem registrar credenciais.
- A fonte observada informa resultados, não estado confirmado de abertura/fechamento de apostas. Não assumir timer ou duração fixa.
- Backtest/simulação recebem callback explícito; projeções atuais são resultados de regras independentes e identificadas.
- Resultados analisados são observados da fonte; fixtures não são resultados reais. A janela observada é recente e não garante histórico completo.

## Limites operacionais permanentes

- Execução automatizada de apostas reais está fora do escopo.
- Não fabricar assertividade nem apresentar fixtures como observações reais. Projeções e recomendações de pesquisa devem identificar hipótese, rodada-base, modo e métricas avaliadas.
- Migrations de produção, credenciais, permissões externas e configuração de secrets exigem ação privada e autorização específica do responsável.
- Validar SQL somente em PostgreSQL isolado e documentar pendência de aplicação remota.

## CORVO IA V3 — projeções e ciclo persistente (implementação local)

- [x] Motor combinado registra análise histórica, walk-forward OOS, métricas separadas, baseline aleatório e referência teórica.
- [x] Projeta ranking de colunas por hipótese sobre a última rodada consolidada; saída identifica rodada-base e separa MODO RISCO/MODO DUPLO.
- [x] Dashboard GET inclui projeções somente com fonte atualizada; `POST /admin/research` executa análise detalhada protegido por Bearer.
- [x] Worker suspende publicação de análise/projeção com fonte stale ou checkpoint regressivo; Telegram tem template HTML de projeções.
- [x] Ledger persistente de idempotência usa chave determinística em `simulation_runs`, sem migration adicional; `PerformanceTracker` omite esses registros administrativos.
- [x] Validação final: 37 testes em PHP 8.3, lint em 40 arquivos PHP, migrations 001–003 em PostgreSQL 16 isolado, claim idempotente confirmado, Docker build e smoke `/health`/`/status` 200 e `/admin/research` 401 sem token.
- [x] Revisão final do diff; `render.yaml` intacto, `EBOOKS/` local preservado e fora do deploy.
- [ ] Confirmar no Render a revisão implantada e `/health`/`/status` após push.

## Ciclo operacional Telegram

Registro da implementação anterior; o ranking de 20 rodadas e o tratamento conjunto dos modos foram substituídos localmente pelo Adaptive Engine documentado em `ARCHITECTURE.md`.

- [x] Templates operacionais para resultado observado, projeção CORVO, WIN DIRETO, WIN G1, RED e relatório acumulado.
- [x] Máquina de estados pura: mantém a entrada pendente até o acerto direto, tentativa G1 ou RED; preserva totais acumulados e zera apenas a sequência após RED.
- [x] Snapshots append-only filtrados em `simulation_runs`, sem migration nova e sem alterações em variáveis do Render.
- [x] Projeção do worker usa ranking de frequência das últimas 20 rodadas consolidadas e informa o número-gatilho; é uma heurística histórica, não uma garantia de probabilidade superior.
- [x] Mensagem de projeção substitui ID da rodada por número-gatilho. Backlog é processado para manter o estado, mas não despeja mensagens de rodadas antigas.
- [x] Telemetria separa idade dos dados da duração de GET/parser para diagnosticar fonte atrasada versus consulta lenta.
- [ ] Validar mensagens ponta a ponta no Render/Telegram após o próximo deploy.
