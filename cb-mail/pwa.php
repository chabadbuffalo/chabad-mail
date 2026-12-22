<?php
/**
 * Chabad Mail as an installable app.
 * A Progressive Web App: on Android, Chrome → "Install app" (or the Install app button in the menu) puts Chabad Mail in the
 * app drawer with its own icon; it opens full screen without the browser bar. The app IS the live /mail page, so every change
 * we make to Chabad Mail shows up in the app right away — nothing to rebuild or reinstall.
 *   /mail/manifest.webmanifest  app name, icons, colors, start page
 *   /mail/sw.js                 tiny service worker: never stores mail; only an "You're offline" page for when there is no internet
 * Icons: cb-mail/icons/*-v3.png. New file names so installed apps notice the change.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CBM_PWA_VER', '9' ); // 9: the notification text arrives inside the push (encrypted); a phone without its secret asks by its push address // 8: a repeat wake redraws the last notifications quietly instead of a bare "You have new activity" // 7: the app can live on its own address (paths come from cbm_base()) // 6: notification badge v4 (transparent) // 5: icon v3 (envelope + menorah letter) // 4: new Chabad icon // 3: open/click notifications open the Activity page // 2: phone notifications // bump only when sw.js below changes

add_action( 'init', function () {
	$p = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	$b = cbm_base();
	if ( ! cbm_on_app_host() && cbm_app_live() ) { // once the app has its own address: retire the old app files on www
		if ( '/mail/manifest.webmanifest' === $p ) { wp_redirect( 'https://' . cbm_app_host() . '/manifest.webmanifest', 302 ); exit; }
		if ( '/mail/sw.js' === $p ) cbm_pwa_sw_retired();
		return;
	}
	if ( $b . '/manifest.webmanifest' === $p ) cbm_pwa_manifest();
	if ( $b . '/sw.js' === $p ) cbm_pwa_sw();
}, 0 );

function cbm_pwa_icon( $f ) { return plugins_url( 'icons/' . $f, __FILE__ ); }

/** The old address's service worker after the move: it removes itself (and its offline page and notification secret) from the browser. */
function cbm_pwa_sw_retired() {
	header( 'Content-Type: application/javascript; charset=utf-8' );
	header( 'Cache-Control: no-cache, no-store, max-age=0' );
	header( 'Service-Worker-Allowed: /mail' );
	echo "// Chabad Mail moved to https://" . cbm_app_host() . "/ - this old worker removes itself.\n"
		. "self.addEventListener('install', () => self.skipWaiting());\n"
		. "self.addEventListener('activate', e => e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k.indexOf('cbm-') === 0).map(k => caches.delete(k)))).then(() => self.registration.unregister())));\n";
	exit;
}

function cbm_pwa_manifest() {
	$b = cbm_base();
	header( 'Content-Type: application/manifest+json; charset=utf-8' );
	header( 'Cache-Control: no-cache, max-age=0' );
	echo wp_json_encode( array(
		'id'               => $b ? $b : '/',
		'name'             => 'Chabad Mail',
		'short_name'       => 'Chabad Mail',
		'description'      => 'Email, tracking and reports for ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '.',
		'start_url'        => $b . '/?app=1',
		'scope'            => $b ? $b : '/',
		'display'          => 'standalone',
		'orientation'      => 'any',
		'background_color' => '#f6f8fc',
		'theme_color'      => '#f6f8fc',
		'categories'       => array( 'productivity', 'business' ),
		'icons'            => array(
			array( 'src' => cbm_pwa_icon( 'icon-192-v3.png' ), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any' ),
			array( 'src' => cbm_pwa_icon( 'icon-512-v3.png' ), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any' ),
			array( 'src' => cbm_pwa_icon( 'icon-maskable-432-v5.png' ), 'sizes' => '432x432', 'type' => 'image/png', 'purpose' => 'maskable' ),
			array( 'src' => cbm_pwa_icon( 'icon-maskable-1024-v6.png' ), 'sizes' => '1024x1024', 'type' => 'image/png', 'purpose' => 'maskable' ),
		),
		'shortcuts'        => array(
			array( 'name' => 'New message', 'url' => $b . '/?app=1&compose=1', 'icons' => array( array( 'src' => cbm_pwa_icon( 'icon-96-v3.png' ), 'sizes' => '96x96' ) ) ),
			array( 'name' => 'Reports', 'url' => $b . '/?app=1&box=reports', 'icons' => array( array( 'src' => cbm_pwa_icon( 'icon-96-v3.png' ), 'sizes' => '96x96' ) ) ),
		),
	), JSON_UNESCAPED_SLASHES );
	exit;
}

function cbm_pwa_sw() {
	header( 'Content-Type: application/javascript; charset=utf-8' );
	header( 'Cache-Control: no-cache, no-store, max-age=0' );
	$b = cbm_base(); $home = $b ? $b : '/';
	header( 'Service-Worker-Allowed: ' . $home );
	$v = CBM_PWA_VER;
	$icon  = cbm_pwa_icon( 'icon-192-v3.png' );
	$badge = cbm_pwa_icon( 'badge-96-v3.png' );
	echo <<<JS
// Chabad Mail service worker v{$v}. Mail is never stored here: every page and every request goes to the server.
// Only a small "You're offline" page is kept, for when the phone has no internet.
const OFF = 'cbm-offline-{$v}', BASE = '{$b}', HOME = '{$home}';
const PAGE = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Chabad Mail</title><style>body{margin:0;font:16px/1.5 Roboto,Arial,sans-serif;background:#f6f8fc;color:#1f1f1f;display:grid;place-items:center;min-height:100vh;text-align:center;padding:24px;box-sizing:border-box}b{display:block;font-size:20px;margin-bottom:6px}button{margin-top:18px;height:44px;padding:0 22px;border:0;border-radius:22px;background:#0b57d0;color:#fff;font:inherit}</style></head><body><div><b>You’re offline</b>Chabad Mail needs an internet connection.<br><button onclick="location.reload()">Try again</button></div></body></html>';
self.addEventListener('install', e => { self.skipWaiting(); e.waitUntil(caches.open(OFF).then(c => c.put(BASE + '/offline', new Response(PAGE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } })))); });
self.addEventListener('activate', e => { e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k.indexOf('cbm-offline-') === 0 && k !== OFF).map(k => caches.delete(k)))).then(() => self.clients.claim())); });
// Notifications: the text (who, which email) arrives inside the push, encrypted for this phone only.
// Fallback when a push comes empty: ask the server what to show — with this device's secret (cache 'cbm-push'), or, when the
// secret is missing or stale, with this device's own push address (/m/n/ep), which also gives the secret back.
const ICON = '{$icon}', BADGE = '{$badge}';
const show = (t, o) => self.registration.showNotification(t, Object.assign({ icon: ICON, badge: BADGE }, o));
const has = d => !!(d && d.items && d.items.length);
const secret = () => caches.open('cbm-push').then(c => c.match(BASE + '/push-secret')).then(r => r ? r.text() : '').catch(() => '');
const keep = s => caches.open('cbm-push').then(c => c.put(BASE + '/push-secret', new Response(s))).catch(() => {});
const bySecret = () => secret().then(s => s ? fetch('/m/n/' + s, { cache: 'no-store', credentials: 'omit' }).then(r => r.json()) : null).catch(() => null);
const byAddress = () => self.registration.pushManager.getSubscription()
  .then(sub => sub ? fetch('/m/n/ep', { method: 'POST', cache: 'no-store', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(sub) }).then(r => r.json()) : null)
  .then(d => d && d.secret ? keep(d.secret).then(() => d) : d).catch(() => null);
