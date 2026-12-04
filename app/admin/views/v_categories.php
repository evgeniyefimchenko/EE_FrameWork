<?php // @ee-align 257 | @ee-flow 11>3>8
if (!defined('ENV_SITE')) exit(header('Location: /', true, 301)); ?>
<!-- Таблица категорий -->
<main>
    <div class="container-fluid px-4">
        <?php
        $availableContentLanguageCodes = is_array($availableContentLanguageCodes ?? null) ? $availableContentLanguageCodes : [];
        $currentContentLanguageCode = strtoupper((string) ($currentContentLanguageCode ?? ee_get_default_content_lang_code()));
        $defaultContentLanguageCode = strtoupper((string) ($defaultContentLanguageCode ?? ee_get_default_content_lang_code()));
        $showContentLanguageSwitcher = count(array_unique(array_map('strtoupper', $availableContentLanguageCodes))) > 1;
        $escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $groupUrl = static fn(?int $group, string $language): string => '/admin/categories?' . http_build_query(['language_code' => $language, 'group' => $group]);
        $groupAction = '/admin/category_group';
        ?>
        <a href="/admin/category_edit/id?language_code=<?= rawurlencode((string) ($currentContentLanguageCode ?: $defaultContentLanguageCode)) ?>" data-bs-toggle="tooltip" data-bs-placement="top" title="<?= $lang['sys.add'] ?>" type="button"
           class="btn btn-info mx-1 float-end">
            <i class="fa fa-plus-circle"></i>&nbsp;<?= $lang['sys.add'] ?>
        </a>        
        <a href="/admin/category_edit/id?preset=storage&amp;language_code=<?= rawurlencode($currentContentLanguageCode) ?>" class="btn btn-outline-secondary mx-1 float-end"><?= htmlspecialchars($lang['sys.create_storage_category'], ENT_QUOTES, 'UTF-8') ?></a>
        <h1 class="mt-4"><?= $lang['sys.categories'] ?></h1>
        <?php if ($showContentLanguageSwitcher): ?>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <span class="small text-muted"><?= htmlspecialchars((string)($lang['sys.content_language'] ?? 'Язык контента')) ?>:</span>
                <div class="btn-group btn-group-sm" role="group" aria-label="<?= htmlspecialchars((string)($lang['sys.content_language'] ?? 'Язык контента')) ?>">
                    <?php foreach ($availableContentLanguageCodes as $availableLanguageCode): ?>
                        <a
                            href="<?= $escape($groupUrl($selectedCategoryGroup, (string) $availableLanguageCode)) ?>"
                            class="btn <?= $availableLanguageCode === $currentContentLanguageCode ? 'btn-primary active' : 'btn-outline-secondary' ?>"
                        >
                            <?= htmlspecialchars((string)$availableLanguageCode) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <span class="small text-muted"><?= htmlspecialchars((string)($lang['sys.translation_list_help'] ?? 'Список показывает записи выбранного языка контента.')) ?></span>
            </div>
        <?php endif; ?>
        <?php if ($categoryGroups): ?>
            <nav class="d-flex flex-wrap gap-2 mb-3" aria-label="<?= $escape($lang['sys.category_groups']) ?>">
                <?php foreach ([-1 => $lang['sys.category_group_all'], 0 => $lang['sys.category_group_none']] + $categoryGroups as $id => $label):
                    $group = $id < 0 ? null : (int) $id;
                    $active = $group === $selectedCategoryGroup; ?>
                    <a class="btn btn-sm <?= $active ? 'btn-primary' : 'btn-outline-secondary' ?>"
                        <?= $active ? 'aria-current="page"' : '' ?>
                        href="<?= $escape($groupUrl($group, $currentContentLanguageCode)) ?>"><?= $escape($label) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php if ($canManageGroups):
            $contextFields = '<input type="hidden" name="csrf" value="' . $escape(\classes\system\CsrfService::tokenForUrl($groupAction)) . '">'
                . '<input type="hidden" name="language_code" value="' . $escape($currentContentLanguageCode) . '">'
                . '<input type="hidden" name="return_group" value="' . ($selectedCategoryGroup ?? -1) . '">';
            ?>
            <details class="border rounded p-2 mb-3">
                <summary><?= $escape($lang['sys.category_group_manage']) ?></summary>
                <p class="small text-body-secondary mt-2"><?= $escape($lang['sys.category_group_help']) ?></p>
                <form method="post" action="<?= $groupAction ?>" class="d-flex flex-wrap align-items-end gap-2 mb-3">
                    <?= $contextFields ?>
                    <label class="form-label mb-0"><?= $escape($lang['sys.category_group_new']) ?>
                        <input class="form-control" name="name" maxlength="80" required>
                    </label>
                    <button class="btn btn-outline-primary" name="operation" value="create"><?= $escape($lang['sys.add']) ?></button>
                </form>
                <?php if ($categoryGroups && $groupCategoryChoices): ?>
                    <form method="post" action="<?= $groupAction ?>" class="d-flex flex-wrap align-items-end gap-2 mb-3">
                        <?= $contextFields ?>
                        <label class="form-label mb-0"><?= $escape($lang['sys.category']) ?>
                            <select class="form-select" name="category_id" required>
                                <option value=""><?= $escape($lang['sys.category_group_choose']) ?></option>
                                <?php foreach ($groupCategoryChoices as $choice): ?>
                                    <option value="<?= (int) $choice['category_id'] ?>"><?= $escape($choice['title']) ?> (#<?= (int) $choice['category_id'] ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="form-label mb-0"><?= $escape($lang['sys.category_group_destination']) ?>
                            <select class="form-select" name="group_id" required>
                                <option value=""><?= $escape($lang['sys.category_group_choose']) ?></option>
                                <option value="0" <?= $selectedCategoryGroup === 0 ? 'selected' : '' ?>><?= $escape($lang['sys.category_group_none']) ?></option>
                                <?php foreach ($categoryGroups as $id => $label): ?>
                                    <option value="<?= (int) $id ?>" <?= $selectedCategoryGroup === (int) $id ? 'selected' : '' ?>><?= $escape($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button class="btn btn-outline-primary" name="operation" value="assign"><?= $escape($lang['sys.category_group_move']) ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($selectedCategoryGroup > 0): ?>
                    <form method="post" action="<?= $groupAction ?>" class="d-flex flex-wrap align-items-end gap-2">
                        <?= $contextFields ?>
                        <input type="hidden" name="group_id" value="<?= $selectedCategoryGroup ?>">
                        <label class="form-label mb-0"><?= $escape($lang['sys.category_group_selected']) ?>
                            <input class="form-control" name="name" maxlength="80" value="<?= $escape($categoryGroups[$selectedCategoryGroup]) ?>" required>
                        </label>
                        <button class="btn btn-outline-primary" name="operation" value="rename"><?= $escape($lang['sys.category_group_rename']) ?></button>
                        <button class="btn btn-outline-danger" name="operation" value="remove" formnovalidate><?= $escape($lang['sys.category_group_delete']) ?></button>
                    </form>
                <?php endif; ?>
            </details>
        <?php endif; ?>
        <div class="row">
            <div class="col">
                <?= $categories_table ?>
            </div>
        </div>
    </div>
</main>
