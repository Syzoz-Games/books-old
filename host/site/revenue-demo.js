/* Static UI sample only. No values enter catalog or history storage. */
function demoRevenueChart(coin) {
 return `<section class="revenue-demo-chart" aria-label="Revenue preview — coming soon">
  <div class="revenue-chart-head">
   <div class="revenue-chart-title">${coin}<h3>Revenue</h3><span class="revenue-demo-label">DEMO</span></div>
   <div class="revenue-periods" role="group" aria-label="Preview periods — unavailable until launch">
    ${['48h','1w','1m','3m','6m','1y'].map(label=>`<button type="button" disabled aria-pressed="${label==='1m'}">${label}</button>`).join('')}
   </div>
  </div>
  <div class="revenue-chart-body">
   <div class="revenue-summary"><small>SAMPLE TOTAL · USD</small><strong>$31,820</strong><span>Illustrative values only.<br>Revenue data is not available yet.</span></div>
   <div class="revenue-chart-preview">
    <div class="revenue-locked-preview" aria-hidden="true">
     <div class="revenue-axis"><span>$2K</span><span>$1K</span><span>$0</span></div>
     <div class="revenue-plot"><svg viewBox="0 0 600 120" preserveAspectRatio="none" aria-hidden="true"><path class="revenue-area" d="M0,82 L22,73 L44,62 L66,69 L88,80 L110,89 L132,78 L154,61 L176,64 L198,43 L220,54 L242,63 L264,48 L286,50 L308,61 L330,48 L352,27 L374,35 L396,43 L418,32 L440,21 L462,26 L484,40 L506,49 L528,45 L550,23 L572,11 L600,30 L600,120 L0,120Z"/><path class="revenue-line" vector-effect="non-scaling-stroke" d="M0,82 L22,73 L44,62 L66,69 L88,80 L110,89 L132,78 L154,61 L176,64 L198,43 L220,54 L242,63 L264,48 L286,50 L308,61 L330,48 L352,27 L374,35 L396,43 L418,32 L440,21 L462,26 L484,40 L506,49 L528,45 L550,23 L572,11 L600,30"/></svg><div class="revenue-x-axis"><span>30 days ago</span><span>Today</span></div></div>
    </div>
    <div class="revenue-coming-soon"><svg viewBox="0 0 40 44" fill="none" aria-hidden="true"><path d="M11 19v-7a9 9 0 0 1 18 0v7" stroke="currentColor" stroke-width="3.5" stroke-linecap="round"/><rect x="5" y="18" width="30" height="23" rx="6" fill="currentColor"/><circle cx="20" cy="28" r="3" fill="#694a15"/><path d="M20 30v4" stroke="#694a15" stroke-width="2.5" stroke-linecap="round"/></svg><strong>Coming soon</strong></div>
   </div>
  </div>
 </section>`;
}
/* Kept for the shared popup mounting contract. This static preview needs no
   listeners, observer, date calculations, or synthetic interactive values. */
function mountRevenueDemo(root) {}
