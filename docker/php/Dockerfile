
FROM php:8.4-fpm

# Dependências do sistema operacional
RUN apt-get update && apt-get install -y \
    git \
    curl \
    unzip \
    libzip-dev \
    libicu-dev \
    libxml2-dev \
    libonig-dev \
    libaio1t64 \
    && ln -s /usr/lib/x86_64-linux-gnu/libaio.so.1t64 /usr/lib/x86_64-linux-gnu/libaio.so.1 \
    && docker-php-ext-install \
    intl \
    zip \
    opcache \
    mbstring \
    xml \
    && rm -rf /var/lib/apt/lists/*

# Instalação do Oracle Instant Client 23.26
COPY docker/oracle/instantclient-basic-linux.x64-23.26.3.0.0.zip /tmp/oracle/
COPY docker/oracle/instantclient-sdk-linux.x64-23.26.3.0.0.zip /tmp/oracle/

RUN mkdir -p /opt/oracle \
    && unzip -oq /tmp/oracle/instantclient-basic-linux.x64-23.26.3.0.0.zip -d /opt/oracle \
    && unzip -oq /tmp/oracle/instantclient-sdk-linux.x64-23.26.3.0.0.zip -d /opt/oracle \
    && ln -s /opt/oracle/instantclient_23_26 /usr/local/instantclient \
    && echo /usr/local/instantclient > /etc/ld.so.conf.d/oracle-instantclient.conf \
    && ldconfig \
    && rm -rf /tmp/oracle

# Extensão PHP OCI8 para comunicação com Oracle
RUN printf "instantclient,/usr/local/instantclient\n" | pecl install oci8 \
    && docker-php-ext-enable oci8

# Extensão PHP para comunicação com Redis
RUN pecl install redis \
    && docker-php-ext-enable redis

# Instalação do Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Diretório de trabalho
WORKDIR /var/www/html
