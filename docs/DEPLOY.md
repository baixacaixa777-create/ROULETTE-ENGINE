# Deploy no Render

## Via Blueprint

1. Envie este repositório para um repositório Git remoto.
2. No Render, selecione **New + → Blueprint** e conecte o repositório.
3. Revise o serviço `roulette-engine` definido em `render.yaml`; confirme o plano **Free**.
4. Crie o serviço e aguarde o build Docker. O Render fornece `PORT`; Supervisor inicia o servidor em `0.0.0.0:$PORT`.
5. Confirme a verificação de saúde em `/health` e consulte `/status`.

## Configuração manual

Crie um **Web Service**, selecione o runtime Docker, a raiz do repositório como contexto e `Dockerfile` como arquivo. Escolha o plano Free e configure `APP_ENV=production`, `APP_NAME=roulette-engine`. Não defina credenciais nesta etapa. Configure o health check em `/health`.

## Operação e limites

Logs estruturados e saída de processos ficam nos logs do serviço Render. O plano Free pode suspender serviços ociosos e tem limites próprios de CPU, memória e disponibilidade; a aplicação não tenta contorná-los. Não use o filesystem efêmero como armazenamento permanente. Banco de dados e Telegram não fazem parte deste deploy.

## Deploy local de validação

```sh
docker build -t roulette-engine .
docker run --rm -p 10000:10000 -e PORT=10000 roulette-engine
```

Em seguida, acesse `http://localhost:10000/health` e `http://localhost:10000/status`.
