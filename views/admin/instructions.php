<?php

use Vpn\Cabinet\Core\Web;

$hasOldInput = Web::hasOldInput();
$oldId = (int) Web::old('id', -1);
?>
<h1>Готовые инструкции</h1>
<div class="stack">
<?php foreach (array_merge($instructions, [['id' => 0, 'slug' => '', 'title' => '', 'summary' => '', 'body' => '', 'is_active' => 1, 'sort_order' => 100]]) as $item):
    $restore = $hasOldInput && $oldId === (int) $item['id'];
?>
    <form class="panel form-grid" method="post">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
        <label>Slug<input class="field" name="slug" value="<?= Web::escape($restore ? Web::old('slug') : $item['slug']) ?>" required></label>
        <label>Название<input class="field" name="title" value="<?= Web::escape($restore ? Web::old('title') : $item['title']) ?>" required></label>
        <label class="wide">Краткое описание<input class="field" name="summary" value="<?= Web::escape($restore ? Web::old('summary') : $item['summary']) ?>"></label>
        <label class="wide">Текст<textarea name="body" required><?= Web::escape($restore ? Web::old('body') : $item['body']) ?></textarea></label>
        <label>Порядок<input class="field" type="number" name="sort_order" value="<?= (int) ($restore ? Web::old('sort_order', 100) : $item['sort_order']) ?>"></label>
        <label class="checkbox"><input type="checkbox" name="is_active" <?= $restore ? (Web::old('is_active', '') !== '' ? 'checked' : '') : ((int) $item['is_active'] ? 'checked' : '') ?>> Показывать</label>
        <div class="wide"><button class="button"><?= (int) $item['id'] ? 'Сохранить' : 'Добавить инструкцию' ?></button></div>
    </form>
<?php endforeach; ?>
</div>
