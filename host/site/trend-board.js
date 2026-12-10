/* Canvas editor only. Analysis semantics live in trend-graph.js and the server pipeline. */
window.createTrendBoard = function ({ schema, apply, closed }) {
  const G = window.TrendGraph,
    NS = "http://www.w3.org/2000/svg";
  const paths = {
    heart: "M20 5c-2-2-5-1-8 2C9 4 6 3 4 5c-5 5 3 11 8 15 5-4 13-10 8-15Z",
    chart: "M4 20V12M10 20V8M16 20V4M22 20H2",
    rocket: "m8 16-4 4m4-9 5-5 7-2-2 7-5 5-5-5Zm0 0H4l-2 5h6m5 0v6l5-2v-5",
    download: "M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5",
    trend: "m3 17 6-6 4 3 8-10m-6 0h6v6",
    calendar: "M4 5h16v16H4Zm0 5h16M8 2v6m8-6v6",
    clock: "M12 3a9 9 0 1 0 .01 0M12 7v6l4 2",
    tag: "m3 3 8 0 10 10-8 8L3 11Zm4 4h.01",
    star: "m12 2 3 6 7 1-5 5 1 7-6-3-6 3 1-7-5-5 7-1Z",
    layers: "m12 3 10 5-10 5L2 8Zm-10 9 10 5 10-5M2 16l10 5 10-5",
    search: "M16 16l6 6M10 3a7 7 0 1 0 .01 0",
    spark: "m12 2 3 7 7 3-7 3-3 7-3-7-7-3 7-3Z",
  };
  const icon = (name) => {
    const s = document.createElementNS(NS, "svg");
    s.setAttribute("viewBox", "0 0 24 24");
    s.setAttribute("aria-hidden", "true");
    const p = document.createElementNS(NS, "path");
    p.setAttribute("d", paths[name] || paths.spark);
    s.append(p);
    return s;
  };
  const el = (tag, cls, text) => {
    const e = document.createElement(tag);
    e.className = cls || "";
    if (text !== undefined) e.textContent = text;
    return e;
  };
  const button = (text, cls, fn) => {
    const b = el("button", cls, text);
    b.type = "button";
    b.onclick = fn;
    return b;
  };
  const dialog = el("dialog", "tg-dialog");
  dialog.setAttribute("aria-labelledby", "tg-title");
  dialog.tabIndex = -1;
  dialog.innerHTML = `<header class="tg-head"><meta charset="utf-8"><div class="tg-brand">✦</div><div><span class="tg-eyebrow">TRENDS STUDIO</span><h2 id="tg-title">Build your discovery flow</h2></div><span class="tg-saved">Local workspace</span><button class="tg-close" type="button" aria-label="Close trend board"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.7" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></header>
 <div class="tg-work"><aside class="tg-library"><div class="tg-library-title"><strong>Building blocks</strong><small>Drag a block or click to add</small></div><div class="tg-palette"></div><div class="tg-library-help"><b>Make it your own</b><p>Drop onto Trend results to connect. Drop on empty space to place freely.</p><p>Connect the right dot to another block’s left dot to move its wire. Click a wire to remove it. Drag empty space to pan.</p></div></aside>
 <section class="tg-editor" aria-label="Analysis canvas"><div class="tg-toolbar"><span class="tg-flow-label">YOUR FLOW <b></b></span><div><button data-tool="select" title="Box select (Shift + drag). Shift-click adds blocks." aria-label="Box selection mode" aria-pressed="false">▧</button><button data-tool="arrange" title="Auto-arrange blocks" aria-label="Auto-arrange blocks">⇥</button><button data-tool="undo" title="Undo edit" aria-label="Undo edit">↶</button><button data-tool="redo" title="Redo edit" aria-label="Redo edit">↷</button><i></i><button data-tool="out" aria-label="Zoom out">−</button><span class="tg-zoom">100%</span><button data-tool="in" aria-label="Zoom in">+</button><button data-tool="fit" aria-label="Fit board">⊡</button></div></div>
 <div class="tg-viewport" tabindex="0" aria-label="Flow canvas. Drag empty space to pan. Use plus and minus controls to zoom."><div class="tg-world"><div class="tg-groups"></div><svg class="tg-wires"></svg><div class="tg-nodes"></div><svg class="tg-wires tg-wires-front" aria-hidden="true"></svg></div><div class="tg-empty-hint">Drop blocks anywhere • Connect to build a pipeline</div></div><div class="tg-canvas-status" role="status"></div></section></div>
 <footer class="tg-foot"><div class="tg-plan-summary"></div><button type="button" class="tg-flows-toggle" aria-expanded="false">Flows ▴</button><button class="tg-reset">Reset defaults</button><button class="tg-run">Start analysis <span aria-hidden="true">→</span></button></footer>`;
  document.body.append(dialog);
  const $ = (s) => dialog.querySelector(s),
    viewport = $(".tg-viewport"),
    world = $(".tg-world"),
    layer = $(".tg-nodes"),
    svg = $(".tg-wires"),
    frontSvg = $(".tg-wires-front");
  let catalogChoices = null, choicesLoading = false;
  let graph,
    selected = null,
    selection = new Set(),
    boxMode = false,
    groupMode = false,
    clipboard = null,
    flowName = "Untitled flow",
    frontNode = null,
    edgeSelected = null,
    port = null,
    view = { x: 40, y: 30, k: 1 },
    undo = [],
    redo = [],
    drag = null,
    paletteDrag = null,
    origin = null;
  const status = (text) => {
    $(".tg-canvas-status").textContent = text;
    // Announce routine actions quietly; keep validation failures visible in the footer.
    if (/invalid|cannot|needs|choose|add at least|loop|no connection|up to|supports/i.test(text)) $(".tg-plan-summary").textContent = text;
  };
  function history() {
    undo.push(G.clone(graph));
    if (undo.length > 40) undo.shift();
    redo = [];
  }
  function updateSummary() {
    try {
      const v = G.validate(graph, schema),
        connected = v.ordered.length - 1;
      $(".tg-plan-summary").textContent =
        connected +
        " connected block" +
        (connected === 1 ? "" : "s") +
        (v.unused ? " · " + v.unused + " parked on canvas" : "") +
        " · Saved games stay untouched";
      $(".tg-run").disabled = !connected;
      $(".tg-flow-label b").textContent = connected + " steps";
    } catch (e) {
      $(".tg-plan-summary").textContent = e.message;
      $(".tg-run").disabled = true;
    }
    $("[data-tool=undo]").disabled = !undo.length;
    $("[data-tool=redo]").disabled = !redo.length;
    selection = new Set([...selection].filter(id => graph.nodes.some(n=>n.id===id)));
    if(selection.size>1) $(".tg-flow-label b").textContent = selection.size + " selected";
  }
  function transform() {
    world.style.transform = `translate(${view.x}px,${view.y}px) scale(${view.k})`;
    viewport.style.backgroundPosition = `${view.x}px ${view.y}px`;
    viewport.style.backgroundSize = `${22 * view.k}px ${22 * view.k}px`;
    $(".tg-zoom").textContent = Math.round(view.k * 100) + "%";
  }
  function point(e) {
    const r = viewport.getBoundingClientRect();
    return {
      x: (e.clientX - r.left - view.x) / view.k,
      y: (e.clientY - r.top - view.y) / view.k,
    };
  }
  function curve(a, b) {
    const bend = Math.max(60, Math.abs(b.x - a.x) * 0.45);
    return `M${a.x},${a.y} C${a.x + bend},${a.y} ${b.x - bend},${b.y} ${b.x},${b.y}`;
  }
  function bringToFront(id) {
    frontNode = id;
    for (const block of layer.children) block.style.zIndex = block.dataset.node === id ? "10" : block.dataset.node === selected ? "5" : "1";
    drawEdges();
  }
  function drawEdges() {
    positionGroups();
    svg.replaceChildren();
    frontSvg.replaceChildren();
    for (const [a, b] of graph.edges) {
      const from = graph.nodes.find((n) => n.id === a),
        to = graph.nodes.find((n) => n.id === b);
      if (!from || !to) continue;
      const path = document.createElementNS(NS, "path");
      path.setAttribute(
        "d",
        curve({ x: from.x + 226, y: from.y + 45 }, { x: to.x, y: to.y + 45 + (to.type === "merge" ? 24 * graph.edges.filter(e=>e[1]===b).findIndex(e=>e[0]===a) : 0) }),
      );
      path.style.stroke = schema.nodes[from.type].color;
      path.classList.toggle("selected", edgeSelected === a + ">" + b);
      const wireLayer = a === frontNode || b === frontNode ? frontSvg : svg;
      wireLayer.append(path);
      const hit = path.cloneNode();
      hit.classList.add("tg-wire-hit");
      hit.setAttribute("tabindex", "0");
      hit.setAttribute("role", "button");
      hit.setAttribute(
        "aria-label",
        "Remove connection from " +
          schema.nodes[from.type].label +
          " to " +
          schema.nodes[to.type].label,
      );
      const remove = () => disconnect(a, b);
      hit.onclick = remove;
      hit.onkeydown = (e) => {
        if (e.key === "Enter" || e.key === "Delete") remove();
      };
      wireLayer.append(hit);
    }
    if (port) {
      const n = graph.nodes.find((n) => n.id === port);
      if (n && drag?.kind === "wire") {
        const p = document.createElementNS(NS, "path");
        p.classList.add("tg-wire-draft");
        p.setAttribute("d", curve({ x: n.x + 226, y: n.y + 45 }, drag.point));
        frontSvg.append(p);
      }
    }
  }
  function disconnect(from, to) {
    history();
    graph.edges = graph.edges.filter(e => !(e[0] === from && e[1] === to));
    port = null;
    render();
    status("Connection removed. Undo restores it.");
  }
  function connect(from, to, replaceParent) {
    try {
      const base=G.clone(graph);
      if(replaceParent && replaceParent!==from)base.edges=base.edges.filter(e=>!(e[0]===replaceParent&&e[1]===to));
      const next = G.connect(base, from, to, schema);
      history();
      graph = next;
      port = null;
      render();
      status("Connected. This output now points only to the selected block. Undo restores the previous connection.");
    } catch (e) {
      status(e.message);
    }
  }
  function autoPosition() {
    const out = graph.nodes.find((n) => n.type === "output");
    const i = graph.edges.filter((e) => e[1] === out.id).length;
    return {
      x: out.x - 340,
      y: out.y + (i % 2 ? 1 : -1) * Math.ceil(i / 2) * 150,
    };
  }
  function add(type, p, auto) {
    if (graph.nodes.length >= 24 || type === "output") {
      status("This board supports up to 24 blocks and one result block.");
      return;
    }
    history();
    const n = {
      id: G.newId(graph, type),
      type,
      ...(p || autoPosition()),
      options: G.options(type),
    };
    graph.nodes.push(n);
    if (auto) {
      const out = graph.nodes.find((n) => n.type === "output");
      if (schema.nodes[type].kind === "source")
        graph.edges.push([n.id, out.id]);
      else {
        const parents = graph.edges.filter((e) => e[1] === out.id);
        if (parents.length) {
          n.x = out.x;
          n.y = out.y;
          out.x += 320;
          graph.edges = graph.edges.filter((e) => e[1] !== out.id);
          for (const edge of parents) graph.edges.push([edge[0], n.id]);
          graph.edges.push([n.id, out.id]);
        }
      }
    }
    selected = null;
    render();
    if (auto) fit();
    status(
      auto && graph.edges.some((e) => e[0] === n.id)
        ? "Added and connected to Trend results."
        : "Block placed. Connect its ports to include it in the analysis.",
    );
  }
  function caption(n) {
    const o = n.options;
    if (n.type === "release_filter") return o.state + (["recent", "next"].includes(o.state) ? " · " + o.days + " days" : "");
    if (n.type === "limit") return "First " + o.count + " games";
    if (n.type === "reviews") return "≥ " + o.rating + " stars · ≥ " + o.reviews + " reviews";
    if (n.type === "category") return o.value || "Choose category / tag";
    if (n.type === "keywords") return (o.terms || []).filter(Boolean).join(o.match === "all" ? " + " : " or ") || "Add keywords";
    if (n.type === "merge") return "Combine branches · Remove duplicates";
    if (n.type === "output") return (o.mode === "priority" ? "Branch priority" : "Balanced branches") + " · Niche groups";
    if (n.type === "sort") return schema.catalogOrders.find(x => x[0] === o.order)?.[1] || "Choose ordering";
    if (n.type === "date_range") return (o.from || "Any start") + " → " + (o.to || "Any end");
    if (n.type === "country") return o.countries || "All saved rating countries";
    if (n.type === "engine") return o.engine || "Choose Steam engine";
    if (n.type === "availability") return o.availability === "all" ? "Live + removed" : o.availability;
    if (n.type === "platform") return o.platform === "windows" ? "Steam" : o.platform === "mobile" ? "Google Play" : "All platforms";
    if (n.type === "catalog_category") return o.category || "All categories";
    if (n.type === "catalog") return [o.platform === "windows" ? "Steam" : o.platform, o.q, o.from && "From " + o.from].filter(Boolean).join(" · ");
    const sourceDetails = {wishlists:"Steam · Wishlist position",sales:"Steam · Top sellers",releases:"Steam · Popular releases",installs:"Google Play · Lifetime installs",growth:"Google Play · Growth / 30 days",newest:"All platforms · Newest releases",most_rated:"All platforms · Review count"};
    return sourceDetails[n.type] || "Configure this block";
  }
  function settings(n) {
    const box = el("div", "tg-settings");
    box.append(el("p", "", schema.nodes[n.type].description));
    const set = (key, value) => {
      history();
      n.options[key] = value;
      render();
      reveal();
    };
    function select(label, key, choices, value) {
      const l = el("label", "", label),
        s = el("select");
      for (const [val, txt] of choices) s.add(new Option(txt, val));
      s.value = n.options[key] ?? value;
      s.onchange = () => set(key, s.value);
      l.append(s);
      box.append(l);
    }
    function number(label, key, min, max, value) {
      const l = el("label", "", label),
        input = el("input");
      input.type = "number";
      input.min = min;
      input.max = max;
      input.step = key === "rating" ? 0.1 : 1;
      input.value = n.options[key] ?? value;
      let recorded = false;
      input.oninput = () => {
        if (input.value === "" || !input.checkValidity()) return;
        if (!recorded) { history(); recorded = true; }
        n.options[key] = +input.value;
        const node = layer.querySelector('[data-node="' + n.id + '"] .tg-node-caption');
        if (node) node.textContent = caption(n);
        updateSummary();
      };
      input.onchange = () => { if (!input.checkValidity() || input.value === "") input.value = n.options[key] ?? value; };
      l.append(input);
      box.append(l);
    }
    if (
      schema.nodes[n.type].kind === "source" &&
      graph.edges.some((e) => e[1] === n.id)
    ) {
      select(
        "Use this step as",
        "order",
        [
          ["primary", "Re-rank incoming games"],
          ["secondary", "Keep previous order"],
        ],
        "primary",
      );
      box.append(
        el(
          "small",
          "",
          "Unknown measurements remain at the end. Previous ordering breaks ties. This step adds no new games.",
        ),
      );
    }
    function catalogSelect(label, key, choices, defaultValue) {
      const values = choices.slice();
      const value = n.options[key] ?? defaultValue;
      if (value && !values.some(c => c[0] === value)) values.push([value, value + " (saved value)"]);
      select(label, key, values, defaultValue);
    }
    function text(label, key, placeholder, type = "text") {
      const l = el("label", "", label), input = el("input");
      input.type = type; input.value = n.options[key] || ""; input.placeholder = placeholder || "";
      input.maxLength = 200;
      input.onchange = () => set(key, input.value.trim());
      l.append(input); box.append(l);
    }
    const all = n.type === "catalog";
    if (all || n.type === "platform") select("Platform", "platform", [["all","All platforms"],["mobile","Google Play"],["windows","Steam"]], "all");
    if (all) text("Search catalog", "q", "Title, developer or package");
    if (all || n.type === "availability") select("Availability", "availability", [["all","Live and removed"],["live","Live"],["removed","Removed"]], "all");
    if (all || n.type === "catalog_category") {
      if (catalogChoices) catalogSelect("Category / Steam tag", "category", catalogChoices.categories.map(c => [c.id,c.title]), "game");
      else box.append(el("small", "", "Loading catalog categories…"));
    }
    if (all || n.type === "country") {
      const countries = catalogChoices?.countries || [];
      const values = (n.options.countries || "").split(",").filter(Boolean);
      const checks = el("fieldset", "tg-countries");
      checks.append(el("legend", "", "Saved rating countries"));
      for (const [code,name] of [["","All countries"],["none","No saved ratings"],...countries.map(c => [c.code,c.name])]) {
        const label = el("label"), check = el("input"); check.type="checkbox"; check.checked=code ? values.includes(code) : !values.length;
        check.onchange = () => set("countries", code ? (check.checked ? [...new Set([...values,code])] : values.filter(v=>v!==code)).join(",") : "");
        label.append(check,el("span","",name));checks.append(label);
      }
      box.append(checks,el("small", "", "Matches saved ratings, not availability in a country."));
    }
    if (all || n.type === "engine") {
      if (catalogChoices) catalogSelect("Steam engine", "engine", [["","All engines"],...catalogChoices.engines.map(e=>[e,e])], "");
      else box.append(el("small", "", "Loading game engines…"));
    }
    if (all || n.type === "date_range") { text("Released from", "from", "", "date"); text("Released through", "to", "", "date"); }
    if (all || n.type === "sort") select("Order / eligible list", "order", schema.catalogOrders, "all");
    if (n.type === "release_filter") {
      select(
        "Release state",
        "state",
        [
          ["recent", "Released in the last…"],
          ["upcoming", "All upcoming"],
          ["next", "Upcoming in the next…"],
          ["released", "All dated releases"],
        ],
        "recent",
      );
      number("Days (for time windows)", "days", 1, 3650, 90);
    }
    if (n.type === "category") {
      const l = el("label", "", "Exact category or tag"),
        v = el("input");
      v.placeholder = "e.g. Puzzle or Strategy";
      v.maxLength = 100;
      v.value = n.options.value || "";
      v.onchange = () => set("value", v.value.trim());
      l.append(v);
      box.append(l);
    }
    if (n.type === "keywords") {
      select("Match", "match", [["any", "Any keyword (OR)"], ["all", "All keywords (AND)"]], "any");
      select("Look in", "field", [["title", "Game title"], ["search", "Title, developer or package"]], "title");
      const terms = n.options.terms?.length ? n.options.terms : [""];
      const list = el("div", "tg-keyword-list");
      terms.forEach((term, index) => {
        const row = el("div", "tg-keyword-row"), input = el("input");
        input.type = "text"; input.maxLength = 100;
        input.placeholder = "Keyword or phrase"; input.value = term;
        input.setAttribute("aria-label", "Keyword " + (index + 1));
        let recorded = false;
        input.oninput = () => {
          if (!recorded) { history(); recorded = true; }
          const next = [...terms]; next[index] = input.value;
          terms[index] = input.value; n.options.terms = next;
          updateSummary();
        };
        const remove = button("−", "tg-keyword-remove", () => {
          set("terms", terms.filter((_, i) => i !== index));
        });
        remove.setAttribute("aria-label", "Remove keyword " + (index + 1));
        remove.disabled = terms.length === 1;
        row.append(input, remove); list.append(row);
      });
      const add = button("+ Add keyword", "tg-keyword-add", () => {
        set("terms", [...terms, ""]);
        layer.querySelector('[data-node="' + n.id + '"] .tg-keyword-row:last-child input')?.focus();
      });
      add.disabled = terms.length >= 20;
      box.append(list, add, el("small", "", "Up to 20 terms. Phrases match together; % and _ are literal text. Blank rows are ignored."));
    }
    if (n.type === "reviews") {
      number("Minimum rating / 5", "rating", 0, 5, 4);
      number("Minimum reviews", "reviews", 0, 1000000000, 100);
    }
    if (n.type === "limit") number("Games to keep", "count", 1, 10000000, 100);
    if (["output","merge"].includes(n.type)) {
      select(
        "Combine branches",
        "mode",
        [
          ["balanced", "Balanced branches"],
          ["priority", "Branch priority"],
        ],
        "balanced",
      );
      box.append(
        el(
          "small",
          "",
          "Results appear as niche groups. Single games remain visible. Expand a group to see more games.",
        ),
      );
      const list = el("div", "tg-branch-order");
      list.append(el("small", "", "Branch priority (top first)"));
      graph.edges
        .filter((e) => e[1] === n.id)
        .forEach((edge, i, edges) => {
          const row = el("div");
          row.append(
            el(
              "span",
              "",
              schema.nodes[graph.nodes.find((x) => x.id === edge[0]).type]
                .label,
            ),
          );
          const up = button("↑", "", () => {
            history();
            const a = graph.edges.indexOf(edge),
              b = graph.edges.indexOf(edges[i - 1]);
            [graph.edges[a], graph.edges[b]] = [graph.edges[b], graph.edges[a]];
            render();
          });
          up.disabled = i === 0;
          up.setAttribute("aria-label", "Move " + edge[0] + " earlier");
          row.append(up);
          list.append(row);
        });
      box.append(list);
    } else {
      const actions = el("div", "tg-block-actions");
      const duplicate = button("", "tg-duplicate", () => {
        if (graph.nodes.length >= 24) return status("This board supports up to 24 blocks.");
        history();
        const copy = G.clone(n); copy.id = G.newId(graph, n.type); copy.x += 45; copy.y += 125;
        graph.nodes.push(copy); selected = copy.id; render(); reveal();
        status("Independent copy added. Connect it to the branch you want.");
      });
      const remove = button("", "tg-remove", () => {
          history();
          graph = G.remove(graph, n.id);
          selected = null;
          port = null;
          render();
          status("Block removed. Other copies keep their settings.");
        });
      for (const [control, label, path] of [
        [duplicate, "Duplicate block", "M8 8h12v12H8ZM4 16V4h12"],
        [remove, "Remove block", "M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7"],
      ]) {
        control.title = label; control.setAttribute("aria-label", label);
        const symbol = icon("layers"); symbol.querySelector("path").setAttribute("d", path);
        control.append(symbol); actions.append(control);
      }
      box.append(actions);
    }
    return box;
  }
  function reveal() {
    if (!selected) return;
    const b = layer.querySelector('[data-node="' + selected + '"]');
    if (!b) return;
    const r = b.getBoundingClientRect(),
      v = viewport.getBoundingClientRect();
    if (r.bottom > v.bottom - 20) view.y -= r.bottom - v.bottom + 20;
    if (r.top < v.top + 20) view.y += v.top + 20 - r.top;
    if (r.right > v.right - 20) view.x -= r.right - v.right + 20;
    if (r.left < v.left + 20) view.x += v.left + 20 - r.left;
    transform();
  }
  function positionGroups() {
    for(const frame of $(".tg-groups").children) {
      const group=(graph.groups||[]).find(g=>g.id===frame.dataset.group);
      if(!group)continue;
      const nodes=graph.nodes.filter(n=>group.members.includes(n.id));if(!nodes.length)continue;
      const x=Math.min(...nodes.map(n=>n.x))-18,y=Math.min(...nodes.map(n=>n.y))-52;
      const right=Math.max(...nodes.map(n=>n.x+226))+18;
      const bottom=Math.max(...nodes.map(n=>n.y+(layer.querySelector('[data-node="'+n.id+'"]')?.offsetHeight||94)))+18;
      Object.assign(frame.style,{left:x+"px",top:y+"px",width:(right-x)+"px",height:(bottom-y)+"px"});
    }
  }
  function renderGroups() {
    const frames=$(".tg-groups");frames.replaceChildren();
    for(const group of graph.groups||[]) {
      const frame=el("section","tg-group");frame.dataset.group=group.id;frame.style.setProperty("--group-color",group.color);
      const header=el("div","tg-group-head");
      const handle=button("⠿","tg-group-drag",()=>{});handle.title="Drag group";handle.setAttribute("aria-label","Move group "+group.name);
      const name=el("input");name.value=group.name;name.maxLength=80;name.readOnly=true;name.setAttribute("aria-label","Group name");
      name.onchange=()=>{history();group.name=name.value.trim()||"Group";name.value=group.name;updateSummary()};
      name.onblur=()=>{name.readOnly=true};
      name.onkeydown=e=>{if(e.key==="Enter"){e.preventDefault();name.blur()}else if(e.key==="Escape"){e.preventDefault();e.stopPropagation();name.value=group.name;name.blur()}};
      header.onpointerdown=e=>{
        if(e.button!==0 || e.target.closest('input[type=color]') || (e.target.closest('button') && !e.target.closest('.tg-group-drag')) || (e.target===name && !name.readOnly))return;
        e.preventDefault();e.stopPropagation();origin={x:e.clientX,y:e.clientY,moved:false};
        drag={kind:"group",before:G.clone(graph),group:new Set(group.members),start:point(e),editName:e.target===name?name:null};
        header.setPointerCapture(e.pointerId);
      };
      const color=el("input");color.type="color";color.value=group.color;color.title="Group color";color.setAttribute("aria-label","Group color");color.onchange=()=>{history();group.color=color.value;frame.style.setProperty("--group-color",group.color);updateSummary()};
      const ungroup=button("×","",()=>{history();graph.groups=graph.groups.filter(g=>g.id!==group.id);render()});ungroup.title="Remove frame, keep blocks";ungroup.setAttribute("aria-label","Ungroup "+group.name);
      header.append(handle,name,color,ungroup);frame.append(header);frames.append(frame);
    }
    positionGroups();
  }
  function groupSelection() {
    const members=[...selection].filter(id=>graph.nodes.some(n=>n.id===id));
    if(!members.length)return status("Choose blocks first: Shift-click or box-select, then Group selection.");
    history();const groups=(graph.groups||[]).map(g=>({...g,members:g.members.filter(id=>!members.includes(id))})).filter(g=>g.members.length);
    let i=1;while(groups.some(g=>g.id==="group_"+i))i++;
    graph.groups=[...groups,{id:"group_"+i,name:"Group "+i,color:"#83b4ff",members}];selected=null;render();
  }
  function render() {
    layer.replaceChildren();
    $(".tg-palette").replaceChildren();
    for (const group of [
      ...new Set(
        Object.values(schema.nodes)
          .filter((s) => s.kind !== "output")
          .map((s) => s.group),
      ),
    ]) {
      const types = Object.entries(schema.nodes).filter(
        ([type, s]) =>
          s.group === group && s.kind !== "output",
      );
      if (!types.length) continue;
      const section = el("section", "tg-palette-section");
      section.append(el("h3", "", group));
      const grid = el("div", "tg-palette-grid");
      for (const [type, s] of types) {
        const b = button("", "tg-tool", () => {
          if (!origin?.moved) add(type, null, true);
        });
        b.style.setProperty("--node-color", s.color);
        b.append(icon(s.icon), el("span", "", s.label));
        b.title = s.description;
        b.dataset.type = type;
        b.onpointerdown = (e) => {
          if (e.button !== 0) return;
          e.preventDefault();
          origin = { x: e.clientX, y: e.clientY, moved: false };
          drag = { kind: "palette", type, ghost: null };
          b.setPointerCapture(e.pointerId);
        };
        grid.append(b);
      }
      section.append(grid);
      $(".tg-palette").append(section);
    }
    if (!$(".tg-palette").children.length)
      $(".tg-palette").append(
        el("p", "tg-empty-library", "No matching blocks. Try another search."),
      );
    for (const n of graph.nodes) {
      const s = schema.nodes[n.type],
        block = el(
          "section",
          "tg-node" +
            (n.type === "output" ? " tg-output" : "") +
            (selected === n.id || selection.has(n.id) ? " tg-selected" : ""),
        );
      block.dataset.node = n.id;
      block.style.zIndex = n.id === frontNode ? "10" : n.id === selected ? "5" : "1";
      block.style.left = n.x + "px";
      block.style.top = n.y + "px";
      block.style.setProperty("--node-color", s.color);
      const head = button("", "tg-node-head", (e) => {
        if (origin && origin.moved) return;
        bringToFront(n.id);
        if (e.shiftKey) { selection.has(n.id) ? selection.delete(n.id) : selection.add(n.id); selected=null; }
        else { selection=new Set([n.id]); selected = selected === n.id ? null : n.id; }
        render();
        reveal();
      });
      head.append(
        icon(s.icon),
        el("span", "", s.label),
        el(
          "small",
          "",
          n.type === "merge" ? "MERGE" : s.kind === "output"
            ? "RESULT"
            : s.kind === "filter"
              ? "FILTER"
              : graph.edges.some((e) => e[1] === n.id)
                ? "RANK"
                : "SOURCE",
        ),
      );
      head.setAttribute("aria-expanded", String(selected === n.id));
      head.onpointerdown = (e) => {
        if (e.button !== 0) return;
          e.preventDefault();
        bringToFront(n.id);
        if (!e.shiftKey && !selection.has(n.id)) selection=new Set([n.id]);
        const p = point(e);
        origin = { x: e.clientX, y: e.clientY, moved: false };
        drag = {
          kind: "node",
          id: n.id,
          dx: p.x - n.x,
          dy: p.y - n.y,
          before: G.clone(graph),
          group: new Set(selection.has(n.id) ? selection : [n.id]),
          start: p,
        };
        head.setPointerCapture(e.pointerId);
      };
      block.append(
        head,
        el(
          "div",
          "tg-node-caption",
          caption(n),
        ),
      );
      // Legacy ranking flows retain their existing pins; newly added sources are output-only.
      if (s.acceptsInput !== false || graph.edges.some(e => e[1] === n.id)) {
        const parents=graph.edges.filter(e=>e[1]===n.id).map(e=>e[0]);
        const count=n.type==="merge" ? Math.min(24,Math.max(2,parents.length+1)) : 1;
        if(n.type==="merge") {
          block.classList.add("tg-merge");
          block.querySelector(".tg-node-caption").style.paddingTop=(32+24*(count-1))+"px";
          block.querySelector(".tg-node-caption").style.maxHeight="none";
        }
        for(let index=0;index<count;index++) {
          const parent=n.type==="merge" ? parents[index] : null;
          const input = button("", "tg-port tg-in", () => {
            if (port) connect(port,n.id,parent);
            else status("Choose another block’s output dot first.");
          });
          input.title = "Input "+(index+1)+": "+s.label;
          input.setAttribute("aria-label","Connect to "+s.label+(n.type==="merge" ? " input "+(index+1) : ""));
          input.dataset.input=n.id;if(parent)input.dataset.parent=parent;
          input.classList.toggle("tg-connected",n.type==="merge" ? !!parent : parents.length>0);
          const label=el("span","tg-pin-label tg-pin-label-in",n.type==="merge" ? "Input "+(index+1) : n.type==="output" ? "Branches" : "Input");
          if(n.type==="merge"){input.style.top=(37+24*index)+"px";label.style.top=(40+24*index)+"px";}
          block.append(input,label);
        }
      }
      if (n.type !== "output") block.append(el("span","tg-pin-label tg-pin-label-out","Games"));
      if (n.type !== "output") {
        const out = button("", "tg-port tg-out", () => {
          if (origin?.moved) return;
          port = n.id;
          status("Now click an input dot to connect " + s.label + ".");
        });
        out.title = "Output: " + s.label;
        out.setAttribute("aria-label", "Connect from " + s.label);
        out.onpointerdown = (e) => {
          e.stopPropagation();
          e.preventDefault();
          port = n.id;
          origin = { x: e.clientX, y: e.clientY, moved: false };
          drag = { kind: "wire", point: point(e) };
          out.setPointerCapture(e.pointerId);
        };
        out.classList.toggle("tg-connected", graph.edges.some(e=>e[0]===n.id));
        block.append(out);
      }
      
      if (selected === n.id) block.append(settings(n));
      layer.append(block);
    }
    renderGroups();
    $(".tg-empty-hint").hidden = graph.nodes.length > 1;
    document.dispatchEvent(new Event("catalog-select-sync"));
    drawEdges();
    updateSummary();
    transform();
  }
  viewport.addEventListener("pointerdown", (e) => {
    if (e.button !== 0 || e.target.closest("button,input,select,.tg-node,path"))
      return;
    e.preventDefault();
    origin = null;
    port = null;
    if (e.shiftKey || boxMode || groupMode) {
      drag={kind:"select",start:point(e),base:e.shiftKey?new Set(selection):new Set(),makeGroup:groupMode};
      selected=null;
      const rect=el("div","tg-selection-box");world.append(rect);drag.rect=rect;
    } else {
      selection.clear();selected=null;render();
      drag = { kind: "pan", x: e.clientX, y: e.clientY, view: { ...view } };
    }
    viewport.setPointerCapture(e.pointerId);
  });
  dialog.addEventListener("pointermove", (e) => {
    if (!drag) return;
    if (origin && Math.hypot(e.clientX - origin.x, e.clientY - origin.y) > 4)
      origin.moved = true;
    if (drag.kind === "palette" && origin?.moved) {
      if (!drag.ghost) {
        drag.ghost = el("div", "tg-drag-ghost", schema.nodes[drag.type].label);
        drag.ghost.style.setProperty(
          "--node-color",
          schema.nodes[drag.type].color,
        );
        dialog.append(drag.ghost);
      }
      const r = dialog.getBoundingClientRect();
      drag.ghost.style.left = e.clientX - r.left + 16 + "px";
      drag.ghost.style.top = e.clientY - r.top + 12 + "px";
      viewport.classList.toggle(
        "tg-drop",
        !!document
          .elementFromPoint(e.clientX, e.clientY)
          ?.closest(".tg-viewport"),
      );
    }
    if (drag.kind === "pan") {
      view.x = drag.view.x + e.clientX - drag.x;
      view.y = drag.view.y + e.clientY - drag.y;
      transform();
    }
    if (drag.kind === "node" || (drag.kind === "group" && origin?.moved)) {
      const p = point(e);
      for(const n of graph.nodes) if(drag.group.has(n.id)) {
        const before=drag.before.nodes.find(x=>x.id===n.id);
        n.x=Math.round(before.x+p.x-drag.start.x);n.y=Math.round(before.y+p.y-drag.start.y);
        const b=layer.querySelector('[data-node="'+n.id+'"]');b.style.left=n.x+"px";b.style.top=n.y+"px";
        b.classList.add("tg-selected");
      }
      drawEdges();
    }
    if (drag.kind === "select") {
      const p=point(e),x=Math.min(p.x,drag.start.x),y=Math.min(p.y,drag.start.y),w=Math.abs(p.x-drag.start.x),h=Math.abs(p.y-drag.start.y);
      Object.assign(drag.rect.style,{left:x+"px",top:y+"px",width:w+"px",height:h+"px"});
      selection=new Set(drag.base);
      for(const n of graph.nodes) if(n.x<x+w&&n.x+226>x&&n.y<y+h&&n.y+94>y)selection.add(n.id);
      for(const b of layer.children)b.classList.toggle("tg-selected",selection.has(b.dataset.node));
      updateSummary();
    }
    if (drag.kind === "wire") {
      drag.point = point(e);
      drawEdges();
    }
  });
  dialog.addEventListener("pointerup", (e) => {
    const completedDrag = drag;
    if (drag?.kind === "palette") {
      drag.ghost?.remove();
      viewport.classList.remove("tg-drop");
      if (origin?.moved) {
        const r = viewport.getBoundingClientRect();
        if (
          e.clientX >= r.left &&
          e.clientX <= r.right &&
          e.clientY >= r.top &&
          e.clientY <= r.bottom
        ) {
          const p = point(e),
            out = graph.nodes.find((n) => n.type === "output");
          const over =
            p.x >= out.x &&
            p.x <= out.x + 226 &&
            p.y >= out.y &&
            p.y <= out.y + 110;
          add(drag.type, over ? null : { x: p.x - 113, y: p.y - 45 }, over);
        }
      }
    }
    if (drag?.kind === "group" && !origin?.moved && drag.editName) { drag.editName.readOnly=false;drag.editName.focus();drag.editName.select(); }
    if (drag?.kind === "group" && origin?.moved) { undo.push(drag.before); if(undo.length>40)undo.shift(); redo=[]; updateSummary(); }
    if (drag?.kind === "node" && origin?.moved) {
      undo.push(drag.before);
      if (undo.length > 40) undo.shift();
      redo = [];
      const n = graph.nodes.find((n) => n.id === drag.id),
        out = graph.nodes.find((n) => n.type === "output"),
        p = point(e);
      if (
        drag.group.size === 1 && n !== out &&
        p.x >= out.x &&
        p.x <= out.x + 226 &&
        p.y >= out.y &&
        p.y <= out.y + 110
      ) {
        try {
          const next = G.connect(graph, n.id, out.id, schema),
            pos = autoPosition();
          graph = next;
          Object.assign(
            graph.nodes.find((x) => x.id === n.id),
            pos,
          );
          render();
          fit();
          status("Block connected to Trend results.");
        } catch (error) {
          status(error.message);
        }
      }
      updateSummary();
    }
    if (drag?.kind === "wire" && origin?.moved) {
      const target = document
        .elementFromPoint(e.clientX, e.clientY)
        ?.closest("[data-input]");
      if (target) connect(port, target.dataset.input, target.dataset.parent);
      else {
        port = null;
        status("No connection made. Drop on an input dot.");
      }
    }
    if(drag?.kind === "select") { drag.rect.remove(); if(drag.makeGroup && selection.size){groupMode=false;groupTool.setAttribute("aria-pressed","false");viewport.classList.toggle("tg-select-mode",boxMode);groupSelection();} else render(); }
    drag = null;
    if (completedDrag) drawEdges();
  });
  dialog.addEventListener("pointercancel", () => {
    drag?.ghost?.remove();
    drag?.rect?.remove();
    if (drag?.kind === "node" || drag?.kind === "group") graph = drag.before;
    drag = null;
    port = null;
    viewport.classList.remove("tg-drop");
    render();
  });
  viewport.ondragover = (e) => {
    if (!paletteDrag) return;
    e.preventDefault();
    viewport.classList.add("tg-drop");
  };
  viewport.ondrop = (e) => {
    if (!paletteDrag) return;
    e.preventDefault();
    const out = e.target.closest(".tg-output"),
      p = point(e);
    add(
      paletteDrag,
      out ? autoPosition() : { x: p.x - 113, y: p.y - 45 },
      !!out,
    );
    paletteDrag = null;
    viewport.classList.remove("tg-drop");
  };
  $(".tg-library").ondragover = (e) => {
    if (paletteDrag) e.preventDefault();
  };
  function copySelection() {
    const ids = selection.size ? selection : new Set(selected ? [selected] : []);
    clipboard=G.clone({nodes:graph.nodes.filter(n=>ids.has(n.id)&&n.type!=="output"),edges:graph.edges.filter(([a,b])=>ids.has(a)&&ids.has(b))});
    return clipboard.nodes.length;
  }
  function pasteSelection() {
    if(!clipboard?.nodes.length)return;
    try { const next=G.paste(graph,clipboard,schema);history();graph=next.graph;selection=new Set(next.ids);selected=null;render();fit(true); }
    catch(error){status(error.message)}
  }
  function deleteSelection() {
    const ids=new Set([...selection,selected].filter(Boolean));
    const remove=graph.nodes.filter(n=>ids.has(n.id)&&n.type!=="output");if(!remove.length)return;
    history();for(const n of remove)graph=G.remove(graph,n.id);selected=null;selection.clear();port=null;render();
  }
  function clearCanvas() {
    if(graph.nodes.length===1&&!graph.edges.length&&!(graph.groups||[]).length)return;
    history();graph={...graph,nodes:graph.nodes.filter(n=>n.type==="output"),edges:[],groups:[]};
    selected=null;selection.clear();port=null;frontNode=null;render();fit();
    status("Canvas cleared. Undo restores your blocks.");
  }
  function arrange() { history();selected=null;graph=G.arrange(graph,schema);render();fit(); }
  $("[data-tool=arrange]").onclick=arrange;
  $("[data-tool=select]").onclick=()=>{groupMode=false;groupTool.setAttribute("aria-pressed","false");boxMode=!boxMode;$("[data-tool=select]").setAttribute("aria-pressed",String(boxMode));viewport.classList.toggle("tg-select-mode",boxMode)};
  const sceneTools=el("div","tg-scene-tools");sceneTools.setAttribute("role","toolbar");sceneTools.setAttribute("aria-label","Canvas editing tools");$(".tg-editor").append(sceneTools);
  sceneTools.append($("[data-tool=select]"),$("[data-tool=arrange]"),el("i"));
  function sceneButton(label,path,fn){const b=button("","",fn);b.title=label;b.setAttribute("aria-label",label);const svg=icon("layers");svg.querySelector("path").setAttribute("d",path);b.append(svg);sceneTools.append(b);return b}
  sceneButton("Duplicate selection (Ctrl/⌘ D)","M8 8h12v12H8ZM4 16V4h12",()=>{if(copySelection())pasteSelection()});
  sceneButton("Delete selection (Delete)","M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7",deleteSelection);
  const groupTool=sceneButton("Draw group — drag around blocks","M4 8V4h7l2 3h7v13H4Z",()=>{
    groupMode=!groupMode;boxMode=false;$("[data-tool=select]").setAttribute("aria-pressed","false");
    groupTool.setAttribute("aria-pressed",String(groupMode));viewport.classList.toggle("tg-select-mode",groupMode);
    status(groupMode ? "Drag a rectangle around blocks to create a named group." : "Drag empty space to pan.");
  });groupTool.setAttribute("aria-pressed","false");
  sceneTools.append(el("i"));
  sceneButton("Frame selection (F)","M8 3H3v5m13-5h5v5M3 16v5h5m8 0h5v-5M8 8h8v8H8Z",()=>fit(true));
  sceneTools.append(el("i"));
  sceneButton("Clear canvas (keep results block) — Undo available","M3 7h18M6 7l1 14h10l1-14M9 3h6l1 4M10 11v6m4-6v6M3 3l18 18",clearCanvas);
  const flows=el("section","tg-flows-menu");flows.hidden=true;flows.setAttribute("aria-label","Saved flows and templates");dialog.append(flows);
  const importFile=el("input");importFile.type="file";importFile.accept=".json,application/json";importFile.hidden=true;dialog.append(importFile);
  function readFlows(){try{const value=JSON.parse(localStorage.getItem("trend-library-v1")||"[]");return Array.isArray(value)?value:[]}catch{return []}}
  function notice(text){let message=flows.querySelector('.tg-flow-notice');if(!message){message=el('p','tg-flow-notice');message.setAttribute('role','status');flows.append(message)}message.textContent=text}
  function saveFlow(){
    try{
      G.validate(graph,schema,{allowIncomplete:true});
      const name=(flows.querySelector('input[type=text]')?.value||flowName).trim().slice(0,80)||"Untitled flow";
      const saved=readFlows(), existing=saved.findIndex(f=>f.name===name);
      const actual=name;
      if(existing<0&&saved.length>=30)throw Error("Your library has 30 flows. Export or remove an old flow first.");
      const item={name:actual,graph:G.clone(graph),savedAt:new Date().toISOString()};
      if(existing>=0)saved[existing]=item;else saved.push(item);
      localStorage.setItem("trend-library-v1",JSON.stringify(saved));flowName=actual;$(".tg-saved").textContent="Saved · "+actual;renderFlows();notice("Saved on this browser.");
    }catch(error){notice("Cannot save: "+error.message)}
  }
  function readDeletedFlows(){try{const value=JSON.parse(localStorage.getItem("trend-library-trash-v1")||"[]");return Array.isArray(value)?value:[]}catch{return []}}
  function removeSavedFlow(name){
    try{const saved=readFlows(),item=saved.find(f=>f.name===name);if(!item)return;
      localStorage.setItem("trend-library-trash-v1",JSON.stringify([...readDeletedFlows(),item].slice(-30)));
      localStorage.setItem("trend-library-v1",JSON.stringify(saved.filter(f=>f.name!==name)));
      renderFlows();notice("Saved flow removed. Use Undo delete to restore it.");
    }catch(error){notice("Cannot remove: "+error.message)}
  }
  function restoreSavedFlow(){
    try{const deleted=readDeletedFlows(),item=deleted.pop();if(!item)return;
      const saved=readFlows();if(saved.length>=30)throw Error("Your library is full.");
      let name=item.name,i=2;while(saved.some(f=>f.name===name))name=item.name+" (restored "+i+++")";
      localStorage.setItem("trend-library-v1",JSON.stringify([...saved,{...item,name}]));
      localStorage.setItem("trend-library-trash-v1",JSON.stringify(deleted));renderFlows();notice("Saved flow restored.");
    }catch(error){notice("Cannot restore: "+error.message)}
  }
  function loadGraph(value,name){
    G.validate(value,schema,{allowIncomplete:true});history();graph=G.clone(value);flowName=name||"Imported flow";selected=null;selection.clear();port=null;frontNode=null;render();fit();flows.hidden=true;$(".tg-flows-toggle").setAttribute("aria-expanded","false");
  }
  function renderFlows(){
    flows.replaceChildren();flows.append(el("strong","","Flows"));
    const name=el("input");name.type="text";name.maxLength=80;name.value=flowName;name.setAttribute("aria-label","Flow name");flows.append(name);
    const actions=el("div","tg-flow-actions");actions.append(button("Save","",()=>saveFlow()),button("Export","",()=>{
      const payload={format:"the-eye-flow",version:1,name:name.value.trim()||flowName,graph};
      const url=URL.createObjectURL(new Blob([JSON.stringify(payload,null,2)],{type:"application/json"}));const a=el("a");a.href=url;a.download=(payload.name.replace(/[^a-z0-9_-]/gi,"_")||"flow")+".json";a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
    }),button("Import","",()=>{importFile.value="";importFile.click()}));flows.append(actions);
    const templates=el("select");templates.setAttribute("aria-label","Choose template");templates.add(new Option("Choose a template…",""));G.templates().forEach((item,i)=>templates.add(new Option(item.name,String(i))));
    templates.onchange=()=>{if(templates.value!==""){const item=G.templates()[+templates.value];loadGraph(G.arrange(item.graph,schema),item.name)}};flows.append(templates,el("small","","Loading a flow or template replaces this canvas. Undo restores it."));
    const list=el("div","tg-saved-list");for(const item of readFlows()){
      const row=el("div","tg-saved-row");row.append(button(item.name,"",()=>{try{loadGraph(item.graph,item.name)}catch(error){notice("Cannot load: "+error.message)}}));
      const remove=button("","tg-delete-saved",()=>removeSavedFlow(item.name));
      remove.title="Remove saved flow";remove.setAttribute("aria-label","Remove saved flow: "+item.name);
      const symbol=icon("layers");symbol.querySelector("path").setAttribute("d","M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7");remove.append(symbol);row.append(remove);
      list.append(row);
    }flows.append(list,el("small","","Save updates this name. Use a new name for a separate flow. Saved in this browser; export for a backup."));
    if(readDeletedFlows().length)flows.append(button("Undo delete","tg-restore-saved",restoreSavedFlow));
    document.dispatchEvent(new Event("catalog-select-sync"));
  }
  function positionFlows(){const r=$(".tg-flows-toggle").getBoundingClientRect(),d=dialog.getBoundingClientRect();flows.style.top="auto";flows.style.bottom=(d.bottom-r.top+8)+"px";flows.style.right=Math.max(12,d.right-r.right)+"px";}
  $(".tg-flows-toggle").onclick=()=>{flows.hidden=!flows.hidden;$(".tg-flows-toggle").setAttribute("aria-expanded",String(!flows.hidden));if(!flows.hidden){renderFlows();positionFlows()}};
  importFile.onchange=async()=>{
    const file=importFile.files[0];if(!file)return;
    try{if(file.size>100000)throw Error("Flow file is too large");const value=JSON.parse(await file.text());if(value.format!=="the-eye-flow"||value.version!==1||typeof value.name!=="string")throw Error("Unsupported flow file");loadGraph(value.graph,value.name.slice(0,80));}
    catch(error){notice("Cannot import: "+error.message)}
  };
  dialog.addEventListener("pointerdown",e=>{if(!flows.hidden&&!e.target.closest('.tg-flows-menu,.tg-flows-toggle,.custom-select-menu')){flows.hidden=true;$(".tg-flows-toggle").setAttribute("aria-expanded","false");}});
  function zoom(factor) {
    const r = viewport.getBoundingClientRect(),
      x = r.width / 2,
      y = r.height / 2,
      k = Math.max(0.35, Math.min(1.6, view.k * factor));
    view = {
      x: x - ((x - view.x) * k) / view.k,
      y: y - ((y - view.y) * k) / view.k,
      k,
    };
    transform();
  }
  viewport.addEventListener(
    "wheel",
    (e) => {
      if (e.target.closest(".tg-settings")) return;
      e.preventDefault();
      if (e.ctrlKey || e.metaKey) zoom(e.deltaY < 0 ? 1.08 : 1 / 1.08);
      else {
        view.x -= e.deltaX;
        view.y -= e.deltaY;
        transform();
      }
    },
    { passive: false },
  );
  function fit(onlySelected = false) {
    const nodes = onlySelected && selection.size ? graph.nodes.filter(n=>selection.has(n.id)) : graph.nodes;
    const xs = nodes.map((n) => n.x),
      ys = nodes.map((n) => n.y),
      r = viewport.getBoundingClientRect(),
      minX = Math.min(...xs) - 40,
      minY = Math.min(...ys) - 40,
      w = Math.max(...xs) + 266 - minX,
      h = Math.max(...ys) + 140 - minY;
    view.k = Math.min(1, r.width / w, r.height / h);
    view.x = (r.width - w * view.k) / 2 - minX * view.k;
    view.y = (r.height - h * view.k) / 2 - minY * view.k;
    transform();
  }
  $("[data-tool=fit]").onclick = () => fit();
  $("[data-tool=in]").onclick = () => zoom(1.15);
  $("[data-tool=out]").onclick = () => zoom(1 / 1.15);
  $("[data-tool=undo]").onclick = () => {
    if (!undo.length) return;
    redo.push(G.clone(graph));
    graph = undo.pop();
    status("Undid the last edit.");
    selected = null;
    selection.clear();
    port = null;
    render();
  };
  $("[data-tool=redo]").onclick = () => {
    if (!redo.length) return;
    undo.push(G.clone(graph));
    graph = redo.pop();
    status("Redid the last edit.");
    selected = null;
    selection.clear();
    port = null;
    render();
  };
  $(".tg-reset").onclick = () => {
    history();
    graph = G.defaults();
    selected = null;
    selection.clear();
    port = null;
    render();
    fit();
    status(
      "Defaults restored: Top wishlists and Play installs.",
    );
  };
  $(".tg-close").onclick = () => dialog.close();
  let backdropPress=false;
  const outsideDialog=e=>{const r=dialog.getBoundingClientRect();return e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom};
  dialog.addEventListener("pointerdown",e=>{backdropPress=e.target===dialog&&outsideDialog(e)});
  dialog.addEventListener("pointercancel",()=>{backdropPress=false});
  dialog.addEventListener("click",e=>{if(backdropPress&&e.target===dialog&&outsideDialog(e))dialog.close();backdropPress=false});
  dialog.onclose = () => {
    drag = null;
    port = null;
    closed();
  };
  $(".tg-run").onclick = () => {
    try {
      G.validate(graph, schema, {ready:true});
      apply(G.clone(graph));
      dialog.close();
    } catch (e) {
      status(e.message);
    }
  };
  dialog.addEventListener("keydown", (e) => {
    if(e.target.closest('input,textarea,select,[contenteditable=true],.custom-select,.custom-select-menu'))return;
    const command=e.metaKey||e.ctrlKey,key=e.key.toLowerCase();
    if(command&&key==='z'){e.preventDefault();$(e.shiftKey?'[data-tool=redo]':'[data-tool=undo]').click();return}
    if(command&&key==='y'){e.preventDefault();$('[data-tool=redo]').click();return}
    if(command&&key==='a'){e.preventDefault();selection=new Set(graph.nodes.map(n=>n.id));selected=null;render();return}
    if(command&&key==='c'){e.preventDefault();copySelection();return}
    if(command&&key==='v'){e.preventDefault();pasteSelection();return}
    if(command&&key==='d'){e.preventDefault();if(copySelection())pasteSelection();return}
    if(command&&key==='s'){e.preventDefault();saveFlow();return}
    if(e.key==='Delete'||e.key==='Backspace'){e.preventDefault();deleteSelection();return}
    if(key==='f'){e.preventDefault();fit(selection.size>0);return}
    if(e.key==='Escape'&&!flows.hidden){e.preventDefault();flows.hidden=true;$(".tg-flows-toggle").setAttribute("aria-expanded","false");return}
    if(e.key==='Escape'&&selection.size&&!port){e.preventDefault();selection.clear();selected=null;render();return}

    if (e.key === "Escape" && port) {
      e.preventDefault();
      port = null;
      status("Connection cancelled.");
      drawEdges();
    }
  });
  const resize = new ResizeObserver(() => { if (dialog.open) fit(); });
  resize.observe(viewport);
  return (saved) => {
    if (!catalogChoices && !choicesLoading) {
      choicesLoading = true;
      fetch("studio-options.php", {credentials:"same-origin"}).then(r=>{if(!r.ok)throw Error("Filter choices unavailable");return r.json()}).then(data=>{
        if (!Array.isArray(data.categories)||!Array.isArray(data.engines)||!Array.isArray(data.countries)) throw Error("Invalid filter choices");
        catalogChoices=data; if(dialog.open && selected) render();
      }).catch(()=>status("Filter choices unavailable. Close and reopen the editor to retry.")).finally(()=>{choicesLoading=false});
    }
    graph = G.clone(saved || G.defaults());
    selection.clear();flows.hidden=true;$(".tg-flows-toggle").setAttribute("aria-expanded","false");
    selected = null;
    undo = [];
    redo = [];
    port = null;
    dialog.showModal();
    dialog.focus({preventScroll:true});
    render();
    fit();
    status(
      "Sources start lists. Filters narrow them. Connected sources re-rank the incoming games.",
    );
  };
};
