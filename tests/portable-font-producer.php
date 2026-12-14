<?php
declare(strict_types=1);
/** Run with PHP CLI. No WordPress, provider, or customer font is needed. */
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/scripts/export-portable-content.php';

function expect_font(bool $check, string $message): void {
    if (!$check) throw new RuntimeException($message);
}

$fake = 'wOF2-demo-fixture';
$inline = '@font-face{font-family:"Demo Face";font-style:normal;font-weight:400;src:url(data:font/woff2;base64,' . base64_encode($fake) . ') format("woff2")}';
$files = $required = [];
$css = syndamorph_portable_export_fonts($inline, $files, $required, []);
expect_font(!$files && count($required) === 1 && !str_contains($css, 'base64'), 'Unapproved bytes escaped');
$key = 'assets/' . hash('sha256', "Demo Face\nnormal\n400") . '.woff2';
expect_font(isset($required[$key]) && str_contains($css, $key), 'Missing or unbound requirement');

$files = $required = [];
$css = syndamorph_portable_export_fonts($inline, $files, $required, [hash('sha256', $fake)]);
expect_font(!$required && count($files) === 1 && reset($files)['data'] === $fake, 'Approved webfont was not bundled');

$desktop = str_replace(['font/woff2', 'format("woff2")', base64_encode($fake)], ['font/otf', 'format("opentype")', base64_encode('OTTO-demo-fixture')], $inline);
$files = $required = [];
syndamorph_portable_export_fonts($desktop, $files, $required, [hash('sha256', 'OTTO-demo-fixture')]);
expect_font(!$files && count($required) === 1, 'Desktop font was bundled');
try {
    syndamorph_portable_export_fonts('div{background:url(data:font/woff2;base64,YQ==)}', $files, $required, []);
    throw new LogicException('Unexpected inline font escaped');
} catch (RuntimeException $expected) {}
echo "PASS: default no font bytes, exact destination requirement, approved webfonts, desktop exclusion, inline rejection\n";
