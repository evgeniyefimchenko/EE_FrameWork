<?php
if (!defined('ENV_SITE')) exit(header('Location: /', true, 301));

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep filter scope and outcome visible
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$label = static fn(string $key): string => $escape($lang[$key] ?? '');
$pageUrl = static fn(int $page): string => '/admin/filters_panel?' . http_build_query([
    'language_code' => $facetLanguage,
    'q' => $facetSearch,
    'page' => $page,
], '', '&', PHP_QUERY_RFC3986);

$renderFacetTable = static function () use ($escape, $label, $pageUrl, $facetTable) {
    $page = $facetTable['page'];
    $pages = $facetTable['pages'];
    ?>
    <div class="table-responsive" tabindex="0" role="region" aria-labelledby="facet-table-caption">
        <table class="table table-hover align-middle mb-0">
            <caption class="visually-hidden" id="facet-table-caption"><?= $label('sys.filters_management') ?></caption>
            <thead>
                <tr>
                    <th scope="col"><?= $label('sys.category') ?></th>
                    <th scope="col"><?= $label('sys.facet_property_count') ?></th>
                    <th scope="col"><?= $label('sys.facet_last_recalculation') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $label('sys.details') ?></span></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($facetTable['rows'] as $category): ?>
                <tr>
                    <th scope="row">
                        <?= $escape($category['entity_name']) ?>
                        <small class="text-body-secondary fw-normal">#<?= (int) $category['entity_id'] ?></small>
                    </th>
                    <td>
                    <?php if ($category['filters_count'] > 0): ?>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal"
                                data-bs-target="#filterDetailModal" data-entity-id="<?= (int) $category['entity_id'] ?>"
                                data-entity-name="<?= $escape($category['entity_name']) ?>">
                            <?= $label('sys.details') ?> (<?= (int) $category['filters_count'] ?>)
                        </button>
                    <?php else: ?>
                        0
                    <?php endif; ?>
                    </td>
                    <td><?= $escape($category['last_recalculation'] ?? '') ?></td>
                    <td class="text-end">
                        <button type="submit" form="facet-rebuild-form" name="entity_id"
                                value="<?= (int) $category['entity_id'] ?>" class="btn btn-sm btn-outline-primary">
                            <?= $label('sys.facet_rebuild_branch') ?>
                        </button>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($facetTable['rows'] === []): ?>
                <tr><td colspan="4" class="text-center text-body-secondary py-4"><?= $label('sys.facet_no_categories') ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($facetTable['total'] > 0): ?>
        <p class="small text-body-secondary mt-2 mb-0"><?= $label('sys.found_count') ?> <?= (int) $facetTable['total'] ?></p>
    <?php endif; ?>
    <?php if ($pages > 1): ?>
        <nav class="mt-3" aria-label="<?= $label('sys.filters_management') ?>">
            <ul class="pagination pagination-sm justify-content-center mb-0">
                <?php if ($page > 1): ?>
                    <li class="page-item"><a class="page-link" href="<?= $escape($pageUrl($page - 1)) ?>">
                        <?= $label('sys.facet_previous_page') ?>
                    </a></li>
                <?php endif; ?>
                <li class="page-item"><span class="page-link" aria-current="page"><?= (int) $page ?> / <?= (int) $pages ?></span></li>
                <?php if ($page < $pages): ?>
                    <li class="page-item"><a class="page-link" href="<?= $escape($pageUrl($page + 1)) ?>">
                        <?= $label('sys.facet_next_page') ?>
                    </a></li>
                <?php endif; ?>
            </ul>
        </nav>
    <?php endif; ?>
    <?php
};

if (empty($is_full_page_load)) {
    $renderFacetTable();
    return;
}

$action = '/admin/regenerate_filters';
$resetUrl = '/admin/filters_panel?' . http_build_query(['language_code' => $facetLanguage], '', '&', PHP_QUERY_RFC3986);
?>
<main>
    <div class="container-fluid px-4" id="facet-panel">
        <h1 class="mt-4 mb-3"><?= $escape($page_title ?? '') ?></h1>

        <div class="d-flex flex-wrap gap-3 justify-content-between align-items-end mb-3">
            <form method="get" action="/admin/filters_panel" class="d-flex flex-wrap gap-2 align-items-end">
                <div>
                    <label class="form-label" for="facet-language"><?= $label('sys.language') ?></label>
                    <select class="form-select" id="facet-language" name="language_code">
                        <?php foreach ($facetLanguages as $code): ?>
                            <option value="<?= $escape($code) ?>"<?= $code === $facetLanguage ? ' selected' : '' ?>><?= $escape($code) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="facet-search"><?= $label('sys.facet_search') ?></label>
                    <input type="search" class="form-control" id="facet-search" name="q" maxlength="120" value="<?= $escape($facetSearch) ?>">
                </div>
                <button class="btn btn-primary" type="submit"><?= $label('sys.apply_filters') ?></button>
                <?php if ($facetSearch !== ''): ?>
                    <a class="btn btn-outline-secondary" href="<?= $escape($resetUrl) ?>"><?= $label('sys.clear') ?></a>
                <?php endif; ?>
            </form>

            <form action="<?= $escape($action) ?>" method="post" id="facet-rebuild-form">
                <input type="hidden" name="language_code" value="<?= $escape($facetLanguage) ?>">
                <input type="hidden" name="csrf" value="<?= $escape(\classes\system\CsrfService::tokenForUrl($action)) ?>">
                <button class="btn btn-outline-primary" type="submit" name="scope" value="all">
                    <?= $label('sys.facet_rebuild_language') ?> (<?= $escape($facetLanguage) ?>)
                </button>
            </form>
        </div>

        <div id="facet-operation-status" class="mb-3" role="status" aria-atomic="true"
             data-running="<?= $label('sys.facet_rebuild_running') ?>"
             data-result="<?= $label('sys.facet_rebuild_result') ?>"
             data-failed="<?= $label('sys.facet_rebuild_failed') ?>"
             data-busy="<?= $label('sys.facet_rebuild_busy') ?>"
             data-refresh-failed="<?= $label('sys.filters_table_update_failed') ?>"></div>

        <div id="filters-table-container" data-refresh-url="/admin/get_filters_table?<?= $escape(http_build_query([
            'language_code' => $facetLanguage,
            'q' => $facetSearch,
            'page' => $facetTable['page'],
        ], '', '&', PHP_QUERY_RFC3986)) ?>">
            <?php $renderFacetTable(); ?>
        </div>
    </div>
</main>

<div class="modal fade" id="filterDetailModal" tabindex="-1" aria-labelledby="filterDetailModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="filterDetailModalLabel"><?= $label('sys.details') ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= $label('sys.close') ?>"></button>
            </div>
            <div class="modal-body" data-loading="<?= $label('sys.loading') ?>"
                 data-empty="<?= $label('sys.filters_no_generated') ?>"
                 data-error="<?= $label('sys.server_request_error') ?>"></div>
        </div>
    </div>
</div>
