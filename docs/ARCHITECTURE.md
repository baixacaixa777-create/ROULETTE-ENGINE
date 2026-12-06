# Arquitetura

## Componentes

```text
public/router.php                         Front controller; mantém /health e /status
src/Http/                                 Respostas e controladores HTTP
src/Infrastructure/Http/                 Transporte HTTP, timeout e retry/backoff
src/Roulette/Domain/                      Modelo e validação estrita de rodadas
src/Roulette/Source/                      Cliente para a fonte configurada
src/Persistence/                          Repositório Supabase via PostgREST
src/Collector/                            Coleta, frescor e detecção heurística de lacunas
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
4. As rodadas são ordenadas cronologicamente e timestamps são normalizados para UTC.
5. O coletor compara timestamps recebidos ao checkpoint PostgreSQL e detecta resposta antiga, regressão da fonte e intervalos acima do limiar configurado.
6. O repositório envia somente os campos permitidos ao Supabase REST (`/rest/v1/roulette_rounds`), com `round_id` como conflito único e `ignore-duplicates`. Uma nova inicialização relê o checkpoint e repete com segurança o lote recente.

Não existe fallback em arquivo ou dados sintéticos. Falhas deixam o banco inalterado e são registradas sem payload, URLs completas ou segredos.

## Banco e segurança

O PostgreSQL/Supabase é a persistência durável. `round_id` é chave primária; índices apoiam checkpoint por mesa/tempo e consultas por coleta. A migration habilita RLS sem políticas públicas e concede SELECT/INSERT ao papel `service_role`; a chave correspondente fica exclusivamente em variável de ambiente privada.

O coletor é desativado por padrão (`COLLECTOR_ENABLED=false`). `/health` e `/status` continuam sem dependências externas. Render Free pode suspender serviços e não promete polling contínuo; não há mecanismos para contornar isso.
