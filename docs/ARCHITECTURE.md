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
- `StrategyLab` contém onze hipóteses explícitas e emite uma execução independente para cada combinação hipótese/modo. `frequencia_janela` ordena as colunas pela frequência da janela móvel configurada, cujo padrão é 50; `transicao_coluna` ordena pelo destino mais comum após a última coluna não-zero. Permanência segue a última coluna; alternância exige duas colunas diferentes e testa a anterior; interruptor usa A-B-A-X e testa B quando X não é B; permanência dupla/tripla exige streak igual; distribuição após zero seleciona 2/3 (ou 2 no MODO RISCO); exclusão omite a última coluna e ordena as duas restantes por frequência na janela anterior de até 12; camuflados numéricos seleciona os alvos do ebook presentes nos três números anteriores e ordena colunas pela cobertura dos membros do grupo.
- `frequencia_minima_gatilho` usa exatamente as últimas 50 rodadas, incluindo a rodada-base: zero é contado separadamente e não pertence a coluna. Se houver uma única coluna menos frequente e ela tiver acabado de ocorrer, a hipótese exclui essa coluna e cobre as outras duas. O MODO RISCO escolhe, entre as restantes, a de maior frequência; empate entre essas duas favorece o menor número da coluna. Empate pela frequência mínima, zero na rodada-base ou menos de 50 rodadas tornam essa hipótese inconclusiva. A hipótese pós-zero é independente.
- Os dois modos contam aposta virtual unitária por coluna. No G1, uma perda abre no máximo uma tentativa na rodada observada seguinte, repetindo a seleção e dobrando stake por coluna; não há ciclos sobrepostos. Fim da amostra sem rodada seguinte é marcado como não resolvido. O ROI usa todo o stake, não a taxa acumulada de recuperação.
- A comparação aleatória usa escolhas uniformes de 1 ou 2 colunas nas mesmas rodadas reais OOS; o baseline teórico é `12/37` ou `24/37` de hit e ROI `-1/37`. Intervalos de ROI são aproximações exploratórias; onze hipóteses e dois modos aumentam risco de falsos positivos. Cada seleção atual é um ranking algorítmico, acompanhado dos resultados OOS disponíveis; não implica certeza. As regras dos ebooks são hipóteses operacionalizadas para pesquisa; especialmente “interruptor” e “camuflados” exigem confirmação conceitual do responsável.

## CORVO IA V3 — Adaptive Engine

- O worker recalcula as hipóteses da rodada atual usando 50 observações, inclusive com Telegram desligado, e compara cada combinação hipótese/modo em até 5.000 rodadas persistidas. Backtests usam apenas dados anteriores a cada decisão hipotética e são explicitamente retrospectivos; não são registros de decisões feitas ao vivo.
- O ranking de cada modo é independente. São expostos acertos/perdas diretos, resultados G1, ROI, drawdown e intervalos históricos e recentes; a janela recente cobre 50 **rodadas observadas**, não 50 sinais. O escore soma ROI direto histórico/recente (25% cada), ROI G1 histórico/recente (15% cada), limites inferiores IC95 direto histórico (10%) e recente (5%) relativos ao ponto de equilíbrio, e penaliza drawdown histórico/recente (2,5% cada, normalizados pelo valor apostado). Componentes amostrais são reduzidos por `n/(n+20)`; ausência de amostra é neutra. O escore é apenas uma ordenação heurística, não probabilidade ou certificação.
- Um filtro separado mantém pelo menos 200 tentativas OOS por hipótese/modo e limite inferior de Wilson com ajuste Bonferroni para as 22 combinações, superior ao equilíbrio de 1/3 ou 2/3. Cada modo é avaliado sem exigir aprovação do outro. Esse filtro é exploratório: por reavaliações sucessivas, seleção adaptativa e possível dependência temporal, sua passagem não certifica vantagem. As projeções são classificadas como experimentais e virtuais independentemente da frequência ou do filtro.
- O ciclo operacional usa exclusivamente MODO DUPLO. Uma perda direta permanece registrada mesmo que G1 acerte; nenhum novo ciclo inicia enquanto o duplo aguarda G1. Após a resolução direta ou de G1, pode-se projetar imediatamente, sem cooldown fixo. O histórico anterior e os contadores de MODO RISCO são preservados no banco, mas esse modo não gera novos eventos operacionais ou mensagens. Com fonte saudável, armazenamento disponível e alguma hipótese acionada, a intenção é iniciar outra projeção após no máximo dois resultados; falhas, lacunas, ausência de sinal, atraso da fonte, indisponibilidade de entrega ou suspensão do serviço impedem prometer cadência.
- Cada nova decisão ou continuação G1 é primeiro gravada em `simulation_runs` como `corvo_cycle_decision`; somente após confirmação dessa escrita o checkpoint `corvo_operational_cycle` recebe o horário de confirmação e é gravado. O primeiro registro contém as escolhas/ordenação compactas de todas as hipóteses e os estágios pendentes; o checkpoint conserva métricas resumidas de comparação. Antes de pontuar um resultado, o ciclo exige confirmação anterior ao horário de liquidação do resultado. Uma lacuna, decisão legada sem confirmação, confirmação tardia ou G1 recuperado depois de já liquidado abandona a parte não verificável sem inventar WIN ou RED. Perdas diretas já verificadas permanecem no histórico. No backlog não são geradas projeções retroativas; o worker retoma a partir da rodada atual. A comparação de timestamps depende de relógios suficientemente sincronizados; o banco não oferece trilha imutável contra a role privilegiada.
- A auditoria adiciona duas linhas por rodada processada, além de eventuais claims Telegram. Em fixture sintética com 5.000 rodadas, o estado JSON não comprimido mediu aproximadamente 37 KiB; o consumo real do PostgreSQL varia com compressão, índices e sinais. Monitorar capacidade do Supabase antes de qualquer deploy; não foi configurada retenção nem exclusão de histórico.
- As prévias de pesquisa do dashboard são identificadas como experimentais e não são decisões operacionais. Os totais legados do MODO DUPLO são preservados, mas excluídos dos contadores públicos de ciclos confirmados. Os contadores anteriores do MODO RISCO permanecem separados e não são incrementados pelo novo ciclo. Os valores financeiros acumulados no estado operacional começam no Adaptive Engine; registros antigos permanecem nos snapshots anteriores. A configuração operacional pressupõe um único worker ativo por mesa: a unicidade do checkpoint da rodada reduz duplicatas, mas não implementa lock distribuído entre réplicas independentes.

