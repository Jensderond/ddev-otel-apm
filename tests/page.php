<?php
// One "request" for insights-test.php, run with the extension: page.php <scenario> <library> [use_yield]
// The time really waited per template goes to stderr, the spans come from OpenTelemetry's console exporter.

namespace App;

$scenario = $argv[1];
$library = "/libraries/{$argv[2]}";
$waited = [];
register_shutdown_function(static function () use (&$waited): void {
    fwrite(STDERR, "\nWAITED " . json_encode($waited) . "\n");
});

if ($scenario === 'files') {
    $dir = '/tmp/lookups';
    @mkdir($dir);
    file_put_contents("$dir/f.txt", "a=1\n");
    $file = "$dir/f.txt";
    // Unqualified calls in a namespace, and every other way to call a function.
    for ($i = 0; $i < 100; $i++) {
        file_exists($file);
        \is_file($file);
    }
    array_map('is_dir', [$dir, $dir, $dir]);
    call_user_func('filemtime', $file);
    $name = 'filesize';
    $name($file);
    $callable = stat(...);
    $callable($file);
    (new \ReflectionFunction('is_readable'))->invoke($file);
    file_exists("$dir/missing");
    scandir($dir);
    glob("$dir/*");
    closedir(opendir($dir));
    fclose(fopen($file, 'r'));
    file_get_contents($file);
    file($file);
    parse_ini_file($file);
    // A path as an object, as Symfony Finder gives.
    is_file(new \SplFileInfo($file));
    // Not lookups on disk.
    fclose(fopen('php://memory', 'r'));
    file_get_contents('data://text/plain,x');
    exit;
}
if ($scenario === 'queries') {
    // More spans than the 512 that are sent at a time, with each way to use a prepared statement.
    $db = new \PDO('sqlite::memory:');
    $once = $db->prepare('select 1 as once where 1 = ?');
    for ($i = 0; $i < 700; $i++) {
        $once->execute([$i]);
        $each = $db->prepare('select 2 as each_time where 1 = ?');
        $each->execute([$i]);
        $each->fetchAll();
    }
    $once->execute([1]);
    // What is remembered for a statement goes away with the statement.
    $jobs = static function () use ($db): int {
        for ($i = 0; $i < 1024; $i++) {
            $db->prepare('select 3 as gone')->execute();
        }

        return memory_get_usage();
    };
    $jobs();
    $before = $jobs();
    fwrite(STDERR, 'RESULT bytes per statement ' . round(($jobs() - $before) / 1024) . "\n");
    exit;
}
if ($scenario === 'paths') {
    for ($i = 0; $i < 3000; $i++) {
        file_exists('/tmp/' . str_repeat('long-name-é-', 40) . $i);
    }
    exit;
}

require "$library/vendor/autoload.php";

if ($scenario === 'blade') {
    function_exists('wait') || eval('function wait(int $ms, string $name): string { global $waited; $s = hrtime(true); usleep($ms * 1000); $waited[$name] = ($waited[$name] ?? 0) + (hrtime(true) - $s) / 1e6; return ""; }');
    $files = new \Illuminate\Filesystem\Filesystem();
    @mkdir('/tmp/blade');
    $app = \Illuminate\Container\Container::getInstance();
    $compiler = new \Illuminate\View\Compilers\BladeCompiler($files, '/tmp/blade');
    $engines = new \Illuminate\View\Engines\EngineResolver();
    $engines->register('blade', fn () => new \Illuminate\View\Engines\CompilerEngine($compiler, $files));
    $factory = new \Illuminate\View\Factory($engines, new \Illuminate\View\FileViewFinder($files, [__DIR__ . '/blade']), new \Illuminate\Events\Dispatcher($app));
    $factory->setContainer($app);
    $app->instance('view', $factory);
    $app->instance(\Illuminate\Contracts\View\Factory::class, $factory);
    $app->instance('blade.compiler', $compiler);
    $app->instance('config', new \Illuminate\Config\Repository(['view' => ['compiled' => '/tmp/blade']]));
    $app->instance(\Illuminate\Contracts\Foundation\Application::class, new class { public function getNamespace(): string { return 'App\\'; } });
    \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    class_exists(InlineBadge::class) || eval('namespace App; class InlineBadge extends \Illuminate\View\Component { public function render() { return "<i>{!! wait(14, \'components.inline-badge\') !!}{{ \$slot }}</i>"; } }');
    $compiler->component(InlineBadge::class, 'inline-badge');
    class_exists(InlineWarmup::class) || eval('namespace App; class InlineWarmup extends \Illuminate\View\Component { public function render() { return "<b>{{ \$slot }}</b>"; } }');
    $compiler->component(InlineWarmup::class, 'inline-warmup');
    // The first view that uses a component loads Laravel's classes for it, which takes a few ms.
    $factory->make('warmup')->render();
    $factory->make('page')->render();
    exit;
}

