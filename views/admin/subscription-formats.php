<?php

use Vpn\Cabinet\Core\Web;

$formatLabels = ['mihomo' => 'Mihomo / Clash', 'singbox' => 'Sing-box', 'xray' => 'Xray JSON'];
$defaultRuleMatch = json_encode(['explicit_format' => ['mihomo'], 'subscription_state' => ['active']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$defaultRuleAction = json_encode(['generator' => 'mihomo', 'template_key' => 'mihomo-default', 'headers' => ['X-Subscription-Format' => 'mihomo'], 'status' => 200], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
<div class="panel-head">
    <div><h1>Форматы подписки</h1><p class="muted">Versioned JSON-шаблоны для трёх генераторов и детерминированные правила HTTP-ответа. Legacy Base64 остаётся fallback.</p></div>
</div>

<section class="panel" id="templates">
    <div class="panel-head"><div><h2>Новая версия шаблона</h2><p class="muted">Сохранение всегда создаёт immutable version. Идентичный повторный POST не создаёт дубль.</p></div></div>
    <div class="stack">
        <?php foreach ($defaultTemplates as $format => $defaultJson): ?>
            <details <?= $format === 'mihomo' ? 'open' : '' ?>>
                <summary><strong><?= Web::escape($formatLabels[$format] ?? $format) ?></strong> · строгий declarative JSON</summary>
                <form class="form-grid" method="post" action="/admin/subscription-formats/templates">
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                    <input type="hidden" name="format" value="<?= Web::escape($format) ?>">
                    <label>Код набора<input class="field" name="template_key" maxlength="64" value="<?= Web::escape($format . '-default') ?>" pattern="[a-z0-9][a-z0-9_-]{1,63}" required></label>
                    <label>Название<input class="field" name="name" maxlength="120" value="<?= Web::escape($formatLabels[$format] . ' default') ?>" required></label>
                    <label class="wide">JSON-конфигурация<textarea name="config_json" rows="10" maxlength="16384" spellcheck="false" required><?= Web::escape($defaultJson) ?></textarea></label>
                    <label class="checkbox"><input type="checkbox" name="activate" checked> Сразу активировать новую версию</label>
                    <div class="actions wide"><button class="button"><i class="ph ph-git-branch" aria-hidden="true"></i>Сохранить новую версию</button></div>
                </form>
            </details>
        <?php endforeach; ?>
    </div>
    <div class="help">Разрешены только поля выбранной схемы. PHP/JS, placeholders, выражения, неизвестные ключи и не-loopback listener запрещены валидатором.</div>
</section>

<section class="panel">
    <div class="panel-head"><div><h2>История и rollback</h2><p class="muted">Preview строится только на синтетических example.test-конфигурациях и не читает реальные ключи клиентов.</p></div><span class="tag"><?= count($templateSets) ?> наборов</span></div>
    <?php if ($templateSets): ?>
        <div class="stack">
            <?php foreach ($templateSets as $set): ?>
                <details open>
                    <summary><strong><?= Web::escape($set['name']) ?></strong> · <?= Web::escape($formatLabels[$set['format']] ?? $set['format']) ?> · active v<?= (int) ($set['active_version'] ?? 0) ?></summary>
                    <div class="table-wrap"><table><thead><tr><th>Версия</th><th>Создана</th><th>JSON</th><th>Действия</th></tr></thead><tbody>
                    <?php foreach ($set['versions'] as $version):
                        $pretty = json_encode(json_decode((string) $version['config_json'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        $isActive = (int) ($set['active_version'] ?? 0) === (int) $version['version'];
                    ?>
                        <tr>
                            <td><strong>v<?= (int) $version['version'] ?></strong><?php if ($isActive): ?> <span class="status active">active</span><?php endif; ?></td>
                            <td><?= Web::escape($version['created_at']) ?></td>
                            <td><details><summary>Показать JSON</summary><pre><?= Web::escape($pretty ?: $version['config_json']) ?></pre></details></td>
                            <td>
                                <div class="actions">
                                    <form method="post" action="/admin/subscription-formats/preview" target="_blank">
                                        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                                        <input type="hidden" name="format" value="<?= Web::escape($set['format']) ?>">
                                        <input type="hidden" name="config_json" value="<?= Web::escape($version['config_json']) ?>">
                                        <button class="button secondary small" type="submit">Preview</button>
                                    </form>
                                    <?php if (!$isActive): ?>
                                        <form method="post" action="/admin/subscription-formats/templates/<?= rawurlencode((string) $set['template_key']) ?>/<?= (int) $version['version'] ?>/activate" onsubmit="return confirm('Переключить активный шаблон на эту версию?');">
                                            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                                            <button class="button secondary small" type="submit">Rollback на v<?= (int) $version['version'] ?></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody></table></div>
                </details>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="muted">Шаблоны ещё не созданы. После migration будут доступны три default v1.</p>
    <?php endif; ?>
</section>

<section class="panel" id="rules">
    <div class="panel-head"><div><h2>Declarative response rules</h2><p class="muted">Меньший priority выполняется первым. Условия внутри правила объединяются AND, значения одного условия — OR.</p></div><span class="tag"><?= count($responseRules) ?> правил</span></div>
    <details>
        <summary><strong>Dry-run сохранённых правил</strong> · только синтетический request context</summary>
        <form class="form-grid" method="post" action="/admin/subscription-formats/rules/preview" target="_blank">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <label>Explicit format<select class="field" name="explicit_format"><option value="">none</option><option value="legacy">legacy</option><option value="mihomo">mihomo</option><option value="singbox">singbox</option><option value="xray">xray</option></select></label>
            <label>Subscription state<select class="field" name="subscription_state"><option value="active">active</option><option value="inactive">inactive</option><option value="expired">expired</option><option value="deleted">deleted</option></select></label>
            <label class="wide">User-Agent<input class="field" name="user_agent" maxlength="500" value="Mihomo/1.19 Android"></label>
            <div class="actions wide"><button class="button secondary" type="submit">Показать выбранное действие</button></div>
        </form>
    </details>
    <form class="form-grid" method="post" action="/admin/subscription-formats/rules">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <label>Код правила<input class="field" name="rule_key" maxlength="64" value="explicit-mihomo" pattern="[a-z0-9][a-z0-9_-]{1,63}" required></label>
        <label>Название<input class="field" name="name" maxlength="120" value="Explicit Mihomo format" required></label>
        <label>Priority<input class="field" type="number" name="priority" min="-10000" max="10000" value="100" required></label>
        <label class="checkbox"><input type="checkbox" name="is_active" checked> Правило активно</label>
        <label class="wide">Conditions JSON<textarea name="match_json" rows="7" maxlength="16384" spellcheck="false" required><?= Web::escape($defaultRuleMatch) ?></textarea></label>
        <label class="wide">Actions JSON<textarea name="action_json" rows="8" maxlength="16384" spellcheck="false" required><?= Web::escape($defaultRuleAction) ?></textarea></label>
        <div class="actions wide"><button class="button"><i class="ph ph-plus" aria-hidden="true"></i>Создать правило</button></div>
    </form>
    <div class="help">Conditions: <code>user_agent</code>, <code>client_family</code>, <code>os_family</code>, <code>explicit_format</code>, <code>subscription_state</code>. Actions: <code>generator</code>, <code>template_key</code>, безопасные headers, status и allowlisted redirect destination. Redirect принимает только website/support/cabinet/subscription_view.</div>

    <?php if ($responseRules): ?>
        <div class="stack">
            <?php foreach ($responseRules as $rule):
                $matchPretty = json_encode($rule['match'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $actionPretty = json_encode($rule['action'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            ?>
                <details>
                    <summary><strong><?= Web::escape($rule['name']) ?></strong> · <?= Web::escape($rule['rule_key']) ?> · priority <?= (int) $rule['priority'] ?> · rev <?= (int) $rule['revision'] ?> <span class="status <?= (int) $rule['is_active'] ? 'active' : 'pending' ?>"><?= (int) $rule['is_active'] ? 'active' : 'disabled' ?></span></summary>
                    <form class="form-grid" method="post" action="/admin/subscription-formats/rules">
                        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                        <input type="hidden" name="id" value="<?= Web::escape($rule['id']) ?>">
                        <input type="hidden" name="revision" value="<?= (int) $rule['revision'] ?>">
                        <label>Код правила<input class="field" name="rule_key" maxlength="64" value="<?= Web::escape($rule['rule_key']) ?>" required></label>
                        <label>Название<input class="field" name="name" maxlength="120" value="<?= Web::escape($rule['name']) ?>" required></label>
                        <label>Priority<input class="field" type="number" name="priority" min="-10000" max="10000" value="<?= (int) $rule['priority'] ?>" required></label>
                        <label class="checkbox"><input type="checkbox" name="is_active" <?= (int) $rule['is_active'] ? 'checked' : '' ?>> Правило активно</label>
                        <label class="wide">Conditions JSON<textarea name="match_json" rows="7" maxlength="16384" spellcheck="false" required><?= Web::escape($matchPretty ?: $rule['match_json']) ?></textarea></label>
                        <label class="wide">Actions JSON<textarea name="action_json" rows="8" maxlength="16384" spellcheck="false" required><?= Web::escape($actionPretty ?: $rule['action_json']) ?></textarea></label>
                        <div class="actions wide"><button class="button secondary">Сохранить revision <?= (int) $rule['revision'] + 1 ?></button></div>
                    </form>
                </details>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
