<?php
declare(strict_types=1);
/** Read-only operations do not need the catalog writer slot. Authentication still
 * runs through pipeline_authenticated_request, including the final run check. */
function checkpoint_is_read_only(array $request):bool {
 return ($request['schema']??null)===2&&($request['provider']??null)==='google_play'
  &&in_array($request['action']??null,['discovery-current','discovery-pages-current',
      'discovery-page-current','discovery-known','discovery-retry-current','status'],true);
}
/** Binding locks one provenance row with FOR UPDATE and never touches catalog
 * records. Let that database lock serialize it; bulk saves must not starve startup. */
function checkpoint_is_run_binding(array $request):bool {
 return ($request['schema']??null)===2&&($request['provider']??null)==='google_play'
  &&($request['action']??null)==='bind-run';
}
