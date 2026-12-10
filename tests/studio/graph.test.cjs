const assert=require('node:assert/strict');
const G=require('../../host/site/trend-graph.js');const schema=require('../../host/site/trend-schema.json');
const g=G.defaults();
for(let i=0;i<2;i++){const n={id:G.newId(g,'release_filter'),type:'release_filter',x:200,y:100+i*120,options:G.options('release_filter')};g.nodes.push(n)}
assert.notEqual(g.nodes[3].id,g.nodes[4].id);g.nodes[3].options.days=30;assert.equal(g.nodes[4].options.days,90);
g.edges=[['wishlists',g.nodes[3].id],['installs',g.nodes[4].id],[g.nodes[3].id,'result'],[g.nodes[4].id,'result']];assert.equal(G.validate(g,schema).ordered.length,5);
assert.throws(()=>G.connect(g,g.nodes[3].id,'wishlists',schema),/loop|only has an output/);
const copy=G.clone(g);copy.nodes[4].options.days=180;assert.equal(g.nodes[4].options.days,90);
const removed=G.remove(g,g.nodes[3].id);assert.equal(removed.nodes.length,4);assert.equal(g.nodes.length,5);
for(const type of Object.keys(schema.nodes)){const o=G.options(type);assert.equal(typeof o,'object')}
console.log('Graph instance, cycle, isolation and removal checks passed');

for (const type of ["wishlists","sales","releases","installs","growth","newest","catalog","most_rated"]) {
 const board=G.defaults(); board.nodes.push({id:"test_source",type,x:0,y:0,options:G.options(type)});
 assert.throws(()=>G.connect(board,"installs","test_source",schema),/only has an output/);
}
assert.equal(schema.nodes.most_rated.acceptsInput,false);
for(const template of G.templates()){
 G.validate(template.graph,schema);
 const arranged=G.arrange(template.graph,schema);
 assert.deepEqual(arranged.edges,template.graph.edges);
 assert.deepEqual(arranged.nodes.map(n=>n.options),template.graph.nodes.map(n=>n.options));
}
const base=G.defaults();const pasted=G.paste(base,{nodes:base.nodes.filter(n=>n.type!=='output'),edges:[]},schema);
assert.equal(pasted.graph.nodes.length,5);assert.equal(new Set(pasted.graph.nodes.map(n=>n.id)).size,5);
assert.equal(base.nodes.length,3);
console.log('Template, arrangement and duplicate checks passed');

const grouped=G.defaults();grouped.groups=[{id:"group_1",name:"Steam + Mobile",color:"#83b4ff",members:["wishlists","installs"]}];
G.validate(grouped,schema);
const once=G.remove(grouped,"wishlists");assert.deepEqual(once.groups[0].members,["installs"]);
assert.deepEqual(G.remove(once,"installs").groups,[]);
const bad=G.clone(grouped);bad.groups[0].color="url(bad)";assert.throws(()=>G.validate(bad,schema),/Invalid group/);
const merged=G.defaults();merged.nodes.push({id:"merge_1",type:"merge",x:300,y:100,options:G.options("merge")});
let m=G.connect(merged,"wishlists","merge_1",schema);m=G.connect(m,"installs","merge_1",schema);m=G.connect(m,"merge_1","result",schema);
assert.equal(G.validate(m,schema).inputs.get("merge_1").length,2);assert.throws(()=>G.connect(m,"merge_1","wishlists",schema));
console.log("Merge and group validation checks passed");
