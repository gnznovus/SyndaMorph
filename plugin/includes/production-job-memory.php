<?php
/** Job-local structured memory; never append full transcripts to model context. */
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/production-settings.php';
final class SyndaMorph_Job_Memory {
    private array $attempts=array();
    private array $seen=array();
    private array $operations=array();
    private array $deferred=array();
    private array $stalled=array();
    public function __construct(private string $brief) {}
    public static function canonical($value, string $key='') {
        if (is_array($value)) {
            if (!array_is_list($value)) ksort($value);
            foreach($value as $k=>$v) $value[$k]=self::canonical($v,is_string($k)?$k:$key);
            return $value;
        }
        if (is_string($value) && preg_match('/^0(?:\.0+)?(?:px|rem|em|vw|vh|svh|dvh)?$/D',$value)) return '0';
        if (in_array($key,array('fontWeight','lineHeight'),true) && is_numeric($value)) return (string)(float)$value;
        return $value;
    }
    public static function fingerprint(array $plan): string {
        return hash('sha256',wp_json_encode(self::canonical($plan)));
    }
    public static function candidateFingerprint(array $plan): string {
        $stripIds=static function(array $block)use(&$stripIds):array {
            unset($block['id']);
            if(isset($block['children']))$block['children']=array_map($stripIds,$block['children']);
            return $block;
        };
        $plan['blocks']=array_map($stripIds,$plan['blocks']);
        return self::fingerprint($plan);
    }
    public function remember(array $plan,string $baseline=''): void {
        $this->seen[$baseline][self::candidateFingerprint($plan)]=true;
    }
    public function seen(array $plan,string $baseline=''): bool {
        $hash=self::candidateFingerprint($plan);
        return isset($this->seen[''][$hash]) || isset($this->seen[$baseline][$hash]);
    }
    public function operationSeen(string $baseline,string $signature): bool {
        return $this->operationOutcome($baseline,$signature)!==null;
    }
    public function operationOutcome(string $baseline,string $signature): ?string {
        return $this->operations[$baseline][$signature]??null;
    }
    public function deferScope(array $assignment): void {
        $this->deferred[$assignment['baselineFingerprint']][$assignment['strategyFingerprint']]=true;
    }
    public function scopeDeferred(string $baseline,string $scope): bool {
        return isset($this->deferred[$baseline][$scope]);
    }
    public function record(string $id,array $attempt): void {
        $this->attempts[$id][]=$attempt;
        if(isset($attempt['baselineFingerprint'],$attempt['operationSignature']))
            $this->operations[$attempt['baselineFingerprint']][$attempt['operationSignature']]??=$attempt['outcome']??'recorded';
        $this->stalled[$id]=!empty($attempt['accepted'])?0:($this->stalled[$id]??0)+1;
    }
    public function reopen(array $ids): void { foreach($ids as $id) unset($this->stalled[$id]); }
    // Attempts remain diagnostic only: paid retries are governed by the job budget.
    public function eligible(string $id): bool { return true; }
    public function operationsOn(string $artifact,array $group): array {
        $matching=array();
        foreach($this->attempts as $entries)foreach($entries as $entry) {
            if(($entry['strategyFingerprint']??$entry['baselineFingerprint']??null)===$artifact && ($group[0]??null)===($entry['issueGroup'][0]??null))
                $matching[]=$entry;
        }
        return $matching;
    }
    public function feedback(string $id,array $related=array(),int $limit=3): array {
        $targets=array_fill_keys(array_merge(array($id),$related),true);
        $attempts=array();
        foreach($this->attempts as $owner=>$entries)foreach($entries as $entry) {
            $touched=array_merge(array($owner),$entry['touched']??array(),$entry['affectedComponents']??array());
            if(array_intersect_key(array_fill_keys($touched,true),$targets))$attempts[]=$entry;
        }
        usort($attempts,static fn($a,$b)=>($a['round']??0)<=>($b['round']??0));
        return array_map(static function(array $entry):array {
            $delta=array_intersect_key($entry,array_flip(array('round','id','status','accepted','detail','reason','scoreBefore','scoreAfter',
                'focusScoreBefore','focusScoreAfter','route','issueGroup','diagnosis','strategy','operationMode','strategyDeviation','wraps','validation','contractDiagnostic','operationSignature','candidateHash','outcome','priorOutcome','nextDirection','pixelDeltas','introducedIssues')));
            if(isset($entry['baselineBefore']['version']))$delta['baselineVersion']=$entry['baselineBefore']['version'];
            if(isset($entry['geometryDeltas']))$delta['geometryDeltas']=array_slice($entry['geometryDeltas'],0,4,true);
            if(isset($entry['replacement'])) {
                $delta['attemptedStyle']=$entry['replacement']['style']??array();
                $delta['candidateFingerprint']=self::fingerprint($entry['replacement']);
            }
            if(isset($entry['changes'])&&is_array($entry['changes'])){
                $delta['attemptedChanges']=array_slice($entry['changes'],0,8);
                if(!isset($delta['candidateHash']))
                    $delta['candidateFingerprint']=hash('sha256',wp_json_encode(self::canonical($entry['changes'])));
                $delta['touched']=array_slice((array)($entry['touched']??array()),0,8);
            }
            $delta['remainingIssueIds']=array_column($entry['remainingIssues']??array(),'id');
            $delta['remainingIssues']=array_map(static fn($issue)=>array(
                'id'=>$issue['id'],'component'=>$issue['component']??'','detail'=>mb_substr($issue['detail']??'',0,180),
            ),array_slice(syndamorph_repair_prioritize($entry['remainingIssues']??array()),0,3));
            return $delta;
        },array_slice($attempts,-max(1,min(syndamorph_production_setting('stm_recent_attempts'),$limit))));
    }
    /**
     * RAM-only short-term repair context. All data is derived from recorded
     * attempts; never keep another transcript or persistent memory store.
     */
    public function stm(string $id,array $related=array(),int $limit=5): array {
        $recent=$this->feedback($id,$related,max(1,min(syndamorph_production_setting('stm_recent_attempts'),$limit)));
        $patterns=array();
        foreach($recent as $entry) {
            if(!empty($entry['accepted']))continue;
            $outcome=(string)($entry['outcome']??$entry['validation']??'unknown');
            $regressions=array();
            foreach((array)($entry['introducedIssues']??array()) as $issue) {
                if(is_array($issue))$regressions[]=(string)($issue['id']??$issue['detail']??'');
                elseif(is_string($issue))$regressions[]=$issue;
            }
            $regressions=array_values(array_unique(array_filter($regressions)));
            sort($regressions);
            // Group equivalent failure families, not raw model prose or hashes.
            $key=$outcome.'|'.implode('|',$regressions);
            if(!isset($patterns[$key]))$patterns[$key]=array(
                'outcome'=>$outcome,'regressions'=>array_slice($regressions,0,syndamorph_production_setting('stm_regressions_per_pattern')),
                'count'=>0,'rounds'=>array(),'strategies'=>array());
            $patterns[$key]['count']++;
            $patterns[$key]['rounds'][]=$entry['round']??null;
            $strategy=(string)($entry['strategy']??'');
            if($strategy!=='')$patterns[$key]['strategies'][$strategy]=true;
        }
        $repeated=array();
        foreach($patterns as $pattern) {
            if($pattern['count']<2)continue;
            $pattern['strategies']=array_keys($pattern['strategies']);
            $pattern['rounds']=array_values(array_filter($pattern['rounds'],static fn($value)=>$value!==null));
            $repeated[]=$pattern;
        }
        usort($repeated,static fn($a,$b)=>$b['count']<=>$a['count']);
        $constraints=array();
        foreach(array_slice($repeated,0,syndamorph_production_setting('stm_failure_patterns')) as $pattern) {
            $issueText=$pattern['regressions']?implode(', ',$pattern['regressions']):$pattern['outcome'];
            $constraints[]='Repeated '.$issueText.' in '.($pattern['count']).' attempts: change approach or show new measurements before retrying.';
        }
        $last=end($recent);
        return array(
            'recentAttempts'=>$recent,
            'repeatedFailures'=>array_slice($repeated,0,syndamorph_production_setting('stm_failure_patterns')),
            'nextConstraints'=>$constraints,
            'lastOutcome'=>is_array($last)?($last['outcome']??$last['validation']??null):null,
        );
    }
    public function snapshot(): array { return array('version'=>1,'brief'=>$this->brief,'attempts'=>$this->attempts,'uniqueCandidates'=>count(array_replace(array(),...array_values($this->seen))),'stalled'=>$this->stalled); }
}
/** Compact data for a task. Full evidence remains in the private archive. */
function syndamorph_evidence_text(string $text): string {
    return trim(preg_replace('/\s+/u',' ',$text)??$text);
}
function syndamorph_memory_measurements(array $samples,array $texts=array(),int $limit=24): array {
    $texts=array_map('syndamorph_evidence_text',$texts);
    return array_map(static function(array $sample)use($texts,$limit):array {
        $elements=array();
        $snapshot=$sample['snapshot']['elements']??array();
        foreach($snapshot as $el) {
            $text=$el['normalizedText']??syndamorph_evidence_text((string)($el['text']??''));
            if($texts && !in_array($text,$texts,true))continue;
            if(!$texts && $text==='' && count($elements)>0)continue;
            $item=array('text'=>mb_substr($text,0,110),'rect'=>$el['rect']??array(),
                'styles'=>array_intersect_key($el['styles']??array(),array_flip(array('fontFamily','fontSize','fontWeight','color','lineHeight','letterSpacing','padding','maxWidth','margin','gap',
                    'textAlign','textTransform','borderTopWidth','borderTopStyle','borderTopColor'))));
            if(isset($el['node']))$item['node']=$el['node'];
            if(isset($el['textRect']))$item['textRect']=$el['textRect'];
            if(!empty($el['lineRects'])){
                $item['lines']=count($el['lineRects']);
                if($texts)$item['lineRects']=array_slice($el['lineRects'],0,6);
            }
            $parent=$snapshot[$el['parent']??-1]??null;
            if($parent)$item['parent']=array('node'=>$parent['node']??null,'rect'=>$parent['rect'],
                'layout'=>array_intersect_key($parent['styles']??array(),array_flip(array('display','gap','alignItems','justifyContent','padding','maxWidth'))));
            $elements[]=$item;
            if(count($elements)>=$limit)break;
        }
        return array('width'=>$sample['width'],'overflow'=>$sample['snapshot']['overflow']??null,
            'rootRect'=>$snapshot[0]['rect']??null,'elements'=>$elements);
    },$samples);
}
function syndamorph_memory_texts(array $node): array {
    $texts=isset($node['text'])?array(syndamorph_evidence_text((string)$node['text'])):array();
    foreach($node['children']??array() as $child) if(is_array($child)) $texts=array_merge($texts,syndamorph_memory_texts($child));
    return $texts;
}
