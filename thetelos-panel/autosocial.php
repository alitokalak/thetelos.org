<?php
session_start();
require_once __DIR__ . '/config.php';
if (empty($_SESSION['tls_auth'])) { header('Location: index.php'); exit; }
?><!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Otomatik Paylaşım — Thetelos Panel</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.box{background:var(--surface2);border:1px solid var(--border);border-radius:10px;padding:16px 18px;margin-bottom:16px}
.box h3{margin:0 0 10px;font-size:15px}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.muted{color:var(--muted);font-size:12px}
.ok{color:#3fb168;font-weight:600}.bad{color:#e06060;font-weight:600}.gold{color:var(--tls-gold)}
.mode{font-size:18px;font-weight:700}
#as-status{font-size:13px;color:var(--tls-gold);min-height:18px;margin:6px 0}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:16px}
.card{background:var(--surface2);border:1px solid var(--border);border-radius:10px;overflow:hidden}
.card img{width:100%;display:block;background:#eee}
.card .b{padding:10px 12px;font-size:12px}
.card pre{white-space:pre-wrap;font-family:inherit;font-size:12px;margin:6px 0 0;line-height:1.5}
.tag{display:inline-block;padding:1px 8px;border-radius:10px;font-size:11px;font-weight:600}
.t-draft{background:rgba(184,146,42,.2);color:var(--tls-gold)}.t-posted{background:rgba(63,177,104,.2);color:#3fb168}
.t-error{background:rgba(224,96,96,.2);color:#e06060}.t-skipped{background:rgba(150,150,150,.2);color:#aaa}
input[type=password],input[type=text]{padding:6px 10px;border-radius:6px;border:1px solid var(--border);background:var(--surface);color:var(--text)}
</style>
</head>
<body>
<div class="tls-shell">
  <?php require __DIR__ . "/_nav.php"; ?>
  <main class="tls-main">
    <div class="tls-header"><div>
      <h2>Otomatik Sosyal Paylaşım</h2>
      <p>Sitedeki özetler X, Instagram ve Facebook'ta kendiliğinden paylaşılır (yeni yazılar öncelikli; aynı yazı 30 gün tekrar paylaşılmaz).
         <b>Taslak modunda</b> hiçbir şey paylaşılmaz; gönderiler aşağıda birikir. Beğenirseniz <b>Canlıya al</b>'a basın.</p>
    </div></div>

    <div class="box">
      <div class="row"><span>Durum:</span> <span class="mode" id="as-mode">…</span>
        <button class="btn" id="b-draft">⏸ Taslak moduna al</button>
        <button class="btn btn-primary" id="b-live">▶ Canlıya al</button>
        <label class="muted"><input type="checkbox" id="c-en"> Sistem açık</label>
        <label class="muted"><input type="checkbox" id="c-x"> X</label>
        <label class="muted"><input type="checkbox" id="c-facebook"> Facebook</label>
        <label class="muted"><input type="checkbox" id="c-instagram"> Instagram</label>
      </div>
      <div class="muted" id="as-info" style="margin-top:8px"></div>
      <div id="as-status"></div>
    </div>

    <div class="box">
      <h3>Hesap bağlantıları</h3>
      <div class="row" style="margin-bottom:8px"><b>X:</b> <span id="s-x">…</span> <a class="muted" href="social.php">(X anahtarları: Sosyal sayfası → Ayarlar)</a></div>
      <div class="row" style="margin-bottom:8px"><b>Facebook / Instagram:</b> <span id="s-meta">…</span></div>
      <div class="row"><input type="password" id="meta-token" placeholder="Meta token'ını buraya yapıştırın" style="width:420px">
        <button class="btn" id="b-meta">Kaydet ve bağla</button></div>
    </div>

    <div class="box">
      <h3>Örnek üret (paylaşmaz, yalnız taslak)</h3>
      <div class="row"><button class="btn" data-s="x">X örneği</button><button class="btn" data-s="instagram">Instagram örneği</button><button class="btn" data-s="facebook">Facebook örneği</button></div>
    </div>

    <h3>Gönderiler (yeniden eskiye)</h3>
    <div class="grid" id="as-log"><div class="muted">Yükleniyor…</div></div>
  </main>
</div>
<script>
const $=s=>document.querySelector(s);
const st=t=>{$('#as-status').textContent=t;};
function esc(s){return String(s??'').replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));}
async function post(d){const f=new FormData();for(const k in d)f.append(k,d[k]);return fetch('api/autosocial.php',{method:'POST',body:f}).then(r=>r.json()).catch(e=>({ok:false,error:e.message}));}
const PF={x:'X',facebook:'Facebook',instagram:'Instagram'};
const STN={draft:'taslak',posted:'paylaşıldı',error:'hata — atlandı',skipped:'atlandı'};
async function load(){
  const r=await fetch('api/autosocial.php?action=status').then(x=>x.json()).catch(e=>({ok:false,error:e.message}));
  if(!r.ok){st('Hata: '+(r.error||'?'));return;}
  const c=r.cfg;
  $('#as-mode').innerHTML=c.mode==='live'?'<span class="ok">CANLI — paylaşıyor</span>':'<span class="gold">TASLAK — paylaşmıyor</span>';
  $('#c-en').checked=!!+c.enabled; ['x','facebook','instagram'].forEach(p=>$('#c-'+p).checked=!!+(c.platforms||{})[p]);
  const sl=Object.entries(r.slots).map(([p,t])=>PF[p]+': '+t.join(', ')).join(' · ');
  $('#as-info').innerHTML='Saatler (TR): '+esc(sl)+' · Son çalışma: '+esc(r.last_tick||'henüz yok')+' · Cron: '+esc(r.cron_last||'yok')+' · Tetik: '+esc(r.fire_last||'yok')
    +(c.draft_since&&c.mode!=='live'?' · Taslak başlangıcı: '+esc(c.draft_since):'')
    +' · Doğum günü bilinen yazar: '+r.births_known+' / '+r.births_checked+' kontrol edildi';
  $('#s-x').innerHTML=r.x?'<span class="ok">✓ anahtarlar girili</span>':'<span class="bad">bağlı değil</span>';
  $('#s-meta').innerHTML=r.meta?'<span class="ok">✓ Sayfa: '+esc(r.meta.page)+'</span> · Instagram: '+(r.meta.ig?'<span class="ok">'+esc(r.meta.ig)+'</span>':'<span class="bad">bağlı değil</span>'):'<span class="bad">bağlı değil</span>';
  $('#as-log').innerHTML=r.log.map(e=>`<div class="card">${e.img?`<a href="${esc(e.img)}" target="_blank"><img src="${esc(e.img)}" loading="lazy"></a>`:''}
    <div class="b"><span class="tag t-${esc(e.status)}">${esc(STN[e.status]||e.status)}</span> <b>${esc(PF[e.platform]||e.platform)}</b> · ${esc(e.when)} · <span class="muted">${esc(e.slot||'')}</span>
    ${e.kind==='born'?' · <span class="gold">bugün doğan</span>':''}
    <div style="margin-top:4px">${e.url?`<a href="${esc(e.url)}" target="_blank" style="color:inherit">${esc(e.title)}</a>`:esc(e.title)}</div>
    ${e.text?`<pre>${esc(e.text)}</pre>`:''}${e.error?`<div class="bad" style="margin-top:6px">${esc(e.error)}</div>`:''}
    ${e.remote&&e.remote.startsWith('http')?`<div style="margin-top:6px"><a href="${esc(e.remote)}" target="_blank">Paylaşımı aç ↗</a></div>`:''}</div></div>`).join('')
    ||'<div class="muted">Henüz gönderi yok. İlk slot saatinde burada görünecek; beklemek istemezseniz yukarıdan "örnek üret"e basın.</div>';
}
$('#b-live').onclick=async()=>{if(!confirm('Gönderiler GERÇEKTEN paylaşılmaya başlasın mı?'))return;const r=await post({action:'set',mode:'live'});st(r.ok?'✓ Canlı mod açıldı.':'✗ '+r.error);load();};
$('#b-draft').onclick=async()=>{const r=await post({action:'set',mode:'draft'});st(r.ok?'✓ Taslak moduna alındı (paylaşım yok).':'✗ '+r.error);load();};
['en','x','facebook','instagram'].forEach(k=>$('#c-'+k).onchange=async e=>{const d={action:'set'};d[k==='en'?'enabled':'pf_'+k]=e.target.checked?1:0;const r=await post(d);st(r.ok?'✓ Kaydedildi.':'✗ '+r.error);});
$('#b-meta').onclick=async()=>{const t=$('#meta-token').value.trim();if(!t){st('Önce token yapıştırın.');return;}st('Bağlanıyor…');const r=await post({action:'save_meta',token:t});$('#meta-token').value='';st(r.ok?'✓ Bağlandı — Sayfa: '+r.page+' · Instagram: '+r.ig:'✗ '+r.error);load();};
document.querySelectorAll('[data-s]').forEach(b=>b.onclick=async()=>{st(PF[b.dataset.s]+' örneği hazırlanıyor (20-40 sn)…');const r=await post({action:'sample',platform:b.dataset.s});st(r.ok?'✓ Örnek hazır (aşağıda).':'✗ '+(r.error||'olmadı'));load();});
load();
</script>
</body>
</html>
