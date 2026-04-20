FROM php:8.2-cli-alpine
RUN apk add --no-cache curl libxml2 libxml2-dev \
    && docker-php-ext-install simplexml \
    && apk del libxml2-dev
WORKDIR /app
COPY index.php /app/index.php
ENV PORT=8080
EXPOSE 8080
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT} /app/index.php"]
