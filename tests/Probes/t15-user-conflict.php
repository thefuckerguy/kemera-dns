<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\TicketService;
use Vpn\Cabinet\Http\WebController;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;

[$script, $databasePath, $sessionPath] = array_pad($argv, 3, '');
if ($databasePath === '' || $sessionPath === '') {
    throw new RuntimeException('T15 probe requires database and session paths.');
}
session_save_path($sessionPath);
Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('database', ['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('telegram.support_forum_id', '');
Auth::loginUser(1);
Web::startSession();
$_SESSION['_csrf'] = 't15-conflict-csrf';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_POST = [
    '_csrf' => 't15-conflict-csrf',
    'message' => 'Stale HTTP reply',
    'ticket_version' => '0',
];

$pdo = Database::connection();
ob_start();
register_shutdown_function(static function () use ($pdo): void {
    $body = (string) ob_get_clean();
    echo json_encode([
        'status' => (int) http_response_code(),
        'body' => json_decode($body, true),
        'messages' => (int) $pdo->query('SELECT COUNT(*) FROM ticket_messages')->fetchColumn(),
        'version' => (int) $pdo->query('SELECT version FROM tickets WHERE id=1')->fetchColumn(),
        'outbox' => (int) $pdo->query('SELECT COUNT(*) FROM ticket_notification_outbox')->fetchColumn(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
});

(new WebController(tickets: new TicketService((new FakeTelegram())->api)))->replyTicket('1');
