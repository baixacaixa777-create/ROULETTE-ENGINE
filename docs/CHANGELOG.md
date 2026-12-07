# Changelog

## Unreleased — Telegram MODO DUPLO

- Publicações e ciclo operacional restritos ao MODO DUPLO: WIN DIRETO, G1 PENDENTE, WIN G1 ou RED com relatório; apenas um contador público de WINs e um de REDs.
- Histórico e contadores anteriores do MODO RISCO são mantidos separados; pendências antigas desse modo são retiradas do ciclo sem gerar WIN ou RED.
- OOS, IC95, ROI e identificadores permanecem no dashboard protegido. O rodapé e a mensagem inicial seguem o texto definido pelo responsável; o motor de pesquisa e a janela de 50 rodadas não foram alterados.

## Unreleased — CORVO IA V3 Adaptive Engine

- Ranking heurístico independente por hipótese/modo, com janela de 50 rodadas, comparação histórica e recente, ROI direto/G1, drawdown e intervalos. O filtro OOS continua separado e não certifica vantagem sob reavaliações sucessivas.
- Nova hipótese `frequencia_minima_gatilho`: ocorrência da única coluna menos frequente na janela completa aciona exclusão dessa coluna; empate é inconclusivo e zero é separado. O pós-zero continua independente.
- Ciclos virtuais contam diretamente cada modo, sem sobreposição e sem cooldown após G1. Persistência prévia das decisões e confirmação temporal evitam pontuar projeções retroativas ou G1 já liquidado.
- Publicações de projeção são identificadas como experimentais; startup, identidade CORVO e infraestrutura existentes são mantidos. Cadência de até dois resultados é um objetivo operacional condicionado à saúde da fonte, da persistência e da entrega, não uma garantia estatística ou de disponibilidade.
- Alteração exclusivamente local; nenhuma migration, variável, secret, deploy ou publicação real foi executada.

## Ciclo operacional CORVO

- Substitui o cartão genérico de pesquisa do worker por resultado observado, projeção operacional com rodada-base, WIN DIRETO, WIN G1, RED e relatório acumulado.
- Persiste snapshots de estado append-only em `simulation_runs`; sequência e totais sobrevivem a reinícios sem migration adicional.
- A seleção da projeção usa a frequência das 20 rodadas observadas anteriores; a mensagem não apresenta esse ranking como garantia de acerto.
- A projeção exibe “Entrada após” com o número-gatilho. Se o worker acumular várias rodadas, processa os estados em ordem, mas só publica mensagens da rodada mais recente.
- Logs registram idade da última rodada e latência da consulta/parsing da API.

## Unreleased — CORVO IA V3

- Acrescentado `ResearchEvaluationEngine`: análise histórica, walk-forward por estratégia/modo e projeção de ranking baseada na última rodada liquidada.
- Catálogo com dez hipóteses independentes, avaliadas em MODO RISCO e MODO DUPLO, com G1 virtual, baseline e comparação teórica.
- Dashboard protegido expõe projeções quando a fonte está fresca e oferece `POST /admin/research` para avaliação detalhada.
- Worker bloqueia análise/publicação quando a fonte está stale ou regressiva; Telegram recebe template HTML por hipótese/modo.
- Adicionado `SupabaseDeliveryLedger` com chave determinística em `simulation_runs`; nenhuma migration adicional é necessária.
- Validação final: 37 testes PHP 8.3, PHP lint, PostgreSQL 16 isolado para migrations 001–003/idempotência, Docker build e smoke HTTP. Nenhuma migration adicional nem mutação Supabase production.
- Deploy V3 autorizado após validação concluída; preservar todas as variáveis/secrets Render.

## 2026-12-06 — Etapa 02 (implementação e validação)