const ask = () => bySecret().then(d => has(d) ? d : byAddress().then(e => has(e) ? e : (d || e)));
const draw = d => {
  const it = (d && d.items) || [], n = Math.max(it.length, (d && d.n) || 0);
  if (!it.length) return show('Chabad Mail', { body: 'Something new in Chabad Mail. Tap to see it.', tag: 'cbm', data: { url: HOME + '?box=activity' } });
  if (d.again) return Promise.all(it.map(x => show(x.title, { body: x.body, tag: x.tag, renotify: false, silent: true, data: { url: x.url } })));
  if (n > 4) return show(n + ' new in Chabad Mail', { body: it.slice(-5).reverse().map(x => x.title + (x.body ? ' — ' + x.body : '')).join('\\n') + (n > 5 ? '\\n…and ' + (n - 5) + ' more' : ''), tag: 'cbm-many', renotify: true, data: { url: it.every(x => String(x.url).indexOf('box=activity') > -1) ? HOME + '?box=activity' : HOME } });
  return Promise.all(it.map(x => show(x.title, { body: x.body, tag: x.tag, renotify: true, data: { url: x.url } })));
};
self.addEventListener('push', e => {
  let d = null;
  try { d = e.data ? e.data.json() : null; } catch (x) { d = null; }
  e.waitUntil((has(d) ? Promise.resolve(d) : ask()).then(draw)
    .catch(() => show('Chabad Mail', { body: 'Something new in Chabad Mail. Tap to see it.', tag: 'cbm', data: { url: HOME + '?box=activity' } })));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || HOME;
  e.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(cs => {
    const c = cs.find(w => new URL(w.url).pathname.indexOf(HOME) === 0);
    if (c) { c.postMessage({ cbm: 'go', url: url }); return c.focus().then(w => w.navigate ? w.navigate(url) : w); }
    return clients.openWindow(url);
  }));
});
self.addEventListener('fetch', e => {
  if (e.request.mode !== 'navigate') return; // everything else goes straight to the network as usual
  e.respondWith(fetch(e.request).catch(() => caches.match(BASE + '/offline')));
});
JS;
	exit;
}

/** <head> tags for /mail (app page and sign-in page). */
function cbm_pwa_head() {
	?>
<link rel="manifest" href="<?php echo esc_attr( cbm_base() ); ?>/manifest.webmanifest">
<meta name="theme-color" content="#f6f8fc">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Chabad Mail">
<link rel="apple-touch-icon" href="<?php echo esc_url( cbm_pwa_icon( 'apple-touch-icon-v3.png' ) ); ?>">
<script>if ('serviceWorker' in navigator) addEventListener('load', function () { navigator.serviceWorker.register('<?php echo esc_js( cbm_base() ); ?>/sw.js', { scope: '<?php echo esc_js( cbm_base() ? cbm_base() : '/' ); ?>' }).catch(function () {}); });
window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); window.cbmInstall = e; document.documentElement.classList.add('cbm-can-install'); });</script>
	<?php
}
