# Test the official PostgreSQL client library in the actual CCS PDO driver.
ARG CCS_IMAGE=ccs-local:dev
FROM postgres@sha256:8e81a484097154610d0b72f2fd1b70e1f8c31fd6b743b6d0da8b2a8c1ab2ea1d AS libraries
RUN mkdir /fixture && cp -L /usr/local/lib/libpq.so.5 /fixture/ && \
    for lib in gssapi_krb5.so.2 ldap.so.2 krb5.so.3 k5crypto.so.3 com_err.so.2 \
        krb5support.so.0 lber.so.2 sasl2.so.3 keyutils.so.1; do cp -L "/usr/lib/lib$lib" /fixture/; done
FROM ${CCS_IMAGE}
COPY --from=libraries /fixture/ /opt/ccs-test-libpq/
ENV LD_LIBRARY_PATH=/opt/ccs-test-libpq
RUN php --ri pdo_pgsql | grep -F 'PostgreSQL(libpq) Version => 19.0'