## Telegram e dashboard

- `TELEGRAM_REPORTS_ENABLED=false` por padrão. `TelegramFormatter` gera HTML com escape de conteúdo e identidade CORVO, publicando exclusivamente seleções e resultados do MODO DUPLO. As mensagens usam o rodapé definido pelo responsável; OOS, IC95, ROI e identificadores de estratégias ficam no dashboard protegido. `TELEGRAM_STATISTICS_URL`/`TELEGRAM_METHODOLOGY_URL` (HTTPS) configuram botões inline. `SupabaseDeliveryLedger` grava uma chave idempotente determinística em `simulation_runs`, tabela existente da migration 003; eventos `delivery_claim` são excluídos dos resumos de desempenho.
- As mensagens de texto do worker incluem um botão inline `🪶 JOGUE AQUI 🎰` com o link público de afiliado fornecido pelo responsável; os botões opcionais de estatísticas e metodologia permanecem em uma linha separada. Nenhuma variável ou credencial adicional é necessária.
- As quatro artes locais são incluídas na imagem como figurinhas WebP: projeção 👀, G1 pendente 🤔, WIN DIRETO 🎉 e RED 😢. Cada figurinha precede sua mensagem e o bot tenta reagir a ambas. WIN G1 🤝 e relatório 🫡 usam somente mensagem e reação. As reações dependem das permissões e da configuração do chat; nenhuma figurinha é automaticamente registrada como pacote.
- Falhas de figurinha ou reação não bloqueiam a tentativa de envio do texto. Os envios de mensagens do ciclo são espaçados em pelo menos um segundo no worker. Usam uma tentativa por requisição não idempotente, além do claim durável já existente; uma falha ambígua pode resultar em entrega parcial e não é repetida automaticamente. Para projeção e G1 pendente, a fonte é verificada antes da figurinha e novamente antes do texto; se avançar entre os dois, a exclusão da figurinha já enviada é tentada, sem garantia de sucesso.
- O aviso de fonte indisponível usa somente a foto `assets/telegram/notices/source-unavailable.png`, sem legenda nem botões, seguida de uma tentativa de reação ⚡. A arte escolhida pelo responsável apresenta uma mensagem de gestão e não descreve a indisponibilidade; o diagnóstico técnico permanece nos logs. As chaves duráveis por janela de 15 minutos são preservadas, a foto tem uma tentativa e falhas não geram texto alternativo.
- `GET /admin` exige Bearer token de ao menos 32 caracteres via `ADMIN_DASHBOARD_TOKEN`; sem configuração/autorização responde 401. Exibe configuração e tenta ler checkpoint do banco, sem expor credenciais.
- A cada acesso autenticado, o dashboard consulta a mesma URL de resultados configurada, valida frescor da API e do checkpoint Supabase, e mostra análise da janela, métricas e projeções se ambas as fontes estão frescas.
- `POST /admin/research` exige o mesmo Bearer e roda a avaliação walk-forward sob demanda, persistindo uma trilha por hipótese/modo antes de responder. Não altera `/health`/`/status`.
- `ResearchEvaluationEngine` operacionaliza as onze regras, calcula frequências walk-forward para cada modo e emite prévias experimentais associadas a métricas OOS, intervalo, baseline aleatório e comparação teórica.

O coletor é desativado por padrão (`COLLECTOR_ENABLED=false`). `/health` e `/status` continuam sem dependências externas. Render Free pode suspender serviços e não promete polling contínuo; não há mecanismos para contornar isso.
