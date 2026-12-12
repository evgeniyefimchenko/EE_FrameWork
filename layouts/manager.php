<!doctype html>
<?php
// @ee-align 257 | @ee-flow 11>3>8
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$bootstrap = ENV_BOOTSTRAP533_CDN
    ? 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css'
    : \classes\system\VendorAssetService::localUrl('bootstrap_css');
?>
<html lang="<?= $escape(ee_get_lang_html_attr(ee_get_current_lang_code())) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $escape($title) ?></title>
    <link rel="stylesheet" href="<?= $escape($bootstrap) ?>">
</head>
<body class="bg-body-tertiary">
    <?= $layout_content ?>
    <!-- start of non-relocatable JS scripts -->
    <?= $this->renderClientTranslations(ee_get_current_lang_code()) ?>
    <!-- end of non-relocatable JS scripts -->
    <!-- ported scripts -->
</body>
</html>
