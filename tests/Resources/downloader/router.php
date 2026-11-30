<?php

declare(strict_types=1);

// Router of the HTTP server ReactDownloaderTest starts with "php -S".
$path = rawurldecode((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH));
$output = fopen('php://output', 'w');
if ($output === false) {
    return false;
}

switch ($path) {
    case '/file':
    case '/dir/my file.zip':
        fwrite($output, 'content');
        break;
    case '/headers':
        fwrite($output, 'authorization='.($_SERVER['HTTP_AUTHORIZATION'] ?? 'none').' host='.($_SERVER['HTTP_HOST'] ?? 'none'));
        break;
    case '/redirect':
        header('Location: '.$_GET['to'], true, 302);
        fwrite($output, '<html>redirecting</html>');
        break;
    case '/loop':
        header('Location: /loop', true, 302);
        break;
    case '/no-location':
        http_response_code(302);
        fwrite($output, '<html>moved somewhere</html>');
        break;
    case '/archive/pkg.zip':
        if (($_GET['sig'] ?? '') === 'abc') {
            fwrite($output, 'signed content');
        } else {
            header('Location: ?sig=abc', true, 302);
        }
        break;
    default:
        http_response_code(404);
}
