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
- [ ] Instalar/autenticar Supabase CLI e vincular o projeto `axlvtntjjsciqgtfitcv`
- [ ] Aplicar a migration no projeto Supabase real e confirmar grants/RLS
- [ ] Validar consulta/upsert PostgREST real e recuperação após reinício da aplicação com Supabase
- [ ] Configurar secrets no Render, fazer build/deploy da Etapa 02 e observar coleta real com autorização

## Observações da fonte — 2026-12-06

- Duas consultas diretas retornaram HTTP 200 e array com 20 eventos, mais recente primeiro. A rodada mais nova mudou entre consultas.
- Uma verificação de tamanho/status via WSL retornou HTTP 200 (11.356 bytes); o corpo não foi salvo nem registrado em logs.
- Foram observados status `Resolved`, mesa `7x0b1tgh7agmf6hv` e campos de timestamps/outcome descritos em `docs/ARCHITECTURE.md`.
- O payload contém um ramo `winners`; a aplicação o descarta integralmente.
- A janela de 20 eventos foi observada, não é um limite contratual confirmado. Foi observada uma lacuna temporal de aproximadamente 115 segundos; não há confirmação de paginação, histórico ilimitado, SLA ou rate limit público.
- Zero não apareceu nos snapshots; o tratamento `green`/`zero` tem teste sintético, mas ainda não foi confirmado com evento real.
- Sem credenciais Supabase, testes do repositório usam transporte e persistência de teste; não equivalem a uma integração real.
- O conjunto automatizado executado no container PHP 8.3 reportou 17 testes aprovados. O PostgreSQL 16 foi isolado para a validação SQL; isso não substitui o teste de Supabase/PostgREST.

## Etapas futuras (exigem autorização)

- Telegram Bot API.
- Estratégias, previsões ou recomendações.
- Outros endpoints, fontes, dashboards ou alertas não autorizados.
