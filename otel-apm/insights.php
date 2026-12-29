<?php
#ddev-generated
/**
 * Template and file insights for the otel-apm add-on.
 *
 * Adds to every trace:
 *  - one span per rendered Twig or Blade template, with its exact self time;
 *  - the number and time of file checks and reads, as totals (never a span per
 *    call): per template, and for the whole request on the root span;
 *  - the size of the answer's body and its Content-Type, on the root span, when that size is known.
 *
 * The distro loads this file at the start of each request, through its option
 * opentelemetry_distro.user_bootstrap_php_file. Nothing in the project changes.
 * It only uses the distro's hook() function, which observes functions from the
 * outside; a hook that throws is logged by the extension and never reaches the
 * page. The size is the exception, see countOutput().
 *
 * How time is measured. There is a stack of the template calls in progress.
 * Whenever it changes, the time since the previous change goes to the template
 * that was on top, so self times never overlap and add up to the time spent in
 * templates. Time spent in the hooks themselves goes to nobody; it is reported
 * as insights.overhead_ms.
 *
 * Twig 3.9+ renders with generators, and PHP reports a generator to hooks as many
 * short calls: one from each resume to the next yield. Hooking the compiled
 * templates would therefore run a hook for every piece of text. Twig\Template's own
 * yield() and yieldBlock() only hand over to those ("yield from"), and PHP skips a
 * generator that is handing over. So they are reported just four times per render:
 * start, hand over, resume, finish. The stack changes at the first and the last.
 */

declare(strict_types=1);

namespace DdevOtelApm;

/** One template render, or all calls of one template's macros by one parent: one span. */
final class Render
{
    public int $self = 0;
    public int $end = 0;
    public int $calls = 1;
    public int $fileCount = 0;
    public int $fileNs = 0;
    public ?object $span = null;
    public ?object $context = null;

    public function __construct(
        public readonly string $engine,
        public readonly string $kind,
        public readonly string $name,
        public readonly int $start,
    ) {
    }
}

/** One call that is in progress: a render, a block or a macro. */
final class Call
{
    public function __construct(public readonly Render $render, public readonly ?object $scope)
    {
    }
}

final class Insights
{
    /**
     * A span costs more than all other work for a render together. So this many
     * renders of a template get a span each, and later ones share one more span
     * per parent, with the number of calls on it. The totals stay exact.
     */
    private const MAX_SPANS_PER_TEMPLATE = 25;
    /** Renders beyond this get no span at all; the summary still counts them. */
    private const MAX_SPANS = 2000;
    /** Rows in the summaries on the root span, and their total size in bytes. */
    private const MAX_TEMPLATES = 100;
    private const MAX_PATHS = 50;
    private const MAX_JSON = 32768;
    private const MAX_NAME = 200;
    /** Distinct paths to remember; calls for further paths only count in the totals. */
    private const MAX_DISTINCT_PATHS = 20000;

    /** Function => group. Only functions that take the path as their first argument. */
    private const FILE_FUNCTIONS = [
        'file_exists' => 'check', 'is_file' => 'check', 'is_dir' => 'check', 'is_link' => 'check',
        'is_readable' => 'check', 'is_writable' => 'check', 'is_writeable' => 'check', 'is_executable' => 'check',
        'stat' => 'check', 'lstat' => 'check', 'filemtime' => 'check', 'fileatime' => 'check', 'filectime' => 'check',
        'filesize' => 'check', 'fileperms' => 'check', 'fileowner' => 'check', 'filegroup' => 'check',
        'fileinode' => 'check', 'filetype' => 'check', 'realpath' => 'check',
        'scandir' => 'list', 'glob' => 'list', 'opendir' => 'list', 'dir' => 'list',
        'fopen' => 'read', 'file_get_contents' => 'read', 'file' => 'read', 'readfile' => 'read',
        'parse_ini_file' => 'read',
    ];

    private static string $ns = '';
    private static ?object $tracer = null;
    /** OpenTelemetry's stack of active spans. */
    private static ?object $storage = null;
    /** Add to hrtime() to get the wall clock in nanoseconds. */
    private static int $clockOffset = 0;

