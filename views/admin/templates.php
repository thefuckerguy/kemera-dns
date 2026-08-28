<?php

use Vpn\Cabinet\Core\Web;

$hasOldInput = Web::hasOldInput();
$oldId = (int) Web::old('id', -1);
?>
<h1>Шаблоны ответов</h1>
<div class="help">В Telegram‑форуме шаблон отправляется командой <code>/tpl код</code>.</div>
<div class="stack" style="margin-top:18px">
<?php foreach (array_merge($templates, [['id' => 0, 'code' => '', 'title' => '', 'body' => '', 'is_active' => 1]]) as $tpl):
    $restore = $hasOldInput && $oldId === (int) $tpl['id'];
?>
    <form class="panel form-grid" method="post">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <input type="hidden" name="id" value="<?= (int) $tpl['id'] ?>">
        <label>Код<input class="field" name="code" value="<?= Web::escape($restore ? Web::old('code') : $tpl['code']) ?>" required></label>
        <label>Название<input class="field" name="title" value="<?= Web::escape($restore ? Web::old('title') : $tpl['title']) ?>" required></label>
        <label class="wide">Текст<textarea name="body" required><?= Web::escape($restore ? Web::old('body') : $tpl['body']) ?></textarea></label>
        <label class="checkbox"><input type="checkbox" name="is_active" <?= $restore ? (Web::old('is_active', '') !== '' ? 'checked' : '') : ((int) $tpl['is_active'] ? 'checked' : '') ?>> Активен</label>
        <div><button class="button"><?= (int) $tpl['id'] ? 'Сохранить' : 'Добавить шаблон' ?></button></div>
    </form>
<?php endforeach; ?>
</div>
