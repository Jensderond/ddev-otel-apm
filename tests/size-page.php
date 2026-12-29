<?php
// The site of size-test.php: one answer per scenario, each sent in another way. Runs in php-fpm.

$text = static fn (int $bytes): string => str_repeat("0123456789abcde\n", intdiv($bytes, 16) + 1);
$body = substr($text(300_000), 0, 300_000);
$file = '/tmp/size-file.bin';
if (!is_file($file)) {
    file_put_contents($file, $body);
}
$scenario = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (!str_starts_with($scenario, 'default-')) {
    header('Content-Type: text/plain');
}
if (str_starts_with($scenario, 'yii') || str_starts_with($scenario, 'symfony')) {
    require '/libraries/http/vendor/autoload.php';
}
$yii = static function (): \yii\web\Response {
    defined('YII_DEBUG') || define('YII_DEBUG', false);
    require_once '/libraries/http/vendor/yiisoft/yii2/Yii.php';
    @mkdir('/tmp/runtime');
    new \yii\web\Application(['id' => 'size', 'basePath' => '/tmp', 'vendorPath' => '/libraries/http/vendor', 'components' => [
        'request' => ['cookieValidationKey' => 'x'],
    ]]);

    return \Yii::$app->getResponse();
};
$request = static fn () => \Symfony\Component\HttpFoundation\Request::createFromGlobals();

switch ($scenario) {
    case 'nothing':
        break;
    // Without a Content-Type. PHP adds its own, for the first before the end of the page and for the second after it.
    case 'default-large':
        echo $body;
        break;
    case 'default-small':
    case 'small':
        echo 'x';
        echo 'é';
        break;
    case 'large':
        echo $body;
        break;
    case 'pieces':
        foreach (str_split($body, 700) as $piece) {
            echo $piece;
        }
        break;
    case 'flushed':
        foreach (str_split($body, 100_000) as $piece) {
            echo $piece;
            ob_flush();
            flush();
        }
        break;
    case 'readfile':
        readfile($file);
        break;
    case 'php-output':
        file_put_contents('php://output', $body);
        break;
    case 'exit':
        echo substr($body, 0, 5000);
        exit('stop');
    case 'shutdown':
        register_shutdown_function(static function (): void {
            echo 'from a shutdown function';
        });
        echo substr($body, 0, 5000);
        break;
    case 'thrown-away':
        echo 'not sent';
        ob_clean();
        echo 'sent';
        break;
    case 'left-open':
        ob_start();
        echo substr($body, 0, 5000);
        ob_start();
        echo 'more';
        break;
    case 'answered':
        ob_start();
        echo substr($body, 0, 5000);
        fastcgi_finish_request();
        echo 'nobody gets this';
        fastcgi_finish_request();
        break;
    case 'exception':
        echo 'before ';
        throw new \RuntimeException('deliberate');
    case 'levels':
        echo json_encode([ob_get_level(), ob_get_length(), ob_get_status()['chunk_size'] ?? null, ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_STDFLAGS]);
        echo json_encode([ob_get_level(), strlen(ob_get_contents())]);
        break;
    case 'redirect':
        header('Location: /small');
        break;

        // Not known.
    case 'no-buffer':
        ob_end_clean();
        echo $body;
        break;
    case 'flushed-away':
        echo 'x';
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        echo $body;
        break;
    case 'own-handler':
        ob_start(static fn (string $output): string => str_replace('a', 'aaa', $output));
        echo $body;
        break;
    case 'gzip':
        ob_start('ob_gzhandler');
        echo $body;
        break;
    case 'not-modified':
        http_response_code(304);
        break;
    case 'accel':
        header('X-Accel-Redirect: /internal/size-file.bin');
        break;
    case 'memory':
        ini_set('memory_limit', '16M');
        ini_set('display_errors', '0');
        echo 'x';
        for ($all = [];;) {
            $all[] = str_repeat('x', 100_000);
        }

        // With Content-Length, as Craft does before a file: its buffer is gone, but the size is known.
    case 'no-buffer-with-length':
        ob_end_clean();
        header('Content-Length: ' . strlen($body));
        echo $body;
        break;

    case 'yii':
        $response = $yii();
        $response->format = 'raw';
        $response->content = $body;
        $response->send();
        break;
    case 'yii-file':
        $yii()->sendFile($file, 'a.bin')->send();
        break;
    case 'yii-file-craft':
        $response = $yii();
        ob_end_clean();
        $response->sendFile($file, 'a.bin')->send();
        break;
    case 'yii-stream':
        $response = $yii();
        $response->stream = static fn (): array => str_split($body, 50_000);
        $response->send();
        break;
    case 'yii-error-page':
        $yii();
        echo 'not sent';
        throw new \yii\web\NotFoundHttpException('deliberate');
    case 'symfony':
        (new \Symfony\Component\HttpFoundation\Response($body))->prepare($request())->send();
        echo 'nobody gets this';
        break;
    case 'symfony-file':
        (new \Symfony\Component\HttpFoundation\BinaryFileResponse($file, 200, ['Content-Type' => 'text/plain']))->prepare($request())->send();
        break;
    case 'symfony-stream':
        (new \Symfony\Component\HttpFoundation\StreamedResponse(static function () use ($body): void {
            foreach (str_split($body, 50_000) as $piece) {
                echo $piece;
                ob_flush();
                flush();
            }
        }))->prepare($request())->send();
        break;
}
