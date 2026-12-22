<?php
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CBM_COOKIE', 'cbm_s' );
define( 'CBM_SESSION_DAYS', 30 );
define( 'CBM_IP_TRIES', 5 );
define( 'CBM_DAY_TRIES', 30 );

function cbm_ip() {
	$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ( $_SERVER['REMOTE_ADDR'] ?? '' ); // origin only answers Cloudflare
	return substr( preg_replace( '/[^0-9a-fA-F:.]/', '', (string) $ip ), 0, 45 );
}
function cbm_pass_sig() { return substr( hash( 'sha256', (string) get_option( 'cbm_pass_hash', '' ) ), 0, 16 ); }

/** The password session for this request, or false. */
function cbm_session() {
	static $s = null;
	if ( null !== $s ) return $s;
	$s   = false;
	$tok = (string) ( $_COOKIE[ CBM_COOKIE ] ?? '' );
	if ( ! preg_match( '/^[A-Za-z0-9]{40}$/', $tok ) ) return $s;
	$all = (array) get_option( 'cbm_sessions', array() );
	$h   = hash( 'sha256', $tok );
	if ( ! isset( $all[ $h ] ) || $all[ $h ]['exp'] <= time() ) return $s;
	$uid = (int) ( $all[ $h ]['uid'] ?? 0 ); // a WordPress admin signed in on the app's own address (apphost.php)
	if ( $uid ? user_can( $uid, 'manage_options' ) : ( get_option( 'cbm_pass_hash' ) && $all[ $h ]['ps'] === cbm_pass_sig() ) ) {
		$s = array( 'hash' => $h, 'csrf' => hash_hmac( 'sha256', $tok, wp_salt( 'auth' ) ), 'uid' => $uid );
	}
	return $s;
}

/** REST permission: a WordPress admin (with nonce), or a password session sending its X-CBM-Token. */
function cbm_can() {
	if ( current_user_can( 'manage_options' ) ) return true;
	$s = cbm_session();
	return $s && hash_equals( $s['csrf'], (string) ( $_SERVER['HTTP_X_CBM_TOKEN'] ?? '' ) );
}

/** Per-user setting for WP users; one shared setting for the password sign-in. */
function cbm_pref( $key, $val = null ) {
	$uid = get_current_user_id();
	$opt = 'cbm_shared_' . preg_replace( '/^cbm_/', '', $key );
	if ( null === $val ) return $uid ? get_user_meta( $uid, $key, true ) : get_option( $opt, '' );
	return $uid ? update_user_meta( $uid, $key, $val ) : update_option( $opt, $val, false );
}

// Never let nginx/Cloudflare keep a copy of the mail API (password users have no WordPress cookie).
add_filter( 'rest_send_nocache_headers', function ( $v ) {
	return false !== strpos( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), 'cbmail' ) ? true : $v;
} );

