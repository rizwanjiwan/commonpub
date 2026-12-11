# This image runs only the synthetic database logger tests, with no Composer install.
# Build separate 8.3 and 8.5 variants to exercise both PDO constant implementations.
ARG PHP_VERSION=8.5
FROM php:${PHP_VERSION}-cli
RUN docker-php-ext-install pdo_mysql
WORKDIR /app
