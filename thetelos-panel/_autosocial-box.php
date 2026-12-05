<?php /* Sosyal sayfasının içindeki OTOMATİK PAYLAŞIM bölümü (api/autosocial.php). social.php içinden include edilir. */ ?>
<style>
.as-box{background:var(--surface2);border:1px solid var(--border);border-radius:10px;padding:14px 16px;margin-bottom:14px}
.as-box h3{margin:0 0 10px;font-size:15px}
.as-row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.as-muted{color:var(--muted);font-size:12px}
.as-ok{color:#3fb168;font-weight:600}.as-bad{color:#e06060;font-weight:600}.as-gold{color:var(--tls-gold)}
.as-mode{font-size:17px;font-weight:700}
#as-status{font-size:13px;color:var(--tls-gold);min-height:18px;margin:6px 0}
.as-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:14px;margin-top:10px}
.as-card{background:var(--surface);border:1px solid var(--border);border-radius:10px;overflow:hidden}
.as-card img{width:100%;display:block;background:#14100c}
.as-card .b{padding:9px 11px;font-size:12px}
.as-card pre{white-space:pre-wrap;font-family:inherit;font-size:12px;margin:6px 0 0;line-height:1.5;max-height:160px;overflow:auto}
.as-tag{display:inline-block;padding:1px 8px;border-radius:10px;font-size:11px;font-weight:600}
.as-t-draft{background:rgba(184,146,42,.2);color:var(--tls-gold)}.as-t-posted{background:rgba(63,177,104,.2);color:#3fb168}
.as-t-error{background:rgba(224,96,96,.2);color:#e06060}.as-t-skipped{background:rgba(150,150,150,.2);color:#aaa}
#as-meta-token{padding:6px 10px;border-radius:6px;border:1px solid var(--border);background:var(--surface);color:var(--text);width:380px}
</style>
<div class="as-box" id="oto">
  <h3>🤖 Otomatik paylaşım <span class="as-muted">— bu sayfadaki alıntı + kart + caption'ı her gün kendisi hazırlar ve paylaşır</span></h3>
  <div class="as-row"><span>Durum:</span> <span class="as-mode" id="as-mode">…</span>
    <button class="btn" id="as-b-draft">⏸ Taslak moduna al</button>
    <button class="btn btn-primary" id="as-b-live">▶ Canlıya al</button>
    <label class="as-muted"><input type="checkbox" id="as-c-en"> Sistem açık</label>
    <label class="as-muted"><input type="checkbox" id="as-c-x"> X</label>
    <label class="as-muted"><input type="checkbox" id="as-c-facebook"> Facebook</label>
    <label class="as-muted"><input type="checkbox" id="as-c-instagram"> Instagram</label>
  </div>
  <div class="as-muted" id="as-info" style="margin-top:8px"></div>
  <div class="as-row" style="margin-top:8px"><b>X:</b> <span id="as-s-x">…</span> · <b>Facebook / Instagram:</b> <span id="as-s-meta">…</span></div>
  <div class="as-row" style="margin-top:8px"><input type="password" id="as-meta-token" placeholder="Meta token'ı (yalnız ilk kurulumda / yenilemede)">
    <button class="btn" id="as-b-meta">Kaydet ve bağla</button>
    <span class="as-muted">Örnek (paylaşmaz):</span>
    <button class="btn" data-as="x">X</button><button class="btn" data-as="instagram">Instagram</button><button class="btn" data-as="facebook">Facebook</button>
  </div>
  <div id="as-status"></div>
  <details open><summary class="as-muted" style="cursor:pointer">Otomatik gönderiler (yeniden eskiye)</summary>
    <div class="as-grid" id="as-log"><div class="as-muted">Yükleniyor…</div></div>
  </details>
</div>
<script>
(function(){
const q=s=>document.querySelector(s);
const st=t=>{q('#as-status').textContent=t;};
const esc=s=>String(s??'').replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
async function asPost(d){const f=new FormData();for(const k in d)f.append(k,d[k]);return fetch('api/autosocial.php',{method:'POST',body:f}).then(r=>r.json()).catch(e=>({ok:false,error:e.message}));}
const PF={x:'X',facebook:'Facebook',instagram:'Instagram'};
const STN={draft:'taslak',posted:'paylaşıldı',error:'hata — atlandı',skipped:'atlandı'};
async function load(){
  const r=await fetch('api/autosocial.php?action=status').then(x=>x.json()).catch(e=>({ok:false,error:e.message}));
  if(!r.ok){st('Hata: '+(r.error||'?'));return;}
  const c=r.cfg;
  q('#as-mode').innerHTML=c.mode==='live'?'<span class="as-ok">CANLI — paylaşıyor</span>':'<span class="as-gold">TASLAK — paylaşmıyor</span>';
  q('#as-c-en').checked=!!+c.enabled; ['x','facebook','instagram'].forEach(p=>q('#as-c-'+p).checked=!!+(c.platforms||{})[p]);
  const sl=Object.entries(r.slots).map(([p,t])=>PF[p]+' '+t.join(', ')).join(' · ');
  q('#as-info').innerHTML='Saatler (TR): '+esc(sl)+' · Son çalışma: '+esc(r.last_tick||'henüz yok')+' · Cron: '+esc(r.cron_last||'yok')+' · Tetik: '+esc(r.fire_last||'yok')
    +' · Doğum günü bilinen yazar: '+r.births_known+' / '+r.births_checked;
  q('#as-s-x').innerHTML=r.x?'<span class="as-ok">✓ bağlı</span>':'<span class="as-bad">bağlı değil</span>';
  q('#as-s-meta').innerHTML=r.meta?'<span class="as-ok">✓ '+esc(r.meta.page)+'</span> · IG: '+(r.meta.ig?'<span class="as-ok">'+esc(r.meta.ig)+'</span>':'<span class="as-bad">yok</span>'):'<span class="as-bad">bağlı değil</span>';
  q('#as-log').innerHTML=r.log.map(e=>`<div class="as-card">${e.img?`<a href="${esc(e.img)}" target="_blank"><img src="${esc(e.img)}" loading="lazy"></a>`:''}
    <div class="b"><span class="as-tag as-t-${esc(e.status)}">${esc(STN[e.status]||e.status)}</span> <b>${esc(PF[e.platform]||e.platform)}</b> · ${esc(e.when)}${e.kind==='born'?' · <span class="as-gold">bugün doğan</span>':''}
    <div style="margin-top:4px">${e.url?`<a href="${esc(e.url)}" target="_blank" style="color:inherit">${esc(e.title)}</a>`:esc(e.title)}</div>
    ${e.text?`<pre>${esc(e.text)}</pre>`:''}${e.error?`<div class="as-bad" style="margin-top:6px">${esc(e.error)}</div>`:''}
    ${e.remote&&e.remote.startsWith('http')?`<div style="margin-top:6px"><a href="${esc(e.remote)}" target="_blank">Paylaşımı aç ↗</a></div>`:''}</div></div>`).join('')
    ||'<div class="as-muted">Henüz gönderi yok. İlk slot saatinde burada görünecek; beklemek istemezseniz yukarıdaki örnek düğmelerine basın.</div>';
}
q('#as-b-live').onclick=async()=>{if(!confirm('Gönderiler GERÇEKTEN paylaşılmaya başlasın mı?'))return;const r=await asPost({action:'set',mode:'live'});st(r.ok?'✓ Canlı mod açıldı.':'✗ '+r.error);load();};
q('#as-b-draft').onclick=async()=>{const r=await asPost({action:'set',mode:'draft'});st(r.ok?'✓ Taslak moduna alındı (paylaşım yok).':'✗ '+r.error);load();};
['en','x','facebook','instagram'].forEach(k=>q('#as-c-'+k).onchange=async e=>{const d={action:'set'};d[k==='en'?'enabled':'pf_'+k]=e.target.checked?1:0;const r=await asPost(d);st(r.ok?'✓ Kaydedildi.':'✗ '+r.error);});
q('#as-b-meta').onclick=async()=>{const t=q('#as-meta-token').value.trim();if(!t){st('Önce token yapıştırın.');return;}st('Bağlanıyor…');const r=await asPost({action:'save_meta',token:t});q('#as-meta-token').value='';st(r.ok?'✓ Bağlandı — Sayfa: '+r.page+' · Instagram: '+r.ig:'✗ '+r.error);load();};
document.querySelectorAll('[data-as]').forEach(b=>b.onclick=async()=>{st(PF[b.dataset.as]+' örneği hazırlanıyor…');const r=await asPost({action:'sample',platform:b.dataset.as});st(r.ok?'✓ Örnek hazır (aşağıda).':'✗ '+(r.error||'olmadı'));load();});
load();
})();
</script>
