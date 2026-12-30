<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent pair each source annotation with a release scenario
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Each axis pairs the constraint with its observable outcome. Only the release tests exercise the application.
$cases = [
    'properties' => [
        'classes/system/ContentApiService.php', false, false,
        ['content-fields-integration.php', 'api-keys.php'],
        ['UID / assigned schema', 'partial update / explicit zero', 'repeat / sibling retained'],
    ],
    'model' => [
        'classes/system/ContentModelPackage.php', true, false,
        ['model-package.php'],
        ['snapshot / target model', 'preview / impact', 'apply / empty second plan'],
    ],
    'access' => [
        'classes/system/AccessPolicy.php', false, false,
        ['manager-access.php', 'user-workspace.php'],
        ['identity / role', 'workspace / capability', 'restricted action / denied'],
    ],
    'payments' => [
        'classes/system/PaymentService.php', false, true,
        ['payments.php'],
        ['notification / merchant record', 'interruption / reconciliation', 'replay / one refund'],
    ],
    'admin-payments' => [
        'app/admin/PaymentsTrait.php', true, true,
        ['manager-access.php', 'payments.php'],
        ['role / permission', 'request / payment ID', 'manager / no admin access'],
    ],
];

function sourceTraces(string $php): array {
    $traces = [];
    foreach (token_get_all($php) as $token) {
        if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        foreach (preg_split('/\R/', $token[1]) as $line) {
            $line = trim($line, " \t/*#");
            if (str_starts_with($line, '@ee-')) {
                $traces[] = $line;
            }
        }
    }
    return $traces;
}

const TRACE_PATTERN = '~^@ee-align (257) \| @ee-flow (11>3>8)(?: \| @ee-cycle (5>3>6>8>5>1>0))?'
    . '(?: \| @ee-finance (9112))?(?: \| @ee-intent ((?!.*@ee-)\S[^|]*))?$~D';

function readGeometry(string $php, bool $cycle, bool $finance): array {
    $traces = sourceTraces($php);
    if (count($traces) !== 1 || !preg_match(TRACE_PATTERN, $traces[0], $m, PREG_UNMATCHED_AS_NULL)
        || ($m[3] !== null) !== $cycle || ($m[4] !== null) !== $finance || $m[5] === null) {
        throw new RuntimeException('Invalid, misplaced or duplicate source annotation.');
    }
    $axes = array_map(null, str_split($m[1]), explode('>', $m[2]));
    return [$axes, $cycle ? explode('>', $m[3]) : [], $m[4]];
}

// Optional, stdout only. No rendering, file access or number-dependent logic in application requests.
function geometrySvg(string $name, array $geometry, array $labels, array $tests): string {
    [$axes, $ring, $finance] = $geometry;
    $point = static fn(float $angle, int $radius): string =>
        sprintf('%.3F,%.3F', 180 + $radius * sin($angle), 180 - $radius * cos($angle));
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 360 480" font-family="sans-serif" text-anchor="middle">';
    $svg .= '<rect width="360" height="480" fill="white"/><circle cx="180" cy="180" r="115" fill="none" stroke="#738397"/>';
    foreach (array_keys($axes) as $i) {
        $a = $i * 2 * M_PI / 3;
        $svg .= '<path d="M' . $point($a, 115) . 'L' . $point($a + M_PI, 115) . '" stroke="#a9b5bf" stroke-dasharray="3 4"/>';
    }
    $nodes = '';
    $node = static function (string $xy, string $value, string $color): string {
        [$x, $y] = explode(',', $xy);
        return "<circle cx=\"$x\" cy=\"$y\" r=\"14\" fill=\"white\" stroke=\"$color\"/><text x=\"$x\" y=\"$y\" dy=\"5\">$value</text>";
    };
    foreach (['#15609a', '#a84810'] as $side => $color) {
        $points = [];
        foreach ($axes as $i => $axis) {
            $xy = $point($i * 2 * M_PI / 3 + $side * M_PI, 115);
            $points[] = $xy;
            $nodes .= $node($xy, $axis[$side], $color);
        }
        $svg .= '<polygon fill="none" stroke="' . $color . '" stroke-width="2" points="' . implode(' ', $points) . '"/>';
    }
    if ($ring) {
        $svg .= '<circle cx="180" cy="180" r="155" stroke="#21694b" fill="none"/>';
        foreach ($ring as $i => $value) {
            $nodes .= $node($point($i * 2 * M_PI / count($ring), 155), $value, '#21694b');
        }
    }
    $svg .= $nodes . '<circle cx="180" cy="180" r="5"/>';
    if ($finance !== null) {
        $svg .= '<text x="180" y="207" font-weight="bold">' . $finance . '</text>';
    }
    $svg .= '<text x="180" y="370" font-weight="bold">' . $name . '</text>';
    foreach ($axes as $i => $axis) {
        $svg .= '<text x="180" y="' . (393 + 20 * $i) . '" font-size="13">' . implode(' / ', $axis) . ' - ' . $labels[$i] . '</text>';
    }
    return $svg . '<text x="180" y="462" font-size="11">' . implode(', ', $tests) . '</text></svg>';
}

