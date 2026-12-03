<?php
declare(strict_types=1);
require __DIR__.'/site/mcp-catalog-tools.php';
final class BatchFixtureStatement {
 public function __construct(private BatchFixtureDB $db){}
 public function execute(array $args):void{$this->db->args=$args;}
 public function fetchAll(int $mode):array{return $this->db->rows;}
}
final class BatchFixtureDB {
 public int $queries=0;public string $sql='';public array $args=[];public array $rows=[];
 public function prepare(string $sql):BatchFixtureStatement{$this->queries++;$this->sql=$sql;return new BatchFixtureStatement($this);}
}
$fixture=new BatchFixtureDB();function mcp_db():BatchFixtureDB{return $GLOBALS['fixture'];}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
$fixture->rows=[['package'=>'steam:570','platform'=>'windows','title'=>'Fixture Steam','installs'=>null,'rating'=>null,'rating_count'=>0,'availability'=>'live'],['package'=>'com.fixture.removed','platform'=>'mobile','title'=>'Removed fixture','installs'=>0,'rating'=>4.2,'rating_count'=>7,'availability'=>'removed','release_basis'=>'update','release_ts'=>1790000000]];
$packages=['com.fixture.removed','com.fixture.absent','steam:570'];
$r=mcp_catalog_call_tool('batch_game_lookup',['packages'=>$packages]);
check($fixture->queries===1,'one query');check($fixture->args===$packages,'bound arguments');check(str_contains($fixture->sql,'IN (?,?,?)'),'bounded placeholders');check(!str_contains($fixture->sql,'SELECT *')&&!str_contains($fixture->sql,'description'),'compact projection');
check(array_column($r['results'],'package')===$packages,'input order despite database order');
check($r['found']===2&&$r['missing']===1,'counts');check($r['results'][1]['status']==='not_saved'&&$r['results'][1]['game']===null,'explicit missing');
check($r['results'][0]['game']['installs']===0&&$r['results'][0]['game']['availability']==='removed','zero and removed retained');
check(str_contains($fixture->sql,'release_basis'),'fallback provenance selected');check($r['results'][0]['game']['release_basis']==='update','fallback provenance returned');
check($r['results'][2]['game']['rating_count']===0&&$r['results'][2]['game']['rating']===null,'zero reviews distinct from missing rating');
foreach([null,[],['steam:570','steam:570'],['bad-package'],['steam:570 OR 1=1'],array_fill(0,51,'steam:570'),['key'=>'steam:570']] as $bad){$before=$fixture->queries;try{mcp_catalog_batch_lookup($bad);throw new RuntimeException('Invalid input accepted');}catch(InvalidArgumentException $e){}check($before===$fixture->queries,'invalid input performed SQL');}
$fixture->rows=[];$fifty=array_map(fn($i)=>'steam:'.$i,range(1,50));$r=mcp_catalog_batch_lookup($fifty);check(count($r['results'])===50&&$r['missing']===50,'maximum boundary');check(substr_count($fixture->sql,'?')===50,'maximum bounded placeholders');
$defs=array_column(mcp_catalog_tool_definitions(),null,'name');$schema=$defs['batch_game_lookup']['inputSchema']['properties']['packages'];check($schema['maxItems']===50&&$schema['uniqueItems']===true,'schema bounds');
echo "PASS: one-query batch lookup, compact projection, input order, unknown/removed/zero semantics, validation and 50-ID boundary\n";
