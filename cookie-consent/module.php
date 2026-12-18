<?php
declare(strict_types=1);
/**
 * Cookie Consent: a compact banner, a cookie button (bottom left) to change the choice later, and country rules.
 *
 *   opt-in   EU/EEA, UK, Switzerland, and Brazil, Canada, India, South Africa, South Korea, China, Turkey (and any
 *            visitor whose country is unknown): nothing beyond necessary cookies until the visitor accepts;
 *            "Reject all" is as easy as "Accept all".
 *   opt-out  United States: analytics and ads run, the visitor can turn off "sale or sharing"; a Global Privacy
 *            Control signal turns it off on its own.
 *   notice   everywhere else: a short notice, with the same controls.
 *
 * The country comes from Cloudflare (/cdn-cgi/trace on the site itself) in the browser, so cached pages work.
 * Google consent mode v2 defaults are printed before Tag Manager / GA4 (Slate hook tracking_prelude, regional
 * defaults), and trackers without a consent mode are held (tracking_consent_gate) and run after consent. Site code can
 * hold its own scripts the same way: <script type="text/plain" data-slate-consent="analytics|marketing">.
 * The choice is kept in localStorage and in a first-party cookie "slate_consent" (a1m0 = analytics on, marketing off).
 */

use Slate\Hooks;
use Slate\Modules;
use Slate\Options;

const CC_OPTIN = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    'IS', 'LI', 'NO', 'GB', 'CH', 'BR', 'CA', 'IN', 'ZA', 'KR', 'CN', 'TR'];
const CC_OPTOUT = ['US'];

Modules::settings([
    ['key' => 'cc_policy_label', 'type' => 'text', 'label' => 'Link text', 'default' => 'Cookie policy'],
    ['key' => 'cc_days', 'type' => 'number', 'label' => 'Ask again after (days)', 'default' => 180, 'help' => 'How long a choice is kept. 180 days suits the EU guidance.'],
    ['key' => 'cc_ads_default', 'type' => 'toggle', 'label' => 'Ad cookies on by default (opt-out countries)', 'default' => false, 'help' => 'Turn on only if the site shows ads or runs ad campaigns. Off: ad storage stays denied until a visitor accepts marketing cookies, so no data is shared for ads by default (US state privacy laws).'],
], ['help' => 'Compact cookie banner and cookie button. The rules follow the visitor\'s country. The banner links to the privacy policy page chosen under Settings › General › Homepage & reading. Colours follow the design system (background, ink, muted, border); override them with the Custom CSS variables --pvc-bg, --pvc-fg, --pvc-accent, --pvc-accent-fg on #pvc-root; a theme or module can give the buttons its own classes with the filter cookie_consent_classes.']);

// Google consent mode v2 defaults, before any tracker. Opt-in countries start denied; elsewhere analytics is granted
// and ads only when the site turned on "Ad cookies on by default";
// a stored choice (or a Global Privacy Control signal) is applied at once.
Hooks::add('tracking_prelude', static function (string $html): string {
    $deny = "{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:'denied'}";
    return $html . "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}"
        . "gtag('consent','default',Object.assign($deny,{region:" . json_encode(CC_OPTIN) . ",wait_for_update:500}));"
        . "gtag('consent','default'," . (Options::get('cc_ads_default', false) ? "{ad_storage:'granted',ad_user_data:'granted',ad_personalization:'granted',analytics_storage:'granted'}" : "{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:'granted'}") . ");"
        . "gtag('set','ads_data_redaction',true);"
        . "(function(){try{var c=JSON.parse(localStorage.getItem('slate_consent')||'null');if(c&&c.v===1&&c.exp>Date.now()){var g=function(x){return x?'granted':'denied'};"
        . "gtag('consent','update',{analytics_storage:g(c.a),ad_storage:g(c.m),ad_user_data:g(c.m),ad_personalization:g(c.m)});return}"
        . "if(navigator.globalPrivacyControl){gtag('consent','update',{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied'})}}catch(e){}})();</script>";
});

// Trackers without a consent mode of their own wait for consent.
Hooks::add('tracking_consent_gate', static fn(array $g): array => $g + ['meta_pixel' => 'marketing', 'adsense' => 'marketing', 'clarity' => 'analytics']);

// The banner, the cookie button and the preferences panel, before </body> (static, so cached pages work).
// Class names avoid the words cookie blockers hide (cc-banner, cookie-notice and the like), so the banner stays visible.
Hooks::add('html_output', static function (string $html): string {
    $end = strripos($html, '</body>');
    if ($end === false || str_contains($html, 'id="pvc-root"')) {
        return $html;
    }
    return substr_replace($html, cc_markup(), $end, 0);
}, 30);