$options = ['cache' => '/tmp/twig-' . $argv[2] . '-' . ($argv[3] ?? '0') . PHP_VERSION_ID, 'auto_reload' => true];
if (!empty($argv[3])) {
    $options['use_yield'] = true;
}
$twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/twig'), $options);
// Compiled code calls this from the template itself, so its file tells which one.
$twig->addFunction(new \Twig\TwigFunction('wait', function (\Twig\Environment $env, int $ms) use (&$waited): string {
    foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 6) as $frame) {
        if (($frame['object'] ?? null) instanceof \Twig\Template) {
            $name = $frame['object']->getTemplateName();
            break;
        }
    }
    $start = hrtime(true);
    usleep($ms * 1000);
    $waited[$name] = ($waited[$name] ?? 0) + (hrtime(true) - $start) / 1e6;

    return '';
}, ['needs_environment' => true]));
$twig->addFunction(new \Twig\TwigFunction('fail', fn () => throw new \RuntimeException('deliberate')));
$twig->addFunction(new \Twig\TwigFunction('stop', function (): void {
    exit;
}));
$twig->addFunction(new \Twig\TwigFunction('attempt', function (string $name) use ($twig): string {
    try {
        return $twig->render($name);
    } catch (\Throwable) {
        return 'caught';
    }
}));
$echo = function (string $what, mixed $value): void {
    fwrite(STDERR, "\nRESULT {$what} " . json_encode($value) . "\n");
};
if ($scenario === 'distinct') {
    // 150 templates of 2 ms each, more than the summary has rows for.
    for ($i = 0; $i < 150; $i++) {
        $twig->createTemplate('{{ wait(2) }}' . $i, "distinct-{$i}")->render();
    }
    exit;
}
if ($scenario === 'fiber') {
    $errors = 0;
    set_error_handler(function () use (&$errors): bool {
        $errors++;

        return false;
    });
    $twig->addFunction(new \Twig\TwigFunction('in_fiber', function () use ($twig): string {
        $fiber = new \Fiber(function () use ($twig): string {
            $html = $twig->render('page.twig');
            \Fiber::suspend();

            return $html . $twig->render('b.twig');
        });
        $fiber->start();
        // Something else is rendered while the fiber waits.
        $twig->render('a.twig');
        $fiber->resume();

        return $fiber->getReturn();
    }));
    $twig->render('fiber-outer.twig');
    $echo('errors', $errors);
    $echo('last', error_get_last());
    exit;
}
if ($scenario === 'stream') {
    if (!method_exists(\Twig\TemplateWrapper::class, 'stream')) {
        $echo('unsupported', true);
        exit;
    }
    // Stopped halfway, and then other work.
    foreach ($twig->load('page.twig')->stream() as $chunk) {
        break;
    }
    unset($chunk);
    usleep(60_000);
    file_exists('/tmp/after-the-stream');
    // Two in turns, with a normal render in between.
    $one = $twig->load('a.twig')->stream();
    $two = $twig->load('tree.twig')->stream(['depth' => 2]);
    while ($one->valid() || $two->valid()) {
        $one->next();
        $twig->render('b.twig');
        $two->next();
    }
    exit;
}
if ($scenario === 'environments') {
    // A worker that makes a new environment for every job.
    foreach ([200, 1200] as $jobs) {
        for ($i = 0; $i < $jobs; $i++) {
            (new \Twig\Environment(new \Twig\Loader\ArrayLoader(['job' => '{% macro m() %}x{% endmacro %}{% import _self as s %}{{ s.m() }}']), ['cache' => '/tmp/twig-jobs']))->render('job');
        }
        gc_collect_cycles();
        $memory[] = memory_get_usage();
    }
    $echo('bytes per job', ($memory[1] - $memory[0]) / 1200);
    exit;
}
$twig->render("{$scenario}.twig", ['i' => 1]);
