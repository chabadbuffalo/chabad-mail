<?php
/**
 * Chabad Mail without WordPress: the settings area at /admin/.
 * - /admin/options-general.php?page=cbm-setup  → Settings (the same page WordPress shows under Settings → Chabad Mail)
 * - /admin/admin-post.php                       → saves forms (the same handlers as in WordPress)
 * - /admin/users.php                            → people who can sign in
 * - /admin/reset.php                            → forgot password (a link by email)
 */
defined( 'CBM_SA_DIR' ) || exit;

$GLOBALS['menu'] = array();
$GLOBALS['cbm_sa_pages'] = array();
function cbm_sa_add_page( $hook, $slug, $title, $cb ) { $GLOBALS['cbm_sa_pages'][ $slug ] = array( 'hook' => $hook, 'title' => $title, 'cb' => $cb ); return $hook; }
function add_menu_page( $page_title, $menu_title, $cap, $slug, $cb = '', $icon = '', $pos = null ) { $GLOBALS['menu'][] = array( $menu_title, $cap, $slug, $page_title ); return cbm_sa_add_page( 'toplevel_page_' . $slug, $slug, $page_title, $cb ); }
function add_options_page( $page_title, $menu_title, $cap, $slug, $cb = '' ) { return cbm_sa_add_page( 'settings_page_' . $slug, $slug, $page_title, $cb ); }
function add_submenu_page( $parent, $page_title, $menu_title, $cap, $slug, $cb = '' ) { return cbm_sa_add_page( ( $parent ? 'admin' : 'admin' ) . '_page_' . $slug, $slug, $page_title, $cb ); }
function add_management_page( $page_title, $menu_title, $cap, $slug, $cb = '' ) { return cbm_sa_add_page( 'tools_page_' . $slug, $slug, $page_title, $cb ); }
function remove_menu_page( $slug ) { return false; }
function settings_errors() {}
function get_current_screen() { return null; }

/** Page frame: a top bar, then the page. */
function cbm_sa_admin_head( $title ) {
	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'X-Frame-Options: DENY' );
	header( 'Referrer-Policy: same-origin' );
	$me  = wp_get_current_user();
	$cur = basename( (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) );
	$css = home_url( '/sa/admin.css?ver=' . rawurlencode( CBM_SA_VER . '-' . @filemtime( CBM_SA_DIR . '/sa/admin.css' ) ) );
	?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title><?php echo esc_html( $title . ' · ' . get_bloginfo( 'name' ) ); ?></title>
<link rel="icon" href="<?php echo esc_url( get_site_icon_url() ); ?>">
<link rel="stylesheet" href="<?php echo esc_url( $css ); ?>">
<?php foreach ( $GLOBALS['cbm_sa_assets']['css'] as $u ) echo '<link rel="stylesheet" href="' . esc_url( $u ) . '">'; ?>
</head><body class="cbm-sa">
<header class="cbm-sa-top"><a class="brand" href="<?php echo esc_url( home_url( '/mail' ) ); ?>"><img src="<?php echo esc_url( get_site_icon_url() ); ?>" alt="" width="28" height="28"><span>Chabad Mail</span></a>
<?php if ( $me->exists() ) : ?><nav>
	<a href="<?php echo esc_url( home_url( '/mail' ) ); ?>">Open mail</a>
	<a href="<?php echo esc_url( admin_url( 'options-general.php?page=cbm-setup' ) ); ?>"<?php echo 'options-general.php' === $cur ? ' class="on"' : ''; ?>>Settings</a>
	<a href="<?php echo esc_url( admin_url( 'users.php' ) ); ?>"<?php echo 'users.php' === $cur ? ' class="on"' : ''; ?>>Who can sign in</a>
	<a href="<?php echo esc_url( wp_logout_url() ); ?>" title="<?php echo esc_attr( 'Signed in as ' . $me->display_name ); ?>">Sign out</a>
</nav><?php endif; ?></header>
<main class="cbm-sa-main">
<?php
}
function cbm_sa_admin_foot() {
	foreach ( $GLOBALS['cbm_sa_assets']['vars'] as $n => $v ) echo '<script>var ' . preg_replace( '/[^A-Za-z0-9_]/', '', $n ) . ' = ' . wp_json_encode( $v ) . ';</script>';
	foreach ( $GLOBALS['cbm_sa_assets']['js'] as $u ) echo '<script src="' . esc_url( $u ) . '"></script>';
	echo '</main><footer class="cbm-sa-foot">Chabad Mail ' . esc_html( defined( 'CBM_VER' ) ? CBM_VER : '' ) . ' · standalone</footer></body></html>';
}

