<?php

declare(strict_types=1);

$failures = 0;
$checks = 0;

function check(string $what, bool $ok, mixed $got = null): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
        echo "  FAIL  {$what}", $got === null ? '' : ': got ' . (is_string($got) ? $got : json_encode($got, JSON_UNESCAPED_SLASHES)), "\n";
    }
}

function same(string $what, mixed $expected, mixed $got): void
{
    check($what, $expected === $got, $got);
    if ($expected !== $got) {
        echo '        expected ', json_encode($expected, JSON_UNESCAPED_SLASHES), "\n";
    }
}

function finish(string $name): never
{
    global $failures, $checks;
    printf("%s %s: %d checks, %d failed\n", $failures ? 'FAILED' : 'ok    ', $name, $checks, $failures);
    exit($failures ? 1 : 0);
}