function cc_markup(): string
{
    $policy = privacy_url();
    $label = trim((string)Options::get('cc_policy_label', 'Cookie policy')) ?: 'Cookie policy';
    $days = max(30, min(395, (int)Options::get('cc_days', 180)));
    $cfgAttr = e((string)json_encode(['optin' => CC_OPTIN, 'optout' => CC_OPTOUT, 'days' => $days]));
    // A theme or module can add its own classes: root (the wrapper its styles need), main and alt buttons, link.
    $cls = (array)Hooks::filter('cookie_consent_classes', ['root' => '', 'main' => '', 'alt' => '', 'link' => '']);
    $rootCls = e(trim('pvc ' . ($cls['root'] ?? '')));
    $main = 'pvc-btn pvc-btn-main ' . e((string)($cls['main'] ?? ''));
    $alt = 'pvc-btn ' . e((string)($cls['alt'] ?? ''));
    $linkCls = e(trim('pvc-link ' . ($cls['link'] ?? '')));
    $icon = '<svg class="pvc-ico" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M12 2a10 10 0 1 0 10 10 4 4 0 0 1-5-5 4 4 0 0 1-5-5Zm-3.5 6a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Zm-1 5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Zm5 2a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Zm4-2a1 1 0 1 1 0 2 1 1 0 0 1 0-2Z"/></svg>';
    $link = $policy !== '' ? ' <a class="' . $linkCls . '" href="' . e($policy) . '">' . e($label) . '</a>' : '';
    return <<<HTML
<div id="pvc-root" class="{$rootCls}" data-pvc="{$cfgAttr}" hidden>
  <section class="pvc-bar" role="region" aria-label="Privacy choices" data-pv-bar hidden>
    <div class="pvc-head">{$icon}<p class="pvc-title">Your privacy</p></div>
    <p class="pvc-text" data-pv-text-optin hidden>We use necessary cookies to run the site. With your OK we also measure visits to improve it.{$link}</p>
    <p class="pvc-text" data-pv-text-optout hidden>We use cookies to run the site, measure visits and show relevant ads. You can opt out of the sale or sharing of your personal information.{$link}</p>
    <p class="pvc-text" data-pv-text-notice hidden>We use cookies to run the site and measure visits.{$link}</p>
    <div class="pvc-actions">
      <button type="button" class="{$alt}" data-pv-reject hidden>Reject all</button>
      <button type="button" class="{$alt}" data-pv-manage>Settings</button>
      <button type="button" class="{$main}" data-pv-accept>Accept all</button>
      <button type="button" class="{$main}" data-pv-ok hidden>OK</button>
    </div>
  </section>
  <section class="pvc-sheet" role="dialog" aria-modal="false" aria-labelledby="pvc-title" data-pv-sheet hidden>
    <div class="pvc-head">{$icon}<p class="pvc-title" id="pvc-title">Privacy settings</p><button type="button" class="pvc-x" data-pv-close aria-label="Close"><svg viewBox="0 0 12 12" width="12" height="12" aria-hidden="true"><path d="M2 2l8 8M10 2l-8 8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button></div>
    <label class="pvc-row"><span><strong>Necessary</strong><small>Keep the site working and secure. Always on.</small></span><input type="checkbox" checked disabled></label>
    <label class="pvc-row"><span><strong>Analytics</strong><small>Count visits and see which pages help, so we can improve them.</small></span><input type="checkbox" data-pv-a></label>
    <label class="pvc-row"><span><strong data-pv-m-label>Marketing</strong><small data-pv-m-help>Measure and personalise ads.</small></span><input type="checkbox" data-pv-m></label>
    <p class="pvc-note" data-pv-gpc hidden>Your browser sent a Global Privacy Control signal, so sale and sharing are off.</p>
    <div class="pvc-actions"><button type="button" class="{$alt}" data-pv-save>Save choices</button><button type="button" class="{$main}" data-pv-accept-all>Accept all</button></div>
    <p class="pvc-note">{$link}</p>
  </section>
  <button type="button" class="pvc-fab" data-pv-fab aria-label="Privacy settings" title="Privacy settings" hidden>{$icon}</button>
</div>
HTML . cc_assets();
}

