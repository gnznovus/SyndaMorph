<?php
/**
 * Read-only selected content export. Run with wp eval-file or bootstrap WordPress
 * in PHP CLI, then call syndamorph_export_portable_content($ids, $destination).
 */
if (!defined('ABSPATH') || PHP_SAPI !== 'cli') {
    exit;
}

function syndamorph_portable_add_file(array &$files, string $path, string $kind, string $data): void {
    if ($data === '') {
        throw new RuntimeException('A required package dependency is empty.');
    }
    $files[$path] = array(
        'kind' => $kind, 'bytes' => strlen($data), 'sha256' => hash('sha256', $data), 'data' => $data,
    );
}

function syndamorph_portable_binary(array &$files, string $file, string $kind, int $limit): string {
    $bytes = @file_get_contents($file, false, null, 0, $limit + 1);
    if (!is_string($bytes) || strlen($bytes) > $limit) {
        throw new RuntimeException('A required local asset is unavailable or oversized.');
    }
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $path = 'assets/' . hash('sha256', $bytes) . '.' . $extension;
    syndamorph_portable_add_file($files, $path, $kind, $bytes);
    return $path;
}

function syndamorph_portable_media(array &$files, int $id): array {
    $uploads = wp_get_upload_dir();
    $root = realpath($uploads['basedir']);
    $file = realpath((string) get_attached_file($id, true));
    $url = wp_get_attachment_url($id);
    if (!wp_attachment_is_image($id) || !$root || !$file || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) ||
        !is_string($url) || !str_starts_with($url, trailingslashit($uploads['baseurl'])) ||
        !preg_match('/\.(?:png|jpe?g|webp|gif|avif)$/iD', $file)) {
        throw new RuntimeException('Selected content requires an unsupported or unavailable local image.');
    }
    return array(
        'sourceId' => $id,
        'sourceUrl' => $url,
        'path' => syndamorph_portable_binary($files, $file, 'image', 8 * 1024 * 1024),
        'alt' => sanitize_text_field(get_post_meta($id, '_wp_attachment_image_alt', true)),
    );
}

function syndamorph_portable_collect_blocks(array $blocks, array &$dependencies, array $versions): void {
    $core = array('group', 'columns', 'column', 'heading', 'paragraph', 'separator', 'spacer',
        'buttons', 'button', 'list', 'list-item', 'quote', 'image', 'details');
    foreach ($blocks as $block) {
        $name = $block['blockName'];
        if ($name === null && trim($block['innerHTML']) === '') {
            continue;
        }
        $component = is_string($name) && str_starts_with($name, 'syndamorph/') ? substr($name, 11) : null;
        if ($component !== null && isset($versions[$component]) &&
            in_array($component, array('recorded-header', 'booking-summary', 'desktop-offer', 'recorded-newsletter', 'tabs'), true)) {
            $dependencies['components'][$component] = $versions[$component];
        } elseif (!is_string($name) || !str_starts_with($name, 'core/') || !in_array(substr($name, 5), $core, true)) {
            throw new RuntimeException('Selected content contains a block outside the supported portability contract.');
        }
        $dependencies['blocks']++;
        $attrs = $block['attrs'];
        $classes = preg_split('/\s+/', $attrs['className'] ?? '');
        foreach ($classes as $class) {
            if (str_starts_with($class, 'sm-') || str_starts_with($class, 'is-style-sm-')) {
                $dependencies['components']['native-layout'] = $versions['native-layout'];
                if ($class === 'sm-rooms-layout') {
                    $dependencies['components']['rooms'] = $versions['rooms'];
                }
            }
        }
        $image = match ($name) {
            'core/image' => $attrs['id'] ?? 0,
            'syndamorph/recorded-header' => $attrs['navigation']['logoId'] ?? 0,
            default => 0,
        };
        if ($image) {
            if (!is_int($image) || $image < 1) {
                throw new RuntimeException('Selected content has an invalid attachment reference.');
            }
            $dependencies['images'][$image] = true;
        } elseif ($name === 'core/image') {
            throw new RuntimeException('An image block has no portable Media Library attachment.');
        }
        syndamorph_portable_collect_blocks($block['innerBlocks'], $dependencies, $versions);
    }
}