/** Serve /admin/<file>. */
function cbm_sa_admin( $file ) {
	define( 'CBM_SA_ADMIN', true );
	if ( 'reset.php' === $file ) { cbm_sa_reset_page(); exit; }
	if ( ! is_user_logged_in() ) {
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) wp_die( 'Please sign in first.', 'Signed out', array( 'response' => 403 ) );
		wp_redirect( home_url( '/mail' ) . '?next=' . rawurlencode( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) );
		exit;
	}
	do_action( 'admin_menu', '' );
	do_action( 'admin_init' );
	if ( 'admin-post.php' === $file ) {
		$a = sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) );
		if ( '' === $a || ! has_action( 'admin_post_' . $a ) ) wp_die( 'Unknown action.', '', array( 'response' => 400 ) );
		do_action( 'admin_post_' . $a );
		wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup' ) );
		exit;
	}
	if ( 'users.php' === $file ) { cbm_sa_users_page(); exit; }
	$page = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
	if ( '' === $page || ! isset( $GLOBALS['cbm_sa_pages'][ $page ] ) ) { wp_redirect( admin_url( 'options-general.php?page=cbm-setup' ) ); exit; }
	$p = $GLOBALS['cbm_sa_pages'][ $page ];
	do_action( 'load-' . $p['hook'] );
	do_action( 'admin_enqueue_scripts', $p['hook'] );
	cbm_sa_admin_head( $p['title'] );
	if ( 'cbm-setup' === $page && isset( $_GET['welcome'] ) ) echo '<div class="notice notice-success"><p><strong>Chabad Mail is installed.</strong> Go through the checklist below; the important part is <a href="#outgoing">Outgoing mail</a>. Then <a href="' . esc_url( home_url( '/mail' ) ) . '">open Chabad Mail</a>.</p></div>';
	if ( is_callable( $p['cb'] ) ) call_user_func( $p['cb'] );
	cbm_sa_admin_foot();
	exit;
}