function cbm_try_password( $user, $pw ) {
	$ipk = 'cbm_fail_' . md5( cbm_ip() );
	$ipn = (int) get_transient( $ipk );
	if ( $ipn >= CBM_IP_TRIES ) return 'wait'; // too many wrong tries from this address: 15 minutes off
	// 1) a WordPress admin signs in with their normal WordPress username (or email) and password
	if ( '' !== trim( $user ) && '' !== $pw ) {
		$wu = wp_authenticate( trim( $user ), $pw );
		if ( ! is_wp_error( $wu ) && user_can( $wu, 'manage_options' ) ) {
			delete_transient( $ipk );
			wp_set_current_user( $wu->ID );
			if ( cbm_on_app_host() ) { // the app's own address has no WordPress cookie: a Chabad Mail session that remembers this admin (apphost.php)
				$tok = wp_generate_password( 40, false, false );
				cbm_session_add( $tok, $wu->ID );
				cbm_set_cookie( $tok );
			} else {
				wp_set_auth_cookie( $wu->ID, true, is_ssl() );
			}
			return 'ok';
		}
	}
	// 2) the optional shared team sign-in (Settings → Chabad Mail)
	$hash = (string) get_option( 'cbm_pass_hash', '' );
	if ( '' === $hash ) { set_transient( $ipk, $ipn + 1, 15 * MINUTE_IN_SECONDS ); return $ipn + 1 >= CBM_IP_TRIES ? 'wait' : 'bad'; }
	$day = get_option( 'cbm_fail_all' );
	if ( ! is_array( $day ) || ( empty( $day['locked'] ) && $day['since'] < time() - DAY_IN_SECONDS ) || ( ! empty( $day['locked'] ) && $day['locked'] < time() ) ) {
		$day = array( 'n' => 0, 'since' => time(), 'locked' => 0 );
	}
	if ( $day['locked'] ) return 'locked';

	$user_ok = '' !== trim( $user ) && '' !== (string) get_option( 'cbm_user', '' ) && 0 === strcasecmp( trim( $user ), (string) get_option( 'cbm_user', '' ) );
	if ( '' !== $pw && wp_check_password( $pw, $hash ) && $user_ok ) {
		delete_transient( $ipk );
		$tok = wp_generate_password( 40, false, false );
		cbm_session_add( $tok );
		cbm_set_cookie( $tok );
		return 'ok';
	}

	set_transient( $ipk, $ipn + 1, 15 * MINUTE_IN_SECONDS );
	$day['n']++;
	if ( $day['n'] >= CBM_DAY_TRIES ) {
		$day['locked'] = time() + DAY_IN_SECONDS;
		wp_mail( get_option( 'admin_email' ), 'Chabad Mail sign-in locked for 24 hours',
			"Someone typed a wrong password " . CBM_DAY_TRIES . " times today at " . cbm_self() . ", so the password sign-in is switched off for 24 hours.\n\n"
			. ( defined( 'CBM_STANDALONE' ) ? "People with their own login can still sign in." : "WordPress admins can still use wp-admin → Mail." ) . "\n\nIf this wasn't you or your team, change the Mail password." );
	}
	update_option( 'cbm_fail_all', $day, false );
	return $ipn + 1 >= CBM_IP_TRIES ? 'wait' : 'bad';
}

add_action( 'init', 'cbm_front', 1 );
function cbm_front() {
	$p = rtrim( (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
	if ( cbm_on_app_host() ) { if ( '' !== $p ) return; } // the app's own address: the app is the front page
	elseif ( '/mail' !== $p ) return;
	elseif ( cbm_app_live() ) cbm_handoff(); // moved: send them to the app's own address, still signed in
	if ( cbm_on_app_host() && isset( $_GET['sso'] ) ) cbm_sso_in();
	nocache_headers();
	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'X-Frame-Options: DENY' );
	header( 'Referrer-Policy: same-origin' );
	$self = cbm_self();

	if ( isset( $_GET['signout'] ) ) {
		$s = cbm_session();
		if ( $s ) {
			$all = (array) get_option( 'cbm_sessions', array() );
			unset( $all[ $s['hash'] ] );
			update_option( 'cbm_sessions', $all, false );
		}
		cbm_set_cookie( '', time() - 3600 );
		wp_safe_redirect( $self . '?out=1', 303 );
		exit;
	}

	$err = '';
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		$r = cbm_try_password( (string) wp_unslash( $_POST['cbm_user'] ?? '' ), (string) wp_unslash( $_POST['cbm_pw'] ?? '' ) );
		if ( 'ok' === $r ) { wp_safe_redirect( cbm_front_next() ? cbm_front_next() : $self, 303 ); exit; }
		$err = array(
			'bad'    => 'That username or password isn’t right. Please try again.',
			'wait'   => 'Too many wrong tries. Please wait 15 minutes and try again.',
			'locked' => 'The team sign-in is paused for today after too many wrong passwords. Sign in with your ' . ( defined( 'CBM_STANDALONE' ) ? 'own email and password' : 'WordPress login' ) . ' instead.',
			'off'    => 'That username or password isn’t right. Please try again.',
		)[ $r ];
	}

	if ( cbm_on_app_host() ) { // no WordPress cookie on this address: everyone has a Chabad Mail session (admins get theirs from the hand-off)
		if ( $s = cbm_session() ) cbm_front_app( array_filter( array( 'token' => $s['csrf'], 'signout' => $self . '?signout=1', 'admin' => current_user_can( 'manage_options' ) ? admin_url() : '' ) ) );
		else cbm_front_login( $err, sanitize_text_field( wp_unslash( $_POST['cbm_user'] ?? '' ) ) );
		exit;
	}
	if ( current_user_can( 'manage_options' ) ) cbm_front_app( array_filter( array( 'nonce' => wp_create_nonce( 'wp_rest' ), 'admin' => defined( 'CBM_STANDALONE' ) ? admin_url( 'options-general.php?page=cbm-setup' ) : admin_url(), 'signout' => defined( 'CBM_STANDALONE' ) ? $self . '?signout=1' : '' ) ) ); // wp-admin → Mail now opens this page, so link to the dashboard
	elseif ( $s = cbm_session() ) cbm_front_app( array( 'token' => $s['csrf'], 'signout' => $self . '?signout=1' ) );
	else cbm_front_login( $err, sanitize_text_field( wp_unslash( $_POST['cbm_user'] ?? '' ) ) );
	exit;
}