- Consultado diretamente o endpoint configurado duas vezes: HTTP 200, array JSON com 20 eventos recentes e atualização entre snapshots.
- Implementado cliente HTTP com timeout, retries limitados, backoff exponencial e respeito a `Retry-After`.
- Implementados parser/validação estritos, seleção da mesa configurada, ordenação UTC, stale/gap detection e filtro de campos.
- Implementado repositório Supabase PostgREST idempotente por `round_id` e migration PostgreSQL com RLS, grants, checks e índices.
- Adicionado worker de coleta ao Supervisor, desativado por padrão via configuração e Blueprint.
- Criados testes com fixtures sintéticas explicitamente identificadas; executados em container PHP 8.3. A integração com serviço Supabase real não foi possível sem CLI/sessão/credenciais.
- CLI Supabase não está instalada no Ubuntu WSL. `login`, `init`, `link`, aplicação da migration remota e deploy Stage 02 permanecem pendentes.
- A resposta da fonte contém `winners`; nenhum dado individual é armazenado/logado. Não foi confirmada paginação histórica nem limite/SLA público.
- Resultado desta validação local: 17 testes automatizados passaram; build Docker e smoke test com coletor desativado passaram. A migration foi aplicada em PostgreSQL 16 de teste isolado; unicidade, check de número e persistência de fixture sintética após restart foram verificados.
- `/health` e `/status` do serviço Render informado responderam HTTP 200 durante a checagem; Blueprint validado por parse YAML e revisão documental, não pelo Render CLI.

## 2026-12-06 — Supabase production e publicação

- CLI Supabase autenticada via `npx`; projeto `axlvtntjjsciqgtfitcv` inicializado/vinculado.
- Migration `202612060001_create_roulette_rounds.sql` aplicada ao Supabase production; `migration list --remote` confirmou a versão.
- Etapa 02 commitada e enviada à branch `main` no commit `640134b`; URL pública Supabase adicionada ao Blueprint.
- `/health` e `/status` no Render responderam HTTP 200 após o push; isso não confirma revisão implantada nem persistência.
- O responsável configurou `sb_secret` como variável privada no Render, sem compartilhar o valor.
- A primeira ativação falhou na validação de outcome por causa do label de zero `type: "None"`; o erro ocorreu antes de qualquer chamada ao repositório, sem persistência. O parser foi corrigido no commit `48c2125`, implantado em `6fc560f`.
- O cliente usa `sb_secret` somente via `apikey`; a chave legada `service_role` continua compatível.
- Um evento zero da fonte usa `type: "None"` e cor `Green`; o parser converte esse label em paridade `zero` apenas para número 0. Cor/paridade são derivadas do número somente quando ausentes, e rótulos presentes continuam validados.
- Após a correção, suíte atual: 21 testes aprovados; build Docker passou. Com coleta desligada, o parser foi aplicado diretamente à resposta atual e aceitou 20 rodadas; nenhum payload bruto foi registrado.
- Após a confirmação do deploy, o responsável reativou a coleta. O Render registrou um ciclo real completo com 20 rodadas enviadas ao PostgREST, última rodada com 48s, zero lacunas detectadas e sem regressão do checkpoint. `submitted_count` pode incluir duplicatas ignoradas.
- A persistência real foi exercitada com sucesso; sobrevivência a reinício da aplicação no Supabase production ainda não foi verificada.

## 2026-12-06 — classificação de coluna

- Adicionada a classificação europeia determinística ao modelo: 1–36 pertencem às colunas 1–3; zero não pertence a coluna.
- Adicionada migration PostgreSQL com `column_no` gerado pelo banco, backfill automático das linhas existentes, check de integridade e índice por mesa/coluna/tempo.
- Nenhuma estratégia, previsão, recomendação de aposta ou temporizador foi implementado.

## Unreleased — plataforma estatística modular

