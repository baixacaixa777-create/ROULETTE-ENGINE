# Contexto e regras do ROULETTE-ENGINE

## Contexto do projeto

ROULETTE-ENGINE será uma plataforma de monitoramento estatístico da Immersive Roulette da Evolution integrada ao Telegram. A fase atual é exclusivamente a infraestrutura base. Evolution, Telegram e PostgreSQL/Supabase ainda não estão integrados.

## Decisões arquiteturais atuais

- PHP 8.3 e Composer; evitar dependências de runtime enquanto a biblioteca padrão for suficiente.
- Aplicação organizada por responsabilidade em `src/Http` e `src/Support`; `public/` é o único document root.
- `public/router.php` fornece `/health` e `/status`; não adicionar rotas de negócio nesta fase.
- Docker usa imagem oficial PHP CLI Alpine e Supervisor como PID 1, gerenciando HTTP e worker de diagnóstico.
- A imagem compila a extensão PHP `pcntl` para permitir que o worker responda a SIGTERM; não presumir que esteja presente em instalações PHP locais.
- PORT é fornecida pelo ambiente (Render) e possui fallback local; o processo escuta em `0.0.0.0`.
- Logs são JSON com timestamp UTC e contexto limitado, enviados a stdout; erros, a stderr.
- Estado em memória/arquivos não é persistência. Não armazenar resultados localmente.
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
- O repositório foi publicado em `https://github.com/baixacaixa777-create/ROULETTE-ENGINE.git`, branch `main`, commit `86d2b44`. Deploy Render permanece pendente da autenticação e ação do responsável.

## Correções confirmadas durante a validação

- Logger passou a escrever via `php://stdout`/`php://stderr`, pois `STDOUT` e `STDERR` não existem no SAPI do servidor HTTP embutido.
- Imagem passou a compilar `pcntl`: sem essa extensão o worker era terminado por SIGTERM sem executar o encerramento cooperativo.

## Regras para próximas sessões

1. Respeitar o escopo explicitamente autorizado; não iniciar a próxima etapa sem confirmação.
2. Não inventar endpoints ou comportamento da API Evolution.
3. Não implementar estratégias, previsões ou alegações sobre resultados nesta fase.
4. Nunca incluir credenciais reais, tokens, URLs privadas ou segredos no repositório ou logs.
5. Não apresentar amostras/simulações como resultados reais.
6. Não introduzir persistência local nem depender do filesystem efêmero do Render.
7. Integrações futuras com PostgreSQL/Supabase e Telegram devem ser configuráveis por variáveis de ambiente e documentadas separadamente.
8. Evitar dependências desnecessárias; atualizar Composer e testes ao adicionar dependências.
9. Preservar mudanças preexistentes do usuário e revisar o diff antes de alterar/remover arquivos.
10. Executar testes e validações disponíveis; declarar claramente ferramentas/validações indisponíveis.
11. Manter endpoints de saúde sem informações sensíveis e sem chamadas a dependências externas.
12. Manter logs estruturados, timestamps e comportamento de encerramento gracioso.
