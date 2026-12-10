/* Pure graph model. The UI and tests use the same validation and connection rules. */
(function (root, factory) {
  const api = factory();
  if (typeof module === "object" && module.exports) module.exports = api;
  else root.TrendGraph = api;
})(typeof window === "undefined" ? this : window, () => {
  "use strict";
  const clone = (v) => JSON.parse(JSON.stringify(v));
  const options = (type) =>
    ["catalog","platform","country","availability","engine","date_range","catalog_category","sort"].includes(type) ? {platform: type === "engine" ? "windows" : "all", order:"all", availability:"all", category:"game", engine:"", countries:"", from:"", to:"", q:""} : type === "keywords" ? {terms:[""],match:"any",field:"title"} : ["output","merge"].includes(type)
      ? { mode: "balanced", view: "groups" }
      : type === "release_filter"
        ? { state: "recent", days: 90 }
        : type === "category"
          ? { value: "" }
          : type === "reviews"
            ? { rating: 4, reviews: 100 }
            : type === "limit"
              ? { count: 100 }
              : { order: "primary" };
  function defaults() {
    return {
      version: 3,
      nodes: [
        {
          id: "wishlists",
          type: "wishlists",
          x: 80,
          y: 80,
          options: options("wishlists"),
        },
        {
          id: "installs",
          type: "installs",
          x: 80,
          y: 245,
          options: options("installs"),
        },
        {
          id: "result",
          type: "output",
          x: 490,
          y: 160,
          options: options("output"),
        },
      ],
      edges: [
        ["wishlists", "result"],
        ["installs", "result"],
      ],
    };
  }
  function validate(graph, schema, {ready = false, allowIncomplete = false} = {}) {
    if (
      !graph ||
      graph.version !== 3 ||
      !Array.isArray(graph.nodes) ||
      !Array.isArray(graph.edges)
    )
      throw Error("This board format is not supported. Reset to defaults.");
    if (
      !graph.nodes.length ||
      graph.nodes.length > 24 ||
      graph.edges.length > 64
    )
      throw Error(
        "Use between 1 and 24 blocks and no more than 64 connections.",
      );
    const nodes = new Map();
    for (const n of graph.nodes) {
      if (
        !/^[a-z][a-z0-9_]{0,39}$/.test(n.id) ||
        nodes.has(n.id) ||
        !schema.nodes[n.type]
      )
        throw Error("Invalid or duplicate block.");
      if (!Number.isFinite(n.x) || !Number.isFinite(n.y))
        throw Error("Invalid block position.");
      if (!n.options || typeof n.options !== "object" || Array.isArray(n.options)) throw Error("Invalid block settings.");
      if (Math.abs(n.x)>1000000 || Math.abs(n.y)>1000000) throw Error("Block position is outside the canvas range.");
      if (n.type === "keywords") {
        const o=n.options || {}, terms=o.terms ?? [];
        if (!Array.isArray(terms) || terms.length>20 || terms.some(t=>typeof t!=="string" || [...t].length>100 || t.includes("\0"))) throw Error("Use up to 20 keywords, each at most 100 characters.");
        if (!["any","all"].includes(o.match ?? "any") || !["title","search"].includes(o.field ?? "title")) throw Error("Invalid keyword settings.");
      }
      nodes.set(n.id, n);
    }
    if (graph.groups !== undefined) {
      if (!Array.isArray(graph.groups) || graph.groups.length>24) throw Error("Use up to 24 groups.");
      const groupIds=new Set(), members=new Set();
      for(const group of graph.groups) {
        if(!group || typeof group.id!=="string" || !/^[a-z][a-z0-9_]{0,39}$/.test(group.id) || groupIds.has(group.id) || typeof group.name!=="string" || group.name.length>80 || !/^#[a-f0-9]{6}$/i.test(group.color) || !Array.isArray(group.members) || !group.members.length) throw Error("Invalid group.");
        groupIds.add(group.id);
        for(const id of group.members){if(!nodes.has(id)||members.has(id))throw Error("Invalid group membership.");members.add(id);}
      }
    }
    const outputs = graph.nodes.filter((n) => n.type === "output");
    if (outputs.length !== 1)
      throw Error("Keep exactly one Trend results block.");
    const seen = new Set(),
      inputs = new Map(graph.nodes.map((n) => [n.id, []]));
    for (const edge of graph.edges) {
      if (!Array.isArray(edge) || edge.length !== 2)
        throw Error("Invalid connection.");
      const [from, to] = edge,
        key = from + ">" + to;
      if (
        !nodes.has(from) ||
        !nodes.has(to) ||
        from === to ||
        seen.has(key) ||
        nodes.get(from).type === "output"
      )
        throw Error("Invalid connection.");
      seen.add(key);
      inputs.get(to).push(from);
    }
    const visited = new Set(),
      pending = new Set(),
      ordered = [];
    function walk(id) {
      if (pending.has(id)) throw Error("This connection would create a loop.");
      if (visited.has(id)) return;
      pending.add(id);
      for (const parent of inputs.get(id)) walk(parent);
      pending.delete(id);
      visited.add(id);
      ordered.push(id);
    }
    for (const id of nodes.keys()) walk(id);
    const active = new Set();
    function mark(id) {
      active.add(id);
      for (const from of inputs.get(id)) if (!active.has(from)) mark(from);
    }
    mark(outputs[0].id);
    for (const id of active) {
      const n = nodes.get(id);
      if (ready && n.type === "keywords" && !(n.options?.terms || []).some(t=>t.trim())) throw Error("Add at least one keyword to the Keywords block.");
      if (!allowIncomplete && schema.nodes[n.type].kind === "filter" && !inputs.get(id).length)
        throw Error(schema.nodes[n.type].label + " needs an input.");
    }
    return {
      nodes,
      inputs,
      ordered: ordered.filter((id) => active.has(id)),
      output: outputs[0].id,
      unused: graph.nodes.filter((n) => !active.has(n.id)).length,
    };
  }
  function connect(g, from, to, schema) {
    const target = g.nodes.find(n => n.id === to);
    if (target && schema.nodes[target.type].acceptsInput === false && !g.edges.some(e => e[1] === to))
      throw Error("This source only has an output. Use a filter or Sort / ranking after it.");
    const next = clone(g);
    // Reconnecting an output moves its wire. Multiple sources may still feed
    // the same input, but moving a wire must not leave a bypass branch behind.
    const outgoing = next.edges.filter(e => e[0] === from);
    if (outgoing.length === 1 && outgoing[0][1] === to) return next;
    next.edges = next.edges.filter(e => e[0] !== from);
    next.edges.push([from, to]);
    validate(next, schema, {allowIncomplete:true});
    return next;
  }
  function remove(g, id) {
    return {
      ...g,
      nodes: g.nodes.filter((n) => n.id !== id),
      edges: g.edges.filter((e) => !e.includes(id)),
      groups: (g.groups||[]).map(group=>({...group,members:group.members.filter(member=>member!==id)})).filter(group=>group.members.length),
    };
  }
  function newId(graph, type) {
    let i = 1;
    while (graph.nodes.some(n => n.id === type + "_" + i)) i++;
    return type + "_" + i;
  }
  function arrange(graph, schema) {
    validate(graph, schema, {allowIncomplete:true});
    const g=clone(graph), depths=new Map();
    function depth(id) { if(depths.has(id))return depths.get(id); const parents=g.edges.filter(e=>e[1]===id).map(e=>e[0]); const d=parents.length?1+Math.max(...parents.map(depth)):0;depths.set(id,d);return d; }
    const columns=new Map();
    for(const n of g.nodes){const d=depth(n.id);if(!columns.has(d))columns.set(d,[]);columns.get(d).push(n)}
    for(const [d,nodes] of columns) nodes.forEach((n,i)=>{n.x=60+d*310;n.y=70+i*145;});
    return g;
  }
  function paste(graph, fragment, schema) {
    const g=clone(graph), copied=fragment.nodes.filter(n=>n.type!=="output"), ids=new Map();
    if(!copied.length)throw Error("Select a source or filter to copy.");
    if(g.nodes.length+copied.length>24)throw Error("This board supports up to 24 blocks.");
    for(const n of copied){const copy=clone(n);copy.id=newId(g,n.type);ids.set(n.id,copy.id);copy.x+=40;copy.y+=100;g.nodes.push(copy)}
    for(const [a,b] of fragment.edges)if(ids.has(a)&&ids.has(b))g.edges.push([ids.get(a),ids.get(b)]);
    validate(g,schema,{allowIncomplete:true});return {graph:g,ids:[...ids.values()]};
  }
  function templates() {
    const n=(id,type,opts={})=>({id,type,x:0,y:0,options:{...options(type),...opts}});
    const build=(nodes,edges)=>({version:3,nodes:[...nodes,n("result","output")],edges});
    return [
      {name:"Steam wishlist watch",graph:build([n("steam","wishlists"),n("window","release_filter",{state:"upcoming"}),n("take","limit",{count:100})],[["steam","window"],["window","take"],["take","result"]])},
      {name:"Recent mobile growth",graph:build([n("growth","growth"),n("window","release_filter",{days:90}),n("take","limit",{count:100})],[["growth","window"],["window","take"],["take","result"]])},
      {name:"Steam + mobile discovery",graph:build([n("steam","releases"),n("mobile","installs"),n("steam_window","release_filter",{days:180}),n("mobile_window","release_filter",{days:30}),n("steam_take","limit",{count:100}),n("mobile_take","limit",{count:100})],[["steam","steam_window"],["steam_window","steam_take"],["steam_take","result"],["mobile","mobile_window"],["mobile_window","mobile_take"],["mobile_take","result"]])},
      {name:"Highly rated recent games",graph:build([n("rated","most_rated"),n("quality","reviews",{rating:4,reviews:100}),n("window","release_filter",{days:90}),n("take","limit",{count:100})],[["rated","quality"],["quality","window"],["window","take"],["take","result"]])}
    ];
  }
  return { clone, defaults, options, validate, connect, remove, newId, arrange, paste, templates };
});