- Adicionados ColumnMapper, ColumnEngine, PatternAnalyzer, RoundMonitor, RiskEngine e ValidationEngine para estatística exclusivamente descritiva por colunas, com split cronológico e intervalo de Wilson.
- Adicionados BacktestingEngine e SimulationEngine com callbacks explícitos, sem estratégia padrão; a simulação é somente virtual e preserva perdas e rodadas sem decisão.
- Adicionados PerformanceTracker e SupabaseSimulationRepository; migration `202612060003` registra runs `virtual_only`, mesa, registros e métricas.
- Worker publica um relatório descritivo Telegram apenas quando `TELEGRAM_REPORTS_ENABLED=true` e há novas rodadas posteriores ao checkpoint. Default permanece false; credenciais privadas.
- Adicionado `GET /admin`, protegido por Bearer token (mínimo 32 caracteres), mostrando checkpoint e histórico de simulações quando configurados. `/health`/`/status` permanecem sem dependências externas.
- Adicionado carregamento cronológico de histórico Supabase e `ColumnResearchService` para análise, backtest e execução virtual auditável sobre resultados persistidos.
- Dashboard consulta sob demanda a API configurada, mostra idade do resultado observado, análise da janela e resumos das últimas 50 simulações quando disponíveis. A fonte fornece resultados, não estado da janela de apostas.
- Validação: 30 testes automatizados passaram; migrations 001–003 aplicadas em PostgreSQL 16 isolado; build Docker e smoke `/health`, `/status`, `/admin` (autorizado e sem token) passaram via WSL.
- Migrations 002/003 foram aplicadas ao Supabase production conforme autorização descrita abaixo. Nenhum secret foi alterado.
- Escrita/leitura real de simulações ainda não foi exercitada; a tabela production está vazia. Envio Telegram real não foi testado e permanece opt-in.
- O responsável autorizou exclusivamente migrations 002/003 e dispensou explicitamente o backup prévio, ciente de `backups: []`/PITR desativado.
- Aplicadas migrations 002/003 no projeto `axlvtntjjsciqgtfitcv` production; migration list confirmou 001–003. Antes: 98 rodadas. Depois: 99 (uma nova coleta durante a janela), zero inconsistências de `column_no`, 3 zeros NULL e 96 números com coluna 1–3.
- Validado: tabela `simulation_runs`, 4 constraints e índices presentes; RLS ativado em ambas. Não há policies; `service_role` bypassa RLS e privilégios efetivos incluem SELECT/INSERT/UPDATE/DELETE por ACL default do Supabase. Nenhuma alteração adicional de grants foi feita.
- Commit `eda2e5a` enviado à `main` para deploy Render; `/health` e `/status` responderam HTTP 200 após o push. A revisão ativa não foi verificada porque Render CLI não está disponível e o Dashboard exigiu login.
- CLI dry-run exibiu uma credencial temporária no diagnóstico; o responsável confirmou rotação. O valor não foi retido em documentação.

## 2026-12-06 — validação 01.1

- Build e execução Docker validados com Docker Engine via Ubuntu WSL; nenhuma ferramenta foi reinstalada no WSL.
- Testados `/health` (200), `/status` (200) e rota inexistente (404); testes PHP passaram dentro de container.
- Verificados processos, logs HTTP/worker e encerramento SIGTERM; worker finalizou cooperativamente com código 0.
- Corrigido logger para usar streams `php://stdout`/`php://stderr`, evitando erro fatal do SAPI HTTP sem constantes CLI.
- Habilitada extensão `pcntl` na imagem para o worker capturar sinais e encerrar corretamente.
- Reforçado `.gitignore` para diretório de segredos, credenciais JSON, chaves e certificados.
- Revisado `render.yaml` pela referência de Blueprint do Render: runtime Docker, plano Free e health check `/health`.
- Repositório GitHub publicado em `https://github.com/baixacaixa777-create/ROULETTE-ENGINE.git`, branch `main`, commit inicial `86d2b44`.
- Deploy no Render segue pendente de autenticação e criação do serviço pelo responsável.

## Unreleased — infraestrutura inicial

- Estrutura PHP 8.3 com Composer e rotas básicas de saúde/diagnóstico.
- Container Docker com Supervisor, servidor HTTP e worker de diagnóstico.
- Logs JSON com timestamp e saída para stdout/stderr.
- Blueprint Render Free e testes automatizados de HTTP.
- Documentação de arquitetura, roadmap, deploy e regras de desenvolvimento.
