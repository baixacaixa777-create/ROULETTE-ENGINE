# Changelog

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
