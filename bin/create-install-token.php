<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Install\BootstrapTokenService;
use Vpn\Cabinet\Install\InstallationState;

if ((new InstallationState())->isSealed()) {
    fwrite(STDERR, "Web-bootstrap отключён: deployment уже содержит .env или отмечен установленным.\n");
    exit(1);
}

$options = getopt('', ['ttl::']);
$ttl = (int) ($options['ttl'] ?? 900);

try {
    $token = (new BootstrapTokenService())->issue($ttl);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}

echo "Одноразовый bootstrap token (показывается только сейчас, не передавайте его в URL):\n";
echo $token . "\n";
echo "Срок действия: {$ttl} секунд. Новый выпуск немедленно отзывает предыдущий token.\n";
