# mod_evasive (per-IP request limit) is not shipped with httpd; build it against the same httpd.
# Upstream source dates from 2017: patched for Apache 2.4 (remote_ip → useragent_ip) and musl (getpid).
ARG BASE_REGISTRY=public.ecr.aws/docker/library
FROM ${BASE_REGISTRY}/httpd:2.4-alpine AS evasive
RUN apk add --no-cache build-base curl apr-dev apr-util-dev \
 && curl -fsSL https://raw.githubusercontent.com/jzdziarski/mod_evasive/ad6e89f6c7d835945a7d329cc0f04adaefc3d114/mod_evasive20.c -o /tmp/mod_evasive.c \
 && sed -i -e 's/connection->remote_ip/useragent_ip/g' -e 's/getpid())/(long) getpid())/' /tmp/mod_evasive.c \
 && sed -i '1i #include <unistd.h>' /tmp/mod_evasive.c \
 && /usr/local/apache2/bin/apxs -c -o /tmp/mod_evasive.so /tmp/mod_evasive.c

FROM ${BASE_REGISTRY}/httpd:2.4-alpine

RUN apk add --no-cache jq
COPY --from=evasive /tmp/.libs/mod_evasive.so /usr/local/apache2/modules/mod_evasive.so