/** After signing in, go back to the settings page that sent you here (standalone: /admin/…), if that is where you came from. */
function cbm_front_next() {
	$n = (string) wp_unslash( $_GET['next'] ?? '' );
	return preg_match( '~^/admin/[A-Za-z0-9._?=&%#/-]*$~', $n ) && false === strpos( $n, '//' ) ? home_url( $n ) : '';
}

function cbm_front_app( $extra ) {
	$u = plugin_dir_url( __FILE__ );
	$d = plugin_dir_path( __FILE__ );
	$c = array_merge( array( 'root' => cbm_on_app_host() ? 'https://' . cbm_app_host() . '/wp-json/cbmail/v1/' : esc_url_raw( rest_url( 'cbmail/v1/' ) ), 'base' => cbm_base(), 'title' => 'Chabad Mail' ), $extra );
	try { if ( function_exists( 'cbm_r_boot' ) ) $c['boot'] = cbm_r_boot(); } catch ( Throwable $e ) {}
	?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Chabad Mail</title>
<link rel="icon" href="<?php echo esc_url( function_exists( 'cbm_pwa_icon' ) ? cbm_pwa_icon( 'icon-192-v3.png' ) : get_site_icon_url( 192 ) ); ?>">
<?php if ( function_exists( 'cbm_pwa_head' ) ) cbm_pwa_head(); ?>
<link rel="stylesheet" href="<?php echo esc_url( $u . 'app.css?ver=' . filemtime( $d . 'app.css' ) ); ?>">
<style>html,body{margin:0;background:#f6f8fc}.cbm-front .cbm{height:100vh;height:100dvh}</style>
</head><body class="cbm-front">
<?php /* opening screen: goes away when the app draws itself */ ?>
<style>
#cbm-splash{position:fixed;inset:0;z-index:2147483000;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:24px;text-align:center;background:#f6f8fc;color:#3c1f2a;font:15px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;transition:opacity .25s}
#cbm-splash.out{opacity:0;pointer-events:none}
#cbm-splash img{width:56px;height:56px;border-radius:13px;box-shadow:0 6px 18px rgba(20,40,80,.18)}
#cbm-splash b{font-size:21px;font-weight:600;margin-top:14px;letter-spacing:-.2px}
#cbm-splash span{color:#6f6468;margin-top:4px}
#cbm-splash i{display:block;position:relative;width:150px;height:4px;border-radius:2px;background:#e4dfe3;margin-top:22px;overflow:hidden}
#cbm-splash i::after{content:"";position:absolute;top:0;bottom:0;left:-40%;width:40%;border-radius:2px;background:#8a1538;animation:cbm-splashk 1.1s ease-in-out infinite}
@keyframes cbm-splashk{to{left:100%}}
#cbm-splash small{position:absolute;left:0;right:0;bottom:calc(18px + env(safe-area-inset-bottom,0px));color:#6f6468;font-size:12px;opacity:.8}
</style>
<div id="cbm-splash" role="status"><img src="<?php echo esc_url( function_exists( 'cbm_pwa_icon' ) ? cbm_pwa_icon( 'icon-192-v3.png' ) : get_site_icon_url( 192 ) ); ?>" alt=""><b>Chabad Mail</b><span>Opening your mail…</span><i></i><small><?php echo esc_html( wp_specialchars_decode( get_bloginfo( "name" ), ENT_QUOTES ) ); ?></small></div>
<script>(function(){var s=document.getElementById('cbm-splash'),t0=Date.now();function done(){if(!s)return;var x=s;s=null;x.className='out';setTimeout(function(){x.remove();},300);}var iv=setInterval(function(){var l=document.querySelector('.cbm-loading');if(!l||!/^Loading/.test(l.textContent)||Date.now()-t0>10000){clearInterval(iv);done();}},80);})();</script>
<div id="cbm-app" class="cbm"><div class="cbm-loading">Loading mail…</div></div>
<script>var CBM = <?php echo wp_json_encode( $c ); ?>;</script>
<script src="<?php echo esc_url( $u . 'app.js?ver=' . filemtime( $d . 'app.js' ) ); ?>"></script>
</body></html>
<?php
}

function cbm_front_login( $err, $user = '' ) {
	$logo = wp_get_attachment_image_url( get_theme_mod( 'custom_logo' ), 'full' );
	$out  = isset( $_GET['out'] ) && ! $err;
	?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Sign in · Chabad Mail</title>
<link rel="icon" href="<?php echo esc_url( function_exists( 'cbm_pwa_icon' ) ? cbm_pwa_icon( 'icon-192-v3.png' ) : get_site_icon_url( 192 ) ); ?>">
<?php if ( function_exists( 'cbm_pwa_head' ) ) cbm_pwa_head(); ?>
<style>
:root { --maroon: #861f41; --maroon-d: #6a1733; --orange: #f26b21; --ink: #241a1e; --mut: #6f6468; --line: #e6dfe1; }
* { box-sizing: border-box; }
html, body { margin: 0; min-height: 100%; }
body { min-height: 100vh; min-height: 100dvh; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 32px 16px;
  font: 16px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: var(--ink);
  background-color: #f7f2ef;
  background-image: radial-gradient(900px 520px at 100% 0%, rgba(242,107,33,.16), transparent 65%), radial-gradient(900px 620px at 0% 100%, rgba(134,31,65,.14), transparent 65%);
  background-repeat: no-repeat; background-attachment: fixed; }
.card { width: 100%; max-width: 410px; background: #fff; border-radius: 22px; padding: 38px 36px 32px; text-align: center;
  box-shadow: 0 1px 2px rgba(60,20,35,.06), 0 12px 40px -8px rgba(60,20,35,.18); position: relative; overflow: hidden; }
.card::before { content: ""; position: absolute; inset: 0 0 auto 0; height: 5px; background: linear-gradient(90deg, var(--maroon), var(--orange)); }
.logo { width: 150px; height: auto; display: block; margin: 0 auto 20px; }
h1 { margin: 0; font-size: 28px; line-height: 1.2; letter-spacing: -.01em; color: var(--maroon); font-weight: 700; }
h1 span { display: inline-flex; vertical-align: -4px; margin-right: 8px; color: var(--orange); }
h1 svg { width: 28px; height: 28px; fill: currentColor; }
h1 span.ic img { width: 40px; height: 40px; border-radius: 10px; box-shadow: 0 0 0 1px rgba(0,0,0,.08); vertical-align: -10px; }
.sub { margin: 8px 0 26px; color: var(--mut); font-size: 15px; }
form { text-align: left; }
label { display: block; font-size: 14px; font-weight: 600; margin: 0 0 6px; }
.pw { position: relative; }
input.txt { display: block; width: 100%; height: 50px; padding: 0 16px; margin: 0 0 16px; font: inherit; font-size: 17px; color: var(--ink); background: #fbf9f8;
  border: 1.5px solid var(--line); border-radius: 12px; outline: 0; transition: border-color .15s, box-shadow .15s, background .15s; }
input.txt:focus { border-color: var(--maroon); background: #fff; box-shadow: 0 0 0 4px rgba(134,31,65,.12); }
.pw input { width: 100%; height: 50px; padding: 0 52px 0 16px; font: inherit; font-size: 17px; color: var(--ink); background: #fbf9f8;
  border: 1.5px solid var(--line); border-radius: 12px; outline: 0; transition: border-color .15s, box-shadow .15s, background .15s; }
.pw input:focus { border-color: var(--maroon); background: #fff; box-shadow: 0 0 0 4px rgba(134,31,65,.12); }
.pw button { position: absolute; right: 6px; top: 6px; width: 38px; height: 38px; border: 0; border-radius: 9px; background: none; color: var(--mut); cursor: pointer; display: grid; place-items: center; }
.pw button:hover { background: #f3eeec; color: var(--ink); }
.pw svg { width: 22px; height: 22px; fill: currentColor; }
.go { width: 100%; height: 50px; margin-top: 18px; border: 0; border-radius: 12px; background: var(--maroon); color: #fff; font: inherit; font-size: 16px; font-weight: 600; cursor: pointer; transition: background .15s, transform .05s; }
.go:hover { background: var(--maroon-d); }
.go:active { transform: translateY(1px); }
.go:focus-visible { outline: 3px solid rgba(242,107,33,.55); outline-offset: 2px; }
.msg { margin: 0 0 18px; padding: 11px 14px; border-radius: 10px; font-size: 14px; text-align: left; }
.msg.err { background: #fdecee; color: #8c1d2b; }
.msg.ok { background: #eef6ef; color: #1d5e2c; }
.foot { margin: 26px 0 0; padding-top: 18px; border-top: 1px solid var(--line); color: var(--mut); font-size: 13px; }
.foot a { color: var(--maroon); text-decoration: none; font-weight: 600; }
.foot a:hover { text-decoration: underline; }
@media (max-width: 420px) { .card { padding: 32px 22px 26px; border-radius: 18px; } .logo { width: 128px; } h1 { font-size: 25px; } }
</style>
</head><body>
<main class="card">
	<?php if ( $logo ) : ?><img class="logo" src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" width="150" height="117"><?php endif; ?>
	<h1><span class="ic"><img src="<?php echo esc_url( plugins_url( 'icons/icon-192-v3.png', __FILE__ ) ); ?>" alt="" width="44" height="44"></span>Chabad Mail</h1>
	<p class="sub">Sign in to read and send your email.</p>
	<?php if ( $err ) : ?><p class="msg err" role="alert"><?php echo esc_html( $err ); ?></p><?php elseif ( $out ) : ?><p class="msg ok" role="status">You’re signed out.</p><?php endif; ?>
	<form method="post" action="<?php echo esc_url( cbm_self() . ( cbm_front_next() ? '?next=' . rawurlencode( (string) wp_unslash( $_GET['next'] ) ) : '' ) ); ?>" autocomplete="on">
		<label for="cbm-user"><?php echo defined( 'CBM_STANDALONE' ) ? 'Email' : 'WordPress username or email'; ?></label>
		<input id="cbm-user" class="txt" name="cbm_user" type="text" value="<?php echo esc_attr( $user ); ?>" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required<?php echo $user ? '' : ' autofocus'; ?>>
		<label for="cbm-pw">Password</label>
		<div class="pw">
			<input id="cbm-pw" name="cbm_pw" type="password" autocomplete="current-password" required<?php echo $user ? ' autofocus' : ''; ?>>
			<button type="button" id="cbm-eye" aria-label="Show password"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg></button>
		</div>
		<button class="go" type="submit">Sign in</button>
	</form>
	<?php if ( defined( 'CBM_STANDALONE' ) ) : ?>
	<p class="foot"><?php echo esc_html( get_bloginfo( 'name' ) ); ?><br><a href="<?php echo esc_url( admin_url( 'reset.php' ) ); ?>">Forgot your password?</a></p>
	<?php else : ?>
	<p class="foot"><?php echo esc_html( get_bloginfo( 'name' ) ); ?><br><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( preg_replace( '/^www\./', '', (string) parse_url( home_url(), PHP_URL_HOST ) ) ); ?></a></p>
	<?php endif; ?>
</main>
<script>
(function () {
	var i = document.getElementById('cbm-pw'), b = document.getElementById('cbm-eye');
	b.onclick = function () { var s = i.type === 'password'; i.type = s ? 'text' : 'password'; b.setAttribute('aria-label', s ? 'Hide password' : 'Show password'); i.focus(); };
	document.querySelector('form').onsubmit = function () { var g = document.querySelector('.go'); g.disabled = true; g.textContent = 'Signing in…'; };
})();
</script>
</body></html>
<?php
}
