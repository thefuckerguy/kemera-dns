<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;

final class BotMenuService
{
    public const CALLBACKS = ['start', 'back', 'main', 'plans', 'access', 'referral', 'promo', 'instructions', 'support', 'web', 'password_reset'];

    private const DEFAULT_BUTTONS = [
        ['row_number' => 1, 'column_number' => 1, 'label' => 'Тарифы и покупка', 'action_value' => 'plans'],
        ['row_number' => 1, 'column_number' => 2, 'label' => 'Мой DNS', 'action_value' => 'access'],
        ['row_number' => 2, 'column_number' => 1, 'label' => 'Промокод', 'action_value' => 'promo'],
        ['row_number' => 2, 'column_number' => 2, 'label' => 'Инструкции', 'action_value' => 'instructions'],
        ['row_number' => 3, 'column_number' => 1, 'label' => 'Поддержка', 'action_value' => 'support'],
        ['row_number' => 3, 'column_number' => 2, 'label' => 'Реферальная программа', 'action_value' => 'referral'],
        ['row_number' => 4, 'column_number' => 1, 'label' => 'Личный кабинет', 'action_value' => 'web'],
    ];

    public function ensureDefaults(): void
    {
        Database::connection()->prepare('UPDATE bot_menu_buttons SET label=?,updated_at=? WHERE action_value=? AND label=?')
            ->execute(['Мой DNS', Database::now(), 'access', 'Мой VPN']);
        if ((int) Database::connection()->query('SELECT COUNT(*) FROM bot_menu_buttons')->fetchColumn() > 0) {
            return;
        }

        Database::transaction(static function (PDO $pdo): void {
            if ((int) $pdo->query('SELECT COUNT(*) FROM bot_menu_buttons')->fetchColumn() > 0) {
                return;
            }
            $stmt = $pdo->prepare('INSERT INTO bot_menu_buttons (id,menu_type,row_number,column_number,label,emoji,custom_emoji_id,button_style,action_type,action_value,is_active,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $now = Database::now();
            foreach (self::DEFAULT_BUTTONS as $button) {
                $stmt->execute([
                    Id::uuid(),
                    'inline',
                    $button['row_number'],
                    $button['column_number'],
                    $button['label'],
                    '',
                    '',
                    'default',
                    'callback',
                    $button['action_value'],
                    1,
                    $now,
                    $now,
                ]);
            }
        });
    }

    public function all(?string $type = null, bool $activeOnly = false): array
    {
        $where = [];
        $values = [];
        if ($type !== null) {
            $where[] = 'menu_type=?';
            $values[] = $type;
        }
        if ($activeOnly) {
            $where[] = 'is_active=1';
        }
        $stmt = Database::connection()->prepare('SELECT * FROM bot_menu_buttons' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY menu_type,row_number,column_number,id');
        $stmt->execute($values);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function save(array $data): void
    {
        $type = (string) ($data['menu_type'] ?? 'inline');
        $label = mb_substr(trim((string) ($data['label'] ?? '')), 0, 64);
        $actionType = (string) ($data['action_type'] ?? 'callback');
        $value = trim((string) ($data['action_value'] ?? ''));
        $style = (string) ($data['button_style'] ?? 'default');
        if (!in_array($type, ['inline', 'reply'], true) || $label === '' || !in_array($actionType, ['callback', 'url'], true) || $value === '') {
            throw new RuntimeException('Проверьте тип меню, подпись и действие кнопки.');
        }
        if ($actionType === 'callback' && !in_array($value, self::CALLBACKS, true)) {
            throw new RuntimeException('Выбрано неизвестное действие бота.');
        }
        if ($actionType === 'url' && filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Укажите полный URL кнопки.');
        }
        if (!in_array($style, ['default', 'primary', 'success', 'danger'], true)) {
            $style = 'default';
        }
        $id = trim((string) ($data['id'] ?? ''));
        $values = [
            $type,
            max(1, min(20, (int) ($data['row_number'] ?? 1))),
            max(1, min(8, (int) ($data['column_number'] ?? 1))),
            $label,
            mb_substr(trim((string) ($data['emoji'] ?? '')), 0, 16),
            mb_substr(trim((string) ($data['custom_emoji_id'] ?? '')), 0, 64),
            $style,
            $actionType,
            mb_substr($value, 0, 700),
            !empty($data['is_active']) ? 1 : 0,
            Database::now(),
        ];
        if ($id !== '') {
            $values[] = $id;
            Database::connection()->prepare('UPDATE bot_menu_buttons SET menu_type=?,row_number=?,column_number=?,label=?,emoji=?,custom_emoji_id=?,button_style=?,action_type=?,action_value=?,is_active=?,updated_at=? WHERE id=?')->execute($values);
            return;
        }
        array_unshift($values, Id::uuid());
        Database::connection()->prepare('INSERT INTO bot_menu_buttons (id,menu_type,row_number,column_number,label,emoji,custom_emoji_id,button_style,action_type,action_value,is_active,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute($values);
    }

    public function delete(string $id): void
    {
        Database::connection()->prepare('DELETE FROM bot_menu_buttons WHERE id=?')->execute([$id]);
    }

    public function inlineMarkup(): ?array
    {
        $this->ensureDefaults();
        $rows = $this->build('inline');
        return $rows === null ? null : ['inline_keyboard' => $rows];
    }

    public function replyMarkup(): ?array
    {
        $rows = $this->build('reply');
        return $rows === null ? null : ['keyboard' => $rows, 'is_persistent' => true, 'resize_keyboard' => true];
    }

    public function findReplyByText(string $text): ?array
    {
        foreach ($this->all('reply', true) as $button) {
            if (hash_equals($this->caption($button), trim($text))) {
                return $button;
            }
        }
        return null;
    }

    private function build(string $type): ?array
    {
        $buttons = $this->all($type, true);
        if ($buttons === []) {
            return null;
        }
        $rows = [];
        foreach ($buttons as $button) {
            $item = ['text' => $this->caption($button)];
            if ((string) $button['custom_emoji_id'] !== '') {
                $item['icon_custom_emoji_id'] = (string) $button['custom_emoji_id'];
            }
            if ((string) $button['button_style'] !== 'default') {
                $item['style'] = (string) $button['button_style'];
            }
            if ($type === 'inline') {
                $item[$button['action_type'] === 'url' ? 'url' : 'callback_data'] = (string) $button['action_value'];
            }
            $rows[(int) $button['row_number']][(int) $button['column_number']] = $item;
        }
        ksort($rows);
        return array_values(array_map(static function (array $row): array {
            ksort($row);
            return array_values($row);
        }, $rows));
    }

    private function caption(array $button): string
    {
        $emoji = trim((string) ($button['emoji'] ?? ''));
        return ($emoji !== '' ? $emoji . ' ' : '') . trim((string) $button['label']);
    }
}
