#!/bin/sh
# Run inside the CCS image with tests mounted at /app/tests and the pinned PHPUnit PHAR supplied locally.
set -eu
phar=${CCS_PHPUNIT:-/tmp/phpunit-12.5.1.phar}
printf '%s  %s\n' 21f4c1d4cb06d9f5dd3e4bebe53d99ae78f6529581d763c11bb7011d1f1c5953 "$phar" | sha256sum -c - >/dev/null
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
cd "$work"
cp -R /app/src /app/bootstrap.php .
runSuite() {
    php "$phar" --no-configuration --do-not-cache-result --bootstrap "$work/bootstrap.php" --log-junit result.xml "$@" \
        /app/tests/Unit/ConfigurationWriteTest.php /app/tests/Unit/PointerPropertyTest.php /app/tests/Unit/ResolverTest.php
}
runSuite
count=$(php -r 'echo count(simplexml_load_file("result.xml")->xpath("//testcase"));')
[ "$count" -gt 0 ]
mutate() {
    file="src/Configuration/$1.php"
    cp "/app/$file" "$file"
    php -r '
        [$file,$old,$new] = array_slice($argv,1);
        $source = file_get_contents($file);
        if (substr_count($source,$old) !== 1) { exit(1); }
        if (file_put_contents($file,str_replace($old,$new,$source)) === false) { exit(1); }
    ' -- "$file" "$2" "$3"
    php -l "$file" >/dev/null
    rm -f result.xml
    status=0
    runSuite --stop-on-failure >runner.log 2>&1 || status=$?
    # A parse failure, missing report or harness error cannot count as a detected mutation.
    if [ "$status" != 1 ] || ! php -r '
        $report = simplexml_load_file("result.xml");
        exit($report && $report->xpath("//testcase/failure") && !$report->xpath("//error")
            && !$report->xpath("//skipped") ? 0 : 1);
    '; then
        echo "Failed mutation check: $4 (PHPUnit exit $status)" >&2
        exit 1
    fi
    cp "/app/$file" "$file"
    echo "Detected: $4"
}
mutate ConfigurationWrite 'return $incoming;' 'return $stored;' 'discard replacements'
mutate ConfigurationWrite '$merged = clone $stored;' '$merged = $stored;' 'modify the stored input during merge'
mutate ConfigurationWrite '$this->apply($stored->{$key} ?? null, $value)' '$value' 'drop nested omitted keys'
mutate ConfigurationWrite '$this === self::Full' '$this === self::Partial' 'reverse full and partial semantics'
mutate Pointer 'return null;' 'return $node;' 'ignore root exclusion'
mutate Pointer 'array_splice($node, (int) $key, 1);' 'array_splice($node, (int) $key, 0);' 'ignore array exclusion'
mutate Pointer '$status = min($status, $e->status);' '$status = max($status, $e->status);' 'return the wrong status for mixed path errors'