    /** @var list<Call> calls in progress, the innermost last */
    private static array $stack = [];
    /** The render of the innermost call: the one that time and file lookups go to. */
    private static ?Render $top = null;
    /** hrtime of the last change of the stack: time before it has been given to a template. */
    private static int $last = 0;

    /** @var list<Render> all renders, to end their spans at the end of the request */
    private static array $renders = [];
    /** @var array<string, list<Call>> generators in progress, per method and template object */
    private static array $running = [];
    /** @var list<?Call> plain functions in progress */
    private static array $functions = [];
    /** @var array<int, list<Render>> renders in progress, per template object */
    private static array $byObject = [];
    /** @var array<string, int> renders so far, per engine, kind and template */
    private static array $seen = [];
    /** @var array<string, Render> renders that share a span, per parent render and template */
    private static array $shared = [];
    /** @var array<class-string, array{string, string}> compiled Twig class => name, kind */
    private static array $twigClasses = [];
    /** @var array<string, string> engine and template name => source file */
    private static array $templatePaths = [];
    /** @var array<string, array{string, string}> hashed view name => component name, class file */
    private static array $inlineComponents = [];
    /** @var array<string, true> compiled macro methods that have a hook */
    private static array $macroMethods = [];
    /** @var ?\WeakMap<object, string> macro object => the name of its template */
    private static ?\WeakMap $macros = null;
    /** @var array<string, array{string,string,int,int,int,int,int}> */
    private static array $templates = [];

    private static int $spanCount = 0;
    private static int $renderCount = 0;
    private static int $overhead = 0;
    /** Renders that were not measured, see canMeasure(). */
    private static int $unmeasured = 0;
    /** Has the page used Twig's stream() or streamBlock()? */
    private static bool $streams = false;

    private static int $fileStart = 0;
    private static int $fileCount = 0;
    private static int $fileNs = 0;
    /** @var array<string, int> */
    private static array $fileGroups = ['check' => 0, 'list' => 0, 'read' => 0];
    /** @var array<string, int> */
    private static array $fileFunctions = [];
    /** @var array<string, array{0:int,1:int,2:array<string,int>,3:array<string,int>}> path => count, ns, functions, templates */
    private static array $paths = [];

    /** Bytes that went through our output buffer, see countOutput(). */
    private static int $sent = 0;
    /** Is our output buffer in place? */
    private static bool $counting = false;
    /** Was it still there when the page ended its answer with fastcgi_finish_request()? */
    private static bool $answered = false;

    private static bool $finished = false;

