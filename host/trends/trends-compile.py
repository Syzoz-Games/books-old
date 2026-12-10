"""Bounded JSON graph -> parameterized SQL using the shared flow compiler."""
import hashlib,json,sys
from pathlib import Path
from trends_database_compiler import compile_plan,bounded_metric_sources
from trends_graph import validate,CATALOG_TYPES,catalog_request

def compile_request(request):
    plan=request['plan'];now=request['now']
    if isinstance(now,bool) or not isinstance(now,int) or now<0:raise ValueError('Invalid analysis time')
    nodes,inputs,active,out=validate(plan)
    ordered=request.get('ordered_sources',[])
    if not isinstance(ordered,list) or any(s not in ('wishlists','sales','releases','installs','growth','newest','most_rated') for s in ordered):raise ValueError('Invalid source indexes')
    ordered=[s for s in ordered if s!='growth']
    sql,args,final,trace=compile_plan(plan,now,'mariadb',selection_only=True,indexed_sources=True,ordered_sources=ordered)
    semantic=[];ids={id:i for i,id in enumerate(active)}
    for id in active:
        node=nodes[id];options=dict(node.get('options',{}))
        if node['type']=='output':options.pop('view',None)
        semantic.append({'type':node['type'],'options':options,'inputs':[ids[x] for x in inputs[id]]})
    signature=hashlib.sha256(json.dumps({"compiler":2,"graph":semantic},sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
    return dict(catalogs={id:catalog_request(nodes[id]["type"],nodes[id].get("options",{})) for id in active if nodes[id]["type"] in CATALOG_TYPES},signature=signature,sources={k:v for k,v in bounded_metric_sources(plan).items() if v['kind'] not in ordered},sql=sql,args=args,final=final,trace=trace,view=nodes[out].get('options',{}).get('view','groups'),mode=nodes[out].get('options',{}).get('mode','balanced'),unused=len(nodes)-len(active))

if __name__=='__main__':
    try:
        raw=sys.stdin.read(40001)
        if len(raw)>40000:raise ValueError('Board is too large')
        print(json.dumps(compile_request(json.loads(raw)),ensure_ascii=False))
    except (ValueError,KeyError,TypeError) as error:
        print(json.dumps({'error':str(error)}));sys.exit(2)
