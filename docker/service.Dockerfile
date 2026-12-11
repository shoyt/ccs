ARG SERVICE_BASE=postgres:17-alpine@sha256:f9cf3e1f0066f0eb0c48707d864f0ac5941e9ff454a072077d97a4d278d07d73
FROM ${SERVICE_BASE} AS patched
USER root
RUN --mount=type=bind,source=normalize-build-date.sh,target=/etc/apk/commit_hooks.d/ccs-build-date apk upgrade --no-cache && rm -f /var/log/apk.log

FROM patched AS postgres
RUN rm /usr/local/bin/gosu
USER postgres

FROM patched AS rabbitmq
COPY --chmod=0555 rabbitmq-start.sh /usr/local/bin/ccs-rabbitmq-start
USER rabbitmq
ENTRYPOINT ["/bin/sh", "/usr/local/bin/ccs-rabbitmq-start"]
CMD ["rabbitmq-server"]
