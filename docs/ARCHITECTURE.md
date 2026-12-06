# Arquitetura

## Visão geral

O repositório segue uma estrutura pequena e modular, sem framework ou dependências de terceiros nesta fase:

```text
public/router.php                 Front controller e rotas HTTP mínimas
src/Http/                         Respostas JSON e controladores
src/Support/Logger.php            Log JSON estruturado
bin/diagnostic-worker.php         Processo auxiliar supervisionado
docker/supervisord.conf           Processos, reinício e parada
tests/run.php                     Testes HTTP de infraestrutura
```

## Ciclo HTTP

O servidor embutido do PHP executa `public/router.php`, vinculado a `0.0.0.0:${PORT}`. `GET /health` retorna somente estado de disponibilidade; `GET /status` informa nome configurável, ambiente e versão principal/secundária do PHP. Métodos e rotas desconhecidos recebem respostas HTTP apropriadas. Nenhuma dessas rotas chama Evolution, Telegram ou banco de dados.

## Processos e sinais

Supervisor roda em primeiro plano no container e gerencia os processos HTTP e `diagnostic-worker`. `autorestart=unexpected` reinicia encerramentos inesperados; `startretries` limita falhas de inicialização. Supervisor propaga SIGTERM ao grupo do processo e aguarda os tempos de parada definidos. O worker captura SIGTERM/SIGINT quando `pcntl` está disponível e encerra seus ciclos de forma cooperativa.

## Observabilidade

Eventos próprios são JSON com timestamp UTC ISO 8601, nível, mensagem e contexto. Logs informativos vão a stdout, erros a stderr. Os fluxos dos processos supervisionados também vão diretamente aos fluxos do container. Não registrar variáveis de ambiente nem credenciais.

## Persistência e integrações futuras

Não há persistência nesta etapa. O filesystem do container não deve ser usado para resultados duráveis. PostgreSQL/Supabase e Telegram são integrações futuras, dependentes de configuração segura e requisitos validados; endpoints externos não foram presumidos.
