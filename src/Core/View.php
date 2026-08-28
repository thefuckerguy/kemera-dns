<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use RuntimeException;

final class View
{
    public static function render(string $template, array $data = [], string $layout = 'layouts/app'): void
    {
        $templateFile = BASE_PATH . '/views/' . $template . '.php';
        $layoutFile = BASE_PATH . '/views/' . $layout . '.php';
        if (!is_file($templateFile) || !is_file($layoutFile)) {
            throw new RuntimeException('Шаблон не найден: ' . $template);
        }
        extract($data, EXTR_SKIP);
        ob_start();
        require $templateFile;
        $content = (string) ob_get_clean();
        $flashes = Web::pullFlash();
        Web::clearOldInput();
        require $layoutFile;
    }
}
