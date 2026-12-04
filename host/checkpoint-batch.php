<?php
declare(strict_types=1);
/** Only replay-safe discovery operations can share a transport envelope. */
function checkpoint_batch_requests(array $request):array {
 if(($request['schema']??null)!==2||($request['provider']??null)!=='google_play'||($request['action']??null)!=='checkpoint-batch'||!is_int($request['cycle']??null)||$request['cycle']<1||!is_array($request['github']??null)||!is_string($request['dispatch_token']??null))throw new InvalidArgumentException('Invalid checkpoint batch');
 $items=$request['requests']??null;
 if(!is_array($items)||!array_is_list($items)||!$items||count($items)>100)throw new InvalidArgumentException('Invalid checkpoint batch size');
 $allowed=['discovery-pages-current','discovery-page-current','discovery-known','discovery-page','discovery-submit'];$out=[];$saves=0;
 foreach($items as $item){
  if(!is_array($item)||($item['schema']??null)!==2||($item['provider']??null)!=='google_play'||($item['cycle']??null)!==$request['cycle']||!in_array($item['action']??null,$allowed,true)||array_key_exists('github',$item)||array_key_exists('dispatch_token',$item)||array_key_exists('token',$item))throw new InvalidArgumentException('Invalid checkpoint batch member');
  if($item['action']==='discovery-submit'&&++$saves>10)throw new InvalidArgumentException('Too many batched saves');
  $out[]=$item+['github'=>$request['github'],'dispatch_token'=>$request['dispatch_token']];
 }
 return $out;
}
/** Each item commits through its existing authenticated transaction. A lost
 * outer HTTP reply can therefore replay individual receipts without double writes. */
function checkpoint_run_batch(array $items,callable $execute,?callable $clock=null):array {
 $clock??=fn()=>hrtime(true)/1e9;$until=$clock()+5;$results=[];
 foreach($items as $index=>$item){
  $row=['index'=>$index];
  if($clock()>=$until){$results[]=$row+['status'=>'busy'];continue;}
  try{$row+=['status'=>'ok','reply'=>$execute($item)];}
  catch(InvalidArgumentException|JsonException|DomainException $e){$row+=['status'=>'rejected'];error_log('Catalog batch rejection: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());}
  catch(Throwable $e){$row+=['status'=>'unavailable'];$code=$e instanceof PDOException?' driver='.(int)($e->errorInfo[1]??0):'';error_log('Catalog batch unavailable: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine().$code);}
  $results[]=$row;
 }
 return ['schema'=>2,'results'=>$results];
}
