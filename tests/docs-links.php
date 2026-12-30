<?php

use custom\docs\ProjectDocsRepository;

// @ee-align 257 | @ee-flow 11>3>8
if (PHP_SAPI !== 'cli') {
    exit(2);
}

define('ENV_DIRSEP', DIRECTORY_SEPARATOR);
define('ENV_CUSTOM_PATH', dirname(__DIR__) . '/custom/');
require ENV_CUSTOM_PATH . 'src/docs/ProjectDocsRepository.php';

$repository = new ProjectDocsRepository();
$directory = $repository->getDocsDirectory();
$routes = [];
foreach ($repository->loadManifest()['groups'] as $group) {
    foreach ($group['items'] as $item) {
        $routes[$item['file']] = '/docs/' . $item['slug'];
    }
}
$docs = [];
foreach (glob($directory . '*.md') ?: [] as $path) {
    $docs[basename($path)] = $path;
}
$rendered = [];
foreach ($routes as $file => $route) {
    $html = $repository->readDocumentHtml($file);
    if (trim($html) === '' || str_contains(html_entity_decode($html, ENT_QUOTES), '@ee-')) {
        throw new RuntimeException("Empty document or source metadata in $route ($file).");
    }
    $rendered[$file] = $html;
}

// Only a standalone source header is private. Literal examples must survive rendering.
$render = new ReflectionMethod($repository, 'renderMarkdown');
$header = '<!-- @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 | @ee-finance 9112 | @ee-intent example -->';
$examples = "# Title\n\n<!-- ordinary -->\n\n```html\n$header\n```\n\nExample $header\n\n`$header`";
$html = $render->invoke($repository, "$header\r\n" . $examples);
if ($html !== $render->invoke($repository, $examples)
    || substr_count(html_entity_decode($html, ENT_QUOTES), $header) !== 3
    || !str_contains($html, '&lt;!-- ordinary --&gt;')) {
    throw new RuntimeException('Source header filtering changed literal examples.');
}

$checked = 0;
foreach ($docs as $file => $path) {
    $markdown = file_get_contents($path);
    if (preg_match('~\]\(/docs(?:/|\))~', $markdown)) {
        throw new RuntimeException("Use repository-relative links in $file.");
    }
    preg_match_all('~\]\((?:\./)?([a-z0-9_-]+\.md)(#[^\s)]+)?\)~i', $markdown, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        $target = $match[1];
        $fragment = $match[2] ?? '';
        if (!isset($docs[$target], $routes[$target])) {
            throw new RuntimeException("Missing documentation target: $file -> $target");
        }
        $rendered[$file] ??= $repository->readDocumentHtml($file);
        $href = htmlspecialchars($routes[$target] . $fragment, ENT_QUOTES);
        if (!str_contains($rendered[$file], 'href="' . $href . '"')) {
            throw new RuntimeException("Built-in link did not resolve: $file -> $href");
        }
        if ($fragment !== '') {
            $rendered[$target] ??= $repository->readDocumentHtml($target);
            if (!str_contains($rendered[$target], 'id="' . htmlspecialchars(substr($fragment, 1), ENT_QUOTES) . '"')) {
                throw new RuntimeException("Missing heading: $target$fragment");
            }
        }
        $checked++;
    }
}
echo "Documentation links checked: $checked, documents checked: " . count($routes) . "\n";