/** Keep theme rules and presets reachable from the selected rendered markup. */
function syndamorph_portable_trim_globals(string $css, string $html): string {
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    if (trim(implode('', array_column($rules, 0))) !== trim($css)) {
        throw new RuntimeException('The source global stylesheet requires a different portability profile.');
    }
    $tags = new WP_HTML_Tag_Processor($html);
    $classes = array();
    $elements = array('body' => true, 'html' => true);
    while ($tags->next_tag()) {
        $elements[strtolower($tags->get_tag())] = true;
        foreach (preg_split('/\s+/', (string) $tags->get_attribute('class')) as $class) {
            $classes[$class] = true;
        }
    }
    $kept = array();
    $variables = array();
    foreach ($rules as [, $selector, $body]) {
        if (trim($selector) === ':root' && str_starts_with(trim($body), '--')) {
            foreach (explode(';', $body) as $declaration) {
                $name = trim(explode(':', $declaration, 2)[0]);
                if ($name !== '') {
                    $variables[$name] = $declaration . ';';
                }
            }
            continue;
        }
        preg_match_all('/\.([a-zA-Z0-9_-]+)/', $selector, $matched);
        if ($matched[1] && !array_intersect_key($classes, array_fill_keys($matched[1], true))) {
            continue;
        }
        if (!$matched[1] && preg_match('/^:root\s+:where\(([a-z0-9]+)\)[\s:\w-]*$/', trim($selector), $tag) &&
            !isset($elements[$tag[1]])) {
            continue;
        }
        $kept[] = $selector . '{' . $body . '}';
    }
    $used = $html . implode('', $kept);
    $resolved = array();
    do {
        $previous = count($resolved);
        preg_match_all('/var\(\s*(--[a-zA-Z0-9_-]+)/', $used, $matches);
        foreach ($matches[1] as $name) {
            if (isset($variables[$name]) && !isset($resolved[$name])) {
                $resolved[$name] = $variables[$name];
                $used .= $variables[$name];
            }
        }
    } while (count($resolved) > $previous);
    return ($resolved ? ':root{' . implode('', array_intersect_key($variables, $resolved)) . '}' : '') . implode('', $kept);
}

/** Mark a render-only copy, or add matched portable classes to the saved block copy. */
function syndamorph_portable_layout_blocks(array $blocks, int &$index, ?array $bindings = null): array {
    foreach ($blocks as &$block) {
        if (str_starts_with((string) $block['blockName'], 'core/') && is_string($block['innerContent'][0] ?? null)) {
            $slot = ++$index;
            if ($bindings === null || isset($bindings[$slot])) {
                $tag = new WP_HTML_Tag_Processor($block['innerContent'][0]);
                if ($tag->next_tag()) {
                    if ($bindings === null) {
                        $tag->set_attribute('data-sm-portable-layout-probe', (string) $slot);
                    } else {
                        foreach ($bindings[$slot] as $class) {
                            $tag->add_class($class);
                        }
                        $block['attrs']['className'] = trim(($block['attrs']['className'] ?? '') . ' ' . implode(' ', $bindings[$slot]));
                    }
                    $block['innerContent'][0] = $tag->get_updated_html();
                }
            }
        }
        if ($block['innerBlocks']) {
            $block['innerBlocks'] = syndamorph_portable_layout_blocks($block['innerBlocks'], $index, $bindings);
        }
    }
    return $blocks;
}

/** Bind source instance rules to classes the destination can preserve through Gutenberg. */
function syndamorph_portable_bind_layout(string $document, string $css, array $blocks, string &$content): string {
    $layout_selector = '/\.(wp-container-[a-zA-Z0-9_-]+)/';
    preg_match_all($layout_selector, $css, $matches);
    $classes = array_fill_keys($matches[1], true);
    if (!$classes) {
        return $css;
    }
    $bindings = $replacements = array();
    $tags = new WP_HTML_Tag_Processor($document);
    while ($tags->next_tag()) {
        $class_list = preg_split('/\s+/', (string) $tags->get_attribute('class'));
        foreach ($class_list as $name) {
            if (!isset($classes[$name])) {
                continue;
            }
            $slot = $tags->get_attribute('data-sm-portable-layout-probe');
            if (!is_string($slot) || !ctype_digit($slot)) {
                throw new RuntimeException('A selected layout rule could not be associated with a saved Core block.');
            }
            $portable = 'sm-portable-layout-' . substr($name, strlen('wp-container-'));
            $bindings[(int) $slot][] = $portable;
            $replacements[$name] = $portable;
        }
    }
    if (array_diff_key($classes, $replacements)) {
        throw new RuntimeException('A selected layout rule has no matching portable block.');
    }
    $index = 0;
    $content = serialize_blocks(syndamorph_portable_layout_blocks($blocks, $index, $bindings));
    return preg_replace_callback($layout_selector,
        static fn(array $match): string => '.' . $replacements[$match[1]], $css);
}


