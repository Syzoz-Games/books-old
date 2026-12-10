"""Compile the validated discovery graph into native SQL, without saved flow data."""
from trends_graph import validate,SOURCE_TYPES,CATALOG_TYPES,validate_options

# SQLite LIKE folds ASCII only; preserve that behavior instead of introducing
# engine-specific Unicode casing changes in search and literal keyword filters.
def folded(column,dialect="duckdb"):
    if dialect=="mariadb":
        value="convert(coalesce("+column+",'') using utf8mb4)"
        for upper,lower in zip("ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"):
            value="replace("+value+",'"+upper+"','"+lower+"')"
        return "("+value+" collate utf8mb4_bin)"
    if column in ('g.title','g.developer','g.package','g.category','t.name'):return column+'_search'
    return "translate(coalesce("+column+",''),'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')"

def literal(value):
    return '%'+value.translate(str.maketrans('ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')).replace('\\','\\\\').replace('%','\\%').replace('_','\\_')+'%'

def bounded_metric_sources(plan):
    nodes,inputs,order,out=validate(plan);sources={}
    for id in order:
        node=nodes[id]
        children=[child for child in order if id in inputs[child]]
        if not inputs[id] and node['type'] in ('installs','most_rated') and len(children)==1 and nodes[children[0]]['type']=='limit':
            count=int(nodes[children[0]].get('options',{}).get('count',100))
            if count<=10000:sources[id]={'kind':node['type'],'count':count}
    return sources

