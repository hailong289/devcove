# Static Vite output. Build on the runner CPU so npm never runs under QEMU:
# arm64 emulation hits "Illegal instruction" inside npm ci and the step hangs.
ARG BASE_REGISTRY=public.ecr.aws/docker/library
FROM --platform=$BUILDPLATFORM ${BASE_REGISTRY}/node:22-alpine AS frontend

WORKDIR /frontend
COPY server/manager/frontend/package.json server/manager/frontend/package-lock.json ./
RUN npm ci
COPY server/manager/frontend/ ./
# vite.config.js writes to ../public → /public
RUN npm run build

FROM ${BASE_REGISTRY}/docker:cli AS dockercli

FROM ${BASE_REGISTRY}/php:8.5-fpm-alpine

RUN apk add --no-cache nginx

# Compose actions run in this image. Shipping the CLI avoids a separate docker:cli pull.
COPY --from=dockercli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=dockercli /usr/local/bin/docker-compose /usr/local/bin/docker-compose
COPY --from=dockercli /usr/local/libexec/docker/cli-plugins/docker-compose /usr/local/libexec/docker/cli-plugins/docker-compose
COPY --from=dockercli /usr/local/libexec/docker/cli-plugins/docker-buildx /usr/local/libexec/docker/cli-plugins/docker-buildx

WORKDIR /app
COPY server/manager/backend ./backend
COPY server/manager/router.php ./router.php
COPY nginx/welcome/index.html ./welcome/index.html
COPY --from=frontend /public ./public
COPY docker_files/manager/nginx.conf /etc/nginx/nginx.conf
COPY docker_files/manager/php-fpm.conf /usr/local/etc/php-fpm.d/zzz-manager.conf

EXPOSE 8080

# bin/ticker.php (stops tunnels of a stopped web server, CPU/RAM history) and php-fpm run beside nginx;
# their loops restart them if they die. nginx is PID 1 and reaps orphaned terminal workers.
CMD ["sh", "-c", "while true; do php backend/bin/ticker.php; sleep 5; done & while true; do php-fpm -R; sleep 1; done & exec nginx -g 'daemon off;'"]
