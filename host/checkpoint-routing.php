<?php
declare(strict_types=1);
/** Only immutable reads may run without the writer slot. Authentication still
 * runs through pipeline_authenticated_request, including the final run check. */
function checkpoint_is_read_only(array $request):bool {
 return ($request['schema']??null)===2&&($request['provider']??null)==='google_play'
  &&in_array($request['action']??null,['discovery-current','discovery-pages-current',
      'discovery-page-current','discovery-known','status'],true);
}
