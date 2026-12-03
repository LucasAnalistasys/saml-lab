
FROM php:8.4-fpm

# Dependências do sistema operacional
RUN apt-get update && apt-get install -y \
    git \
    curl \
    unzip \
    libzip-dev \
    libicu-dev \
    libxml2-dev \
    && docker-php-ext-install \
    intl \
    zip \
    opcache \
    && rm -rf /var/lib/apt/lists/*

# Extensão PHP para comunicação com Redis
RUN pecl install redis \
    && docker-php-ext-enable redis

WORKDIR /var/www/html


