/* Trends controller: editor integration, asynchronous jobs, and paged evidence-led results. */
(() => {
  "use strict";
  const toggle = document.getElementById("trends-switch");
  if (!toggle) return;
  const el = (tag, cls, text) => {
    const n = document.createElement(tag);
    n.className = cls || "";
    if (text !== undefined) n.textContent = text;
    return n;
  };
  const button = (text, fn, cls = "nt-button") => {
    const b = el("button", cls, text);
    b.type = "button";
    b.onclick = fn;
    return b;
  };
  const number = (v) =>
    Number(v).toLocaleString(undefined, { maximumFractionDigits: 1 });
  const tools = el("div", "nt-tools");
  tools.innerHTML =
    '<label>Search results<input type="search" placeholder="Game, developer or package…"></label><label>Category<select><option value="">All categories</option></select></label><label>Sort by<select class="tf-sort"><option value="flow">Flow priority</option><option value="latest">Newest release</option><option value="size">Most games</option><option value="popular">Most popular</option></select></label><label>Release dates<select class="tf-release"><option value="all">Any date</option><option value="7">Last 7 days</option><option value="30">Last 30 days</option><option value="90">Last 90 days</option><option value="upcoming">Upcoming</option></select></label>';
  toggle.closest("label").after(tools);
  const [query, category, sort, release] = tools.querySelectorAll("input,select");
  query.setAttribute("aria-label","Search results");
  const searchStatus=el("span","tf-search-status","");
  searchStatus.setAttribute("role","status");query.parentElement.append(searchStatus);
  const clearSearch=button("×",()=>{query.value="";clearSearch.hidden=true;query.focus();clearTimeout(timer);offset=0;results();},"tf-search-clear");
  clearSearch.setAttribute("aria-label","Clear search");clearSearch.title="Clear search";clearSearch.hidden=true;query.parentElement.append(clearSearch);
  const refreshNotice=el("div","tf-index-notice","");tools.after(refreshNotice);
  let searchController=null,refreshTimer=null;
  const container = el("section", "nt-results");
  document.querySelector(".results-head").before(container);
  let plan = window.TrendGraph.defaults(),
    schema,
    openBoard,
    job = null,
    epoch = 0,
    resultRequest = 0,
    offset = 0,
    next = null,
    timer,
    summary = null,
    groupVersion = 0;
  try {
    const stored = JSON.parse(localStorage.getItem("trend-flow-v3"));
    if (stored) plan = stored;
    for (const n of plan.nodes)
      if (n.type === "output") n.options = { ...n.options, view: "groups" };
  } catch {}
  const isOn = () => document.body.classList.contains("trends-mode");
  async function api(action, args = {}, body, signal, attempt=0) {
    const r = await fetch(
      "trends.php?" + new URLSearchParams({ action, ...args }),
      {
        method: body ? "POST" : "GET",
        headers: body
          ? {
              "Content-Type": "application/json",
              "X-CSRF-Token":
                document.querySelector("meta[name=catalog-csrf]")?.content ||
                "",
            }
          : {},
        body: body ? JSON.stringify(body) : undefined,
        cache: "no-store",
        signal,
      },
    );
    if(r.status===429&&attempt<(action==="results"?15:3)){
      if(action==="results"&&!signal?.aborted)searchStatus.textContent="Search queued…";
      const retrySeconds=Number(r.headers.get("Retry-After"))||1;
      await new Promise(resolve=>setTimeout(resolve,Math.min(2000,Math.max(500,retrySeconds*1000))+Math.random()*200));
      if(signal?.aborted)throw new DOMException("Cancelled","AbortError");
      return api(action,args,body,signal,attempt+1);
    }
    const data = await r.json();
    if(r.status===409&&action==="results"&&data.status){
      if(!["starting","running"].includes(data.status.state)||attempt>=15)throw Error(data.status.stage||data.error||"Saved results are unavailable. Refresh data to try again.");
      searchStatus.textContent=data.status.stage||"Updating analysis…";
      await new Promise(resolve=>setTimeout(resolve,1800));
      if(signal?.aborted)throw new DOMException("Cancelled","AbortError");
      return api(action,args,body,signal,attempt+1);
    }
    if (!r.ok) throw Error(data.error || "Request failed.");
    return data;
  }
  const ready = fetch("trend-schema.json", {cache:"no-store"})
    .then((r) => {
      if (!r.ok) throw Error("Unable to load the flow editor.");
      return r.json();
    })
    .then((s) => {
      schema = s;
      try {
        window.TrendGraph.validate(plan, schema);
      } catch {
        plan = window.TrendGraph.defaults();
      }
      openBoard = window.createTrendBoard({
        schema,
        closed: () => {
          toggle.checked = isOn();
        },
        apply: (value) => {
          plan = value;
          try {
            localStorage.setItem("trend-flow-v3", JSON.stringify(plan));
          } catch {}
          document.body.classList.add("trends-mode");
          toggle.checked = true;
          query.value = "";clearSearch.hidden=true;
          category.value = "";
          begin();
        },
      });
    });
  async function setup() {
    try {
      await ready;
      openBoard(plan);
    } catch (e) {
      toggle.checked = false;
      container.replaceChildren(el("p", "nt-error", e.message));
      document.body.classList.add("trends-mode");
    }
  }
  const edit = button("Edit flow", setup);
  const rerun = button("Refresh data", () => begin(true));
  tools.append(edit, rerun);
  toggle.onchange = () => (toggle.checked ? setup() : leave());
  function leave() {
    epoch++;
    resultRequest++;
    clearTimeout(timer);clearTimeout(refreshTimer);searchController?.abort();refreshNotice.textContent="";
    document.body.classList.remove("trends-mode");
    container.replaceChildren();
  }
  function waiting(status = {}) {
    const panel = el("section", "nt-progress");
    panel.setAttribute("role", "status");
    const measured =
        status.progress_kind === "measured" && Number.isFinite(status.percent) && status.state !== "queued",
      bubble = el("div", "nt-scan-bubble");
    bubble.setAttribute("aria-hidden", "true");
    for (let i = 0; i < 3; i++) bubble.append(el("i"));
    const value = el(
      "strong",
      measured ? "nt-scan-percent" : "nt-scan-dots",
      measured ? status.percent + "%" : "",
    );
    if (!measured) for (let i = 0; i < 3; i++) value.append(el("span"));
    bubble.append(value);
    panel.append(
      bubble,
      el("h3", "", status.stage || "Preparing your flow"),
      el(
        "p",
        "nt-muted",
        status.total
          ? status.stage?.startsWith("Processing")
            ? "Step " + status.done + " of " + status.total
            : number(status.done) + " / " + number(status.total) + " games"
          : "Reading saved catalog data. Collection workers continue independently.",
      ),
    );
    if (measured) {
      const progress = el("progress", "nt-scan-progress");
      progress.max = 100;
      progress.value = status.percent;
      progress.setAttribute("aria-label", "Analysis progress");
      panel.append(progress);
    }
    if (status.started_at) {
      const seconds=Math.max(0,Math.floor(Date.now()/1000-status.started_at));
      panel.append(el("p","nt-muted", "Elapsed " + Math.floor(seconds/60) + "m " + seconds%60 + "s"));
    }
    container.replaceChildren(panel);
  }
  async function begin(fresh = false) {
    const run = ++epoch;
    resultRequest++;
    offset = 0;
    rerun.disabled = true;
    for(const input of [query,category,sort,release])input.disabled=true;
    waiting({ stage: "Preparing your analysis" });
    try {
      let s = await api("start", fresh ? { fresh: "1" } : {}, plan);
      job = s.id;
      while (run === epoch && s.state !== "ready") {
        if (s.state === "error" || s.state === "idle")
          throw Error(s.stage || "Analysis stopped. Please retry.");
        waiting(s);
        await new Promise((r) => setTimeout(r, 1800));
        if (run !== epoch) return;
        s = await api("status", { id: job });
      }
      if (run === epoch){await results(true);if(s.refreshing)watchRefresh(run);else if(s.refresh_error)refreshNotice.textContent=s.refresh_error+" · showing published results";}
    } catch (e) {
      if (run === epoch)
        container.replaceChildren(
          el("p", "nt-error", e.message),
          button("Retry analysis", () => begin()),
        );
    } finally {
      if (run === epoch){rerun.disabled = false;for(const input of [query,category,sort,release])input.disabled=false;}
    }
  }
  async function watchRefresh(run){
    refreshNotice.textContent="Catalog index updating in the background · showing published results";
    clearTimeout(refreshTimer);
    refreshTimer=setTimeout(async()=>{
      if(run!==epoch||!isOn())return;
      try{
        const s=await api("status",{id:job});
        if(s.refreshing||s.state!=="ready")watchRefresh(run);
        else{refreshNotice.textContent="";await results(true);}
      }catch(e){refreshNotice.textContent="Background refresh status unavailable. Published results remain available.";}
    },5000);
  }
  function art(game, useBanner = false) {
    const a = el("div", "tf-art", game.title?.trim().slice(0, 1) || "?");
    const artwork = useBanner && game.card_image ? game.card_image : game.icon;
    if (artwork && /^https:\/\//i.test(artwork)) {
      const img = el("img");
      img.dataset.lazySrc = artwork;
      img.alt = "";
      img.loading = "lazy";
      img.decoding = "async";
      img.onerror = () => img.remove();
      a.append(img);
    }
    return a;
  }
  function gameCard(g) {
    const card = el("article", "tf-card");
    card.dataset.package = g.package;
    const open = button("", () => {});
    open.onclick = () => {
      if (g.available && typeof showDetail === "function")
        showDetail(g.package, false, {
          game: {
            ...g,
            platform: g.platform === "steam" ? "windows" : "mobile",
          },
        });
      else
        window.open(
          "https://store.steampowered.com/app/" + g.package.slice(6) + "/",
          "_blank",
          "noopener",
        );
    };
    open.className = "tf-game-open";
    open.setAttribute("aria-label", "Open " + g.title);
    const text = el("div", "tf-game-title");
    text.append(
      el(
        "small",
        "tf-platform",
        g.platform === "steam" ? "STEAM" : "GOOGLE PLAY",
      ),
      el("h3", "", g.title),
      el("span", "nt-muted", g.developer || "Developer unavailable"),
    );
    open.append(art(g), text);
    card.append(open);
    const evidence = el("div", "tf-evidence");
    for (const [key, label] of [
      ["wishlist", "Wishlist"],
      ["sales", "Top sales"],
      ["releases", "Top releases"],
    ])
      if (g[key] != null)
        evidence.append(el("span", "tf-rank", label + " #" + number(g[key])));
    if (g.installs != null)
      evidence.append(
        el("span", "tf-install", number(g.installs) + " installs"),
      );
    if (g.growth != null)
      evidence.append(
        el("span", "tf-growth", "+" + number(g.growth) + " / day"),
      );
    if (!evidence.childNodes.length)
      evidence.append(
        el("span", "nt-muted", "No chart or install measurement"),
      );
    card.append(evidence);
    const foot = el("div", "tf-card-foot"),
      date = g.release_ts
        ? new Date(g.release_ts * 1000).toLocaleDateString(undefined, {
            year: "numeric",
            month: "short",
            day: "numeric",
          })
        : null;
    foot.append(
      el(
        "span",
        "",
        g.upcoming
          ? date
            ? "Upcoming · " + date
            : "Upcoming · date unannounced"
          : date
            ? "Released " + date
            : "Release date unknown",
      ),
    );
    if (g.category) foot.append(el("span", "tf-category", g.category));
    card.append(foot);
    const details = el("details", "tf-game-proof");
    details.append(el("summary", "", "Data details"));
    const proof = el("div");
    proof.append(
      el(
        "p",
        "",
        g.rating != null
          ? "Rating " +
              number(g.rating) +
              "/5 · " +
              number(g.rating_count || 0) +
              " reviews"
          : "Rating unavailable",
      ),
    );
    if (g.metrics_at)
      proof.append(
        el(
          "p",
          "",
          "Metrics observed " + new Date(g.metrics_at * 1000).toLocaleString(),
        ),
      );
    if (g.growth_first)
      proof.append(
        el(
          "p",
          "",
          "Growth: +" +
            number(g.growth_delta) +
            " recorded installs from " +
            new Date(g.growth_first * 1000).toLocaleDateString() +
            " to " +
            new Date(g.growth_last * 1000).toLocaleDateString() +
            ". Not an exact acquisition count.",
        ),
      );
    proof.append(el("code", "", g.package));
    if (!g.available)
      proof.append(
        el(
          "p",
          "",
          "Present in Steam’s list; catalog metadata has not arrived yet. Opens the Steam store.",
        ),
      );
    details.append(proof);
    card.append(details);
    return card;
  }
  function tracePanel(s) {
    const d = el("details", "tf-trace");
    d.append(
      el("summary", "", "How this flow ran · " + s.trace.length + " steps"),
    );
    const body = el("div", "tf-trace-body");
    for (const t of s.trace) {
      const row = el("div", "tf-trace-row");
      row.append(
        el("strong", "", schema.nodes[t.type]?.label || t.type),
        el(
          "span",
          "",
          (t.input === null ? "Catalog" : number(t.input)) +
            " → " +
            number(t.output) +
            " games",
        ),
      );
      if (t.missing)
        row.append(
          el(
            "small",
            "",
            "No measurement for " +
              number(t.missing) +
              " games; " +
              (t.order === "secondary"
                ? "previous order preserved."
                : "placed after measured games, retaining previous order."),
          ),
        );
      body.append(row);
    }
    if (s.unused)
      body.append(
        el("p", "", s.unused + " disconnected blocks were not executed."),
      );
    body.append(
      el(
        "p",
        "",
        "One result per AppID or package. Mobile and Steam listings are not assumed to be the same game.",
      ),
    );
    if (s.rankings?.published)
      body.append(
        el(
          "p",
          "",
          "Steam lists published " +
            new Date(s.rankings.published * 1000).toLocaleString() +
            ". Positions are not wishlist or sales counts.",
        ),
      );
    d.append(body);
    return d;
  }
  function openGame(g) {
    if (g.available && typeof showDetail === "function")
      showDetail(g.package, false, {
        game: { ...g, platform: g.platform === "steam" ? "windows" : "mobile" },
      });
    else if (g.platform === "steam")
      window.open(
        "https://store.steampowered.com/app/" + g.package.slice(6) + "/",
        "_blank",
        "noopener",
      );
  }
  function groupTile(g) {
    const tile = el("div", "tf-tile" + (g.platform === "steam" ? " is-steam" : ""));
    tile.title = g.title;
    tile.append(
      art(g, true),
      el(
        "span",
        "tf-tile-platform",
        g.platform === "steam" ? "Steam" : "Mobile",
      ),
      el("strong", "tf-tile-name", g.title),
    );
    const measurements = [];
    if (g.wishlist != null)
      measurements.push("Wishlist #" + number(g.wishlist));
    if (g.sales != null) measurements.push("Sales #" + number(g.sales));
    if (g.releases != null)
      measurements.push("New releases #" + number(g.releases));
    if (g.installs != null) measurements.push(number(g.installs) + " installs");
    if (g.growth != null) measurements.push("+" + number(g.growth) + " / day");
    if (measurements.length)
      tile.append(el("small", "tf-tile-metric", measurements[0]));
    tile.title =
      g.title + (measurements.length ? " · " + measurements.join(" · ") : "");
    return tile;
  }
  function groupCard(group, revision) {
    const params={id:job,group:group.id,category:category.value,release:release.value};
    const open=()=>window.developerStore.openCollection({
      id:JSON.stringify([params,query.value.trim(),sort.value]),name:group.name,
      description:[group.scope,group.category_label].filter(Boolean).join(' · '),
      q:query.value.trim(),order:sort.value==='size'?'flow':sort.value,
      orders:[['flow','Flow priority'],['popular','Most popular'],['latest','Newest release']],
      async load({q,order,page,signal}){
        const d=await api('results',{...params,q,sort:order,offset:(page-1)*100,cards:'1'},undefined,signal);
        return {developer:{name:group.name,platform:'mixed'},games:d.items,total:d.total,page,pages:Math.max(1,Math.ceil(d.total/100))};
      }
    });
    return window.catalogGroupCard(group,{tile:groupTile,open});
  }

  async function results(first = false, append = false) {
    if (!job || !isOn()) return;
    const rev = ++resultRequest;
    searchController?.abort();searchController=new AbortController();
    searchStatus.textContent=query.value.trim()?"Searching…":"Loading…";
    if (!append) groupVersion++;
    if (first) waiting({ stage: "Loading your niche groups" });
    container.setAttribute("aria-busy", "true");
    try {
      const data = await api("results", {
        id: job,
        offset,
        q: query.value.trim(),
        category: category.value,
        sort: sort.value,
        release: release.value,
      },undefined,searchController.signal);
      if (rev !== resultRequest || !isOn()) return;
      summary = data.summary;
      next = data.next;
      if (first) {
        const selected = category.value;
        category.replaceChildren(new Option("All categories", ""));
        for (const c of summary.categories) category.add(new Option(c, c));
        category.value = selected;
      }
      const header = el("div", "tf-overview");
      header.append(
        el("span", "nt-eyebrow", "DISCOVERY / TRENDS"),
        el(
          "h2",
          "",
          number(data.total) +
            (data.groups
              ? (data.total === 1 ? " niche group" : " niche groups")
              : data.total === 1
                ? " game"
                : " games"),
        ),
        el(
          "p",
          "nt-muted",
          (data.groups ? number(data.games) + " games · " : "") +
            (sort.value === "latest" ? "Newest release" : sort.value === "size" ? "Most games first" : sort.value === "popular" ? "Most popular · strongest game per group" : summary.mode === "priority" ? "Branch priority" : "Balanced branch order") +
            " · No duplicate IDs · Analyzed " +
            new Date(summary.built * 1000).toLocaleString(),
        ),
      );
      const list = append
        ? container.querySelector(".tf-groups")
        : el("div", data.groups ? "tf-groups" : "tf-grid");
      if (!append) container.replaceChildren(header, tracePanel(summary), list);
      else container.querySelector(".tf-pagination")?.remove();
      if (data.groups)
        list.append(...data.groups.map((g) => groupCard(g, groupVersion)));
      else list.append(...data.items.map(gameCard));
      if (!data.total)
        list.append(
          el(
            "p",
            "tf-empty",
            "No games match this flow. Check the filters or add a source.",
          ),
        );
      const nav = el("nav", "tf-pagination");
      nav.setAttribute("aria-label", "Trend result pages");
      const pageSize=data.groups?12:100, totalPages=Math.max(1,Math.ceil(data.total/pageSize));
      const currentPage=Math.floor(offset/pageSize)+1;
      const moveTo=(page)=>{
        if(!Number.isInteger(page)||page<1||page>totalPages||page===currentPage)return;
        offset=(page-1)*pageSize;
        nav.querySelectorAll("button,input").forEach(control=>control.disabled=true);
        results().then(()=>{if(rev+1===resultRequest)container.scrollIntoView({block:"start",behavior:"instant"});});
      };
      const previous=button("← Previous",()=>moveTo(currentPage-1));
      const following=button("Next →",()=>moveTo(currentPage+1));
      previous.disabled=currentPage<=1;following.disabled=currentPage>=totalPages;
      const label=el("label","tf-page-label","Page "),pageInput=el("input","tf-page-number");
      pageInput.type="number";pageInput.min="1";pageInput.max=String(totalPages);pageInput.value=String(currentPage);pageInput.setAttribute("aria-label","Trend page number");
      const go=()=>{if(pageInput.reportValidity())moveTo(Number(pageInput.value));};
      pageInput.onkeydown=e=>{if(e.key==="Enter"){e.preventDefault();go();}};
      label.append(pageInput,el("span","", " of "+totalPages.toLocaleString()));
      nav.append(previous,label,button("Go",go),following);
      const start=data.total?offset+1:0,end=Math.min(data.total,offset+(data.groups||data.items).length);
      const note=el("p","tf-page-note", "Showing "+start.toLocaleString()+"–"+end.toLocaleString()+" of "+data.total.toLocaleString()+(data.groups?" niches":" games"));
      container.append(nav,note);
    } catch (e) {
      if(e.name==="AbortError")return;
      if (rev === resultRequest)
        container.replaceChildren(
          el("p", "nt-error", e.message),
          button("Retry results", () => results()),
        );
    } finally {
      if (rev === resultRequest){container.removeAttribute("aria-busy");searchStatus.textContent="";}
    }
  }
  query.oninput = () => {
    clearSearch.hidden=!query.value;
    clearTimeout(timer);
    timer = setTimeout(() => {
      offset = 0;
      results();
    }, 250);
  };
  category.onchange = sort.onchange = release.onchange = () => {
    offset = 0;
    results();
  };
})();
