ARG COMPILER=ccs-coverage-compiler:local
ARG CANDIDATE=ccs-hardening-q:review
FROM ${COMPILER} AS instrument
RUN apk add --no-cache linux-headers
WORKDIR /tmp/instrument
ADD --checksum=sha256:5f464dfbba2f2aec384f9a10cb42cbfb2b3c07274b70491c46080b707271fcde https://xdebug.org/files/xdebug-3.6.0alpha1.tgz /tmp/instrument/source.tgz
RUN tar -xzf source.tgz && cd xdebug-3.6.0alpha1 && phpize && ./configure --enable-xdebug && make -j2 && cp modules/xdebug.so /tmp/instrument/xdebug.so

FROM ${CANDIDATE}
COPY --from=instrument /tmp/instrument/xdebug.so /opt/ccs-test/xdebug.so
COPY collect.php /opt/ccs-test/collect.php
COPY BranchGraph.php /opt/ccs-test/BranchGraph.php
USER root
# Each HTTP request needs its own Xdebug branch graph, including on a warm server.
RUN printf '%s\n' 'zend_extension=/opt/ccs-test/xdebug.so' 'xdebug.mode=coverage' 'auto_prepend_file=/opt/ccs-test/collect.php' 'memory_limit=512M' 'opcache.enable=0' 'opcache.enable_cli=0' > /usr/local/etc/php/conf.d/zz-test-coverage.ini && php --ri xdebug
USER ccs
