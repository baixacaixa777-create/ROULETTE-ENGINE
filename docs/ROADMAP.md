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
- [x] Confirmar no Render Dashboard que a revisão `9497315` foi implantada
- [x] Configurar `SUPABASE_SERVICE_ROLE_KEY` privada no Render com `sb_secret` (valor não compartilhado)
- [x] Publicar correção do label real `type: "None"` para resultado zero (commit `48c2125`)
- [x] Confirmar que o Render terminou o deploy da correção (`48c2125`, incluída em `6fc560f`)
- [x] Validar uma consulta/upsert PostgREST real com o coletor
- [x] Habilitar `COLLECTOR_ENABLED=true` e observar um ciclo real, por autorização do responsável
- [ ] Verificar recuperação após reinício da aplicação com Supabase

## Observações da fonte — 2026-12-06

- Duas consultas diretas retornaram HTTP 200 e array com 20 eventos, mais recente primeiro. A rodada mais nova mudou entre consultas.
- Uma verificação de tamanho/status via WSL retornou HTTP 200 (11.356 bytes); o corpo não foi salvo nem registrado em logs.
- Foram observados status `Resolved`, mesa `7x0b1tgh7agmf6hv` e campos de timestamps/outcome descritos em `docs/ARCHITECTURE.md`.
- O payload contém um ramo `winners`; a aplicação o descarta integralmente.
- A janela de 20 eventos foi observada, não é um limite contratual confirmado. Foi observada uma lacuna temporal de aproximadamente 115 segundos; não há confirmação de paginação, histórico ilimitado, SLA ou rate limit público.
- Snapshot posterior mostrou número zero com cor `Green` e tipo `None`; a regra foi confirmada e normalizada para `green`/`zero` somente quando número = 0.
- Os testes automatizados do repositório usam transporte e persistência de teste, além de uma validação separada de um ciclo real no Render/PostgREST.
- O conjunto automatizado executado no container PHP 8.3 reportou 21 testes aprovados. O PostgreSQL 16 foi isolado para a validação SQL; isso não substitui o teste de Supabase/PostgREST.
- Com o coletor desligado, o parser atual aceitou 20 rodadas resolvidas da resposta atual do endpoint; payload bruto não foi salvo nem exibido. Isso não comprova persistência.
- A CLI confirmou que a migration local e remota `202612060001` estão sincronizadas em production.
- A primeira ativação do worker falhou na validação de outcome com `type: "None"`; não alcançou consulta ou gravação PostgREST. A correção foi publicada e implantada, e o responsável reativou a coleta.
- Log de produção confirmou um ciclo completo: `fetched_count=20`, `submitted_count=20`, `latest_age_seconds=48`, `possible_gap_count=0`, `source_behind_checkpoint=false`. Por `ignore-duplicates`, o contador enviado não equivale a novas linhas.
- O Render implantou o commit `6fc560f`; coleta estava ativa após o deploy confirmado.

## Etapas futuras (exigem autorização)

- Telegram Bot API.
- Estratégias, previsões ou recomendações.
- Outros endpoints, fontes, dashboards ou alertas não autorizados.