def compile_plan(plan,now,dialect="duckdb",selection_only=False,indexed_sources=False,ordered_sources=()):
    if dialect not in ("duckdb","mariadb"):raise ValueError("Unsupported SQL dialect")
    games="trend_games" if dialect=="mariadb" else "games"
    def fold(column):return folded(column,dialect)
    def ordered(value,direction):
        return value+" is null,"+value+" "+direction if dialect=="mariadb" else value+" "+direction+" nulls last"
    nodes,inputs,order,out=validate(plan);ctes=[];params=[];counts=[]
    indexed=bounded_metric_sources(plan) if indexed_sources and selection_only and dialect=="mariadb" else {}
    def add(name,sql,values=()):
        ctes.append(name+' as ('+sql+')');params.extend(values);return name
    def incoming(parents,name,mode='balanced'):
        if len(parents)==1:return 'n_'+parents[0]
        ranked='branch,position' if mode=='priority' else 'position,branch'
        union=' union all '.join('select id,position,'+str(i)+' branch from n_'+parent for i,parent in enumerate(parents))
        outer_ranked=','.join('occurrences.'+part for part in ranked.split(','))
        return add(name,'select id,row_number() over(order by '+outer_ranked+') position from (select *,row_number() over(partition by id order by '+ranked+') occurrence from ('+union+') branches) occurrences where occurrence=1')
    for id in order:
        n=nodes[id];kind=n['type'];o=n.get('options',{});parents=inputs[id]
        src=incoming(parents,'input_'+id,o.get('mode','balanced') if kind in ('output','merge') else 'balanced') if parents else None
        missing='0';values=[]
        if kind in CATALOG_TYPES:
            seed='catalog_'+id
            if parents:
                sorting='c.position,i.position' if kind in ('catalog','sort') else 'i.position'
                sql='select i.id,row_number() over(order by '+sorting+') position from '+src+' i join '+seed+' c on c.id=i.id'
            else:sql='select id,position from '+seed
        elif kind in SOURCE_TYPES:
            column={'wishlists':'wishlist','installs':'installs','sales':'sales','releases':'releases','growth':'growth','newest':'release_ts','most_rated':'rating_count'}[kind]
            value='g.'+column;direction='asc' if kind in ('wishlists','sales','releases') else 'desc'
            if kind=='newest' and parents:value='case when g.upcoming=0 and g.release_ts<='+str(int(now))+' then g.release_ts end'
            if parents:
                table=games+' g join '+src+' i on i.id=g.id';where=''
                sorting=('i.position,' if o.get('order')=='secondary' else '')+ordered(value,direction)+',i.position,g.package_order'
                missing='(select count(*) from '+table+' where '+value+' is null)'
            else:
                table=games+' g';sorting=ordered(value,direction)+',g.package_order'
                eligible=value+' is not null'
                if kind=='wishlists':eligible+=' and coalesce(g.upcoming,1)=1'
                elif kind=='installs':
                    eligible="g.platform='mobile'";missing="(select count(*) from "+games+" where platform='mobile' and installs is null)"
                elif kind=='newest':eligible+=' and g.upcoming=0 and g.release_ts<='+str(int(now))
                where=' where '+eligible
            sql='select g.id,row_number() over(order by '+sorting+') position from '+table+where
            # A direct Take-first child can bound sorting before the window.
            # Trace compilation remains unbounded so source counts stay truthful.
            children=[child for child in order if id in inputs[child]]
            if selection_only and dialect=='mariadb' and not parents and len(children)==1 and nodes[children[0]]['type']=='limit':
                cap=int(nodes[children[0]].get('options',{}).get('count',100))
                inner='select g.id,g.package_order,'+value+' ranking_value from '+table+where+' order by '+sorting+' limit '+str(cap)
                sql='select id,row_number() over(order by '+ordered('ranking_value',direction)+',package_order) position from ('+inner+') bounded_source'
            if id in indexed:sql='select p.id,p.position from trend_source_'+id+' p'
            if dialect=='mariadb' and not parents and kind in ordered_sources:
                sql="select p.game_id id,p.position from trend_source_order p where p.source='"+kind+"'"
                missing="(select missing_count from trend_source_state where source='"+kind+"')"
            if dialect=='duckdb' and not parents and kind not in ('newest','most_rated'):sql='select g.id,g.source_'+kind+' position from games g where g.source_'+kind+' is not null'
        elif kind in ('output','merge'):sql='select * from '+src
        else:
            where='true'
            if kind=='limit':where='i.position<=?';values=[int(o.get('count',100))]
            elif kind=='reviews':where='g.rating>=? and g.rating_count>=?';values=[o.get('rating',4),o.get('reviews',100)]
            elif kind=='release_filter':
                state=o.get('state','recent');days=o.get('days',90)*86400
                if state=='upcoming':where='g.upcoming=1'
                elif state=='released':where='g.upcoming=0 and g.release_ts<=?';values=[now]
                elif state=='next':where='g.upcoming=1 and g.release_ts between ? and ?';values=[now,now+days]
                else:where='g.upcoming=0 and g.release_ts between ? and ?';values=[now-days,now]
            elif kind=='category':
                val=o.get('value','').strip()
                if not val:raise ValueError('Choose a category or tag in the Category block')
                where=fold('g.category')+'='+fold('?')+' or exists(select 1 from '+('trend_tags t where t.game_id=g.id' if dialect=='mariadb' else 'tags t where t.package=g.package')+' and '+fold('t.name')+'='+fold('?')+')';values=[val,val]
            elif kind=='keywords':
                fields=['title'] if o.get('field','title')=='title' else ['title','developer','package'];terms=validate_options(o);clauses=[]
                for term in terms:
                    clauses.append('('+' or '.join(fold('g.'+f)+" like ? escape '\\'" for f in fields)+')');values.extend([literal(term)]*len(fields))
                where=(' and ' if o.get('match','any')=='all' else ' or ').join(clauses)
            sql='select i.id,row_number() over(order by i.position) position from '+src+' i join '+games+' g on g.id=i.id where ('+where+')'
        if dialect=='mariadb':sql=sql.replace("escape '\\'","escape '\\\\'")
        add('n_'+id,sql,values)
        count_sql='(select count(*) from '+table+where+')' if kind in SOURCE_TYPES and not parents else None
        if dialect=='mariadb' and not parents and kind in ordered_sources:count_sql="(select row_count from trend_source_state where source='"+kind+"')"
        counts.append(dict(id=id,type=kind,input_relation=src,relation='n_'+id,missing_sql=missing,count_sql=count_sql,order=o.get('order','primary')))
    return 'with '+',\n'.join(ctes),params,'n_'+out,counts
