<?php

/**
 * Compara o JUnit da suíte no PostgreSQL com tests/pg/known-failures.txt.
 * Uso: php tests/pg/check-baseline.php junit.xml
 * Sai com 1 se houver falha fora da lista; avisa as da lista que já passam.
 */
$xml = simplexml_load_file($argv[1] ?? 'junit.xml') ?: exit("JUnit ilegível\n");
$known = array_values(array_filter(array_map('trim', file(__DIR__.'/known-failures.txt')), fn ($l) => $l !== '' && $l[0] !== '#'));
$failed = [];
$ran = [];
foreach ($xml->xpath('//testcase') as $case) {
    $id = ((string) $case['class']).'::'.((string) $case['name']);
    $ran[$id] = true;
    if (isset($case->failure) || isset($case->error)) {
        $failed[$id] = true;
    }
}
$new = array_keys(array_diff_key($failed, array_flip($known)));
$fixed = array_filter($known, fn ($k) => isset($ran[$k]) && ! isset($failed[$k]));
foreach ($fixed as $k) {
    fwrite(STDOUT, "::notice::passou no PostgreSQL, remova de known-failures.txt: $k\n");
}
foreach ($new as $k) {
    fwrite(STDOUT, "::error::falha nova no PostgreSQL: $k\n");
}
printf("PostgreSQL: %d falha(s), %d conhecida(s), %d nova(s)\n", count($failed), count($failed) - count($new), count($new));
exit($new === [] ? 0 : 1);
