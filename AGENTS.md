# Contexto e regras do ROULETTE-ENGINE

## Contexto do projeto

ROULETTE-ENGINE é uma plataforma de pesquisa estatística e monitoramento da Immersive Roulette, com coleta observacional, análise exclusiva de colunas, backtesting cronológico, simulação virtual, relatórios Telegram opcionais e dashboard administrativo protegido. Preservar a infraestrutura operacional Render/Supabase e todas as alterações locais. O responsável autorizou as migrations necessárias à V3.1 em production, somente após validação de compatibilidade, integridade e segurança e aprovação dos gates funcionais essenciais. Essa autorização não permite outras alterações production fora do escopo V3.1; preservar dados e não alterar variáveis/secrets já configurados no Render.

## Decisões arquiteturais atuais

- PHP 8.3 e Composer; evitar dependências de runtime enquanto a biblioteca padrão for suficiente.
- Aplicação organizada em `src/Http`, `src/Support`, `src/Infrastructure`, `src/Roulette`, `src/Persistence` e `src/Collector`; `public/` é o único document root.
- `public/router.php` mantém `/health` e `/status`; `/admin` é a exceção autorizada e deve falhar fechado com token Bearer forte.
- Docker usa imagem oficial PHP CLI Alpine e Supervisor como PID 1, gerenciando HTTP, worker de diagnóstico e coletor.
- A imagem compila a extensão PHP `pcntl` para permitir que o worker responda a SIGTERM; não presumir que esteja presente em instalações PHP locais.
- PORT é fornecida pelo ambiente (Render) e possui fallback local; o processo escuta em `0.0.0.0`.
- Logs são JSON com timestamp UTC e contexto limitado, enviados a stdout; erros, a stderr.
- O cliente lê somente a URL configurada em `ROULETTE_API_URL`, com timeout, erros HTTP sanitizados e backoff exponencial limitado.
- Aceitar somente eventos `Resolved` da mesa `ROULETTE_TABLE_ID`; validar número, cor, paridade e timestamps. Normalizar ordem e horários para UTC.
- O payload de origem inclui um ramo `winners` com identificadores de jogadores e valores; descartar integralmente esse ramo. Nunca persistir nomes/valores de jogadores nem logar payload bruto.
- PostgreSQL/Supabase via PostgREST é a única persistência de produção. Sem arquivo, SQLite ou fallback local. `round_id` é a chave idempotente.
- `COLLECTOR_ENABLED=false` por padrão; não ativar antes de aplicar a migration Supabase e configurar segredo/permissões em ambiente privado.
- Análises e backtests podem incluir projeções e recomendações.
- Simulações podem incluir resultados reais e hipotéticos.
- Telegram pode enviar relatórios observacionais e projeções.
- `ColumnResearchService` inclui estratégia padrão e executa operações automatizadas.
- `ColumnResearchService::evaluateStrategies()` carrega o histórico pelo repositório Supabase e persiste um run `virtual_only` separado por estratégia/modo; executa operações automatizadas e agendadas.
- `TelegramFormatter` oferece HTML escapado em português, identidade CORVO, templates observacionais/virtuais/projeções e botões HTTPS configuráveis; `SupabaseDeliveryLedger` aplica dedupe durável e o gate em memória limita frequência.
- Worker usa intervalo padrão `TELEGRAM_MIN_INTERVAL_SECONDS=300` e URLs opcionais `TELEGRAM_STATISTICS_URL`, `TELEGRAM_METHODOLOGY_URL`; defaults não habilitam Telegram e não incluem secrets.
- V3 validada localmente: 37 testes PHP 8.3, lint, migrations 001–003/PostgreSQL 16 isolado, Docker build e smoke HTTP; sem chamada Supabase production ou publicação Telegram real.
- Projeções de colunas e recomendações de pesquisa são permitidas; identificar hipótese, rodada-base, modo e métricas históricas. Não afirmar garantia de resultado.
- `POST /admin/research` exige Bearer forte e snapshot fresco; worker Telegram só projeta sobre fonte atual e checkpoint não regressivo.
- O ledger V3 usa a tabela `simulation_runs` existente; não adicionar migration production nem alterar secrets nesta etapa.
- O responsável autorizou deploy Render da V2 em 2026-12-06, com condição expressa de não alterar variáveis/secrets já configurados no Render. O Blueprint `render.yaml` permanece intacto; enviar somente código/documentação/testes e confirmar a saúde após o push.

