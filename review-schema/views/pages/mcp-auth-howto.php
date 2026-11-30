<?php
/**
 * MCP Setup: "How to create the Authorization value" (D27).
 *
 * Included by views/pages/mcp-setup.php once per app tab, in the left
 * column below Generate prompt and "Prefer manual configuration?"; the
 * manual configuration links to it. Expects $rtrs_mcpa_id (the app key), $rtrs_mcpa_login
 * (the current user's login), $rtrs_mcpa_level (heading level, 3 or 4) and
 * $rtrs_mcpa_profile (the profile's application passwords URL).
 *
 * The commands carry the login only when it is shell-safe
 * (McpClientConfig::command_login()). The "Or create it here" helper (the
 * script in mcp-setup.php) first checks the pair with this site: one GET to
 * the REST route wp/v2/users/me (same origin, no cookies, the pair only in the
 * Authorization header; MCP-H1), and only when application passwords are
 * available (data-rtrs-mcp-auth-available). The Base64 value is then
 * calculated in the browser. Its fields sit outside any form; nothing is
 * saved or kept after the page is left.
 *
 * @package Rtrs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Rtrs\Abilities\McpClientConfig;

$rtrs_mcpa_h    = 4 === (int) $rtrs_mcpa_level ? 'h4' : 'h3';
$rtrs_mcpa_h2   = 'h3' === $rtrs_mcpa_h ? 'h4' : 'h5';
$rtrs_mcpa_base = 'rtrs-mcp-authhowto-' . sanitize_html_class( (string) $rtrs_mcpa_id );
$rtrs_mcpa_cmds = [
	[
		'os'    => 'unix',
		'label' => __( 'macOS / Linux — Terminal', 'review-schema' ),
		'cmd'   => McpClientConfig::unix_command( (string) $rtrs_mcpa_login ),
		'open'  => __( 'Open Terminal (Applications → Utilities), then paste the command, replace APPLICATION PASSWORD, press Enter.', 'review-schema' ),
		'aria'  => __( 'Copy the macOS / Linux command', 'review-schema' ),
		'icon'  => '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><rect x="2" y="4" width="20" height="16" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M6 9l3 3-3 3M11 15h6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
	],
	[
		'os'    => 'windows',
		'label' => __( 'Windows — PowerShell', 'review-schema' ),
		'cmd'   => McpClientConfig::powershell_command( (string) $rtrs_mcpa_login ),
		'open'  => __( 'Open PowerShell (Start → type PowerShell), then paste the command, replace APPLICATION PASSWORD, press Enter.', 'review-schema' ),
		'aria'  => __( 'Copy the Windows PowerShell command', 'review-schema' ),
		'icon'  => '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M5 3h16l-3 18H2z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M7 8l4 4-5 4M12 16h4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
	],
];
// MCP-H1: what the helper's check needs (WordPress's own checks; no new route).
$rtrs_mcpa_avail = wp_is_application_passwords_available() && wp_is_application_passwords_available_for_user( get_current_user_id() );
// MCP-H1.1: only the path (and a ?rest_route= query on plain permalinks) of the check URL; the browser puts its own origin in front.
$rtrs_mcpa_check = (string) wp_parse_url( rest_url( 'wp/v2/users/me' ), PHP_URL_PATH );
$rtrs_mcpa_query = (string) wp_parse_url( rest_url( 'wp/v2/users/me' ), PHP_URL_QUERY );
$rtrs_mcpa_check = ( '' !== $rtrs_mcpa_check ? $rtrs_mcpa_check : '/' ) . ( '' !== $rtrs_mcpa_query ? '?' . $rtrs_mcpa_query : '' );
$rtrs_mcpa_icons = [ 'svg' => [ 'viewbox' => true, 'width' => true, 'height' => true, 'aria-hidden' => true, 'focusable' => true ], 'rect' => [ 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true ], 'path' => [ 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true ] ];
?>
<section class="rtrs-mcps-auth" id="<?php echo esc_attr( $rtrs_mcpa_base ); ?>" aria-labelledby="<?php echo esc_attr( $rtrs_mcpa_base ); ?>-title" tabindex="-1" data-rtrs-mcp-auth>
	<<?php echo $rtrs_mcpa_h; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- h3 or h4. ?> class="rtrs-mcps-auth-title" id="<?php echo esc_attr( $rtrs_mcpa_base ); ?>-title"><?php esc_html_e( 'How to create the Authorization value', 'review-schema' ); ?></<?php echo $rtrs_mcpa_h; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- h3 or h4. ?>>
	<p><?php esc_html_e( 'Combine your username and an application password as username:password, encode it in Base64, and put it after “Authorization: Basic ”.', 'review-schema' ); ?></p>
	<ol class="rtrs-mcps-auth-steps">
		<li>
			<a href="<?php echo esc_url( $rtrs_mcpa_profile ); ?>"><?php esc_html_e( 'Create an application password', 'review-schema' ); ?></a>.
			<?php esc_html_e( 'Copy it exactly as shown, spaces included.', 'review-schema' ); ?>
		</li>
		<li>
			<?php esc_html_e( 'Run the command for your computer:', 'review-schema' ); ?>
			<div class="rtrs-mcps-cmds" data-rtrs-mcp-cmds>
				<?php foreach ( $rtrs_mcpa_cmds as $rtrs_mcpa_cmd ) : ?>
					<?php
					$rtrs_mcpa_cid   = $rtrs_mcpa_base . '-' . $rtrs_mcpa_cmd['os'];
					$rtrs_mcpa_parts = explode( McpClientConfig::COMMAND_SECRET, $rtrs_mcpa_cmd['cmd'], 2 );
					?>
					<div class="rtrs-mcps-cmd" data-rtrs-mcp-os="<?php echo esc_attr( $rtrs_mcpa_cmd['os'] ); ?>">
						<div class="rtrs-mcps-cmd-head">
							<span class="rtrs-mcps-cmd-icon"><?php echo wp_kses( $rtrs_mcpa_cmd['icon'], $rtrs_mcpa_icons ); ?></span>
							<span class="rtrs-mcps-cmd-label" id="<?php echo esc_attr( $rtrs_mcpa_cid ); ?>-label"><?php echo esc_html( $rtrs_mcpa_cmd['label'] ); ?></span>
							<span class="rtrs-mcps-cmd-yours" hidden><?php esc_html_e( 'Your computer', 'review-schema' ); ?></span>
							<button type="button" class="button button-small rtrs-mcps-cmd-copy" data-rtrs-mcp-copy-cmd="<?php echo esc_attr( $rtrs_mcpa_cid ); ?>" aria-describedby="<?php echo esc_attr( $rtrs_mcpa_cid ); ?>-label"><?php esc_html_e( 'Copy command', 'review-schema' ); ?></button>
						</div>
						<div class="rtrs-mcps-cmd-code" id="<?php echo esc_attr( $rtrs_mcpa_cid ); ?>" role="button" tabindex="0" aria-label="<?php echo esc_attr( $rtrs_mcpa_cmd['aria'] ); ?>" data-rtrs-mcp-command="<?php echo esc_attr( $rtrs_mcpa_cmd['cmd'] ); ?>"><code><?php echo esc_html( $rtrs_mcpa_parts[0] ); ?><mark><?php echo esc_html( McpClientConfig::COMMAND_SECRET ); ?></mark><?php echo esc_html( $rtrs_mcpa_parts[1] ?? '' ); ?></code></div>
						<p class="rtrs-mcps-cmd-open"><?php echo esc_html( $rtrs_mcpa_cmd['open'] ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>
		</li>
		<li><?php esc_html_e( 'Replace BASE64_OF_USERNAME_COLON_APPLICATION_PASSWORD in the config with the result.', 'review-schema' ); ?></li>
	</ol>
	<ul class="rtrs-mcps-auth-tips">
		<li><?php esc_html_e( 'Use printf, not echo (echo adds a newline and the value won’t work).', 'review-schema' ); ?></li>
		<li><?php esc_html_e( 'Keep the single quotes so spaces and special characters stay intact.', 'review-schema' ); ?></li>
	</ul>
	<p class="rtrs-mcps-auth-connector"><?php esc_html_e( 'Claude’s “Add custom connector” needs a public HTTPS site. For local or development sites, use Local MCP servers → Edit config with the setup above.', 'review-schema' ); ?></p>
	<p class="rtrs-mcps-warning"><?php esc_html_e( 'The Authorization value is your password in another form (base64 is not encryption). Keep it private.', 'review-schema' ); ?></p>
	<div class="rtrs-mcps-auth-helper" data-rtrs-mcp-auth-helper data-rtrs-mcp-auth-check="<?php echo esc_attr( $rtrs_mcpa_check ); ?>" data-rtrs-mcp-auth-uid="<?php echo esc_attr( (string) get_current_user_id() ); ?>" data-rtrs-mcp-auth-available="<?php echo $rtrs_mcpa_avail ? '1' : '0'; ?>">
		<<?php echo $rtrs_mcpa_h2; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- h4 or h5. ?> class="rtrs-mcps-auth-helper-title"><?php esc_html_e( 'Or create it here', 'review-schema' ); ?></<?php echo $rtrs_mcpa_h2; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- h4 or h5. ?>>
		<p class="rtrs-mcps-auth-field">
			<label for="<?php echo esc_attr( $rtrs_mcpa_base ); ?>-user"><?php esc_html_e( 'Username', 'review-schema' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $rtrs_mcpa_base ); ?>-user" class="regular-text" value="<?php echo esc_attr( (string) $rtrs_mcpa_login ); ?>" data-rtrs-mcp-auth-user data-rtrs-mcp-default="<?php echo esc_attr( (string) $rtrs_mcpa_login ); ?>" autocomplete="off" spellcheck="false">
		</p>
		<p class="rtrs-mcps-auth-field">
			<label for="<?php echo esc_attr( $rtrs_mcpa_base ); ?>-pass"><?php esc_html_e( 'Existing Application Password (Any One)', 'review-schema' ); ?></label>
			<input type="password" id="<?php echo esc_attr( $rtrs_mcpa_base ); ?>-pass" class="regular-text" value="" data-rtrs-mcp-auth-pass autocomplete="off" data-1p-ignore data-lpignore="true" spellcheck="false">
			<span class="rtrs-mcps-auth-local"><?php esc_html_e( 'Enter any previously created application password, if you remember it. You don\'t need to create a new one.', 'review-schema' ); ?></span>
		</p>
		<p><button type="button" class="button rtrs-mcps-auth-create" data-rtrs-mcp-auth-create><?php esc_html_e( 'Create value', 'review-schema' ); ?></button></p>
		<p class="rtrs-mcps-auth-field" data-rtrs-mcp-auth-out hidden>
			<label for="<?php echo esc_attr( $rtrs_mcpa_base ); ?>-result"><?php esc_html_e( 'Your Base64 value (use it in place of BASE64_OF_USERNAME_COLON_APPLICATION_PASSWORD)', 'review-schema' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $rtrs_mcpa_base ); ?>-result" class="large-text code rtrs-mcps-auth-result" value="" readonly data-rtrs-mcp-auth-result autocomplete="off" spellcheck="false">
			<button type="button" class="button button-small rtrs-mcps-cmd-copy" data-rtrs-mcp-copy-cmd="<?php echo esc_attr( $rtrs_mcpa_base ); ?>-result"><?php esc_html_e( 'Copy value', 'review-schema' ); ?></button>
		</p>
		<p class="rtrs-mcps-auth-nocheck" data-rtrs-mcp-auth-nocheck hidden><button type="button" class="button-link" data-rtrs-mcp-auth-nocheck-btn><?php esc_html_e( 'Create without checking', 'review-schema' ); ?></button></p>
		<p class="rtrs-mcps-auth-local"><?php esc_html_e( 'Checked with this site, then calculated in your browser. Nothing is saved.', 'review-schema' ); ?></p>
	</div>
	<p class="rtrs-mcps-auth-status" role="status" aria-live="polite" data-rtrs-mcp-auth-status></p>
</section>
