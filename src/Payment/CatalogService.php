<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Domain\TicketService;

final class CatalogService
{
    public function __construct(
        private readonly CryptoPayGateway $cryptoPay = new CryptoPayGateway(),
        private readonly YooKassaGateway $yooKassa = new YooKassaGateway(),
        private readonly TicketService $tickets = new TicketService(),
    ) {
    }

    public function products(bool $activeOnly = false): array
    {
        return Database::connection()->query(
            'SELECT * FROM catalog_products' . ($activeOnly ? ' WHERE is_active=1' : '') . ' ORDER BY sort_order,name'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveProduct(array $data): void
    {
        $code = strtolower(trim((string) ($data['code'] ?? '')));
        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 190);
        $type = (string) ($data['item_type'] ?? 'service');
        if (!preg_match('/^[a-z0-9_-]{2,64}$/', $code) || $name === '' || !in_array($type, ['service', 'product'], true)) {
            throw new RuntimeException('Проверьте код, название и тип позиции.');
        }
        $priceRub = max(0, (float) ($data['price_rub'] ?? 0));
        $priceCrypto = max(0, (float) ($data['price_crypto'] ?? 0));
        $cryptoAsset = strtoupper(mb_substr(trim((string) ($data['crypto_asset'] ?? 'USDT')), 0, 16));
        $sberRate = (float) Config::get('pricing.sber_usd_sell_rate', 0);
        if ((bool) Config::get('pricing.sber_usdt_enabled', true) && $sberRate > 0) {
            $priceCrypto = SberUsdtPricingService::convertRub($priceRub, $sberRate);
            $cryptoAsset = 'USDT';
        }
        $values = [
            $code,
            $name,
            mb_substr(trim((string) ($data['description'] ?? '')), 0, 5000),
            $type,
            $priceRub,
            $priceCrypto,
            $cryptoAsset,
            !empty($data['is_active']) ? 1 : 0,
            (int) ($data['sort_order'] ?? 100),
            Database::now(),
        ];
        if (Database::isSqlite()) {
            $sql = 'INSERT INTO catalog_products (code,name,description,item_type,price_rub,price_crypto,crypto_asset,is_active,sort_order,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)
                    ON CONFLICT(code) DO UPDATE SET name=excluded.name,description=excluded.description,item_type=excluded.item_type,price_rub=excluded.price_rub,price_crypto=excluded.price_crypto,crypto_asset=excluded.crypto_asset,is_active=excluded.is_active,sort_order=excluded.sort_order,updated_at=excluded.updated_at';
        } else {
            $sql = 'INSERT INTO catalog_products (code,name,description,item_type,price_rub,price_crypto,crypto_asset,is_active,sort_order,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE name=VALUES(name),description=VALUES(description),item_type=VALUES(item_type),price_rub=VALUES(price_rub),price_crypto=VALUES(price_crypto),crypto_asset=VALUES(crypto_asset),is_active=VALUES(is_active),sort_order=VALUES(sort_order),updated_at=VALUES(updated_at)';
        }
        Database::connection()->prepare($sql)->execute($values);
    }

    public function createOrder(array $user, string $code, string $provider): array
    {
        if (!in_array($provider, ['cryptopay', 'yookassa'], true)) {
            throw new RuntimeException('Неизвестный способ оплаты.');
        }
        $stmt = Database::connection()->prepare('SELECT * FROM catalog_products WHERE code=? AND is_active=1');
        $stmt->execute([strtolower(trim($code))]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Услуга или товар не найдены.');
        $amount = $provider === 'cryptopay' ? (float) $product['price_crypto'] : (float) $product['price_rub'];
        if ($amount <= 0) {
            throw new RuntimeException('Для этого способа оплаты цена не задана.');
        }
        $order = [
            'public_id' => Id::uuid(),
            'amount' => $amount,
            'currency' => $provider === 'cryptopay' ? strtoupper((string) $product['crypto_asset']) : 'RUB',
            'idempotency_key' => Id::uuid(),
        ];
        Database::connection()->prepare(
            'INSERT INTO catalog_orders (public_id,user_id,product_code,provider,amount,currency,status,idempotency_key) VALUES (?,?,?,?,?, ?,"creating",?)'
        )->execute([$order['public_id'], $user['id'], $product['code'], $provider, $amount, $order['currency'], $order['idempotency_key']]);
        $paymentProduct = [
            'id' => 0,
            'name' => $product['name'],
            'duration_days' => 0,
            'crypto_asset' => $order['currency'],
            'payment_description' => ($product['item_type'] === 'product' ? 'Товар: ' : 'Услуга: ') . $product['name'],
            'payment_type' => 'catalog',
            'return_url' => rtrim((string) Config::get('app.cabinet_url'), '/') . '/cabinet#catalog',
        ];
        try {
            $payment = $provider === 'cryptopay'
                ? $this->cryptoPay->createInvoice($order, $paymentProduct)
                : $this->yooKassa->createPayment($order, $paymentProduct, $user);
            $externalId = (string) ($provider === 'cryptopay' ? ($payment['invoice_id'] ?? '') : ($payment['id'] ?? ''));
            $paymentUrl = (string) ($provider === 'cryptopay'
                ? ($payment['bot_invoice_url'] ?? $payment['web_app_invoice_url'] ?? '')
                : ($payment['confirmation']['confirmation_url'] ?? ''));
            if ($externalId === '' || $paymentUrl === '') {
                throw new RuntimeException('Платежная система не вернула ссылку.');
            }
            Database::connection()->prepare('UPDATE catalog_orders SET status="pending",external_id=?,payment_url=?,provider_payload=? WHERE public_id=?')
                ->execute([$externalId, $paymentUrl, json_encode($payment, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $order['public_id']]);
        } catch (Throwable $exception) {
            Database::connection()->prepare('UPDATE catalog_orders SET status="failed",error_message=? WHERE public_id=?')->execute([$exception->getMessage(), $order['public_id']]);
            throw $exception;
        }
        return $this->find((string) $order['public_id']) ?? throw new RuntimeException('Заказ не найден.');
    }

    public function findByExternal(string $provider, string $externalId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT o.*,p.name product_name,p.description product_description,p.item_type,
                    u.id,u.telegram_id,u.username,u.first_name,u.last_name,u.email,u.is_blocked
             FROM catalog_orders o JOIN catalog_products p ON p.code=o.product_code JOIN users u ON u.id=o.user_id
             WHERE o.provider=? AND o.external_id=?'
        );
        $stmt->execute([$provider, $externalId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function complete(array $order, array $payload): void
    {
        $current = Database::transaction(static function (PDO $pdo) use ($order, $payload): ?array {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM catalog_orders WHERE public_id=?'));
            $stmt->execute([$order['public_id']]);
            $locked = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$locked || $locked['status'] === 'paid') {
                return null;
            }
            if (!in_array($locked['status'], ['pending', 'processing'], true)) {
                throw new RuntimeException('Заказ каталога нельзя завершить из статуса ' . $locked['status'] . '.');
            }
            if (!empty($locked['ticket_id'])) {
                $pdo->prepare('UPDATE catalog_orders SET status="paid",paid_at=?,provider_payload=?,error_message=NULL WHERE public_id=?')
                    ->execute([Database::now(), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $order['public_id']]);
                return null;
            }
            $pdo->prepare('UPDATE catalog_orders SET status="processing",provider_payload=?,error_message=NULL WHERE public_id=?')
                ->execute([json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $order['public_id']]);
            return $locked;
        });
        if ($current === null) {
            return;
        }
        $ticket = $this->tickets->createForCatalogOrder($order, implode("\n", [
            'Оплачен заказ дополнительной позиции.',
            'Заказ: ' . $order['public_id'],
            ($order['item_type'] === 'product' ? 'Товар: ' : 'Услуга: ') . $order['product_name'],
            'Сумма: ' . $order['amount'] . ' ' . $order['currency'],
            'Пожалуйста, уточните детали выполнения заказа в этом диалоге.',
        ]), (string) $order['public_id']);
        Database::connection()->prepare(
            'UPDATE catalog_orders
             SET status="paid",paid_at=COALESCE(paid_at,?),ticket_id=?,error_message=NULL
             WHERE public_id=? AND status IN ("pending","processing") AND (ticket_id IS NULL OR ticket_id=?)'
        )->execute([Database::now(), (int) $ticket['id'], $order['public_id'], (int) $ticket['id']]);
    }

    private function find(string $publicId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM catalog_orders WHERE public_id=?');
        $stmt->execute([$publicId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
