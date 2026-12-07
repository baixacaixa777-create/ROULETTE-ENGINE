FROM php:8.3-cli-alpine

RUN apk add --no-cache supervisor \
    && docker-php-ext-install pcntl \
    && mkdir -p /etc/supervisor/conf.d /var/log/supervisor \
    && rm -rf /var/cache/apk/*

WORKDIR /app

COPY composer.json ./
COPY src ./src
COPY public ./public
COPY bin ./bin
COPY assets/telegram/stickers ./assets/telegram/stickers
COPY supabase/migrations ./supabase/migrations
COPY docker/supervisord.conf /etc/supervisord.conf

ENV APP_ENV=production \
    APP_NAME=roulette-engine \
    COLLECTOR_ENABLED=false \
    PORT=10000

EXPOSE 10000

STOPSIGNAL SIGTERM
CMD ["/usr/bin/supervisord", "-n", "-c", "/etc/supervisord.conf"]
