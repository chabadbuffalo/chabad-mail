<?php
/**
 * Chabad Mail without WordPress: the one-time installer. Shown while there is no config.php.
 * Asks for the database and the first person who signs in, writes config.php, makes the tables.
 */
defined( 'CBM_SA_DIR' ) || exit;

function cbm_sa_install_base() {
	$https = is_ssl();
	$host  = preg_replace( '/[^A-Za-z0-9.:\-\[\]]/', '', (string) ( $_SERVER['HTTP_HOST'] ?? 'localhost' ) );
	$path  = rtrim( str_replace( '\\', '/', dirname( (string) ( $_SERVER['SCRIPT_NAME'] ?? '/index.php' ) ) ), '/' );
	return array( ( $https ? 'https' : 'http' ) . '://' . $host, $path );
}
function cbm_sa_install_checks() {
	$c = array();
	$c[] = array( PHP_VERSION_ID >= 80000, 'PHP ' . PHP_VERSION, 'Chabad Mail needs PHP 8.0 or newer.' );
	foreach ( array( 'mysqli' => 'the database', 'openssl' => 'keeping passwords and Gmail keys encrypted', 'curl' => 'Gmail, notifications and sending through SMTP2GO / Amazon SES', 'mbstring' => 'names and subjects in Hebrew and other languages', 'dom' => 'cleaning up email HTML', 'json' => 'the app' ) as $ext => $why ) {
		$c[] = array( extension_loaded( $ext ), 'PHP extension: ' . $ext, 'Needed for ' . $why . '. Ask your host to turn it on.' );
	}
	$c[] = array( is_writable( CBM_SA_DIR ), 'This folder can be written to', 'Chabad Mail saves config.php and private files here. Let the web server write to ' . CBM_SA_DIR . ', or make config.php yourself from the text shown after you fill in the form.' );
	return $c;
}
function cbm_sa_installer() {
	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'X-Frame-Options: DENY' );
	list( $origin, $path ) = cbm_sa_install_base();
	$err = array(); $cfg_text = ''; $in = array();
	$path_ok = '' === $path || '/' === $path;
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && $path_ok ) {
		$in = array_map( function ( $v ) { return is_string( $v ) ? trim( $v ) : ''; }, $_POST );
		$need = array( 'org' => 'the name of your Chabad house', 'name' => 'your name', 'email' => 'your email', 'pw' => 'a password', 'db_name' => 'the database name', 'db_user' => 'the database user' );
		foreach ( $need as $k => $label ) if ( '' === ( $in[ $k ] ?? '' ) ) $err[] = 'Fill in ' . $label . '.';
		if ( ! empty( $in['email'] ) && ! is_email( $in['email'] ) ) $err[] = 'Your email doesn’t look right.';
		if ( ! empty( $in['pw'] ) && strlen( $in['pw'] ) < 10 ) $err[] = 'The password needs at least 10 characters.';
		$prefix = preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $in['prefix'] ?? 'cbm_' ) );
		if ( '' === $prefix ) $prefix = 'cbm_';
		if ( 'wp_' === strtolower( $prefix ) ) $err[] = 'Use a table prefix other than wp_ (that one belongs to WordPress).';
		$tz = in_array( $in['tz'] ?? '', timezone_identifiers_list(), true ) ? $in['tz'] : 'America/New_York';
		if ( ! $err ) {
			$db = new wpdb( $in['db_user'], (string) ( $_POST['db_pass'] ?? '' ), $in['db_name'], '' !== ( $in['db_host'] ?? '' ) ? $in['db_host'] : 'localhost', $prefix );
			if ( ! $db->ready ) $err[] = 'Could not open the database: ' . $db->last_error . '. Check the name, user, password and server.';
			elseif ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $prefix . 'users' ) ) && (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}users`" ) > 0 ) $err[] = 'This database already has a Chabad Mail with the table prefix “' . $prefix . '”. Put its config.php back, or choose another prefix for a new one.';
		}
		if ( ! $err ) {
			$key = bin2hex( random_bytes( 32 ) );
			$url = $origin;
			$cfg_text = "<?php\n// Chabad Mail (standalone) settings. Keep this file private: it has the database password and the secret key.\n"
				. "define( 'DB_NAME', " . var_export( $in['db_name'], true ) . " );\n"
				. "define( 'DB_USER', " . var_export( $in['db_user'], true ) . " );\n"
				. "define( 'DB_PASSWORD', " . var_export( (string) ( $_POST['db_pass'] ?? '' ), true ) . " );\n"
				. "define( 'DB_HOST', " . var_export( '' !== ( $in['db_host'] ?? '' ) ? $in['db_host'] : 'localhost', true ) . " );\n"
				. "\$table_prefix = " . var_export( $prefix, true ) . ";\n\n"
				. "// The address Chabad Mail lives at (no slash at the end). Change it only if you move to a new address.\n"
				. "define( 'CBM_SA_URL', " . var_export( $url, true ) . " );\n"
				. "// Secret key: signs sign-ins and encrypts saved passwords. Changing it signs everyone out and loses saved mail passwords.\n"
				. "define( 'CBM_SA_KEY', '" . $key . "' );\n\n"
				. "// Background jobs (scheduled emails, Gmail checks…) run after visits. With a server cron job running cron.php every minute or five, set this to false.\n"
				. "define( 'CBM_SA_HTTP_CRON', true );\n";
			if ( ! @file_put_contents( CBM_SA_DIR . '/config.php', $cfg_text, LOCK_EX ) ) {
				$err[] = 'Could not save config.php in ' . CBM_SA_DIR . '. Make a file named config.php there with the text below, then reload this page.';
			} else {
				@chmod( CBM_SA_DIR . '/config.php', 0640 );
				$cfg_text = '';
				require CBM_SA_DIR . '/config.php';
				$GLOBALS['wpdb'] = $db;
				cbm_sa_core_tables();
				update_option( 'blogname', $in['org'], true );
				update_option( 'admin_email', $in['email'], true );
				update_option( 'timezone_string', $tz, true );
				update_option( 'cbm_sa_installed', gmdate( 'Y-m-d H:i:s' ), false );
				$uid = cbm_sa_add_user( $in['name'], $in['email'], (string) $_POST['pw'] );
				if ( is_wp_error( $uid ) ) $err[] = $uid->get_error_message();
				else {
					$data = WP_CONTENT_DIR;
					if ( ! is_dir( $data ) ) wp_mkdir_p( $data );
					if ( ! is_file( $data . '/.htaccess' ) ) @file_put_contents( $data . '/.htaccess', "Require all denied\nDeny from all\n" );
					if ( ! is_file( $data . '/index.html' ) ) @file_put_contents( $data . '/index.html', '' );
					wp_set_auth_cookie( $uid, true, 0 === strpos( $url, 'https' ) );
					header( 'Location: ' . $url . '/admin/options-general.php?page=cbm-setup&welcome=1', true, 303 );
					exit;
				}
			}
		}
	}
	$checks = cbm_sa_install_checks();
	$v = function ( $k, $d = '' ) use ( $in ) { return esc_attr( $in[ $k ] ?? $d ); };
	?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Install Chabad Mail</title><link rel="stylesheet" href="sa/admin.css"></head><body class="cbm-sa">
<header class="cbm-sa-top"><span class="brand"><img src="cb-mail/icons/icon-192-v3.png" alt="" width="28" height="28" onerror="this.remove()"><span>Chabad Mail</span></span></header>
<main class="cbm-sa-main"><div class="wrap" style="max-width:720px">
<h1>Install Chabad Mail</h1>
<p>Chabad Mail runs on its own here, no WordPress needed. It takes one MySQL or MariaDB database (make an empty one in your hosting panel first) and about two minutes.</p>
<?php if ( ! $path_ok ) : ?>
	<div class="notice notice-error"><p><strong>Chabad Mail needs its own address</strong>, like <code>mail.yourdomain.org</code>, not a folder (<code><?php echo esc_html( $origin . $path ); ?></code>). In your hosting panel, add a subdomain, point it to this folder, and open that address instead.</p></div>
<?php endif; ?>
<?php if ( ! is_ssl() ) : ?>
	<div class="notice notice-warning"><p>This address is not on <strong>https</strong>. Turn on HTTPS for it first (a free Let’s Encrypt certificate, usually one click in your hosting panel), then open <code>https://<?php echo esc_html( preg_replace( '#^https?://#', '', $origin ) ); ?></code>. Phone notifications and the phone app only work on https.</p></div>
<?php endif; ?>
<h2 style="border:0;padding:0;margin-top:14px">This server</h2>
<table class="widefat striped"><tbody>
<?php foreach ( $checks as $x ) : ?><tr><td style="width:28px;font-size:18px"><?php echo $x[0] ? '<span style="color:#1e7a3c">✓</span>' : '<span style="color:#b3261e">✗</span>'; ?></td><td><strong><?php echo esc_html( $x[1] ); ?></strong><?php if ( ! $x[0] ) echo '<br><span class="description">' . esc_html( $x[2] ) . '</span>'; ?></td></tr><?php endforeach; ?>
</tbody></table>
<?php if ( $err ) echo '<div class="notice notice-error"><p>' . implode( '<br>', array_map( 'esc_html', $err ) ) . '</p></div>'; ?>
<?php if ( $cfg_text ) echo '<p><textarea class="large-text code" rows="16" readonly onclick="this.select()">' . esc_textarea( $cfg_text ) . '</textarea></p>'; ?>
<?php if ( $path_ok ) : ?>
<form method="post" autocomplete="off">
<h2>Your Chabad house</h2>
<table class="form-table" role="presentation">
<tr><th scope="row"><label for="org">Name</label></th><td><input id="org" name="org" class="regular-text" value="<?php echo $v( 'org' ); ?>" placeholder="Chabad of Springfield" required><p class="description">Shown on the sign-in page and as the sender name.</p></td></tr>
<tr><th scope="row"><label for="tz">Time zone</label></th><td><select id="tz" name="tz"><?php $cur = $in['tz'] ?? 'America/New_York'; foreach ( timezone_identifiers_list() as $z ) echo '<option' . ( $z === $cur ? ' selected' : '' ) . '>' . esc_html( $z ) . '</option>'; ?></select><p class="description">For scheduled emails and “sent at” times.</p></td></tr>
</table>
<h2>You (the first person who signs in)</h2>
<table class="form-table" role="presentation">
<tr><th scope="row"><label for="name">Your name</label></th><td><input id="name" name="name" class="regular-text" value="<?php echo $v( 'name' ); ?>" placeholder="Rabbi Levi Cohen" required></td></tr>
<tr><th scope="row"><label for="email">Email</label></th><td><input id="email" name="email" type="email" class="regular-text" value="<?php echo $v( 'email' ); ?>" required><p class="description">You sign in with it. Alerts go here too.</p></td></tr>
<tr><th scope="row"><label for="pw">Password</label></th><td><input id="pw" name="pw" type="password" class="regular-text" minlength="10" autocomplete="new-password" required><p class="description">At least 10 characters.</p></td></tr>
</table>
<h2>Database</h2>
<p class="description">From your hosting panel (Plesk: Databases; cPanel: MySQL Databases). Make an empty database and a user with all rights on it.</p>
<table class="form-table" role="presentation">
<tr><th scope="row"><label for="db_name">Database name</label></th><td><input id="db_name" name="db_name" class="regular-text code" value="<?php echo $v( 'db_name' ); ?>" required></td></tr>
<tr><th scope="row"><label for="db_user">Database user</label></th><td><input id="db_user" name="db_user" class="regular-text code" value="<?php echo $v( 'db_user' ); ?>" required></td></tr>
<tr><th scope="row"><label for="db_pass">Database password</label></th><td><input id="db_pass" name="db_pass" type="password" class="regular-text code" autocomplete="off"></td></tr>
<tr><th scope="row"><label for="db_host">Database server</label></th><td><input id="db_host" name="db_host" class="regular-text code" value="<?php echo $v( 'db_host', 'localhost' ); ?>"><p class="description">Almost always <code>localhost</code>.</p></td></tr>
<tr><th scope="row"><label for="prefix">Table prefix</label></th><td><input id="prefix" name="prefix" class="small-text code" value="<?php echo $v( 'prefix', 'cbm_' ); ?>"><p class="description">Keep <code>cbm_</code> unless the database is shared with something else that uses it.</p></td></tr>
</table>
<p class="submit"><button class="button button-primary" type="submit">Install Chabad Mail</button></p>
</form>
<?php if ( ! isset( $in['tz'] ) ) : ?><script>(function () { var s = document.getElementById('tz'); try { var z = Intl.DateTimeFormat().resolvedOptions().timeZone; if (z && s.querySelector('option[value="' + z + '"], option:not([value])')) { for (var i = 0; i < s.options.length; i++) if (s.options[i].text === z) { s.selectedIndex = i; break; } } } catch (e) {} })();</script><?php endif; ?>
<?php endif; ?>
</div></main></body></html>
<?php
}