/** Only explicitly approved webfont bytes may leave the producer. */
function syndamorph_portable_export_fonts(string $css, array &$files, array &$requirements, array $approved): string {
    $pattern = '~@font-face\{font-family:"([A-Za-z0-9][A-Za-z0-9 ._-]{0,63})";font-style:(normal|italic);font-weight:([0-9]{1,4}(?: [0-9]{1,4})?);src:url\(data:font/(woff2?|otf|ttf);base64,([A-Za-z0-9+/=]+)\) format\("(woff2?|opentype|truetype)"\)\}~';
    $result = preg_replace_callback($pattern, static function (array $match) use (&$files, &$requirements, $approved): string {
        [, $family, $style, $weight, $ext, $encoded, $format] = $match;
        $data = base64_decode($encoded, true);
        if ($data === false) throw new RuntimeException('A selected local font could not be decoded.');
        $digest = hash('sha256', $data);
        if (in_array($ext, array('woff', 'woff2'), true) && in_array($digest, $approved, true)) {
            $path = "assets/$digest.$ext";
            syndamorph_portable_add_file($files, $path, 'font', $data);
        } else {
            $key = hash('sha256', "$family\n$style\n$weight");
            $path = "assets/$key.woff2";
            $requirements[$path] = array('family' => $family, 'style' => $style, 'weight' => $weight);
            $format = 'woff2'; // Destination resolution removes this placeholder hint.
        }
        return '@font-face{font-family:"'.$family.'";font-style:'.$style.';font-weight:'.$weight.
            ';src:url(sm-asset:'.$path.') format("'.$format.'")}';
    }, $css);
    if (!is_string($result) || preg_match('~(?:data\s*:\s*font/|\bbase64\s*,)~i', $result)) {
        throw new RuntimeException('An unrecognized inline font or binary cannot be exported.');
    }
    return $result;
}

function syndamorph_portable_styles(array &$files, WP_Post $post, array $record, array $blocks, string &$content, array &$font_requirements, array $approved_webfonts): string {
    $index = 0;
    $document = $record
        ? syndamorph_scope_page_document($post, $record, syndamorph_portable_layout_blocks($blocks, $index))
        : syndamorph_scope_document($post->post_content, $post->post_title);
    $global = wp_get_global_stylesheet();
    $font_input = $record ? $document : str_replace($global, '', $document);
    $aliases = '';
    if (!$record) {
        foreach (syndamorph_production_font_families() as $slug => $preset) {
            if (str_contains($font_input, 'has-' . $slug . '-font-family') ||
                str_contains($font_input, '--wp--preset--font-family--' . $slug)) {
                $rule = '.has-' . $slug . '-font-family{font-family:"' . $preset['name'] . '",system-ui,sans-serif!important}';
                $aliases .= $rule;
            }
        }
    }
    $font_frame = syndamorph_production_font_frame($font_input . ($aliases !== '' ? '<style>' . $aliases . '</style>' : ''));
    if (is_wp_error($font_frame)) {
        throw new RuntimeException($font_frame->get_error_message());
    }
    preg_match_all('~<style(?: data-sm-installed-fonts="[a-f0-9]{64}")?>(.*?)</style>~s', $font_frame['html'], $styles);
    $styles = $styles[1];
    $css = $record ? implode("\n", $styles) : ($font_frame['sha256'] ? $styles[0] . $aliases : '');
    if ($record && $global !== '') {
        $trimmed = syndamorph_portable_trim_globals($global, str_replace($global, '', $document));
        $css = str_replace($global, $trimmed, $css);
    }
    if ($record) {
        $css = syndamorph_portable_bind_layout($document, $css, $blocks, $content);
    }
    $css = syndamorph_portable_export_fonts($css, $files, $font_requirements, $approved_webfonts);
    $circle = 'url(\'data:image/svg+xml;utf8,<svg viewBox="0 0 100 100" xmlns="http://www.w3.org/2000/svg"><circle cx="50" cy="50" r="50"/></svg>\')';
    $css = str_replace(array($circle, '\\2016', '\\25B6'),
        array('radial-gradient(circle closest-side,#000 99%,transparent 100%)', '‖', '▶'), $css);
    return trim(preg_replace('~/\*.*?\*/~s', '', $css));
}

