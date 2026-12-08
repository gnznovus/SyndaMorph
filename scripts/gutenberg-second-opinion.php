<?php
/** Local, read-only archive replay helper. Feed through the companion PowerShell script. */
if (PHP_SAPI !== 'cli' || !isset($sequence, $buttonId, $fontSlug)) exit(2);
require '/var/www/html/wp-load.php';

function sm_diag_need(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function sm_diag_button(array $block): ?array {
    if (($block['blockName'] ?? null) !== 'core/button') return null;
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">'.($block['innerHTML'] ?? ''), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $links = $dom->getElementsByTagName('a');
    if ($links->length !== 1) return null;
    $a = $links->item(0);
    return ['text'=>$a->textContent, 'href'=>$a->getAttribute('href'), 'attrs'=>$block['attrs'] ?: new stdClass()];
}
function sm_diag_collect(array $blocks): array {
    $out = [];
    foreach ($blocks as $b) {
        if ($row = sm_diag_button($b)) $out[] = $row;
        array_push($out, ...sm_diag_collect($b['innerBlocks'] ?? []));
    }
    return $out;
}
function sm_diag_plan(array &$nodes, string $id, ?string $font = null): array {
    $hits = [];
    foreach ($nodes as &$n) {
        if (($n['type'] ?? null) === 'button' && ($n['id'] ?? null) === $id) {
            $hits[] = $n;
            if ($font !== null) $n['style']['fontFamily'] = $font;
        }
        if (isset($n['children'])) array_push($hits, ...sm_diag_plan($n['children'], $id, $font));
    }
    return $hits;
}
function sm_diag_swap(array $blocks, array $expected, array $replacement, int &$count): array {
    foreach ($blocks as &$b) {
        $button = sm_diag_button($b);
        if ($button && $button['text'] === $expected['text'] && $button['href'] === $expected['href']) {
            $b = $replacement;
            $count++;
        } elseif (!empty($b['innerBlocks'])) {
            $b['innerBlocks'] = sm_diag_swap($b['innerBlocks'], $expected, $replacement, $count);
        }
    }
    return $blocks;
}
function sm_diag_measure(string $html, string $label, array $widths, ?string &$renderer): array {
    $samples = syndamorph_collab_inspect($html, $widths, $renderer);
    sm_diag_need(is_array($samples) && count($samples) === count($widths), 'Local browser did not return full evidence.');
    $out = [];
    foreach ($samples as $sample) {
        $m = array_values(array_filter($sample['snapshot']['elements'] ?? [], static fn($e)=>
            ($e['tag'] ?? '') === 'A' && ($e['visible'] ?? false) && ($e['normalizedText'] ?? null) === $label));
        sm_diag_need(count($m) === 1 && isset($m[0]['styles']['fontFamily'], $m[0]['rect'][2]), 'Rendered button missing or ambiguous.');
        $out[] = ['viewport'=>$sample['width'], 'font'=>$m[0]['styles']['fontFamily'], 'buttonWidth'=>$m[0]['rect'][2]];
    }
    sm_diag_need(array_column($out, 'viewport') === $widths, 'Rendered viewports are not the pinned set.');
    return $out;
}
try {
    global $wpdb;
    [$jobs] = syndamorph_history_tables();
    $id = (int)$wpdb->get_var($wpdb->prepare("SELECT id FROM $jobs WHERE category='GEN' AND sequence_no=%d", $sequence));
    sm_diag_need($id > 0, 'Archived GEN not found.');
    $archive = syndamorph_history_best_candidate($id);
    $candidate = $archive['candidate'] ?? [];
    $content = $candidate['artifact']['content'] ?? null;
    $plan = $candidate['plan'] ?? null;
    sm_diag_need(is_string($content) && is_array($plan) && is_string($archive['referenceHtml'] ?? null), 'Archive has no retained native candidate and reference.');
    sm_diag_need(isset(syndamorph_production_font_families()[$fontSlug]), 'Requested font preset is not installed in the local WordPress theme.');
    $blocks = parse_blocks($content);
    $button = sm_diag_plan($plan['blocks'], $buttonId);
    sm_diag_need(count($button) === 1, 'Plan button ID absent or ambiguous.');
    $button = $button[0];
    if (!isset($probeB64)) {
        echo wp_json_encode(['content'=>$content, 'plan'=>$plan, 'buttons'=>sm_diag_collect($blocks)]);
        exit;
    }
    $probe = json_decode(base64_decode($probeB64, true), true, 32, JSON_THROW_ON_ERROR);
    sm_diag_need(($probe['advisoryOnly'] ?? false) === true && ($probe['buttonId'] ?? null) === $buttonId &&
        ($probe['contentSha256'] ?? null) === hash('sha256',$content), 'Probe belongs to a different archive or button.');
    $widths = [1440,768,375];
    $reference = sm_diag_measure($archive['referenceHtml'], $button['text'], $widths, $refBuild);
    $archivedNative = sm_diag_measure($candidate['artifact']['preview'], $button['text'], $widths, $archiveBuild);
    $result = [];
    foreach (['baseline'=>null,'candidate'=>$fontSlug] as $key=>$font) {
        $row = $probe[$key] ?? [];
        sm_diag_need(($row['ok'] ?? false) === true && array_key_exists('requested',$row) &&
            $row['requested'] === $font && is_string($row['markup'] ?? null) && strlen($row['markup']) <= 24000,
            'Block Runner did not produce a strictly valid local probe.');
        $tree = array_values(array_filter(parse_blocks($row['markup']), static fn($b)=>$b['blockName'] !== null));
        sm_diag_need(count($tree)===1 && $tree[0]['blockName']==='core/buttons' && count($tree[0]['innerBlocks'])===1, 'Unexpected probe tree.');
        $leaf = $tree[0]['innerBlocks'][0];
        $value = sm_diag_button($leaf);
        sm_diag_need($value && $value['text']===$button['text'] && $value['href']===$button['href'] &&
            ($font===null || ($value['attrs']['fontFamily'] ?? null)===$font), 'Probe did not preserve the requested button.');
        $count = 0;
        $swapped = sm_diag_swap(array_values(array_filter($blocks,static fn($b)=>$b['blockName']!==null)),
            ['text'=>$button['text'],'href'=>$button['href']], $leaf, $count);
        sm_diag_need($count===1, 'Expected exactly one replaced button in the disposable copy.');
        $result[$key] = sm_diag_measure(syndamorph_native_core_preview($swapped,null,
            ($plan['sectionAlignment'] ?? null)!==null), $button['text'], $widths, $build);
        sm_diag_need($build === $refBuild && $archiveBuild === $refBuild, 'Renderer changed during replay.');
    }
    // A candidate cannot isolate a font difference if its unmodified control
    // changes the archived button under the same host and renderer.
    $same = static function(array $a,array $b): bool {
        foreach ($a as $i=>$row) {
            if (!isset($b[$i]) || $row['viewport'] !== $b[$i]['viewport'] ||
                $row['font'] !== $b[$i]['font'] ||
                abs($row['buttonWidth']-$b[$i]['buttonWidth']) > 0.1) return false;
        }
        return count($a) === count($b);
    };
    $baselineReproduced = $same($result['baseline'],$archivedNative);
    $mismatchReproduced = !$same($result['baseline'],$reference);
    $candidateMatchesReference = $same($result['candidate'],$reference);
    sm_diag_plan($plan['blocks'],$buttonId,$fontSlug);
    $compiled = syndamorph_compile_block_plan(wp_json_encode($plan));
    echo wp_json_encode(['advisoryOnly'=>true, 'generation'=>$sequence, 'buttonId'=>$buttonId, 'contentSha256'=>hash('sha256',$content),
        'baselineReproduced'=>$baselineReproduced, 'mismatchReproduced'=>$mismatchReproduced, 'candidateMatchesReference'=>$candidateMatchesReference, 'wordpress'=>get_bloginfo('version'), 'theme'=>get_stylesheet(), 'renderer'=>$refBuild,
        'syndamorphExplicitFont'=>is_wp_error($compiled)?['error'=>$compiled->get_error_code(),'field'=>$compiled->get_error_data()['field']??null]:['accepted'=>true],
        'blockRunner'=>['version'=>$probe['version'],'baseline'=>$probe['baseline']['summary'],'candidate'=>$probe['candidate']['summary']],
        'reference'=>$reference, 'archivedNative'=>$archivedNative, 'runnerBaseline'=>$result['baseline'], 'runnerWithFont'=>$result['candidate']]);
} catch(Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
