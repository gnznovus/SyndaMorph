<?php
/**
 * Read-only local SyndaMorph delivery checkpoint replay. No AI or renderer calls.
 * Pipe to the local WordPress container: see docs/production-agent-readiness.md.
 */
if (PHP_SAPI !== 'cli') exit(2);
require '/var/www/html/wp-load.php';

global $wpdb;
[$jobs] = syndamorph_history_tables();
$lowRaw = getenv('SM_GEN_MIN') ?: '68';
$highRaw = getenv('SM_GEN_MAX') ?: '125';
if (!ctype_digit($lowRaw) || !ctype_digit($highRaw) ||
    (int)$lowRaw < 1 || (int)$highRaw < (int)$lowRaw || (int)$highRaw - (int)$lowRaw > 200) {
    fwrite(STDERR, "Supply a positive GEN range spanning at most 200 sequence numbers.\n");
    exit(2);
}
$rows = $wpdb->get_results($wpdb->prepare(
    "SELECT id, sequence_no, status, context FROM $jobs WHERE category='GEN' AND sequence_no BETWEEN %d AND %d ORDER BY sequence_no",
    (int)$lowRaw, (int)$highRaw), ARRAY_A);
if (!$rows || $wpdb->last_error) {
    fwrite(STDERR, "No readable GEN jobs matched that range.\n");
    exit(2);
}

$counts = array();
$checkpoints = array();
$controls = array('matchingApprovalReused'=>0,'changedEvidenceRejected'=>0,'staleEditorRejected'=>0);
foreach ($rows as $row) {
    $status = $row['status'];
    $counts[$status] = ($counts[$status] ?? 0) + 1;
    $id = (int)$row['id'];
    $final = syndamorph_history_latest($id, 'delivery_pending');
    $editor = syndamorph_history_latest($id, 'editor_validation');
    if (!$final || !$editor) continue;
    $ledger = syndamorph_history_latest($id, 'requirement_ledger');
    $ready = syndamorph_delivery_reconcile_editor($final, $editor);
    $entry = array('generation'=>(int)$row['sequence_no'],'status'=>$status,
        'editorPassed'=>($editor['passed'] ?? null)===true,
        'storedBlockers'=>$ledger['unresolved'] ?? $final['stageStatus']['blockerIds'] ?? array());
    if (is_wp_error($ready)) {
        $entry['replayError'] = $ready->get_error_code();
    } else {
        $entry['replayedBlockers'] = $ready['stageStatus']['blockerIds'];
        $entry['ledgerCleared'] = $ready['requirementLedger']['unresolved'] === array();
        $stale = array_replace($editor, array('checkpointEvidenceSha256'=>str_repeat('0',64)));
        $staleResult = syndamorph_delivery_reconcile_editor($final, $stale);
        if (!is_wp_error($staleResult) || $staleResult->get_error_code() !== 'sm_delivery_stale')
            throw new RuntimeException('Stale editor receipt passed for GEN-'.$row['sequence_no']);
        ++$controls['staleEditorRejected'];
        // Only actual saved matching owner decisions qualify. Never invent one for a pending run.
        $known = syndamorph_history_latest($id, 'agent_decision');
        $jobContext = json_decode($row['context'], true);
        $entry['deliveryReady'] = syndamorph_delivery_evidence_ready($ready, $jobContext['sourceEvidence'] ?? null);
        if ($entry['deliveryReady'] && $status === 'completed' && ($known['decision'] ?? null) === 'approved') {
            $result = syndamorph_delivery_apply_boss_decision($ready, $known);
            $entry['savedApprovalReplay'] = is_wp_error($result) ? $result->get_error_code() : $result['status'];
            if (!is_wp_error($result) && $result['status'] === 'completed') {
                ++$controls['matchingApprovalReused'];
                $bad = $known;
                $bad['payload']['evidenceSha256'] = str_repeat('0',64);
                if (!is_wp_error(syndamorph_delivery_apply_boss_decision($ready, $bad)))
                    throw new RuntimeException('Changed evidence did not invalidate approval for GEN-'.$row['sequence_no']);
                ++$controls['changedEvidenceRejected'];
            }
        }
    }
    $checkpoints[] = $entry;
}
ksort($counts);
echo wp_json_encode(array('range'=>array((int)$lowRaw,(int)$highRaw),'historyCounts'=>$counts,
    'deliveryCheckpoints'=>$checkpoints,'recoveryControls'=>$controls), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
