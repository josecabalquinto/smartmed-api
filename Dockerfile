FROM dunglas/frankenphp:1-php8.3-alpine

# Install required PHP extensions for Turso HTTP API and UTF-8 validation
RUN install-php-extensions curl mbstring opcache

# Copy Composer binary from official image and install production dependencies
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --optimize-autoloader

COPY bin ./bin
COPY migrations ./migrations
COPY public ./public
COPY src ./src
COPY Caddyfile ./Caddyfile

ENV APP_ENV=production
ENV APP_DEBUG=false
ENV PORT=8080

EXPOSE 8080

CMD ["frankenphp", "run", "--config", "/app/Caddyfile"]