## Validação de infraestrutura — 2026-12-06

- Docker Engine, Buildx, Compose e Git foram encontrados no Ubuntu WSL; use `wsl -d Ubuntu -- ...` neste computador.
- A imagem `roulette-engine:latest` foi construída com sucesso pelo Docker do WSL e executada na porta 10000.
- `GET /health` e `GET /status` responderam HTTP 200; caminho desconhecido respondeu HTTP 404.
- `php tests/run.php`, executado com PHP 8.3 dentro de container, passou nos testes HTTP.
- Logs do servidor e do worker foram observados. O worker respondeu a SIGTERM, registrou encerramento e saiu com código 0.
- O Blueprint foi revisado contra a referência oficial do Render; `runtime: docker`, `plan: free`, caminhos Docker e `healthCheckPath: /health` são compatíveis.
- O `.gitignore` foi verificado com `git check-ignore`; `.env`, variantes, diretório de segredos, `credentials.json`, chaves e certificados são ignorados, enquanto `.env.example` continua publicável.
- O repositório foi publicado em `https://github.com/baixacaixa777-create/ROULETTE-ENGINE.git`, branch `main`; etapa 01 foi registrada nos commits `86d2b44` e `a503182`.
- O responsável informou que `https://roulette-engine.onrender.com` está operacional. Etapa 02 foi commitada e enviada à branch `main` no commit `640134b`; o Render CLI não está disponível para confirmar a revisão implantada.
- Após o push, `/health` e `/status` no Render responderam HTTP 200; isso confirma disponibilidade, mas não identifica a revisão nem comprova persistência no Supabase.

## Etapa 02 — observação da fonte e validação local

- Consultas diretas à URL configurada em 2026-12-06 retornaram HTTP 200; duas respostas observadas continham array com 20 eventos recentes em ordem descendente e a rodada mais recente mudou entre consultas.
- Foi observada uma separação de aproximadamente 115 segundos entre eventos consecutivos. Não há confirmação de paginação/histórico ilimitado, SLA ou limite público de chamadas; não prometer recuperação após janela indisponível.
- Um snapshot posterior continha número zero com cor `Green` e tipo `None`; o parser normaliza esse label para `zero` apenas quando número = 0. Cor/paridade ausentes são derivadas do número; rótulos fornecidos são validados.
- A resposta contém `winners`; o contrato do coletor seleciona exclusivamente campos da rodada definidos na migration.
- Supabase CLI foi executada via `npx` no Ubuntu WSL; o projeto `axlvtntjjsciqgtfitcv` foi vinculado e a migration `202612060001` foi aplicada ao ambiente Supabase production. `migration list --remote` confirmou a versão aplicada.
- O responsável configurou uma chave `sb_secret` como variável privada no Render; o valor não foi compartilhado nem acessado. O código suporta `sb_secret` pelo cabeçalho `apikey` e a chave legada `service_role` via `apikey` e Bearer.
- A primeira ativação encontrou `type: "None"` em resultados zero; o parser antigo rejeitou o evento antes de qualquer chamada ao repositório. A normalização foi publicada no commit `48c2125`, implantada no Render pelo commit `6fc560f`, e o responsável reativou o coletor.
- Um ciclo real do Render completou consulta e upsert PostgREST sem erro: 20 rodadas recebidas/enviadas, idade da última 48s, zero lacunas detectadas e sem regressão do checkpoint. `submitted_count` não significa 20 novas linhas, pois duplicatas são ignoradas.
- A recuperação após reinício da aplicação ainda não foi verificada com o Supabase production.
- Fixtures sintéticas são usadas somente nos testes automatizados e são identificadas como fixtures; nunca apresentá-las como rodadas reais.
- `php tests/run.php` executado na imagem PHP 8.3 reportou 21 testes aprovados; build Docker passou.
- Uma verificação direta do endpoint pela imagem PHP aplicou o parser em 20 rodadas resolvidas (sem imprimir/salvar payload); depois o ciclo real do Render confirmou acesso PostgREST.
- A migration foi aplicada em um container PostgreSQL 16 isolado de teste; checks, idempotência da chave e persistência de fixture sintética após restart foram verificados. Isso não equivale a teste Supabase real.
- `render.yaml` passou parse YAML/

