<?php
declare(strict_types=1);
define('ABSPATH',__DIR__.'/');
define('SYNDAMORPH_SOURCE_WIDTHS',[1440,768,375]);
function add_action(...$args): void {}
function add_filter(...$args): void {}
require dirname(__DIR__).'/plugin/includes/production-rooms.php';
function check_room_evidence(bool $ok,string $reason): void {
    if(!$ok)throw new RuntimeException($reason);
}
$categories=[];
foreach(['Standard','Premium','Suite','Thonglor'] as $name)$categories[]=['header'=>[$name],'details'=>['Book','View room']];
$steps=[['initial',0,0],['previous-wrap',2,0],['next-wrap',0,0],['direct-photo',2,0],
    ['category-1',0,1],['category-2',0,2],['category-3',0,3],['category-0',0,0],['category-0',0,0],
    ['label-All',0,0],['label-Book',0,0],['label-View room',0,0]];
$strip=['copy'=>['Standard','Premium','Suite','Thonglor'],'wheel'=>[0,0,0],'keyboard'=>null];
$mobile=['copy'=>$strip['copy'],'wheel'=>[0,138,0],'keyboard'=>40];
$r=['views'=>[1440=>['categories'=>$categories,'steps'=>$steps],768=>['strip'=>$strip],375=>['strip'=>$mobile]]];
$desktop=[[0,0]];
foreach(array_slice($steps,1,8) as [,$photo,$cat])$desktop[]=[$photo,$cat,$categories[$cat]['header'][0],$categories[$cat]['details']];
$rows=[
    ['width'=>1440,'proof'=>['steps'=>$desktop,'autoplay'=>true,'insidePage'=>true]],
    ['width'=>1024,'proof'=>['steps'=>$desktop,'autoplay'=>false,'insidePage'=>true]],
    ['width'=>1023,'proof'=>$strip],['width'=>768,'proof'=>$strip],['width'=>375,'proof'=>$mobile],
];
check_room_evidence(syndamorph_rooms_interaction_evidence($rows,$r)['passed'],'Exact receipts should match.');
foreach([
    [0,'insidePage',false],
    [0,'autoplay',false],
    [1,'autoplay',true],
    [4,'keyboard',0],
    [4,'wheel',[0,137,0]],
    [0,'steps',[]],
] as [$index,$field,$value]){
    $altered=$rows;$altered[$index]['proof'][$field]=$value;
    check_room_evidence(!syndamorph_rooms_interaction_evidence($altered,$r)['passed'],'Accepted altered '.$field);
}
check_room_evidence(!syndamorph_rooms_interaction_evidence(array_slice($rows,0,4),$r)['passed'],'Accepted missing width.');
check_room_evidence(!syndamorph_rooms_interaction_evidence($rows,[])['passed'],'Accepted missing source receipt.');
echo "PASS: exact recorded interactions at all five widths; missing, escaping, altered autoplay and scroll fail\n";
