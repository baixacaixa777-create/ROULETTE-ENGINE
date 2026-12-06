# ROULETTE-ENGINE

Base de infraestrutura da futura plataforma de monitoramento estatístico da Immersive Roulette da Evolution, com integração planejada ao Telegram. Esta etapa contém somente a fundação operacional: servidor HTTP, diagnóstico, logs, containerização e documentação. Não consulta serviços externos nem implementa estratégias.

## Requisitos

- PHP 8.3+
- Composer 2+
- Docker (opcional para execução local sem instalação de PHP)

## Execução local

```sh
cp .env.example .env
composer install
composer serve
```

O servidor local escuta `0.0.0.0:8080`. Para alterar a porta, defina `PORT` no ambiente e inicie o comando manualmente:

```sh
PORT=9000 php -S 0.0.0.0:9000 -t public public/router.php
```

No PowerShell: `$env:PORT=9000; php -S 0.0.0.0:9000 -t public public/router.php`.

Rotas disponíveis: `GET /health` (liveness) e `GET /status` (diagnóstico não sensível).

## Testes

```sh
composer test
# ou
php tests/run.php
```

## Docker

```sh
docker build -t roulette-engine .
docker run --rm -p 10000:10000 -e PORT=10000 roulette-engine
```

Supervisor mantém o servidor HTTP e o worker de diagnóstico, reinicia falhas inesperadas e encaminha logs para stdout/stderr. Encerramento com `docker stop` envia SIGTERM e respeita as janelas de parada configuradas.

## Deploy

O blueprint `render.yaml` configura um Web Service Docker no plano Free e verifica `/health`. Instruções passo a passo em [docs/DEPLOY.md](docs/DEPLOY.md).

## Planejamento

- [Arquitetura](docs/ARCHITECTURE.md)
- [Roadmap](docs/ROADMAP.md)
- [Changelog](docs/CHANGELOG.md)
- [Regras para agentes e futuras sessões](AGENTS.md)
