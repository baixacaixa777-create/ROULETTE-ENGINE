# Contexto e regras do ROULETTE-ENGINE

## Contexto do projeto

ROULETTE-ENGINE é uma plataforma de monitoramento estatístico da Immersive Roulette. A infraestrutura foi publicada no GitHub e, conforme informado pelo responsável, está operacional no Render Free. A Etapa 02 implementa o coletor e a camada Supabase, mas coleta em produção continua desativada até que projeto, migration e credenciais sejam configurados.

## Decisões arquiteturais atuais

- PHP 8.3 e Composer; evitar dependências de runtime enquanto a biblioteca padrão for suficiente.
- Aplicação organizada em `src/Http`, `src/Support`, `src/Infrastructure`, `src/Roulette`, `src/Persistence` e `src/Collector`; `public/` é o único document root.
- `public/router.php` mantém `/health` e `/status`; não adicionar rotas de negócio sem autorização.
- Docker usa imagem oficial PHP CLI Alpine e Supervisor como PID 1, gerenciando HTTP, worker de diagnóstico e coletor.
- A imagem compila a extensão PHP `pcntl` para permitir que o worker responda a SIGTERM; não presumir que esteja presente em instalações PHP locais.
- PORT é fornecida pelo ambiente (Render) e possui fallback local; o processo escuta em `0.0.0.0`.
- Logs são JSON com timestamp UTC e contexto limitado, enviados a stdout; erros, a stderr.
- O cliente lê somente a URL configurada em `ROULETTE_API_URL`, com timeout, erros HTTP sanitizados e backoff exponencial limitado.
- Aceitar somente eventos `Resolved` da mesa `ROULETTE_TABLE_ID`; validar número, cor, paridade e timestamps. Normalizar ordem e horários para UTC.
- O payload de origem inclui um ramo `winners` com identificadores de jogadores e valores; descartar integralmente esse ramo. Nunca persistir nomes/valores de jogadores nem logar payload bruto.
- PostgreSQL/Supabase via PostgREST é a única persistência de produção. Sem arquivo, SQLite ou fallback local. `round_id` é a chave idempotente.
- `COLLECTOR_ENABLED=false` por padrão; não ativar antes de aplicar a migration Supabase e configurar segredo/permissões em ambiente privado.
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

## Regras para próximas sessões

1. Respeitar o escopo explicitamente autorizado; não iniciar a próxima etapa sem confirmação.
2. Não inventar endpoints nem comportamento além do contrato observado da URL fornecida; revalidar mudanças.
3. Não implementar Telegram, estratégias, previsões ou alegações de assertividade sem autorização explícita.
4. Nunca incluir credenciais reais, tokens, URLs privadas ou segredos no repositório, imagens ou logs. Não solicitar que secrets sejam colados na conversa.
5. Não apresentar fixtures/simulações como resultados reais.
6. Não introduzir persistência local nem depender do filesystem efêmero do Render.
7. A chave service role e access tokens Supabase devem ficar em variáveis secretas privadas; `/health`, `/status`, logs e payloads de saída não podem expô-los.
8. Evitar dependências desnecessárias; atualizar Composer e testes ao adicionar dependências.
9. Preservar mudanças preexistentes do usuário e revisar o diff antes de alterar/remover arquivos.
10. Executar testes e validações disponíveis; declarar claramente ferramentas/validações indisponíveis.
11. Manter endpoints de saúde sem informações sensíveis e sem chamadas a dependências externas.
12. Manter logs estruturados, timestamps e comportamento de encerramento gracioso.
