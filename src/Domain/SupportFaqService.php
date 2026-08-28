<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Database;

final class SupportFaqService
{
    public function categories(bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM support_faq_categories' . ($activeOnly ? ' WHERE is_active=1' : '') . ' ORDER BY sort_order,title';
        return Database::connection()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function items(?string $category = null, bool $activeOnly = false): array
    {
        $where = [];
        $values = [];
        if ($category !== null) {
            $where[] = 'i.category_code=?';
            $values[] = $category;
        }
        if ($activeOnly) {
            $where[] = 'i.is_active=1';
            $where[] = 'c.is_active=1';
        }
        $stmt = Database::connection()->prepare(
            'SELECT i.*,c.title category_title FROM support_faq_items i JOIN support_faq_categories c ON c.code=i.category_code'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY c.sort_order,i.sort_order,i.question'
        );
        $stmt->execute($values);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function item(string $code): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT i.*,c.title category_title FROM support_faq_items i JOIN support_faq_categories c ON c.code=i.category_code WHERE i.code=? AND i.is_active=1 AND c.is_active=1'
        );
        $stmt->execute([$code]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function saveCategory(array $data): void
    {
        $code = strtolower(trim((string) ($data['code'] ?? '')));
        $title = mb_substr(trim((string) ($data['title'] ?? '')), 0, 190);
        if (!preg_match('/^[a-z0-9_-]{2,32}$/', $code) || $title === '') {
            throw new RuntimeException('Проверьте код и название раздела FAQ.');
        }
        $values = [$code, $title, (int) ($data['sort_order'] ?? 100), !empty($data['is_active']) ? 1 : 0, Database::now()];
        $sql = Database::isSqlite()
            ? 'INSERT INTO support_faq_categories (code,title,sort_order,is_active,updated_at) VALUES (?,?,?,?,?) ON CONFLICT(code) DO UPDATE SET title=excluded.title,sort_order=excluded.sort_order,is_active=excluded.is_active,updated_at=excluded.updated_at'
            : 'INSERT INTO support_faq_categories (code,title,sort_order,is_active,updated_at) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),sort_order=VALUES(sort_order),is_active=VALUES(is_active),updated_at=VALUES(updated_at)';
        Database::connection()->prepare($sql)->execute($values);
    }

    public function saveItem(array $data): void
    {
        $code = strtolower(trim((string) ($data['code'] ?? '')));
        $category = strtolower(trim((string) ($data['category_code'] ?? '')));
        $question = mb_substr(trim((string) ($data['question'] ?? '')), 0, 255);
        $answer = trim((string) ($data['answer'] ?? ''));
        if (!preg_match('/^[a-z0-9_-]{2,32}$/', $code) || !preg_match('/^[a-z0-9_-]{2,32}$/', $category) || $question === '' || $answer === '') {
            throw new RuntimeException('Заполните код, раздел, вопрос и ответ.');
        }
        $values = [$code, $category, $question, $answer, (int) ($data['sort_order'] ?? 100), !empty($data['is_active']) ? 1 : 0, Database::now()];
        $sql = Database::isSqlite()
            ? 'INSERT INTO support_faq_items (code,category_code,question,answer,sort_order,is_active,updated_at) VALUES (?,?,?,?,?,?,?) ON CONFLICT(code) DO UPDATE SET category_code=excluded.category_code,question=excluded.question,answer=excluded.answer,sort_order=excluded.sort_order,is_active=excluded.is_active,updated_at=excluded.updated_at'
            : 'INSERT INTO support_faq_items (code,category_code,question,answer,sort_order,is_active,updated_at) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE category_code=VALUES(category_code),question=VALUES(question),answer=VALUES(answer),sort_order=VALUES(sort_order),is_active=VALUES(is_active),updated_at=VALUES(updated_at)';
        Database::connection()->prepare($sql)->execute($values);
    }
}
