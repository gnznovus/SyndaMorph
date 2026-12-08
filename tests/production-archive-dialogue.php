<?php
/** Offline archive regressions using original agent outputs and fresh Playwright receipts. */
if(PHP_SAPI!=='cli')exit(1);

function boss_audit_dialogue_replays(string $fixtureDirectory,array $settings): void {
    $archives=json_decode(file_get_contents($fixtureDirectory.'/production-dialogue-archives.json'),true,32,JSON_THROW_ON_ERROR);
    $corrected=$archives['GEN-000004'];
    $candidate=$corrected['candidates'][1];
    $archiveChecklist=$corrected['designChecks'][1];
    $deferred=array_column(array_filter($archiveChecklist['checks'],
        static fn($row)=>$row['owner']==='implementation_qa'&&$row['status']==='uncertain'),'id');
    boss_audit_assert($corrected['archiveSha256']==='01d016bf6a04dd844b54b23106225a499870a8f8bfcc37712d61efd059b22896'&&
        $corrected['failure']['code']==='sm_design_requirements'&&$corrected['designGates'][1]['agentDecision']==='approved'&&
        $corrected['designGates'][1]['executionStatus']==='blocked'&&$deferred&&
        $archiveChecklist['referenceSha256']===$candidate['sha256'],'GEN-000004 does not identify the blocked corrected design.');
    $result=boss_audit_run(array('brief'=>$corrected['brief'],'source'=>null,'replay'=>$corrected['calls']),$settings);
    $handoff=$result['developerEvidence'];
    boss_audit_assert($result['handoff']&&$result['gate']['executionStatus']==='ready'&&
        $handoff['referenceSha256']===$candidate['sha256']&&($handoff['binding']['artifactVersion']??null)===2&&
        !array_diff($deferred,$handoff['unresolved']),
        'GEN-000004 archive did not forward the exact corrected CTA reference and deferred requirement IDs.');

    $disputed=$archives['GEN-000060'];
    $initial=$disputed['candidates'][0];
    $candidate=$disputed['candidates'][1];
    boss_audit_assert($disputed['archiveSha256']==='5bedbcba10a974d64aa8f65200ce7677144d047b014d879e703ac617085880ad'&&
        $disputed['failure']['code']==='sm_design_dispute'&&$disputed['designGates'][0]['agentDecision']==='approved'&&
        $disputed['designGates'][0]['executionStatus']==='blocked'&&$initial['responsivePassed']&&count($initial['widths'])===11&&
        $disputed['dispute']['referenceSha256']===$candidate['sha256'],
        'GEN-000060 does not identify the archived native heuristic and disputed reference.');
    // The archived work order predates executable font guards. Keep the recorded
    // model output and its hash intact; mock only the new, offline Boss correction.
    // Neither archived reference sets a font family, so use the allowed inheritance path.
    $planningText=$disputed['calls'][0]['text'];
    $planningSha=$disputed['calls'][0]['sha256'];
    $fontCorrection=array('task'=>'boss','response'=>static function(array $input)use($planningText,$planningSha):string {
        $correction=$input['correction']??array();
        $field=$correction['field']??array();
        boss_audit_assert($correction['workOrderSha256']===$planningSha&&
            $input['workOrder']===json_decode(syndamorph_native_json_text($planningText),true,32,JSON_THROW_ON_ERROR)&&
            ($field['field']??null)==='nativeGuard'&&($field['requirementId']??null)==='hero-font'&&
            ($field['requiredField']??null)==='style.fontFamily'&&!isset($field['nativeGuard']),
            'GEN-000060 must request the missing font guard on the exact archived work order.');
        return wp_json_encode(array('workOrderSha256'=>$planningSha,'requirementId'=>'hero-font',
            'nativeGuard'=>array('blockTypes'=>array('group','heading','paragraph','button'),
                'field'=>'style.fontFamily','allowed'=>array(null))));
    });
    $initialReplay=array_merge(array($disputed['calls'][0],$fontCorrection),array_slice($disputed['calls'],1,2));
    $first=boss_audit_run(array('brief'=>$disputed['brief'],'source'=>null,'replay'=>$initialReplay),$settings);
    boss_audit_assert($first['handoff']&&$first['gate']['executionStatus']==='ready'&&
        $first['developerEvidence']['referenceSha256']===$initial['sha256']&&
        $first['developerEvidence']['nativeConstraints'],
        'GEN-000060 initial approval still failed to advance with measured capability findings.');

    $earlierSurgery=json_decode(syndamorph_native_json_text($disputed['calls'][4]['text']),true,32,JSON_THROW_ON_ERROR);
    $correctedReference=boss_audit_ok(syndamorph_design_surgery($initial['html'],$earlierSurgery))['reference'];
    boss_audit_assert(hash('sha256',trim($correctedReference))===$candidate['sha256'],
        'GEN-000060 recorded correction does not reproduce the retained reference.');
    $archivedChallenge=$disputed['calls'][7];
    $reason=json_decode(syndamorph_native_json_text($archivedChallenge['text']),true,32,JSON_THROW_ON_ERROR)['reason'];
    preg_match('~<p class="hero__intro">([^<]+)</p>~',$candidate['html'],$paragraph);
    $literal=$paragraph[1]??'';
    boss_audit_assert(str_ends_with($literal,'you from the moment you arrive.')&&str_contains($reason,$literal),
        'GEN-000060 does not contain the complete introduction in the reference and recorded challenge.');
    foreach(array('revised','upheld') as $decision){
        // No Boss response exists after the historical termination. Inject the new decision only.
        $revalidation=array('task'=>'dispute_resolution','response'=>static function(array $input)use($decision,$reason,$candidate,$literal):string {
            $challenge=$input['challenge'];
            $copy=$input['evidence']['literalCopy'];
            boss_audit_assert($challenge['binding']['artifactSha256']===$candidate['sha256']&&
                $challenge['payload']['reason']===$reason&&$challenge['payload']['transportBoundLegacy']&&
                count(array_filter($copy,static fn($row)=>str_contains($row['copy']??'',$literal)))===count($copy)&&$copy&&
                $input['priorDecision']['decision']==='changes_requested'&&
                str_contains($input['priorDecision']['issues'][0]['problem'],'truncated'),
                'Boss did not receive the original challenge, complete measured introduction and previous decision.');
            return wp_json_encode(array('challengeId'=>$challenge['id'],'decision'=>$decision,
                'reason'=>'Reviewed the exact retained reference and literal browser copy.',
                'review'=>array('decision'=>'approved','issues'=>array(),'requirementChecks'=>array())));
        });
        $replay=array_merge(array($fontCorrection),array_slice($disputed['calls'],5),array($revalidation));
        if($decision==='upheld'){
            $replay[]=$archivedChallenge;
            foreach(array('designer'=>'developer','developer'=>'boss','boss'=>null) as $speaker=>$recipient)
                $replay[]=array('task'=>'meeting_'.$speaker,'response'=>static function(array $input)use($recipient,$candidate):string {
                    $pinned=$input['stageContext']['authoritativeRebase'];
                    boss_audit_assert($pinned['referenceSha256']===$candidate['sha256'],
                        'The repeated challenge rebase did not pin the exact retained reference.');
                    return wp_json_encode(array('action'=>$recipient===null?'resolve':'send','recipient'=>$recipient,
                        'summary'=>'The remaining issue needs the authorized design owner.',
                        'referenceSha256'=>$candidate['sha256']));
                });
            $replay[]=array('task'=>'final_approval','response'=>static fn()=>
                '{"decision":"design_review_required","issues":[],"requirementChecks":[]}');
        }
        $result=boss_audit_run(array('brief'=>$disputed['brief'],'source'=>null,'replay'=>$replay,
            'resume'=>array('planningText'=>$planningText,'referenceHtml'=>$candidate['html'],
                'archivedSha256'=>$candidate['sha256'],'round'=>$candidate['round'],
                'surgery'=>$disputed['surgeryReceipts'][0])),$settings);
        $verified=array_values(array_filter($result['events'],static fn($event)=>$event[0]==='tool_invocation'));
        boss_audit_assert(count($verified)===1&&$verified[0][1]['artifactSha256']===$disputed['verification']['artifactSha256']&&
            $verified[0][1]['viewports']===$disputed['verification']['viewports'],
            'GEN-000060 archived targeted verification did not use the exact retained reference.');
        if($decision==='revised')
            boss_audit_assert($result['handoff']&&$result['developerEvidence']['referenceSha256']===$candidate['sha256'],
                'The revised decision failed to return the exact disputed artifact to production.');
        else
            boss_audit_assert(!$result['handoff']&&$result['outcome']==='needs_review'&&
                $result['referenceSha256']===$candidate['sha256']&&$result['reviewReason']==='repeated_unchanged_challenge'&&
                count(array_filter($result['events'],static fn($event)=>$event[0]==='rebase_open'))===1,
                'The repeated archived challenge failed to retain its checkpoint for review: '.wp_json_encode(array(
                    'handoff'=>$result['handoff'],'outcome'=>$result['outcome'],'code'=>$result['code'],
                    'reference'=>$result['referenceSha256'],'reason'=>$result['reviewReason'],
                    'rebases'=>count(array_filter($result['events'],static fn($event)=>$event[0]==='rebase_open')))));
    }
    echo "PASS: GEN-000004 and GEN-000060 archived model outputs, exact references and dispute recovery\n";
}

boss_audit_dialogue_replays($fixtureDirectory,$settings);
