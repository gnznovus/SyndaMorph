<?php
declare(strict_types=1);
/** Exercise the native CTA compiler with a real sealed capture in local WordPress. */
$GLOBALS['wp_filter']['option_active_plugins'][5][]=['function'=>static fn()=>[],'accepted_args'=>0];
require '/var/www/html/wp-load.php';
require dirname(__DIR__).'/plugin/syndamorph.php';

$captured=json_decode(file_get_contents($argv[1]),true,64,JSON_THROW_ON_ERROR);
$label=$argv[2]??'';
$needle=$argv[3]??'';
$source=null;
foreach($captured['sections'] as $section)if($section['label']===$label){$source=$section;break;}
$check=static function($passed,string $message):void{if(!$passed)throw new RuntimeException($message);};
$check($source&&syndamorph_production_reference_valid($captured['referenceArchive']??null,$captured['url']),'Missing validated capture.');
$links=syndamorph_native_captured_page_links($source,$captured['url']);
$destinations=[];
foreach(array_keys($links) as $key){[$href,$text]=explode("\n",$key,2);if(str_contains($href,$needle))$destinations[]=[$href,$text];}
$check(count($destinations)===2,'Expected two recorded room variants.');
$buttons=[];
foreach($destinations as $index=>[$href,$text])$buttons[]=['type'=>'button','id'=>'link-'.($index+1),'href'=>$href,'text'=>$text];
$plan=['version'=>1,'blocks'=>[['type'=>'group','id'=>'root','children'=>[
    ['type'=>'heading','id'=>'title','level'=>2,'text'=>$label],
    ['type'=>'buttons','id'=>'destinations','children'=>$buttons],
]]]];
$encode=static fn($plan)=>wp_json_encode($plan,JSON_UNESCAPED_SLASHES);
$compile=static fn($p,$s)=>syndamorph_compile_block_plan($encode($p),$s,$captured['url']);
$native=$compile($plan,$source);
$check(!is_wp_error($native),is_wp_error($native)?$native->get_error_message():'');
$parsed=parse_blocks($native['content']);
$check(($parsed[0]['innerBlocks'][1]['blockName']??'')==='core/buttons','Links are not native Gutenberg blocks.');
$actual=[];
$doc=new DOMDocument();
$doc->loadHTML($native['content'],LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
foreach($doc->getElementsByTagName('a') as $elem)$actual[]=[$elem->getAttribute('href'),$elem->textContent];
$check($actual===$destinations,'Native links differ from exact captured label or URL.');
$check(is_wp_error(syndamorph_compile_block_plan($encode($plan))),'Unsourced absolute URLs must remain blocked.');
foreach(['https://unrelated.example/room','https://www.syndacast.com/unrecorded?room=1','#','javascript:void(0)'] as $invalid){
    $bad=$plan;$bad['blocks'][0]['children'][1]['children'][0]['href']=$invalid;
    $check(is_wp_error($compile($bad,$source)),'An unproved URL was accepted.');
}
$incomplete=$source;unset($incomplete['variants'][375]);
$check(is_wp_error($compile($plan,$incomplete)),'Missing compact evidence must fail closed.');
$bad=$plan;$bad['blocks'][0]['children'][1]['children'][0]['text']='Wrong label';
$check(is_wp_error($compile($bad,$source)),'Changed label must not be accepted.');
if(!empty($argv[4]))file_put_contents($argv[4],$native['content'],LOCK_EX);
echo wp_json_encode(['status'=>'pass','nativeRoomLinks'=>count($actual),'blockedUnproved'=>7]).PHP_EOL;