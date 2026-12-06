# Roadmap

Este roadmap registra trabalho autorizado e pendências; não autoriza iniciar etapas futuras.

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
- [ ] Confirmar no Render Dashboard que a revisão `640134b` foi implantada (Render CLI indisponível)
- [ ] Configurar `SUPABASE_SERVICE_ROLE_KEY` como secret no Render (a chave `sb_secret` localizada pelo responsável ainda não foi configurada; chave publishable não serve)
- [ ] Validar consulta/upsert PostgREST real e recuperação após reinício da aplicação com Supabase
- [ ] Só depois de validar credencial/permissões, habilitar `COLLECTOR_ENABLED=true` e observar coleta real

## Observações da fonte — 2026-12-06

- Duas consultas diretas retornaram HTTP 200 e array com 20 eventos, mais recente primeiro. A rodada mais nova mudou entre consultas.
- Uma verificação de tamanho/status via WSL retornou HTTP 200 (11.356 bytes); o corpo não foi salvo nem registrado em logs.
- Foram observados status `Resolved`, mesa `7x0b1tgh7agmf6hv` e campos de timestamps/outcome descritos em `docs/ARCHITECTURE.md`.
- O payload contém um ramo `winners`; a aplicação o descarta integralmente.
- A janela de 20 eventos foi observada, não é um limite contratual confirmado. Foi observada uma lacuna temporal de aproximadamente 115 segundos; não há confirmação de paginação, histórico ilimitado, SLA ou rate limit público.
- Zero não apareceu nos snapshots; o tratamento `green`/`zero` tem teste sintético, mas ainda não foi confirmado com evento real.
- Sem credenciais Supabase, testes do repositório usam transporte e persistência de teste; não equivalem a uma integração real.
- O conjunto automatizado executado no container PHP 8.3 reportou 18 testes aprovados. O PostgreSQL 16 foi isolado para a validação SQL; isso não substitui o teste de Supabase/PostgREST.
- A CLI confirmou que a migration local e remota `202612060001` estão sincronizadas em production.
- Após o push do commit `640134b`, `/health` e `/status` do Render responderam HTTP 200. Isso não confirma qual revisão está servindo nem que o worker está conectado ao banco; coleta permanece desligada.

## Etapas futuras (exigem autorização)

- Telegram Bot API.
- Estratégias, previsões ou recomendações.
- Outros endpoints, fontes, dashboards ou alertas não autorizados.
