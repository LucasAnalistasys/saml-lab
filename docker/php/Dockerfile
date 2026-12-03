
FROM php:8.4-fpm

# OS dependencies
RUN apt-get update && apt-get install -y \
    git \
    curl \
    unzip \
    tar \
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

# Oracle Instant Client 23.26
COPY docker/oracle/instantclient-basic-linux.x64-23.26.3.0.0.zip /tmp/oracle/
COPY docker/oracle/instantclient-sdk-linux.x64-23.26.3.0.0.zip /tmp/oracle/

RUN mkdir -p /opt/oracle \
    && unzip -oq /tmp/oracle/instantclient-basic-linux.x64-23.26.3.0.0.zip -d /opt/oracle \
    && unzip -oq /tmp/oracle/instantclient-sdk-linux.x64-23.26.3.0.0.zip -d /opt/oracle \
    && ln -s /opt/oracle/instantclient_23_26 /usr/local/instantclient \
    && echo /usr/local/instantclient > /etc/ld.so.conf.d/oracle-instantclient.conf \
    && ldconfig \
    && rm -rf /tmp/oracle

# OCI8
RUN printf "instantclient,/usr/local/instantclient\n" | pecl install oci8 \
    && docker-php-ext-enable oci8

# PHP Redis extension
RUN pecl install redis \
    && docker-php-ext-enable redis

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# SimpleSAMLphp 2.4.13
COPY simplesamlphp-2.4.13-full.tar.gz /tmp/

RUN mkdir -p /var/www/simplesamlphp \
    && tar -xzf /tmp/simplesamlphp-2.4.13-full.tar.gz \
        --strip-components=1 \
        -C /var/www/simplesamlphp \
    && rm /tmp/simplesamlphp-2.4.13-full.tar.gz

# SimpleSAMLphp cache
RUN mkdir -p /var/cache/simplesamlphp \
    && chown www-data:www-data /var/cache/simplesamlphp \
    && chmod 0750 /var/cache/simplesamlphp

# O código da aplicação chega por bind mount, com o dono do host.
# www-data precisa ser esse UID/GID para gravar storage, cache e o SQLite.
ARG WWW_UID=1000
ARG WWW_GID=1000
RUN groupmod -o -g ${WWW_GID} www-data \
    && usermod -o -u ${WWW_UID} -g ${WWW_GID} www-data \
    && chown www-data:www-data /var/cache/simplesamlphp

COPY docker/php/zz-clear-env.conf /usr/local/etc/php-fpm.d/zz-clear-env.conf

WORKDIR /var/www/html