    public static function start(): void
    {
        // The distro's own copy of the OpenTelemetry classes has a prefix, so it
        // can't clash with a copy in the project.
        self::$ns = \OpenTelemetry\Distro\get_config_option_by_name('scoped_deps_enabled') ? 'OTelDistroScoped\\' : '';
        // The distro looks at OTEL_PHP_EXCLUDED_URLS after it has loaded this file. A queue that
        // runs for minutes must not pay for hooks, and remember every render, for nothing.
        $excluded = [self::$ns . 'OpenTelemetry\SDK\SdkAutoloader', 'isExcludedUrl'];
        if (is_callable($excluded) && $excluded()) {
            return;
        }
        self::$clockOffset = (int) (microtime(true) * 1e9) - hrtime(true);

        // Runs just before the root span ends, after all shutdown functions of the project.
        \OpenTelemetry\Distro\hook(self::$ns . 'OpenTelemetry\SDK\Trace\AutoRootSpan', 'shutdownHandler', static function (): void {
            try {
                self::finish();
            } catch (\Throwable $e) {
                error_log('otel-apm insights: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            }
        });

        self::hookTwig();
        self::hookBlade();
        self::hookFiles();
        self::countOutput();
    }

    // ---------------------------------------------------------------- stack

    /**
     * Can the template that starts now be measured? There is one stack and one clock,
     * so not when other code can run halfway without a hook telling so:
     *  - in a PHP Fiber, which can pause anywhere. OpenTelemetry also gives a warning
     *    in the page when it is used in a Fiber that it doesn't know;
     *  - below Twig's stream(), where the page gets each piece, can do anything
     *    before it asks for the next one, and may never do that.
     */
    private static function canMeasure(): bool
    {
        if (\Fiber::getCurrent() !== null) {
            return false;
        }
        if (self::$streams) {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (($frame['class'] ?? '') === 'Twig\TemplateWrapper' && str_starts_with($frame['function'], 'stream')) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function enter(Render $render, int $now): Call
    {
        if (self::$top !== null) {
            self::$top->self += $now - self::$last;
        }
        // Spans started from here on (queries, HTTP calls) become children of this one.
        // Attached to the storage directly: Context::activate() adds a debug object when
        // zend.assertions is on, as in DDEV, and that one takes two backtraces per call:
        // 40% of the cost of these hooks on a page with 700 renders.
        $scope = null;
        if ($render->context !== null && $render->context !== self::$top?->context) {
            self::$storage ??= (self::$ns . 'OpenTelemetry\Context\Context')::storage();
            $scope = self::$storage->attach($render->context);
        }
        self::$stack[] = $call = new Call($render, $scope);
        self::$top = $render;
        self::resumeClock($now);

        return $call;
    }

    private static function leave(?Call $call, int $now): void
    {
        // Not on the stack: thrown away together with a call around it.
        if ($call === null || !in_array($call, self::$stack, true)) {
            return;
        }
        self::$top->self += $now - self::$last;
        // Calls above this one were interrupted by an exception and never finished.
        do {
            $last = array_pop(self::$stack);
            $last->render->end = $now;
            $last->scope?->detach();
        } while ($last !== $call);
        self::$top = self::$stack === [] ? null : self::$stack[count(self::$stack) - 1]->render;
        self::resumeClock($now);
    }

    /** The time since $now was spent in a hook, so it goes to nobody. */
    private static function resumeClock(int $now): void
    {
        self::$last = hrtime(true);
        self::$overhead += self::$last - $now;
    }

    /** The render for a template that starts now: a new one, or a shared one if there were many. */
    private static function render(string $engine, string $kind, string $name, int $now): Render
    {
        self::$renderCount++;
        $key = $engine . $kind . $name;
        self::$seen[$key] = ($seen = self::$seen[$key] ?? 0) + 1;

        return $seen < self::MAX_SPANS_PER_TEMPLATE
            ? self::begin($engine, $kind, $name, $now)
            : self::shared($engine, $kind, $name, $now);
    }

    /** One render, and one span, for all calls of a template by the same parent. */
    private static function shared(string $engine, string $kind, string $name, int $now): Render
    {
        // Called by itself (a macro that calls a macro, a template that includes itself).
        if (self::$top !== null && self::$top->name === $name && self::$top->kind === $kind) {
            self::$top->calls++;

            return self::$top;
        }
        $key = (self::$top === null ? 0 : spl_object_id(self::$top)) . $engine . $kind . $name;
        if (isset(self::$shared[$key])) {
            self::$shared[$key]->calls++;

            return self::$shared[$key];
        }

        return self::$shared[$key] = self::begin($engine, $kind, $name, $now);
    }

    private static function begin(string $engine, string $kind, string $name, int $now): Render
    {
        $render = new Render($engine, $kind, $name, $now);
        self::$renders[] = $render;
        if (self::$spanCount < self::MAX_SPANS) {
            self::$spanCount++;
            self::$tracer ??= (self::$ns . 'OpenTelemetry\API\Globals')::tracerProvider()->getTracer('ddev-otel-apm.insights');
            $context = (self::$ns . 'OpenTelemetry\Context\Context')::getCurrent();
            $render->span = self::$tracer->spanBuilder($engine . ' ' . $name)
                ->setParent($context)
                ->setStartTimestamp($now + self::$clockOffset)
                ->startSpan();
            $render->context = $render->span->storeInContext($context);
        } else {
            // No span of its own: what runs in it stays below the nearest parent that has one.
            $render->context = self::$top?->context;
        }

        return $render;
    }

    /** Hooks a function that isn't a generator. $render gives its render, or null to skip the call. */
    private static function hookFunction(?string $class, string $function, \Closure $render, bool $isRender = false): void
    {
        \OpenTelemetry\Distro\hook(
            $class,
            $function,
            static function (mixed $object, array $params) use ($render, $isRender): void {
                $now = hrtime(true);
                if (!self::canMeasure()) {
                    self::$unmeasured += $isRender ? 1 : 0;
                    // Fibers take turns, so their calls can't be on this list.
                    if (\Fiber::getCurrent() === null) {
                        self::$functions[] = null;
                    }

                    return;
                }
                $new = $render($object, $params, $now);
                self::$functions[] = $new === null ? null : self::enter($new, $now);
            },
            static function (): void {
                if (\Fiber::getCurrent() === null) {
                    self::leave(array_pop(self::$functions), hrtime(true));
                }
            },
        );
    }

    private static function name(string $name): string
    {
        if (str_starts_with($name, '__string_template__')) {
            return '(string template)';
        }

        return strlen($name) > self::MAX_NAME ? substr($name, 0, self::MAX_NAME - 3) . '...' : $name;
    }

    // ----------------------------------------------------------------- Twig

    private static function hookTwig(): void
    {
        // Hooks are looked up by the class that declares the method, so these cover
        // every compiled template: they all extend Twig\Template.
        $render = static fn (object $template, array $params, int $now): Render => self::beginTwig($template, $now);
        self::hookGenerator('yield', $render);
        self::hookGenerator('yieldBlock', self::blockOwner(...));

        $stream = static function (): void {
            self::$streams = true;
        };
        \OpenTelemetry\Distro\hook('Twig\TemplateWrapper', 'stream', $stream);
        \OpenTelemetry\Distro\hook('Twig\TemplateWrapper', 'streamBlock', $stream);

        // Twig 3.0 to 3.8, without generators.
        self::hookFunction('Twig\Template', 'displayWithErrorHandling', $render, true);
        self::hookFunction('Twig\Template', 'displayBlock', static fn (object $template, array $params, int $now): ?Render
            => method_exists($template, 'yieldBlock') ? null : self::blockOwner($template, $params, $now));

        // Macros: objects that hold a closure (3.30+), a static method (3.9+) or a function.
        self::hookFunction('Twig\TwigMacro', 'callLegacy', self::macroOwner(...));
        self::hookFunction('Twig\TwigMacro', 'call', self::macroOwner(...));
        $macro = static fn (mixed $object, array $params, int $now): ?Render => ($params[0] ?? null) instanceof \Twig\Template
            ? self::ownerOf($params[0], 'macro', self::twigName($params[0])[0], $now)
            : null;
        self::hookFunction('Twig\Extension\CoreExtension', 'callMacro', $macro);
        self::hookFunction(null, 'twig_call_macro', $macro);
        // Twig 3.15 to 3.29 call the compiled macro_name() method directly, on the
        // template that this method gives.
        \OpenTelemetry\Distro\hook('Twig\Template', 'getTemplateForMacro', null, static function (object $template, array $params, mixed $owner): void {
            $method = $params[0] ?? null;
            if (!is_object($owner) || !is_string($method) || isset(self::$macroMethods[$owner::class . $method])) {
                return;
            }
            self::$macroMethods[$owner::class . $method] = true;
            self::hookFunction($owner::class, $method, static fn (object $template, array $params, int $now): Render
                => self::ownerOf($template, 'macro', self::twigName($template)[0], $now));
        });
    }

    /** @return array{string, string} the name and kind of a compiled template */
    private static function twigName(object $template): array
    {
        if (isset(self::$twigClasses[$template::class])) {
            return self::$twigClasses[$template::class];
        }
        $name = $template->getTemplateName();
        $path = $template->getSourceContext()->getPath();
        // Craft renders the homepage as "", and finds templates/index.twig.
        $name = self::name($name !== '' ? $name : basename($path));
        self::$templatePaths['twig ' . $name] = $path;

        // An embed is a class of its own with the name of the template it is in.
        return self::$twigClasses[$template::class] = [$name, preg_match('/___\d+$/', $template::class) ? 'embed' : 'render'];
    }

    private static function beginTwig(object $template, int $now): Render
    {
        [$name, $kind] = self::twigName($template);

        return self::$byObject[spl_object_id($template)][] = self::render('twig', $kind, $name, $now);
    }

    /** Hooks a method of Twig\Template that is a generator. */
    private static function hookGenerator(string $method, \Closure $render): void
    {
        $startLine = 0;
        /** @var ?array<int, true> $handOvers lines with "yield from" */
        $handOvers = null;

        \OpenTelemetry\Distro\hook(
            'Twig\Template',
            $method,
            static function (object $template, array $params) use ($method, $render, &$startLine): void {
                $now = hrtime(true);
                $line = self::line();
                // The first call is a start, and a generator never resumes at the first
                // statement of its method.
                $startLine = $startLine ?: $line;
                if ($line !== $startLine) {
                    self::skip($now);

                    return;
                }
                $id = $method . spl_object_id($template);
                if (!self::canMeasure()) {
                    self::$unmeasured += $method === 'yield' ? 1 : 0;
                    // A null for the end of this call. Not for a Fiber: they take turns.
                    if (\Fiber::getCurrent() === null) {
                        self::$running[$id][] = null;
                    }

                    return;
                }
                $new = $render($template, $params, $now);
                self::$running[$id][] = $new === null ? null : self::enter($new, $now);
            },
            static function (object $template, array $params, mixed $value, ?\Throwable $error) use ($method, &$handOvers): void {
                $now = hrtime(true);
                if (\Fiber::getCurrent() !== null) {
                    return;
                }
                $handOvers ??= self::linesWithYieldFrom($method);
                // It has only paused if it gives a value, or nothing from a "yield from".
                if ($error === null && ($value !== null || isset($handOvers[self::line()]))) {
                    self::skip($now);

                    return;
                }
                $id = spl_object_id($template);
                $call = self::pop(self::$running, $method . $id);
                if ($call !== null && $method === 'yield') {
                    self::pop(self::$byObject, $id);
                }
                self::leave($call, $now);
            },
        );
    }

    /** Takes the last item from one of the lists, and the list too when it is empty: a worker can make many templates. */
    private static function pop(array &$lists, string|int $key): ?object
    {
        if (!isset($lists[$key])) {
            return null;
        }
        $item = array_pop($lists[$key]);
        if ($lists[$key] === []) {
            unset($lists[$key]);
        }

        return $item;
    }

    /** For a hook that changes nothing: keep its own time out of the template's. */
    private static function skip(int $now): void
    {
        if (self::$top !== null) {
            self::$top->self += $now - self::$last;
        }
        self::resumeClock($now);
    }

    /** The line where the hooked method is now. */
    private static function line(): int
    {
        return debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['line'] ?? 0;
    }

    /** @return array<int, true> */
    private static function linesWithYieldFrom(string $method): array
    {
        $reflection = new \ReflectionMethod('Twig\Template', $method);
        $lines = [];
        // Not file(): that one is hooked.
        $source = new \SplFileObject($reflection->getFileName());
        $source->seek($reflection->getStartLine() - 1);
        for ($line = $reflection->getStartLine(); $line <= $reflection->getEndLine() && $source->valid(); $line++) {
            if (str_contains((string) $source->current(), 'yield from ')) {
                $lines[$line] = true;
            }
            $source->next();
        }

        return $lines;
    }

    /** The render of a call to yieldBlock() or displayBlock(). */
    private static function blockOwner(object $template, array $params, int $now): ?Render
    {
        // The same choice as Twig makes in that method.
        [$name, , $blocks, $useBlocks] = $params + [null, [], [], true];
        $owner = ($useBlocks ? $blocks[$name][0] ?? null : null) ?? $template->getBlocks()[$name][0] ?? null;

        // No owner: Twig now calls the same method on the parent template.
        return $owner === null ? null : self::ownerOf($owner, 'block', self::twigName($owner)[0], $now);
    }

    /** The render of a call to a macro object. */
    private static function macroOwner(object $macro, array $params, int $now): Render
    {
        self::$macros ??= new \WeakMap();
        if (!isset(self::$macros[$macro])) {
            $body = \Closure::bind(fn (): \Closure => $this->body, $macro, $macro::class)();
            $template = (new \ReflectionFunction($body))->getClosureThis();
            self::$macros[$macro] = $template instanceof \Twig\Template ? self::twigName($template)[0] : '(macro)';
        }

        return self::ownerOf($macro, 'macro', self::$macros[$macro], $now);
    }

    /**
     * The render that a block or macro belongs to. A block of a template that is
     * being rendered counts as part of that render, also when a parent layout
     * calls it. Macros, and blocks of a template that isn't being rendered
     * itself, get one span per calling template, with the number of calls.
     */
    private static function ownerOf(object $owner, string $kind, string $name, int $now): Render
    {
        $id = spl_object_id($owner);
        if ($kind === 'block' && !empty(self::$byObject[$id])) {
            return self::$byObject[$id][count(self::$byObject[$id]) - 1];
        }

        return self::shared('twig', $kind, $name, $now);
    }

    // ---------------------------------------------------------------- Blade

    private static function hookBlade(): void
    {
        // Which inline component a view with a hash for a name belongs to.
        \OpenTelemetry\Distro\hook('Illuminate\View\Component', 'resolveView', null, static function (object $component, array $params, mixed $view): void {
            if (!is_string($view) || !str_starts_with($view, '__components::') || isset(self::$inlineComponents[$view])) {
                return;
            }
            $class = new \ReflectionClass($component);
            // Blade::render() wraps its text in an anonymous class.
            self::$inlineComponents[$view] = $class->isAnonymous()
                ? ['(string template)', '']
                : ['components.' . ($component->componentName ?: $class->getName()), (string) $class->getFileName()];
        });
        // Views, includes, layouts, and components (class based, anonymous and
        // inline) all end up here, once per render.
        self::hookFunction('Illuminate\View\View', 'getContents', static function (object $view, array $params, int $now): Render {
            $path = (string) $view->getPath();
            $engine = str_ends_with($path, '.blade.php') ? 'blade' : 'php';
            $name = $view->name();
            // Laravel stores a view that comes from a string under a hash of its text.
            if (str_starts_with($name, '__components::')) {
                [$name, $path] = self::$inlineComponents[$name] ?? ['(string template)', ''];
            }
            $name = self::name($name);
            self::$templatePaths[$engine . ' ' . $name] ??= $path;

            return self::render($engine, 'render', $name, $now);
        }, true);
    }

    // ---------------------------------------------------------------- files

    private static function hookFiles(): void
    {
        $pre = static function (): void {
            self::$fileStart = hrtime(true);
        };
        foreach (self::FILE_FUNCTIONS as $function => $group) {
            if (!function_exists($function)) {
                continue;
            }
            self::$fileFunctions[$function] = 0;
            \OpenTelemetry\Distro\hook(null, $function, $pre, static function (mixed $object, array $params) use ($function, $group): void {
                $now = hrtime(true);
                $path = $params[0] ?? '';
                if (
                    !is_string($path)
                    // Not a file on disk: php://temp, https://... and the like.
                    || (str_contains($path, '://') && !str_starts_with($path, 'file://'))
                    // The distro's own class loader.
                    || str_starts_with($path, '/opt/opentelemetry/')
                ) {
                    return;
                }
                $ns = $now - self::$fileStart;
                self::$fileCount++;
                self::$fileNs += $ns;
                self::$fileGroups[$group]++;
                self::$fileFunctions[$function]++;
                $template = '';
                if (self::$top !== null) {
                    self::$top->fileCount++;
                    self::$top->fileNs += $ns;
                    $template = self::$top->name;
                }
                if (isset(self::$paths[$path])) {
                    $row = &self::$paths[$path];
                    $row[0]++;
                    $row[1] += $ns;
                    $row[2][$function] = ($row[2][$function] ?? 0) + 1;
                    $row[3][$template] = ($row[3][$template] ?? 0) + 1;
                } elseif (count(self::$paths) < self::MAX_DISTINCT_PATHS) {
                    self::$paths[$path] = [1, $ns, [$function => 1], [$template => 1]];
                }
            });
        }
    }

    // --------------------------------------------------------------- output

    /**
     * Echo can't be hooked, and PHP doesn't tell how much it sent. But with the setting output_buffering, as in
     * DDEV, each request starts with an empty output buffer that everything goes through: echo, readfile(),
     * php://output. This puts one that counts in its place, with the same size. So the page finds as many buffers
     * as before, and what it writes leaves at the same moments. Without that buffer there is nothing to replace,
     * and one more could change what a page does with its own.
     */
    private static function countOutput(): void
    {
        $buffers = ob_get_status(true);
        if (count($buffers) !== 1 || $buffers[0]['name'] !== 'default output handler' || $buffers[0]['buffer_used'] !== 0) {
            return;
        }
        ob_end_clean();
        self::$counting = ob_start(static function (string $output, int $phase): string {
            // Also called for output that the page throws away.
            if (($phase & PHP_OUTPUT_HANDLER_CLEAN) === 0) {
                self::$sent += strlen($output);
            }
            if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0) {
                self::$counting = false;
            }

            return $output;
        }, $buffers[0]['chunk_size']);

        // Laravel and Symfony end every answer with this. PHP sends nothing of what comes after it.
        if (function_exists('fastcgi_finish_request')) {
            \OpenTelemetry\Distro\hook(null, 'fastcgi_finish_request', static function (): void {
                self::$answered = self::$answered || self::$counting;
            });
        }
    }

    /** Records the bytes of the body before compression, and what they are. Not when that isn't certain. */
    private static function recordAnswer(object $root): void
    {
        // What PHP sends when the page doesn't say.
        $type = ini_get('default_mimetype') . (ini_get('default_charset') ? '; charset=' . ini_get('default_charset') : '');
        $headers = [];
        foreach (headers_list() as $header) {
            [$name, $value] = explode(':', $header, 2) + ['', ''];
            $headers[strtolower($name)] = trim($value);
        }
        $size = self::bodySize($headers);
        if ($size !== null) {
            $root->setAttribute('http.response.body.size', $size);
            $root->setAttribute('http.response.header.content-type', [$headers['content-type'] ?? $type]);
        }
    }

    /** @param array<string, string> $headers */
    private static function bodySize(array $headers): ?int
    {
        // No body is sent, whatever the page wrote.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD' || in_array(http_response_code(), [204, 304], true)) {
            return null;
        }
        // Compressed by the page itself, or a file that the web server sends.
        if (isset($headers['content-encoding']) || isset($headers['x-accel-redirect']) || isset($headers['x-sendfile'])) {
            return null;
        }
        $length = ctype_digit($headers['content-length'] ?? '') ? (int) $headers['content-length'] : null;
        if (self::$answered) {
            return self::$sent;
        }
        // PHP throws all buffers away when memory runs out, without telling ours.
        $buffers = ob_get_status(true);
        if (!self::$counting || $buffers === []) {
            // The page took our buffer away, as Craft does before it sends a file. Then it gives the size itself.
            return $length;
        }
        $size = self::$sent + array_shift($buffers)['buffer_used'];
        // Those that the page left open. PHP sends what is in them after this.
        foreach ($buffers as $buffer) {
            if ($buffer['name'] !== 'default output handler') {
                return $length;
            }
            $size += $buffer['buffer_used'];
        }

        return $size;
    }

    // --------------------------------------------------------------- finish

    private static function finish(): void
    {
        if (self::$finished) {
            return;
        }
        self::$finished = true;
        $begin = hrtime(true);
        // Still in progress: the page stopped in the middle of a template.
        self::leave(self::$stack[0] ?? null, $begin);
        $root = (self::$ns . 'OpenTelemetry\API\Trace\LocalRootSpan')::current();

        foreach (self::$renders as $render) {
            $key = $render->engine . ' ' . $render->kind . ' ' . $render->name;
            $row = &self::$templates[$key];
            $row ??= [$render->engine, $render->kind, $render->name, 0, 0, 0, 0];
            $row[3] += $render->calls;
            $row[4] += $render->self;
            $row[5] += $render->fileCount;
            $row[6] += $render->fileNs;
            unset($row);
            if ($render->span === null) {
                continue;
            }
            $render->span->setAttribute('template.engine', $render->engine);
            $render->span->setAttribute('template.name', $render->name);
            $render->span->setAttribute('template.kind', $render->kind);
            $render->span->setAttribute('template.self_ms', self::ms($render->self));
            if ($render->calls > 1) {
                $render->span->setAttribute('template.calls', $render->calls);
            }
            if ($render->fileCount > 0) {
                $render->span->setAttribute('file.count', $render->fileCount);
                $render->span->setAttribute('file.ms', self::ms($render->fileNs));
            }
            $render->span->end(max($render->end, $render->start) + self::$clockOffset);
        }

        $root->setAttribute('template.count', self::$renderCount);
        $root->setAttribute('template.total_ms', self::ms(array_sum(array_column(self::$templates, 4))));
        $root->setAttribute('template.unmeasured', self::$unmeasured);
        $root->setAttribute('template.spans_dropped', count(self::$renders) - self::$spanCount);
        uasort(self::$templates, static fn (array $a, array $b): int => $b[4] <=> $a[4]);
        $rows = [];
        foreach (array_slice(self::$templates, 0, self::MAX_TEMPLATES) as [$engine, $kind, $name, $count, $self, $files, $fileNs]) {
            $path = self::$templatePaths[$engine . ' ' . $name] ?? '';
            $rows[] = ['name' => $name, 'path' => self::name(self::shortPath($path)), 'engine' => $engine, 'kind' => $kind, 'count' => $count, 'self_ms' => self::ms($self), 'files' => $files, 'files_ms' => self::ms($fileNs)];
        }
        $root->setAttribute('template.summary', self::json($rows));
        $root->setAttribute('template.summary_total', count(self::$templates));

        $root->setAttribute('file.count', self::$fileCount);
        $root->setAttribute('file.ms', self::ms(self::$fileNs));
        $root->setAttribute('file.check_count', self::$fileGroups['check']);
        $root->setAttribute('file.list_count', self::$fileGroups['list']);
        $root->setAttribute('file.read_count', self::$fileGroups['read']);
        $root->setAttribute('file.path_count', count(self::$paths));
        $root->setAttribute('file.functions', self::json(array_filter(self::$fileFunctions)));
        uasort(self::$paths, static fn (array $a, array $b): int => $b[0] <=> $a[0] ?: $b[1] <=> $a[1]);
        $rows = [];
        foreach (array_slice(self::$paths, 0, self::MAX_PATHS, true) as $path => [$count, $ns, $functions, $templates]) {
            arsort($functions);
            arsort($templates);
            $row = ['path' => self::name(self::shortPath((string) $path)), 'count' => $count, 'ms' => self::ms($ns), 'functions' => $functions];
            if (array_key_first($templates) !== '') {
                $row['template'] = array_key_first($templates);
            }
            $rows[] = $row;
        }
        $root->setAttribute('file.top_paths', self::json($rows));

        self::recordAnswer($root);

        $root->setAttribute('insights.parts', 'templates,files');
        $root->setAttribute('insights.overhead_ms', self::ms(self::$overhead + hrtime(true) - $begin));
    }

    private static function shortPath(string $path): string
    {
        return str_starts_with($path, '/var/www/html/') ? substr($path, 14) : $path;
    }

    private static function ms(int $ns): float
    {
        return round($ns / 1e6, 3);
    }

    /** JSON of a list, with rows left out from the end until it fits. */
    private static function json(array $rows): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $json = (string) json_encode($rows, $flags);
        while (strlen($json) > self::MAX_JSON && $rows !== []) {
            $rows = array_slice($rows, 0, intdiv(count($rows) * 3, 4), true);
            $json = (string) json_encode($rows, $flags);
        }

        return $json;
    }
}

Insights::start();
