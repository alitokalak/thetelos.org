<?php /* Sosyal sayfasının içindeki OTOMATİK PAYLAŞIM bölümü (api/autosocial.php). social.php içinden include edilir. */ ?>
<style>
.as-wrap{background:var(--surface2);border:1px solid var(--border);border-radius:12px;padding:18px 20px;margin-bottom:18px}
.as-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.as-title{font-size:16px;font-weight:700;margin:0}
.as-sub{color:var(--muted);font-size:12px;margin-top:3px}
.as-pill{display:inline-block;padding:3px 10px;border-radius:20px;font-size:12px;font-weight:700;margin-left:8px;vertical-align:middle}
.as-pill.draft{background:rgba(184,146,42,.18);color:var(--tls-gold)}.as-pill.live{background:rgba(63,177,104,.18);color:#3fb168}.as-pill.off{background:rgba(150,150,150,.18);color:#aaa}
.as-plats{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-top:16px}
@media(max-width:900px){.as-plats{grid-template-columns:1fr}}
.as-plat{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:12px 14px;display:flex;flex-direction:column;gap:6px}
.as-plat-top{display:flex;align-items:center;justify-content:space-between}
.as-plat-name{font-weight:700;font-size:14px}
.as-plat small{color:var(--muted);font-size:12px}
.as-ok{color:#3fb168;font-weight:600}.as-bad{color:#e06060;font-weight:600}.as-gold{color:var(--tls-gold)}
.as-sw{position:relative;width:38px;height:21px;flex:0 0 auto}.as-sw input{display:none}
.as-sw span{position:absolute;inset:0;background:#555;border-radius:21px;cursor:pointer;transition:.2s}
.as-sw span:before{content:'';position:absolute;width:15px;height:15px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.2s}
.as-sw input:checked+span{background:#3fb168}.as-sw input:checked+span:before{transform:translateX(17px)}
.as-link{background:none;border:0;color:var(--tls-gold);cursor:pointer;font-size:12px;padding:0;text-align:left}
.as-foot{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-top:12px;color:var(--muted);font-size:11px}
#as-status{font-size:13px;color:var(--tls-gold);min-height:16px;margin-top:10px}
#as-meta-row{display:none;margin-top:10px;gap:8px;align-items:center}
#as-meta-token{padding:6px 10px;border-radius:6px;border:1px solid var(--border);background:var(--surface);color:var(--text);width:360px}
.as-logh{display:flex;justify-content:space-between;align-items:center;margin:18px 0 8px}
.as-logh b{font-size:14px}
.as-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px}
.as-card{background:var(--surface);border:1px solid var(--border);border-radius:10px;overflow:hidden;display:flex;flex-direction:column}
.as-card img{width:100%;aspect-ratio:4/5;object-fit:cover;display:block;background:#14100c}
.as-card .b{padding:9px 11px;font-size:12px;display:flex;flex-direction:column;gap:4px}
.as-card .t{font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.as-card .m{color:var(--muted);font-size:11px}
.as-card details summary{cursor:pointer;color:var(--tls-gold);font-size:11px}
.as-card pre{white-space:pre-wrap;font-family:inherit;font-size:11px;margin:6px 0 0;line-height:1.45;max-height:180px;overflow:auto;color:var(--text)}
.as-thumbs{display:flex;gap:4px;padding:6px;background:#14100c;overflow-x:auto}.as-thumbs img{width:44px;aspect-ratio:4/5;border-radius:3px;flex:0 0 auto}
.as-fmt{background:rgba(90,160,255,.18);color:#7fb4ff}
.as-tag{display:inline-block;padding:1px 7px;border-radius:9px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.as-t-draft{background:rgba(184,146,42,.2);color:var(--tls-gold)}.as-t-posted{background:rgba(63,177,104,.2);color:#3fb168}
.as-t-error{background:rgba(224,96,96,.2);color:#e06060}.as-t-skipped{background:rgba(150,150,150,.2);color:#aaa}
</style>

<div class="as-wrap" id="oto">
  <div class="as-head">
    <div>
      <h3 class="as-title">🤖 Otomatik paylaşım <span class="as-pill" id="as-pill">…</span></h3>
      <div class="as-sub" id="as-sub">Bu sayfadaki alıntı, kart/karosel ve caption her gün kendiliğinden hazırlanır. Uzun ve bölümlü özetler Instagram/Facebook'ta karosel, diğerleri tek kart olur.</div>
    </div>
    <div style="display:flex;gap:8px;align-items:center">
      <button class="btn" id="as-b-mode">…</button>
    </div>
  </div>

  <div class="as-plats">
    <?php foreach (['x' => 'X', 'instagram' => 'Instagram', 'facebook' => 'Facebook'] as $k => $n): ?>
    <div class="as-plat">
      <div class="as-plat-top"><span class="as-plat-name"><?= $n ?></span>
        <label class="as-sw" title="Bu platformda otomatik paylaşım"><input type="checkbox" id="as-c-<?= $k ?>"><span></span></label></div>
      <small id="as-s-<?= $k ?>">…</small>
      <small id="as-t-<?= $k ?>">…</small>
      <div style="display:flex;gap:12px"><button class="as-link" data-as="<?= $k ?>">Örnek üret (paylaşmaz)</button>
        <button class="as-link" data-now="<?= $k ?>" style="color:#3fb168">Şimdi paylaş →</button></div>
    </div>
    <?php endforeach; ?>
  </div>

  <div id="as-status"></div>
  <div id="as-meta-row" class="as-head"><input type="password" id="as-meta-token" placeholder="Meta token'ını yapıştırın"><button class="btn" id="as-b-meta">Kaydet ve bağla</button></div>
  <div class="as-foot">
    <span id="as-info"></span>
    <span><button class="as-link" id="as-b-showmeta">Facebook/Instagram bağlantısını yenile</button> · <label style="cursor:pointer"><input type="checkbox" id="as-c-en"> Sistem açık</label></span>
  </div>

  <div class="as-logh"><b>Otomatik gönderiler</b><span class="as-sub" id="as-count"></span></div>
  <div class="as-grid" id="as-log"><div class="as-sub">Yükleniyor…</div></div>
</div>

<script>
(function(){
const q=s=>document.querySelector(s);
const st=t=>{q('#as-status').textContent=t;};
const esc=s=>String(s??'').replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
async function asPost(d){const f=new FormData();for(const k in d)f.append(k,d[k]);return fetch('api/autosocial.php',{method:'POST',body:f}).then(r=>r.json()).catch(e=>({ok:false,error:e.message}));}
const PF={x:'X',facebook:'Facebook',instagram:'Instagram'};
const STN={draft:'taslak',posted:'paylaşıldı',error:'hata',skipped:'atlandı'};
let MODE='draft';
async function load(){
  const r=await fetch('api/autosocial.php?action=status').then(x=>x.json()).catch(e=>({ok:false,error:e.message}));
  if(!r.ok){st('Hata: '+(r.error||'?'));return;}
  const c=r.cfg; MODE=c.mode;
  const on=!!+c.enabled, pill=q('#as-pill');
  pill.className='as-pill '+(!on?'off':(MODE==='live'?'live':'draft'));
  pill.textContent=!on?'KAPALI':(MODE==='live'?'CANLI':'TASLAK');
  q('#as-sub').textContent=MODE==='live'?'Gönderiler zamanında gerçekten paylaşılıyor.':'Taslak modu: hiçbir şey paylaşılmaz, gönderiler aşağıda birikir. Beğenince "Canlıya al".';
  const b=q('#as-b-mode'); b.textContent=MODE==='live'?'⏸ Taslağa al':'▶ Canlıya al'; b.className='btn'+(MODE==='live'?'':' btn-primary');
  q('#as-c-en').checked=on;
  const conn={x:r.x?'<span class="as-ok">✓ bağlı</span>':'<span class="as-bad">bağlı değil</span>',
    facebook:r.meta?'<span class="as-ok">✓ '+esc(r.meta.page)+'</span>':'<span class="as-bad">bağlı değil</span>',
    instagram:r.meta&&r.meta.ig?'<span class="as-ok">✓ @'+esc(r.meta.ig)+'</span>':'<span class="as-bad">bağlı değil</span>'};
  ['x','facebook','instagram'].forEach(p=>{q('#as-c-'+p).checked=!!+(c.platforms||{})[p]; q('#as-s-'+p).innerHTML=conn[p];
    q('#as-t-'+p).textContent='Her gün '+(r.slots[p]||[]).join(' ve ')+' (TR)';});
  const lastRun=r.clock_last||r.last_tick, stale=!lastRun||(Date.now()-new Date(lastRun.replace(' ','T')).getTime())>3*3600e3;
  q('#as-info').innerHTML='Zamanlayıcı son çalışma: '+esc(lastRun||'henüz yok')+(stale?' · <span class="as-bad">bekleniyor</span>':' · <span class="as-ok">✓ çalışıyor</span>');
  q('#as-count').textContent=r.log.length?r.log.length+' kayıt':'';
  q('#as-log').innerHTML=r.log.map(e=>`<div class="as-card">${e.img?`<a href="${esc(e.img)}" target="_blank"><img src="${esc(e.img)}" loading="lazy"></a>`:''}
    ${(e.imgs&&e.imgs.length>1)?`<div class="as-thumbs">${e.imgs.map(u=>`<a href="${esc(u)}" target="_blank"><img src="${esc(u)}" loading="lazy"></a>`).join('')}</div>`:''}
    <div class="b"><div><span class="as-tag as-t-${esc(e.status)}">${esc(STN[e.status]||e.status)}</span> <b>${esc(PF[e.platform]||e.platform)}</b>${e.format==='carousel'?` <span class="as-tag as-fmt">karosel · ${(e.imgs||[]).length}</span>`:''}${e.kind==='born'?' · <span class="as-gold">bugün doğan</span>':''}</div>
    <div class="t" title="${esc(e.title)}">${e.url?`<a href="${esc(e.url)}" target="_blank" style="color:inherit">${esc(e.title)}</a>`:esc(e.title)}</div>
    <div class="m">${esc(e.when)}${e.remote&&e.remote.startsWith('http')?` · <a href="${esc(e.remote)}" target="_blank">paylaşımı aç ↗</a>`:''}</div>
    ${e.error?`<div class="as-bad">${esc(e.error)}</div>`:''}
    ${e.text?`<details><summary>Metni göster</summary><pre>${esc(e.text)}</pre></details>`:''}</div></div>`).join('')
    ||'<div class="as-sub">Henüz gönderi yok. İlk saat geldiğinde burada görünecek; beklemek istemezseniz yukarıdan "Örnek üret"e basın.</div>';
}
q('#as-b-mode').onclick=async()=>{
  if(MODE!=='live'&&!confirm('Gönderiler GERÇEKTEN paylaşılmaya başlasın mı?'))return;
  const r=await asPost({action:'set',mode:MODE==='live'?'draft':'live'}); st(r.ok?(MODE==='live'?'✓ Taslağa alındı.':'✓ Canlı mod açıldı.'):'✗ '+r.error); load();};
['en','x','facebook','instagram'].forEach(k=>q('#as-c-'+k).onchange=async e=>{const d={action:'set'};d[k==='en'?'enabled':'pf_'+k]=e.target.checked?1:0;const r=await asPost(d);st(r.ok?'✓ Kaydedildi.':'✗ '+r.error);load();});
q('#as-b-showmeta').onclick=()=>{const r=q('#as-meta-row');r.style.display=r.style.display==='flex'?'none':'flex';};
q('#as-b-meta').onclick=async()=>{const t=q('#as-meta-token').value.trim();if(!t){st('Önce token yapıştırın.');return;}st('Bağlanıyor…');const r=await asPost({action:'save_meta',token:t});q('#as-meta-token').value='';st(r.ok?'✓ Bağlandı — '+r.page+' · Instagram: '+r.ig:'✗ '+r.error);load();};
document.querySelectorAll('[data-as]').forEach(b=>b.onclick=async()=>{st(PF[b.dataset.as]+' örneği hazırlanıyor…');const r=await asPost({action:'sample',platform:b.dataset.as});st(r.ok?'✓ Örnek hazır (aşağıda).':'✗ '+(r.error||'olmadı'));load();});
document.querySelectorAll('[data-now]').forEach(b=>b.onclick=async()=>{const p=b.dataset.now;if(!confirm(PF[p]+' hesabında ŞİMDİ gerçekten paylaşılsın mı?'))return;st(PF[p]+' paylaşılıyor… (1-2 dk sürebilir)');const r=await asPost({action:'post_now',platform:p});st(r.ok?'✓ '+PF[p]+' paylaşıldı.':'✗ '+PF[p]+': '+(r.error||'olmadı'));load();});
load();
})();
</script>
