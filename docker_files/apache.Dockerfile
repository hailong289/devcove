FROM httpd:2.4-alpine

# jq: scripts/apache/generate-vhosts.sh reads env.json.
RUN apk add --no-cache jq
