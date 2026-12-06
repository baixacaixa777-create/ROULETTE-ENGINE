# Roadmap

Este roadmap registra possibilidades, não autorização para iniciar etapas futuras.

## Etapa atual — infraestrutura base

- [x] Aplicação PHP 8.3 e estrutura modular
- [x] Servidor HTTP com `/health` e `/status`
- [x] Docker, Supervisor, worker de diagnóstico e logs estruturados
- [x] Testes automatizados e configuração Render Free
- [x] Documentação operacional
- [x] Validação real em Docker via Ubuntu WSL (build, rotas, testes PHP e SIGTERM gracioso; 2026-12-06)
- [x] Repositório GitHub configurado e branch `main` publicada (commit `86d2b44`, 2026-12-06)
- [ ] Deploy real no Render após autenticação do responsável

## Resultados da validação 01.1 — 2026-12-06

- Build `docker build -t roulette-engine:latest .`: aprovado no Docker Engine do Ubuntu WSL.
- Container em `-p 10000:10000 -e PORT=10000`: inicializou Supervisor, HTTP e worker.
- `GET /health`: HTTP 200; `GET /status`: HTTP 200 sem segredos; rota inexistente: HTTP 404.
- `php tests/run.php` dentro do container: aprovado (`PASS HTTP health and status routes`, `PASS HTTP unknown route`).
- Logs confirmaram startup HTTP e heartbeat do worker. Ao parar o container, o worker registrou encerramento cooperativo e saiu com status 0.
- Render Blueprint: estrutura Docker Free e health check compatíveis com a referência oficial consultada.
- Git ignore: arquivos `.env` e padrões comuns de credenciais foram ignorados; `.env.example` permaneceu fora dos padrões de exclusão.

## Possíveis etapas futuras (exigem autorização)

1. Definir requisitos funcionais e fontes de dados oficiais/verificáveis; validar limites e permissões antes de qualquer integração com Evolution.
2. Projetar persistência PostgreSQL/Supabase, migrações, retenção e segurança.
3. Planejar integração Telegram Bot API, comandos, autorização e tratamento de segredos.
4. Construir ingestão e monitoramento estatístico após validar a origem e qualidade dos dados.
5. Avaliar métricas, alertas, operação e testes adicionais.

Não inventar endpoints, não tratar demonstrações como resultados reais e não contornar limites de hospedagem.
