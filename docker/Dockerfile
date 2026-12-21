# PHP CLI with the two C extensions (pdo_firebird, interbase) and what the pure driver needs (gmp or bcmath, openssl),
# plus pcntl for the cancel tests.
# Headers come from Debian's firebird-dev; the client library used at run time is the Firebird 5 one
# copied from the official Firebird image (it is put first in the linker path).
ARG PHP_VERSION=8.6
FROM firebirdsql/firebird:5 AS fb
FROM php:${PHP_VERSION}-cli
ARG PHP_FIREBIRD_TAG=v6.1.1
RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libgmp-dev firebird-dev libtommath1 libicu-dev ca-certificates \
    && rm -rf /var/lib/apt/lists/*
RUN docker-php-ext-install -j"$(nproc)" gmp bcmath pcntl pdo_firebird
RUN git clone --depth 1 --branch ${PHP_FIREBIRD_TAG} https://github.com/FirebirdSQL/php-firebird.git /usr/src/php-firebird \
    && cd /usr/src/php-firebird && phpize && ./configure && make -j"$(nproc)" && make install \
    && docker-php-ext-enable interbase
COPY --from=fb /opt/firebird /opt/firebird
RUN echo /opt/firebird/lib > /etc/ld.so.conf.d/000-firebird5.conf && ldconfig
ENV FIREBIRD=/opt/firebird
# PHPUnit needs mbstring
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install -j"$(nproc)" mbstring
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