/* ---------- who can sign in ---------- */
function cbm_sa_users_page() {
	global $wpdb;
	$me = wp_get_current_user();
	$msg = ''; $bad = '';
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		check_admin_referer( 'cbm_sa_users' );
		$do = sanitize_key( $_POST['do'] ?? '' );
		$in = wp_unslash( $_POST );
		if ( 'add' === $do ) {
			$r = cbm_sa_add_user( (string) ( $in['name'] ?? '' ), (string) ( $in['email'] ?? '' ), (string) ( $in['pw'] ?? '' ) );
			if ( is_wp_error( $r ) ) $bad = $r->get_error_message(); else $msg = 'Added. They sign in at ' . preg_replace( '#^https?://#', '', home_url( '/mail' ) ) . ' with their email and the password you set; tell them the password in person or by phone.';
		} elseif ( 'remove' === $do ) {
			$id = (int) ( $in['id'] ?? 0 );
			if ( $id === $me->ID ) $bad = 'You can’t remove yourself.';
			elseif ( ! get_userdata( $id ) ) $bad = 'Not found.';
			else { $wpdb->delete( $wpdb->users, array( 'ID' => $id ) ); $wpdb->delete( $wpdb->usermeta, array( 'user_id' => $id ) ); unset( $GLOBALS['cbm_sa_users'][ $id ] ); $msg = 'Removed. They can’t sign in anymore.'; }
		} elseif ( 'pw' === $do ) {
			if ( ! wp_check_password( (string) ( $in['old'] ?? '' ), $me->user_pass ) ) $bad = 'Your current password isn’t right.';
			elseif ( strlen( (string) ( $in['new'] ?? '' ) ) < 10 ) $bad = 'The new password needs at least 10 characters.';
			else { $wpdb->update( $wpdb->users, array( 'user_pass' => wp_hash_password( (string) $in['new'] ) ), array( 'ID' => $me->ID ) ); unset( $GLOBALS['cbm_sa_users'][ $me->ID ] ); wp_set_auth_cookie( $me->ID, true ); $msg = 'Your password is changed. Other devices are signed out.'; }
		} elseif ( 'me' === $do ) {
			$name = sanitize_text_field( (string) ( $in['name'] ?? '' ) ); $email = sanitize_email( (string) ( $in['email'] ?? '' ) );
			$other = $email ? get_user_by( 'email', $email ) : false;
			if ( ! is_email( $email ) ) $bad = 'That email address doesn’t look right.';
			elseif ( $other && $other->ID !== $me->ID ) $bad = 'Someone else already uses that email.';
			else { $wpdb->update( $wpdb->users, array( 'display_name' => '' !== $name ? $name : $email, 'user_email' => $email, 'user_login' => strtolower( $email ) ), array( 'ID' => $me->ID ) ); $p = preg_split( '/\s+/', $name, 2 ); update_user_meta( $me->ID, 'first_name', $p[0] ?? '' ); update_user_meta( $me->ID, 'last_name', $p[1] ?? '' ); unset( $GLOBALS['cbm_sa_users'][ $me->ID ] ); $msg = 'Saved.'; }
		}
		$me = wp_get_current_user();
	}
	cbm_sa_admin_head( 'Who can sign in' );
	$users = get_users();
	?>
	<div class="wrap" style="max-width:860px">
	<h1>Who can sign in</h1>
	<?php if ( $msg ) echo '<div class="notice notice-success"><p>' . esc_html( $msg ) . '</p></div>'; if ( $bad ) echo '<div class="notice notice-error"><p>' . esc_html( $bad ) . '</p></div>'; ?>
	<p>Everyone here signs in at <a href="<?php echo esc_url( home_url( '/mail' ) ); ?>"><?php echo esc_html( preg_replace( '#^https?://#', '', home_url( '/mail' ) ) ); ?></a> with their email and own password, and can change these settings. Each person gets their own signature and notifications. For a shared team login instead, see <a href="<?php echo esc_url( admin_url( 'options-general.php?page=cbm-setup#team' ) ); ?>">Settings → Team sign-in</a>.</p>
	<table class="widefat striped"><thead><tr><th>Name</th><th>Email</th><th>Added</th><th></th></tr></thead><tbody>
	<?php foreach ( $users as $u ) : ?>
		<tr><td><strong><?php echo esc_html( $u->display_name ); ?></strong><?php echo $u->ID === $me->ID ? ' <span class="description">(you)</span>' : ''; ?></td><td><?php echo esc_html( $u->user_email ); ?></td><td><?php echo esc_html( $u->user_registered ? get_date_from_gmt( $u->user_registered, 'M j, Y' ) : '' ); ?></td>
		<td style="text-align:right"><?php if ( $u->ID !== $me->ID ) : ?><form method="post" onsubmit="return confirm('Remove <?php echo esc_js( $u->display_name ); ?>? They won’t be able to sign in.')"><?php wp_nonce_field( 'cbm_sa_users' ); ?><input type="hidden" name="do" value="remove"><input type="hidden" name="id" value="<?php echo (int) $u->ID; ?>"><button class="button" type="submit">Remove</button></form><?php endif; ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>

	<h2>Add someone</h2>
	<form method="post"><?php wp_nonce_field( 'cbm_sa_users' ); ?><input type="hidden" name="do" value="add">
	<table class="form-table" role="presentation">
	<tr><th scope="row"><label for="n">Name</label></th><td><input id="n" name="name" class="regular-text" required placeholder="Rabbi Levi Cohen"></td></tr>
	<tr><th scope="row"><label for="e">Email</label></th><td><input id="e" name="email" type="email" class="regular-text" required></td></tr>
	<tr><th scope="row"><label for="p">Password</label></th><td><input id="p" name="pw" type="text" class="regular-text code" required minlength="10" autocomplete="off" value="<?php echo esc_attr( wp_generate_password( 14, false ) ); ?>"><p class="description">At least 10 characters. A random one is filled in; they can change it after signing in (Who can sign in → Your password).</p></td></tr>
	</table><?php submit_button( 'Add', 'primary', 'submit', true ); ?></form>

	<h2>You</h2>
	<form method="post"><?php wp_nonce_field( 'cbm_sa_users' ); ?><input type="hidden" name="do" value="me">
	<table class="form-table" role="presentation">
	<tr><th scope="row"><label for="mn">Name</label></th><td><input id="mn" name="name" class="regular-text" value="<?php echo esc_attr( $me->display_name ); ?>"><p class="description">Used for “Hi, …” and who sent what.</p></td></tr>
	<tr><th scope="row"><label for="me">Email</label></th><td><input id="me" name="email" type="email" class="regular-text" value="<?php echo esc_attr( $me->user_email ); ?>"><p class="description">You sign in with it, and password-reset links go there.</p></td></tr>
	</table><?php submit_button( 'Save', 'secondary', 'submit', true ); ?></form>

	<h3>Your password</h3>
	<form method="post"><?php wp_nonce_field( 'cbm_sa_users' ); ?><input type="hidden" name="do" value="pw">
	<table class="form-table" role="presentation">
	<tr><th scope="row"><label for="o">Current password</label></th><td><input id="o" name="old" type="password" class="regular-text" autocomplete="current-password" required></td></tr>
	<tr><th scope="row"><label for="w">New password</label></th><td><input id="w" name="new" type="password" class="regular-text" autocomplete="new-password" minlength="10" required></td></tr>
	</table><?php submit_button( 'Change password', 'secondary', 'submit', true ); ?></form>
	</div>
	<?php
	cbm_sa_admin_foot();
}