## Janela móvel StrategyLab — 2026-12-06

- `ANALYSIS_WINDOW=50` define a janela descritiva e operacional padrão. `StrategyLab::nextSelections()` e cada decisão walk-forward usam somente as últimas 50 observações disponíveis; o cálculo se atualiza ao entrar cada rodada nova.
- O worker continua carregando até 5.000 rodadas persistidas do Supabase. `validatedNextSelection()` mantém até 1.500 observações para o gate OOS e não reduz o mínimo de 200 tentativas nem os limites de confiança ajustados.
- O dashboard analisa as últimas 50 rodadas, reportando frequências, alternâncias, permanências, transições e distribuição C1/C2/C3/zero; carrega o histórico persistido sem apagar registros.
- `ANALYSIS_WINDOW_SIZE` em configurações antigas não controla a janela; usar `ANALYSIS_WINDOW`. Não alterar Blueprint, variáveis/secrets já configurados nem templates Telegram como parte dessa mudança.

## Checklist cumulativo de release V3.1

Concluir e validar todos os itens aplicáveis abaixo antes de migration production, commit, push ou deploy. A autorização de release não dispensa os gates nem autoriza expansão de escopo.

- [ ] Silent Auto Recovery: retomar processamento sem mensagens técnicas no canal Telegram; backoff progressivo em falhas; ressincronizar automaticamente a fonte quando voltar; não fabricar resultados nem avançar checkpoint sem continuidade verificável; preservar pendências quando a continuidade não puder ser provada.
- [ ] Integridade de recuperação: processar somente transições comprovadamente adjacentes no snapshot; registrar transições inconclusivas de forma idempotente; não contar como WIN/RED nem inventar resultado em lacunas; notificações não essenciais não podem bloquear recuperação.
- [ ] Fechamento e relatório diário: persistir no Supabase, com idempotência e concorrência segura; fechar automaticamente às 00:00 em `America/Sao_Paulo`, inclusive datas vencidas durante indisponibilidade/restart; calcular estatísticas e pendências no limite local correto; não apagar nem reescrever histórico de rodadas/checkpoints.
- [ ] Entrega diária Telegram: claim durável contra duplicidade; concluir estados `SENT`/`FAILED`/`UNKNOWN`; retry somente falha comprovada, sem reenviar resultado ambíguo nem claim abandonado que possa duplicar mensagem; nenhum aviso técnico no canal.
- [ ] Primeiro marco V3.1: na primeira inicialização em produção, consolidar o histórico anterior como legado auditável e criar um marco único para a nova contagem diária, começando WINs e REDs em zero; identificar o período inicial como parcial; preservar integralmente todos os resultados anteriores ao marco. Não executar essa inicialização mais de uma vez.
- [ ] Relatório após cada RED: capturar a sequência de WINs antes do reset do ciclo e informar WINs consecutivos, WINs acumulados no dia, `WIN DIRETO`, `WIN G1`, REDs acumulados no dia, assertividade e total de ciclos resolvidos; manter os contadores coerentes com o marco V3.1.
- [ ] Cobertura/validação essencial: testes automatizados e integração isolada com PostgreSQL local, relógio controlado e API/Supabase/Telegram simulados; comprovar fechamento na virada e fuso, estatísticas, reset diário sem perda de histórico, recuperação/backoff/ressincronização, idempotência, retry seguro e execução do `collector-worker.php` original. Rodar testes PHP 8.3, lint, migration/RPC isolada, Docker build e smoke HTTP (`GET`/`HEAD /health`, `/status` e rotas protegidas quando aplicável); declarar limitações sem alegar validação não executada.
- [ ] Compatibilidade e segurança: revisar migration contra esquema existente, transações, constraints, índices, grants/RLS e preservação de dados; confirmar que payloads de jogadores e credenciais não são persistidos, registrados ou expostos; não alterar secrets/configuração Render nem o Blueprint.
- [ ] Release condicionada: somente após aprovação dos gates, aplicar exclusivamente migrations necessárias à V3.1, verificar resultado/saúde e então realizar commit, push para `main` e deploy Render; confirmar saúde pós-deploy. Não alterar o Adaptive Engine, não apagar dados, não iniciar V4 e não ampliar escopo.