function cc_assets(): string
{
    return <<<'HTML'
<style id="pvc-css">
.pvc{--pvc-bg:var(--color-background,#fff);--pvc-fg:var(--color-secondary,#141414);--pvc-muted:var(--color-muted,#5f5f5f);--pvc-line:var(--color-border,rgba(0,0,0,.12));--pvc-accent:var(--color-secondary,#141414);--pvc-accent-fg:var(--color-background,#fff);--pvc-radius:16px;--pvc-shadow:0 12px 40px rgba(0,0,0,.18);color:var(--pvc-fg)}
.pvc[hidden],.pvc [hidden]{display:none!important}
.pvc-bar,.pvc-sheet{position:fixed;left:16px;bottom:16px;z-index:2147483000;box-sizing:border-box;width:min(360px,calc(100vw - 32px));background:var(--pvc-bg);color:var(--pvc-fg);border:1px solid var(--pvc-line);border-radius:var(--pvc-radius);box-shadow:var(--pvc-shadow);padding:16px 16px 14px;font-size:14px;line-height:1.45;animation:pvc-in .22s ease-out}
@keyframes pvc-in{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}
@media (prefers-reduced-motion:reduce){.pvc-bar,.pvc-sheet{animation:none}}
.pvc-head{display:flex;align-items:center;gap:8px;margin:0 0 6px}
.pvc-ico{flex:0 0 auto;display:block}
.pvc-title{margin:0;font-weight:700;font-size:15px;line-height:1.2;flex:1}
.pvc-text{margin:0 0 12px;font-size:13.5px}
.pvc-link{color:inherit;text-decoration:underline;text-underline-offset:2px;white-space:nowrap}
.pvc-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.pvc-btn{flex:1 1 auto;box-sizing:border-box;min-height:38px;margin:0;cursor:pointer;display:inline-flex;align-items:center;justify-content:center}
/* Plain look when no classes come from the site (zero specificity, so site button classes win). */
:where(.pvc-btn){padding:8px 14px;border-radius:999px;border:1px solid var(--pvc-accent);background:var(--pvc-bg);color:var(--pvc-fg);font:inherit;font-weight:600;font-size:13.5px;line-height:1.2}
:where(.pvc-btn-main){background:var(--pvc-accent);color:var(--pvc-accent-fg)}
.pvc-x{display:grid;place-items:center;width:30px;height:30px;padding:0;border-radius:50%;border:1px solid var(--pvc-line);background:transparent;color:inherit;cursor:pointer}
.pvc-row{display:flex;justify-content:space-between;align-items:center;gap:14px;padding:10px 0;border-top:1px solid var(--pvc-line);cursor:pointer}
.pvc-row>span{display:flex;flex-direction:column;gap:3px;line-height:1.4}
.pvc-row strong{display:block;font-size:13.5px;line-height:1.3}.pvc-row small{display:block;color:var(--pvc-muted);font-size:12.5px;line-height:1.45}
.pvc-row input{appearance:none;flex:0 0 38px;width:38px;height:22px;border-radius:99px;background:#cfcfcf;position:relative;cursor:pointer;transition:background .15s;margin:0}
.pvc-row input::after{content:"";position:absolute;top:3px;left:3px;width:16px;height:16px;border-radius:50%;background:#fff;transition:transform .15s}
.pvc-row input:checked{background:var(--pvc-accent)}.pvc-row input:checked::after{transform:translateX(16px)}.pvc-row input:disabled{opacity:.55;cursor:default}
.pvc-note{margin:8px 0 0;font-size:12.5px;color:var(--pvc-muted)}
.pvc-fab{position:fixed;left:16px;bottom:16px;z-index:2147482999;box-sizing:border-box;width:40px;height:40px;padding:0;border-radius:50%;border:1px solid var(--pvc-line);background:var(--pvc-bg);color:var(--pvc-fg);display:grid;place-items:center;box-shadow:0 4px 14px rgba(0,0,0,.15);cursor:pointer;transition:transform .15s}
.pvc-fab:hover{transform:scale(1.06)}
.pvc-btn:focus-visible,.pvc-fab:focus-visible,.pvc-x:focus-visible,.pvc-link:focus-visible{outline:2px solid var(--pvc-accent);outline-offset:2px}
@media (max-width:480px){.pvc-bar,.pvc-sheet{left:8px;right:8px;bottom:8px;width:auto}.pvc-fab{left:10px;bottom:10px;width:36px;height:36px}}
@media print{.pvc{display:none!important}}
</style>
<script id="pvc-js">
(function(){
var root=document.getElementById("pvc-root");if(!root)return;
var cfg={};try{cfg=JSON.parse(root.getAttribute("data-pvc"))}catch(e){}
var $=function(s){return root.querySelector(s)},banner=$("[data-pv-bar]"),panel=$("[data-pv-sheet]"),fab=$("[data-pv-fab]");
var KEY="slate_consent",gpc=!!navigator.globalPrivacyControl,mode="optin",region="";
var read=function(){try{var c=JSON.parse(localStorage.getItem(KEY)||"null");return c&&c.v===1&&c.exp>Date.now()?c:null}catch(e){return null}};
var gtagUpdate=function(a,m){window.dataLayer=window.dataLayer||[];window.gtag=window.gtag||function(){dataLayer.push(arguments)};var g=function(x){return x?"granted":"denied"};
  gtag("consent","update",{analytics_storage:g(a),ad_storage:g(m),ad_user_data:g(m),ad_personalization:g(m)});dataLayer.push({event:"slate_consent",consent_analytics:a,consent_marketing:m})};
var ranA=false,ranM=false;
var run=function(a,m){ranA=ranA||!!a;ranM=ranM||!!m;document.querySelectorAll('script[type="text/plain"][data-slate-consent]').forEach(function(s){var cat=s.getAttribute("data-slate-consent");
  if(!((cat==="analytics"&&a)||(cat==="marketing"&&m)))return;var n=document.createElement("script");for(var i=0;i<s.attributes.length;i++){var at=s.attributes[i];
  if(at.name==="type"||at.name==="data-slate-consent")continue;n.setAttribute(at.name==="data-src"?"src":at.name,at.value)}if(!s.getAttribute("data-src"))n.text=s.text;s.parentNode.replaceChild(n,s)})};
var show=function(el){banner.hidden=true;panel.hidden=true;fab.hidden=true;if(el){el.hidden=false}};
var close=function(){banner.hidden=true;panel.hidden=true;fab.hidden=false};
var save=function(a,m){var prev=read();var c={v:1,a:a?1:0,m:m?1:0,mode:mode,region:region,ts:Date.now(),exp:Date.now()+(cfg.days||180)*864e5};
  try{localStorage.setItem(KEY,JSON.stringify(c))}catch(e){}
  document.cookie="slate_consent=a"+c.a+"m"+c.m+";path=/;max-age="+Math.round((cfg.days||180)*86400)+";SameSite=Lax"+(location.protocol==="https:"?";Secure":"");
  gtagUpdate(!!a,!!m);
  if((ranA&&!a)||(ranM&&!m)||(prev&&((prev.a&&!a)||(prev.m&&!m)))){location.reload();return}
  run(!!a,!!m);close();fab.focus({preventScroll:true})};
var defaults=function(){return mode==="optin"?{a:false,m:false}:{a:true,m:!gpc}};
var openPanel=function(){var c=read(),d=defaults();$("[data-pv-a]").checked=c?!!c.a:d.a;$("[data-pv-m]").checked=c?!!c.m:d.m;
  if(mode==="optout"){$("[data-pv-m-label]").textContent="Ads and sharing";$("[data-pv-m-help]").textContent="Turn off to opt out of the sale or sharing of your personal information.";$("[data-pv-gpc]").hidden=!gpc}
  show(panel);var f=panel.querySelector("[data-pv-a]");if(f)f.focus({preventScroll:true})};
var setMode=function(code){region=(code||"").toUpperCase();mode=cfg.optout&&cfg.optout.indexOf(region)>=0?"optout":(region&&cfg.optin&&cfg.optin.indexOf(region)<0?"notice":"optin");
  root.hidden=false;var c=read();
  if(c){run(!!c.a,!!c.m);close();return}
  ["optin","optout","notice"].forEach(function(k){$("[data-pv-text-"+k+"]").hidden=k!==mode});
  $("[data-pv-reject]").hidden=mode!=="optin";$("[data-pv-accept]").hidden=mode!=="optin";$("[data-pv-ok]").hidden=mode==="optin";
  if(mode!=="optin"){var d=defaults();run(d.a,d.m)}
  show(banner)};
root.addEventListener("click",function(e){var t=e.target.closest("button");if(!t)return;
  if(t.hasAttribute("data-pv-accept")||t.hasAttribute("data-pv-accept-all"))save(1,1);
  else if(t.hasAttribute("data-pv-reject"))save(0,0);
  else if(t.hasAttribute("data-pv-ok")){var d=defaults();save(d.a,d.m)}
  else if(t.hasAttribute("data-pv-manage")||t.hasAttribute("data-pv-fab"))openPanel();
  else if(t.hasAttribute("data-pv-save"))save($("[data-pv-a]").checked,$("[data-pv-m]").checked);
  else if(t.hasAttribute("data-pv-close")){if(read())close();else show(banner)}});
document.addEventListener("keydown",function(e){if(e.key==="Escape"&&!panel.hidden){if(read())close();else show(banner)}});
window.slateConsent={open:openPanel,get:read};
var c=read();if(c){mode=c.mode||"optin";setMode(c.region||"");return}
var cached="";try{cached=sessionStorage.getItem("pvc_geo")||""}catch(e){}
if(cached){setMode(cached==="--"?"":cached);return}
var done=false,finish=function(code){if(done)return;done=true;try{sessionStorage.setItem("pvc_geo",code||"--")}catch(e){}setMode(code)};
setTimeout(function(){finish("")},2500);
if(!window.fetch){finish("");return}
fetch("/cdn-cgi/trace",{credentials:"omit",cache:"no-store"}).then(function(r){return r.ok?r.text():""}).then(function(t){var m=/(?:^|\n)loc=([A-Z]{2})/.exec(t||"");finish(m?m[1]:"")}).catch(function(){finish("")});
})();
</script>
HTML;
}
