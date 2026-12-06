# Contexto e regras do ROULETTE-ENGINE

## Contexto do projeto

ROULETTE-ENGINE é uma plataforma de pesquisa estatística e monitoramento da Immersive Roulette, com coleta observacional, análise exclusiva de colunas, backtesting cronológico, simulação virtual, relatórios Telegram opcionais e dashboard administrativo protegido. Preservar a infraestrutura operacional Render/Supabase e todas as alterações locais. O responsável autorizou exclusivamente as migrations 002/003 em production, incluindo waiver explícito do backup prévio; ambas foram aplicadas e validadas em 2026-12-06. Nenhuma outra alteração production está autorizada. Nunca executar apostas reais nem alegar capacidade preditiva.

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
- Análises e backtests são descritivos/históricos; nunca apresentar frequência observada como probabilidade futura ou recomendação segura.
- Simulações são exclusivamente virtuais, auditáveis, incluem perdas e usam resultados reais observados; fixtures sintéticas são somente para testes.
- Telegram é opt-in, envia apenas relatórios observacionais e mantém token/chat em variáveis privadas.
- Dashboard administrativo deve falhar fechado sem token forte e não expor segredos; `/health` e `/status` permanecem públicos, mínimos e sem dependências externas.
- Não assumir duração de rodada ou janela de apostas; a API conhecida fornece resultados, não estado confirmado da mesa.
- Deploy Render é Web Service Docker no plano Free. Não contornar limites da plataforma.
- Testes automatizados usam o servidor embutido do PHP e não precisam de serviços externos.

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
- `render.yaml` passou parse YAML/checagem estática; URL pública do projeto Supabase está configurada e a chave de servidor continua `sync: false`. Render CLI não está disponível para validar Blueprint ou revisão do deploy.
- O Render confirmou deploy do commit `6fc560f`; logs posteriores mostraram `Collector worker started` e `Collector cycle completed`.
- `COLLECTOR_ENABLED=true` está configurado privadamente no Render por autorização do responsável; `render.yaml` mantém o default seguro `false`.

## Correções confirmadas durante a validação

- Logger passou a escrever via `php://stdout`/`php://stderr`, pois `STDOUT` e `STDERR` não existem no SAPI do servidor HTTP embutido.
- Imagem passou a compilar `pcntl`: sem essa extensão o worker era terminado por SIGTERM sem executar o encerramento cooperativo.

## Plataforma estatística — implementação local em andamento

- Escopo mestre autorizado: análise exclusiva de colunas, padrões, backtest walk-forward, simulação virtual auditável, risco/validação, monitoramento, relatórios Telegram opt-in e dashboard protegido.
- Criados `src/Roulette/Statistics/` e `src/Collector/RoundMonitor.php`; histórico é carregado do Supabase em ordem cronológica por `latestRounds`.
- `ColumnResearchService` aceita hipótese/decisão via callback, não inclui estratégia padrão, e persiste simulação virtual completa em `simulation_runs`.
- Migrations `202612060002` (`column_no`) e `202612060003` (`simulation_runs`) foram validadas em PostgreSQL 16 isolado e aplicadas em production após autorização explícita.
- O responsável autorizou exclusivamente migrations 002/003 e depois explicitamente dispensou backup prévio, ciente de que `backups list` estava vazio e PITR desativado. Aplicadas em production após confirmar projeto `axlvtntjjsciqgtfitcv`, migration 001 existente e 98 rodadas antes. Verificação posterior: 99 rodadas, zero inconsistências de coluna, tabela `simulation_runs` presente, constraints validadas, RLS ligado em ambas. A rodada adicional pode ter sido inserida pelo coletor ativo durante a janela.
- RLS está sem policies nas duas tabelas. `service_role` tem `BYPASSRLS` e ACL efetiva ampla (SELECT/INSERT/UPDATE/DELETE), conforme defaults Supabase; não foi alterada além das migrations autorizadas. O código de simulações escreve somente INSERT, mas a imutabilidade não é imposta no banco.
- Commit `eda2e5a` foi enviado à `main` para disparar deploy Render; `/health` e `/status` responderam 200 após o push. Revisão ativa não foi confirmada: Render CLI indisponível e Dashboard sem sessão autenticada.
- Durante o diagnóstico `db dump --dry-run`, a CLI exibiu uma credencial temporária de banco; o responsável confirmou que a rotacionou. Não registrar nem repetir qualquer credencial.
- Telegram segue desligado por padrão; dashboard `/admin` requer token Bearer com mínimo 32 caracteres. Nenhuma credencial nova foi configurada remotamente.
- Frequências e retorno hipotético são descritivos. Fonte conhecida não fornece estado confirmado da janela de apostas, e nenhum timer/sinal/aposta real foi implementado.
- Validação local atual: 30 testes automatizados em PHP 8.3, build Docker, migrations 001–003 em PostgreSQL 16 isolado e smoke `/health`/`/status` (200), `/admin` autorizado (200) e sem token (401) passaram via WSL.

