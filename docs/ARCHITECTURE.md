# Arquitetura

## Componentes

```text
public/router.php                         Front controller; mantém /health e /status
src/Http/                                 Respostas e controladores HTTP
src/Infrastructure/Http/                 Transporte HTTP, timeout e retry/backoff
src/Roulette/Domain/                      Modelo e validação estrita de rodadas
src/Roulette/Statistics/                  ColumnMapper, padrões, risco, validação, backtest e simulação
src/Roulette/Source/                      Cliente para a fonte configurada
src/Persistence/                          Repositório Supabase via PostgREST
src/Collector/                            Coleta, monitoramento de IDs, frescor e lacunas heurísticas
src/Telegram/                              Publicação de relatórios observacionais opt-in
bin/collector-worker.php                  Worker de coleta supervisionado
bin/diagnostic-worker.php                 Worker de diagnóstico existente
supabase/migrations/                      Migration SQL PostgreSQL/Supabase
```

## Fonte e contrato observado

A fonte configurada é a URL fornecida pelo responsável:

`https://data.spinlytics.workers.dev/proxy/svc-evolution-game-events/api/immersiveroulette?last=true`

Em duas consultas diretas em 2026-12-06, a resposta foi um array JSON com 20 eventos, mais recente primeiro. Foram observados `id`, `data.startedAt`, `data.settledAt`, `data.status`, `data.gameType`, `data.table.id`, `data.table.name`, `data.result.outcome.number`, `.color` e `.type`. A status final observada foi `Resolved`; o ID da mesa configurada é `7x0b1tgh7agmf6hv`. A rodada mais recente mudou entre as consultas, mas isso não constitui garantia de tempo real ou SLA.

O payload também contém dados `winners` com screen names e valores. O parser não os transforma em domínio, não os envia ao banco e não os escreve em logs. Só os campos da migration são persistidos.

Os snapshots observados tinham 20 eventos, indicando uma janela recente limitada, mas não provando o limite ou paginação oficial. Foi observada uma diferença de cerca de 115 segundos entre dois `settledAt` consecutivos em um snapshot. `COLLECTOR_GAP_THRESHOLD_SECONDS` gera alertas heurísticos; não determina com certeza se houve uma rodada perdida. Se a indisponibilidade exceder a janela que a fonte ainda retorna, não há mecanismo conhecido para recuperar o histórico ausente.

Um snapshot posterior continha eventos de número zero com cor `Green` e tipo `None`. O parser normaliza `None` para `zero` somente para o número 0; quando cor/paridade não são fornecidas, deriva esses rótulos do número pela convenção de roleta europeia. Rótulos fornecidos continuam sendo validados contra o número.

## Fluxo do coletor

1. O worker consulta a fonte no intervalo configurado, com timeout e retry limitado para falhas de transporte, HTTP 408/429 e 5xx; o atraso entre tentativas cresce exponencialmente e respeita `Retry-After` numérico.
2. A resposta deve ser JSON array. Apenas registros `Resolved` da mesa configurada são considerados.
3. Número (0–36) é obrigatório. Cor europeia e paridade são derivadas deterministicamente quando ausentes; valores fornecidos são validados em conjunto. Para zero, `None` da fonte é normalizado para `zero`; outras inconsistências rejeitam a resposta sem persistência.
4. A coluna europeia é derivada como `((number - 1) % 3) + 1` para 1–36; zero não pertence a coluna (`null`). O PostgreSQL a persiste como coluna gerada `column_no`, inclusive para linhas históricas.
5. As rodadas são ordenadas cronologicamente e timestamps são normalizados para UTC.
6. O coletor compara timestamps recebidos ao checkpoint PostgreSQL e detecta resposta antiga, regressão da fonte e intervalos acima do limiar configurado.
7. O repositório envia somente os campos permitidos ao Supabase REST (`/rest/v1/roulette_rounds`), com `round_id` como conflito único e `ignore-duplicates`. Uma nova inicialização relê o checkpoint e repete com segurança o lote recente.
8. `RoundMonitor` compara IDs conhecidos no lote e checkpoint temporal; gaps são heurísticos, pois a fonte não garante paginação completa.

Não existe fallback em arquivo ou dados sintéticos. Falhas deixam o banco inalterado e são registradas sem payload, URLs completas ou segredos.

## Banco e segurança

O PostgreSQL/Supabase é a persistência durável. `round_id` é chave primária; índices apoiam checkpoint por mesa/tempo, consultas por coleta e histórico por coluna. Migration 002 cria `column_no` como coluna gerada do número; migration 003 cria armazenamento de simulações virtuais. Ambas foram aplicadas em production após autorização específica. RLS está habilitado e não há policies. A role `service_role` possui `BYPASSRLS` e a ACL efetiva permite SELECT/INSERT/UPDATE/DELETE por defaults Supabase; a credencial fica exclusivamente privada. A aplicação de simulação só usa INSERT, mas o banco não impõe imutabilidade contra essa role.