$release = file_get_contents(__DIR__ . '/release.sh');
$shapes = [];
foreach ($cases as $name => [$file, $cycle, $finance, $tests, $labels]) {
    try {
        $shapes[$name] = readGeometry(file_get_contents(dirname(__DIR__) . '/' . $file), $cycle, $finance);
    } catch (RuntimeException $e) {
        throw new RuntimeException("$file: " . $e->getMessage());
    }
    foreach ($tests as $test) {
        if (!is_file(__DIR__ . '/' . $test) || !preg_match('~^php "\$src/tests/' . preg_quote($test, '~') . '"~m', $release)) {
            throw new RuntimeException("$file requires the release scenario $test.");
        }
    }
}
if ($shapes['properties'][0] !== [['2','11'], ['5','3'], ['7','8']]
    || $shapes['model'][1] !== ['5','3','6','8','5','1','0'] || $shapes['payments'][2] !== '9112') {
    throw new RuntimeException('Unexpected axes, cycle or payment label.');
}

$sample = file_get_contents(dirname(__DIR__) . '/' . $cases['admin-payments'][0]);
foreach ([
    str_replace('257', '275', $sample), str_replace('11>', '1>', $sample),
    str_replace('>8>5>', '>8>', $sample), str_replace('>1>0', '>1', $sample),
    str_replace('9112', '9113', $sample), $sample . "\n// " . sourceTraces($sample)[0],
    '<?php $text = ' . var_export(sourceTraces($sample)[0], true) . ';',
] as $invalid) {
    try {
        readGeometry($invalid, true, true);
    } catch (RuntimeException) {
        continue;
    }
    throw new RuntimeException('An invalid annotation was accepted.');
}

foreach ([[false, true], [true, false]] as [$cycle, $finance]) {
    try {
        readGeometry($sample, $cycle, $finance);
    } catch (RuntimeException) {
        continue;
    }
    throw new RuntimeException('An annotation from another domain was accepted.');
}

$option = $argv[1] ?? '';
$name = substr($option, 6);
if ($argc === 2 && $option === '--diff') {
    // Read a zero-context Git diff. Do not retroactively require annotations on unrelated legacy files.
    $file = '';
    while (($line = fgets(STDIN)) !== false) {
        if (str_starts_with($line, '+++ b/')) {
            $file = trim(substr($line, 6));
            continue;
        }
        if ($file === '' || !preg_match('~^\+\s*(?://|/\*+|\*|#|<!--)\s*(@ee-.+?)\s*(?:-->|\*/)?\s*$~D', $line, $match)) {
            continue;
        }
        if (!preg_match(TRACE_PATTERN, $match[1])) {
            throw new RuntimeException("Invalid new annotation in $file.");
        }
        if (str_ends_with($file, '.php') && count(sourceTraces(file_get_contents(dirname(__DIR__) . '/' . $file))) !== 1) {
            throw new RuntimeException("Expected one PHP source annotation in $file.");
        }
    }
} elseif ($argc === 2 && str_starts_with($option, '--svg=') && isset($cases[$name])) {
    echo geometrySvg($name, $shapes[$name], $cases[$name][4], $cases[$name][3]);
} elseif ($argc === 1) {
    echo 'Verified source annotations and release scenarios: ' . implode(', ', array_keys($cases)) . "\n";
} else {
    fwrite(STDERR, 'Usage: php tests/ee-alignment.php [--diff | --svg=' . implode('|', array_keys($cases)) . "]\n");
    exit(2);
}