function syndamorph_export_portable_content(array $ids, string $destination, array $approved_webfonts = array()): array {
    if (!$ids || count($ids) > 40 || count(array_unique($ids)) !== count($ids) || is_file($destination)) {
        throw new InvalidArgumentException('Provide distinct selected WordPress IDs and a new private ZIP path.');
    }
    if (!class_exists('ZipArchive') || !function_exists('syndamorph_scope_page_document')) {
        throw new RuntimeException('WordPress, SyndaMorph, and PHP ZipArchive must be loaded.');
    }
    $versions = require dirname(__DIR__) . '/runtime/components.php';
    $files = $items = $media = $components = $font_requirements = array();
    foreach ($ids as $source_id) {
        $post = is_int($source_id) && $source_id > 0 ? get_post($source_id) : null;
        if (!$post || !in_array($post->post_type, array('page', 'wp_block'), true) ||
            !in_array($post->post_status, array('draft', 'publish', 'private'), true) ||
            $post->post_password !== '' || strlen($post->post_content) > 2097152) {
            throw new RuntimeException('A selection is not an eligible saved page or Pattern.');
        }
        $kind = $post->post_type === 'page' ? 'page' : 'pattern';
        $local_id = $kind . '-' . $source_id;
        $content = "items/$local_id.blocks.html";
        $counted = array('blocks' => 0, 'images' => array(), 'components' => array());
        $blocks = parse_blocks($post->post_content);
        syndamorph_portable_collect_blocks($blocks, $counted, $versions);
        if (!$counted['blocks']) {
            throw new RuntimeException('A selected item contains no supported blocks.');
        }
        foreach ($counted['images'] as $id => $_) {
            $media['media-' . $id] ??= syndamorph_portable_media($files, $id);
        }
        $record = $kind === 'page' ? get_post_meta($source_id, '_syndamorph_scope_manifest', true) : array();
        $regions = null;
        if ($record) {
            if (($record['id'] ?? null) !== $source_id || ($record['blockCount'] ?? null) !== $counted['blocks'] ||
                ($record['contentSha256'] ?? null) !== hash('sha256', $post->post_content) || empty($record['placements'])) {
                throw new RuntimeException('The saved production canvas does not match its approved layout record.');
            }
            $regions = count($record['placements']);
            $components['production-canvas'] = $versions['production-canvas'];
        }
        $portable_content = $post->post_content;
        if (preg_match('~(?:data\s*:\s*font/|\bbase64\s*,)~i', html_entity_decode($portable_content, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
            throw new RuntimeException('A selected block contains inline binary data and cannot be exported.');
        }
        $css = syndamorph_portable_styles($files, $post, $record ?: array(), $blocks, $portable_content, $font_requirements, $approved_webfonts);
        $style = $css === '' ? null : "items/$local_id.css";
        if ($style !== null) {
            syndamorph_portable_add_file($files, $style, 'style', $css);
            $components['native-layout'] = $versions['native-layout'];
        }
        $components += $counted['components'];
        syndamorph_portable_add_file($files, $content, 'blocks', $portable_content);
        $title = sanitize_text_field($post->post_title);
        $slug = preg_replace('/%[a-f0-9]{2}/i', '', sanitize_title($title));
        $slug = trim(substr(preg_replace('/-+/', '-', $slug), 0, 100), '-');
        $items[] = array(
            'id' => $local_id, 'kind' => $kind, 'title' => $title,
            'slug' => $slug ?: $local_id,
            'content' => $content, 'blocks' => $counted['blocks'], 'regions' => $regions,
            'canvas' => $record ? 'production-v1' : 'native', 'style' => $style,
        );
    }
    ksort($files, SORT_STRING);
    ksort($media, SORT_STRING);
    ksort($components, SORT_STRING);
    $inventory = array_map(static fn(array $entry): array => array_diff_key($entry, array('data' => true)), $files);
    $manifest = array(
        'schema' => 2, 'type' => 'wordpress-portable-content', 'items' => $items,
        'files' => $inventory, 'media' => (object) $media, 'components' => (object) $components,
    );
    if ($font_requirements) {
        ksort($font_requirements, SORT_STRING);
        if (count($font_requirements) > 64 || array_intersect_key($files, $font_requirements)) {
            throw new RuntimeException('The package has conflicting or too many font requirements.');
        }
        $manifest['fontRequirements'] = (object) $font_requirements;
    }
    $encoded = wp_json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($encoded) || strlen($encoded) > 65536 || count($files) > 160 ||
        array_sum(array_column($inventory, 'bytes')) + strlen($encoded) > 32 * 1024 * 1024) {
        throw new RuntimeException('The package exceeds the portable content limits.');
    }
    $temp = tempnam(dirname($destination), '.portable-');
    if ($temp === false) {
        throw new RuntimeException('A private temporary ZIP could not be created.');
    }
    $zip = new ZipArchive();
    try {
        if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The portable content ZIP could not be opened.');
        }
        $entries = array('manifest.json' => $encoded) + array_map(static fn(array $entry): string => $entry['data'], $files);
        foreach ($entries as $path => $bytes) {
            if (!$zip->addFromString($path, $bytes) || !$zip->setMtimeName($path, 946684800)) {
                throw new RuntimeException('The portable content ZIP entry could not be written.');
            }
        }
        if (!$zip->close() || filesize($temp) > 25 * 1024 * 1024 || !rename($temp, $destination)) {
            throw new RuntimeException('The portable content ZIP could not be finalized.');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
    return $manifest;
}