A classificação por coluna é um atributo descritivo do resultado. As projeções V3 aplicam regras explícitas à história consolidada; não representam estado confirmado da janela de apostas nem garantia de resultado.

## Estatística, backtest e simulação

- `ColumnEngine` agrega uma janela configurável de resultados resolvidos; `PatternAnalyzer` calcula contagens, frequências observadas, streaks, alternâncias entre colunas não-zero, ausências finais/máximas e matriz de transições. Zero é separado das três colunas.
- `ValidationEngine` faz split cronológico e intervalo de Wilson; baseline nominal de hit em coluna é `12/37` (roleta europeia single-zero), como comparação teórica, não previsão.
- `BacktestingEngine` usa walk-forward com janela de treino inicial e validação expansiva cronológica. A callback recebe somente histórico anterior; nenhum modelo/estratégia é embutido. `SimulationEngine` aplica a mesma separação e registra cada rodada, inclusive sem decisão e perdas. Retorno virtual de uma unidade em coluna é +2 se acerta e −1 se erra, inclusive zero.
- `RiskEngine` informa net units, retorno sobre stake, média, variância, perdas, ganhos e drawdown. Métricas são amostrais e não garantem desempenho futuro.
- `PerformanceTracker` valida execuções `virtual_only`; `SupabaseSimulationRepository` grava relatórios completos na tabela da migration 003. Eventos internos de dedupe também são gravados ali como `delivery_claim` e filtrados dos resumos de desempenho.
- `StrategyLab` contém dez hipóteses explícitas e emite uma execução independente para cada combinação hipótese/modo. Além das regras abaixo, `frequencia_janela` ordena as colunas pela frequência das últimas 12 rodadas, e `transicao_coluna` ordena pelo destino mais comum após a última coluna não-zero. Permanência segue a última coluna; alternância exige duas colunas diferentes e testa a anterior; interruptor usa A-B-A-X e testa B quando X não é B; permanência dupla/tripla exige streak igual; distribuição após zero seleciona 2/3 (ou 2 no MODO RISCO); exclusão omite a última coluna e ordena as duas restantes por frequência na janela anterior de até 12; camuflados numéricos seleciona os alvos do ebook presentes nos três números anteriores e ordena colunas pela cobertura dos membros do grupo. Empates são determinísticos.
- Os dois modos contam aposta virtual unitária por coluna. No G1, uma perda abre no máximo uma tentativa na rodada observada seguinte, repetindo a seleção e dobrando stake por coluna; não há ciclos sobrepostos. Fim da amostra sem rodada seguinte é marcado como não resolvido. O ROI usa todo o stake, não a taxa acumulada de recuperação.
- A comparação aleatória usa escolhas uniformes de 1 ou 2 colunas nas mesmas rodadas reais OOS; o baseline teórico é `12/37` ou `24/37` de hit e ROI `-1/37`. Intervalos de ROI são aproximações exploratórias; dez hipóteses e dois modos aumentam risco de falsos positivos. Cada seleção atual é um ranking algorítmico, acompanhado dos resultados OOS disponíveis; não implica certeza. As regras dos ebooks são hipóteses operacionalizadas para pesquisa; especialmente “interruptor” e “camuflados” exigem confirmação conceitual do responsável.

## Telegram e dashboard

- `TELEGRAM_REPORTS_ENABLED=false` por padrão. `TelegramFormatter` gera HTML com escape de conteúdo, identidade CORVO, mensagens em português e modelos de observação, projeção por estratégia/modo, simulação, parcial, diário e indisponibilidade de API. `TELEGRAM_STATISTICS_URL`/`TELEGRAM_METHODOLOGY_URL` (HTTPS) configuram botões inline. `SupabaseDeliveryLedger` grava uma chave idempotente determinística em `simulation_runs`, tabela existente da migration 003; eventos `delivery_claim` são excluídos dos resumos de desempenho.
- `GET /admin` exige Bearer token de ao menos 32 caracteres via `ADMIN_DASHBOARD_TOKEN`; sem configuração/autorização responde 401. Exibe configuração e tenta ler checkpoint do banco, sem expor credenciais.
- A cada acesso autenticado, o dashboard consulta a mesma URL de resultados configurada, valida frescor da API e do checkpoint Supabase, e mostra análise da janela, métricas e projeções se ambas as fontes estão frescas.
- `POST /admin/research` exige o mesmo Bearer e roda a avaliação walk-forward sob demanda, persistindo uma trilha por hipótese/modo antes de responder. Não altera `/health`/`/status`.
- `ResearchEvaluationEngine` operacionaliza dez regras, calcula frequências walk-forward para cada modo e emite seleções/rankings atuais associados a métricas OOS, intervalo, baseline aleatório e comparação teórica.

O coletor é desativado por padrão (`COLLECTOR_ENABLED=false`). `/health` e `/status` continuam sem dependências externas. Render Free pode suspender serviços e não promete polling contínuo; não há mecanismos para contornar isso.