## CORVO IA — evolução V2 (validada; deploy Render autorizado)

- Adicionado `src/Roulette/Statistics/StrategyLab.php`: avaliações independentes de oito hipóteses x MODO RISCO/MODO DUPLO, treino cronológico e métricas OOS, comparação teórica/Monte Carlo, G1 virtual com perdas/stakes e ciclos auditáveis.
- `ColumnResearchService::evaluateStrategies()` carrega o histórico pelo repositório Supabase e persiste um run `virtual_only` separado por estratégia/modo; não executa sozinho nem há agendamento novo.
- Regras de ebooks operacionalizadas estão em `docs/ARCHITECTURE.md`; “alternância com interruptor” e “camuflados numéricos” são formalizações de pesquisa, não alegações preditivas. Revisar o comportamento conceitual com o responsável após validação.
- `TelegramFormatter` oferece HTML escapado em português, identidade CORVO, templates observacionais/virtuais e botões HTTPS configuráveis; `TelegramNotificationGate` aplica dedupe/cooldown somente em memória.
- Worker usa intervalo padrão `TELEGRAM_MIN_INTERVAL_SECONDS=300` e URLs opcionais `TELEGRAM_STATISTICS_URL`, `TELEGRAM_METHODOLOGY_URL`; defaults não habilitam Telegram e não incluem secrets.
- `php tests/run.php` executado em PHP 8.3 reportou 33 testes aprovados; build Docker e smoke local `/health` 200, `/status` 200 e `/admin` sem token 401 passaram. Nenhuma chamada Supabase ou publicação real foi feita.
- O responsável autorizou deploy Render da V2 em 2026-12-06, com condição expressa de não alterar variáveis/secrets já configurados no Render. O Blueprint `render.yaml` permanece intacto; enviar somente código/documentação/testes e confirmar a saúde após o push.

## Regras para próximas sessões

1. Escopo autorizado: ColumnMapper/ColumnEngine, análise estatística, backtesting, simulação virtual, validação, monitoramento, performance auditável, relatórios Telegram e dashboard protegido. Não pedir autorização etapa a etapa.
2. Não inventar endpoints nem comportamento além do contrato observado da URL fornecida; revalidar mudanças.
3. Não implementar apostas reais, previsões, sinais ou alegações de assertividade. Relatórios Telegram permitidos somente como publicação descritiva opt-in.
4. Nunca incluir credenciais reais, tokens, URLs privadas ou segredos no repositório, imagens ou logs. Não solicitar que secrets sejam colados na conversa.
5. Não apresentar fixtures/simulações como resultados reais.
6. Não introduzir persistência local nem depender do filesystem efêmero do Render.
7. A chave service role e access tokens Supabase devem ficar em variáveis secretas privadas; `/health`, `/status`, logs e payloads de saída não podem expô-los.
8. Evitar dependências desnecessárias; atualizar Composer e testes ao adicionar dependências.
9. Preservar mudanças preexistentes do usuário e revisar o diff antes de alterar/remover arquivos.
10. Executar testes e validações disponíveis; declarar claramente ferramentas/validações indisponíveis.
11. Manter endpoints de saúde sem informações sensíveis e sem chamadas a dependências externas.
12. Manter logs estruturados, timestamps e comportamento de encerramento gracioso.
13. Nunca aplicar migrations nem alterar dados/configuração do Supabase production sem autorização específica; validar migrations em PostgreSQL isolado.
14. Atualizar este arquivo e `docs/ROADMAP.md` como memória persistente quando o escopo ou estado de implementação mudar.
