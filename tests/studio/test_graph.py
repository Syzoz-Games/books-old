import importlib.util
import pathlib
import sqlite3
import sys
import unittest
root=pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0,str(root/'host/trends'))
from trends_graph import validate,catalog_request,ORDERS
from trends_database_compiler import compile_plan
spec=importlib.util.spec_from_file_location('entry',root/'host/trends/trends-compile.py');entry=importlib.util.module_from_spec(spec);spec.loader.exec_module(entry)
def node(id,kind,**options):return dict(id=id,type=kind,x=0,y=0,options=options)
def plan(nodes,edges):return dict(version=3,nodes=nodes+[node('out','output')],edges=edges)
class StudioTests(unittest.TestCase):
 def test_independent_branches_execute(self):
  p=plan([node('steam','catalog',platform='windows'),node('mobile','catalog',platform='mobile'),node('short','release_filter',days=10),node('long','release_filter',days=100)],[['steam','short'],['mobile','long'],['short','out'],['long','out']])
  sql,args,final,trace=compile_plan(p,20000000,'mariadb')
  db=sqlite3.connect(':memory:')
  db.executescript('CREATE TABLE trend_games(id INTEGER,upcoming INTEGER,release_ts INTEGER); INSERT INTO trend_games VALUES(1,0,19900000),(2,0,17000000),(3,0,17000000),(4,0,5000000); CREATE TABLE catalog_steam(id INTEGER,position INTEGER); INSERT INTO catalog_steam VALUES(1,1),(2,2); CREATE TABLE catalog_mobile(id INTEGER,position INTEGER); INSERT INTO catalog_mobile VALUES(3,1),(4,2);')
  self.assertEqual([r[0] for r in db.execute(sql+' SELECT id FROM '+final+' ORDER BY position',args)],[1,3])
 def test_filters_preserve_order_sort_changes_it(self):
  for kind,expected in [('platform',[1,2]),('sort',[2,1])]:
   p=plan([node('a','catalog'),node('b',kind)],[['a','b'],['b','out']])
   sql,args,final,_=compile_plan(p,100,'mariadb');db=sqlite3.connect(':memory:')
   db.executescript('CREATE TABLE catalog_a(id INTEGER,position INTEGER);INSERT INTO catalog_a VALUES(1,1),(2,2),(3,3);CREATE TABLE catalog_b(id INTEGER,position INTEGER);INSERT INTO catalog_b VALUES(2,1),(1,2);')
   self.assertEqual([r[0] for r in db.execute(sql+' SELECT id FROM '+final+' ORDER BY position',args)],expected)
 def test_merge_deduplicates_and_balances_branches(self):
  p=plan([node('a','catalog'),node('b','catalog'),node('merged','merge')],[['a','merged'],['b','merged'],['merged','out']])
  sql,args,final,_=compile_plan(p,100,'mariadb');db=sqlite3.connect(':memory:')
  db.executescript('CREATE TABLE catalog_a(id INTEGER,position INTEGER);INSERT INTO catalog_a VALUES(1,1),(2,2);CREATE TABLE catalog_b(id INTEGER,position INTEGER);INSERT INTO catalog_b VALUES(3,1),(1,2),(4,3);')
  self.assertEqual([r[0] for r in db.execute(sql+' SELECT id FROM '+final+' ORDER BY position',args)],[1,3,2,4])
  p['nodes'][2]['options']['mode']='priority'
  sql,args,final,_=compile_plan(p,100,'mariadb')
  self.assertEqual([r[0] for r in db.execute(sql+' SELECT id FROM '+final+' ORDER BY position',args)],[1,2,3,4])
 def test_groups_do_not_change_analysis_signature(self):
  p=plan([node('a','catalog')],[['a','out']]);before=entry.compile_request({'plan':p,'now':100})['signature']
  p['groups']=[dict(id='group_1',name='Steam',color='#83b4ff',members=['a'])]
  self.assertEqual(before,entry.compile_request({'plan':p,'now':100})['signature'])
 def test_empty_merge_rejected(self):
  with self.assertRaises(ValueError):validate(plan([node('a','merge')],[['a','out']]))
 def test_all_orders(self):
  for order in ORDERS:
   r=catalog_request('sort',{'order':order});self.assertEqual(r['order'],order)
   if order.startswith('steam_'):self.assertEqual(r['platform'],'windows')
 def test_all_nodes_compile(self):
  import json
  schema=json.loads((root/'host/site/trend-schema.json').read_text())
  for kind in schema['nodes']:
   if kind=='output':continue
   opts={'category':{'value':'Puzzle'},'keywords':{'terms':['farm']}}.get(kind,{})
   nodes=[node('a','catalog'),node('b',kind,**opts)]
   p=plan(nodes,[['a','b'],['b','out']]);out=entry.compile_request({'plan':p,'now':20000000})
   self.assertEqual(out['final'],'n_out');self.assertEqual(out['sql'].count('?'),len(out['args']))
 def test_reject_bad_graphs(self):
  for nodes,edges in [([node('a','catalog'),node('a','catalog')],[['a','out']]),([node('a','catalog'),node('b','limit')],[['a','b'],['b','a'],['b','out']]),([node('a','limit')],[['a','out']]),([node('a;drop','catalog')],[['a;drop','out']]),([node('a','limit',count=-1)],[['a','out']])]:
   with self.assertRaises(ValueError):validate(plan(nodes,edges))
 def test_dates_and_options(self):
  for options in [{'from':'2026-02-31'},{'from':'2026-12-10','to':'2026-12-01'},{'order':'invalid'},{'platform':'invalid'}]:
   with self.assertRaises(ValueError):catalog_request('catalog',options)
 def test_signature_ignores_positions_not_settings(self):
  p=plan([node('a','catalog')],[['a','out']]);a=entry.compile_request({'plan':p,'now':100})['signature'];p['nodes'][0]['x']=200
  self.assertEqual(a,entry.compile_request({'plan':p,'now':100})['signature'])
  p['nodes'][0]['options']['platform']='mobile';self.assertNotEqual(a,entry.compile_request({'plan':p,'now':100})['signature'])
if __name__=='__main__':unittest.main()