/* ---------- forgot password: a link by email, good for one hour ---------- */
function cbm_sa_reset_page() {
	global $wpdb;
	$msg = ''; $bad = ''; $form = 'ask';
	$uid = (int) ( $_GET['u'] ?? 0 ); $key = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $_GET['k'] ?? '' ) );
	$valid = function () use ( $uid, $key ) {
		if ( ! $uid || '' === $key ) return false;
		$s = (array) get_user_meta( $uid, 'cbm_sa_reset', true );
		return ! empty( $s['h'] ) && (int) ( $s['exp'] ?? 0 ) > time() && hash_equals( $s['h'], hash_hmac( 'sha256', $key, wp_salt( 'reset' ) ) );
	};
	if ( $uid && $key ) $form = $valid() ? 'new' : 'expired';
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		$in = wp_unslash( $_POST );
		if ( 'new' === $form ) {
			if ( strlen( (string) ( $in['pw'] ?? '' ) ) < 10 ) $bad = 'The password needs at least 10 characters.';
			else {
				$wpdb->update( $wpdb->users, array( 'user_pass' => wp_hash_password( (string) $in['pw'] ) ), array( 'ID' => $uid ) );
				delete_user_meta( $uid, 'cbm_sa_reset' );
				unset( $GLOBALS['cbm_sa_users'][ $uid ] );
				$form = 'done';
			}
		} else {
			$ipk = 'cbm_sa_rst_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
			$n = (int) get_transient( $ipk );
			if ( $n >= 5 ) $bad = 'Too many tries. Please wait an hour.';
			else {
				set_transient( $ipk, $n + 1, HOUR_IN_SECONDS );
				$u = get_user_by( 'email', sanitize_email( (string) ( $in['email'] ?? '' ) ) );
				if ( $u ) {
					$k = wp_generate_password( 32, false );
					update_user_meta( $u->ID, 'cbm_sa_reset', array( 'h' => hash_hmac( 'sha256', $k, wp_salt( 'reset' ) ), 'exp' => time() + HOUR_IN_SECONDS ) );
					$link = admin_url( 'reset.php?u=' . $u->ID . '&k=' . $k );
					wp_mail( $u->user_email, 'Chabad Mail: choose a new password', "Someone (hopefully you) asked to reset the Chabad Mail password for " . $u->user_email . ".\n\nChoose a new password here (the link works for one hour):\n" . $link . "\n\nIf you didn't ask, ignore this email; nothing changes." );
				}
				$msg = 'If that email can sign in, a link to choose a new password is on its way. Check your inbox (and spam) in a few minutes.';
			}
		}
	}
	cbm_sa_admin_head( 'Reset password' );
	echo '<div class="wrap cbm-sa-narrow"><h1>Choose a new password</h1>';
	if ( $msg ) echo '<div class="notice notice-success"><p>' . esc_html( $msg ) . '</p></div>';
	if ( $bad ) echo '<div class="notice notice-error"><p>' . esc_html( $bad ) . '</p></div>';
	if ( 'done' === $form ) echo '<p>Your password is changed. <a class="button button-primary" href="' . esc_url( home_url( '/mail' ) ) . '">Sign in</a></p>';
	elseif ( 'new' === $form ) echo '<form method="post"><p><label for="pw">New password (at least 10 characters)</label><br><input id="pw" name="pw" type="password" class="regular-text" minlength="10" autocomplete="new-password" required autofocus></p><p><button class="button button-primary">Save password</button></p></form>';
	else {
		if ( 'expired' === $form ) echo '<div class="notice notice-error"><p>That link has expired or was already used. Ask for a new one below.</p></div>';
		if ( ! $msg ) echo '<form method="post" action="' . esc_url( admin_url( 'reset.php' ) ) . '"><p>Type the email you sign in with. We’ll send a link to choose a new password.</p><p><input name="email" type="email" class="regular-text" required autofocus placeholder="you@example.org"></p><p><button class="button button-primary">Send the link</button> &nbsp; <a href="' . esc_url( home_url( '/mail' ) ) . '">Back to sign in</a></p></form>';
		echo '<p class="description">No email arriving? Whoever runs the server can set a new password from the command line: <code>php cron.php password you@example.org</code></p>';
	}
	echo '</div>';
	cbm_sa_admin_foot();
}
