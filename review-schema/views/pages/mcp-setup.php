<?php
/**
 * MCP Setup admin page (D24).
 *
 * Connects Claude Code, Claude Desktop, Codex, Cursor or another MCP app to
 * this site through the MCP Adapter's default server (D18.1): a requirements
 * checklist (only when something is missing), app tabs, and per app a
 * generated setup prompt (Generate prompt, D23: an application password for
 * the current user, returned once by wp_ajax_rtrs_mcp_setup_prompt) or the
 * manual configuration (placeholders). The configuration and the prompt are
 * built in one place, McpClientConfig. A generated connection is remembered
 * per app without the password (McpConnections, D25): the tab shows its
 * saved setup with the placeholder and Regenerate (D25; it never revokes:
 * the older passwords that still work are listed, D25.2); no Disconnect and
 * no "Connected" card (D25.1): only a password revoked elsewhere shows once
 * as Disconnected. The "How to create the Authorization value" box
 * (views/pages/mcp-auth-howto.php, D27) is in the left column of each tab;
 * the manual configuration links to it. Above the tabs, the "AI app access" card (D26, D26.1):
 * the state and one button that does the opposite, saved at once by
 * administrators (McpAccessSave; a plain form without JavaScript); while MCP
 * is off, Generate / Regenerate are disabled. Right above that card, while the
 * MCP Adapter is not ready, the MCP Adapter notice (D24.1, McpAdapterNotice;
 * shown only on this page, not dismissible); the checklist then leaves out
 * its MCP Adapter item.
 * Below the tabs, the one "Ready-to-use prompt" (D32, McpStarterPrompt):
 * "Discover SchemaEngine AI" with this site's home_url( '/' ), copied with
 * the page's Copy handler; no prompt and no Copy without a valid address.
 * No password is ever in this HTML.
 *
 * @package Rtrs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Rtrs\Abilities\McpAccess;
use Rtrs\Abilities\McpClientConfig;
use Rtrs\Abilities\McpConnections;
use Rtrs\Abilities\McpStarterPrompt;
use Rtrs\Controllers\Admin\McpAccessSave;
use Rtrs\Controllers\Admin\McpAdapterNotice;
use Rtrs\Controllers\Ajax\McpSetupPrompt;

$rtrs_mcps_user     = wp_get_current_user();
$rtrs_mcps_apps     = McpClientConfig::apps();
$rtrs_mcps_key      = McpClientConfig::server_key();
$rtrs_mcps_url      = McpClientConfig::server_url();
$rtrs_mcps_reqs     = McpSetupPrompt::requirements( $rtrs_mcps_user );
$rtrs_mcps_missing  = array_values( array_filter( $rtrs_mcps_reqs, static fn( $item ) => ! $item['ok'] ) );
$rtrs_mcps_blocked  = $rtrs_mcps_missing ? $rtrs_mcps_missing[0]['message'] : '';
// D24.1: while the MCP Adapter notice shows, the checklist leaves out its MCP Adapter item (Generate stays blocked).
$rtrs_mcps_notice = (bool) McpAdapterNotice::get_setup_notice();
$rtrs_mcps_list   = $rtrs_mcps_notice ? array_values( array_filter( $rtrs_mcps_reqs, static fn( $item ) => 'adapter' !== $item['key'] ) ) : $rtrs_mcps_reqs;
// D26.1: AI app access. Off: the tabs and saved setups stay, Generate / Regenerate are disabled with the reason.
$rtrs_mcps_mcp_on   = McpAccess::enabled();
$rtrs_mcps_override = McpAccess::override();
$rtrs_mcps_admin    = current_user_can( McpAccess::CAPABILITY );
$rtrs_mcps_texts    = McpAccess::texts( $rtrs_mcps_mcp_on );
$rtrs_mcps_result   = isset( $_GET[ McpAccessSave::RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ McpAccessSave::RESULT ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the notice text.
$rtrs_mcps_docs     = admin_url( 'admin.php?page=' . \Rtrs\Controllers\Admin\AdminSettings::MCP_PAGE_SLUG );
$rtrs_mcps_profile  = admin_url( 'profile.php#application-passwords-section' );
// D27: the Authorization how-to box (views/pages/mcp-auth-howto.php), included per tab.
$rtrs_mcpa_login   = $rtrs_mcps_user->user_login;
$rtrs_mcpa_profile = $rtrs_mcps_profile;
$rtrs_mcps_is_https = 'https' === wp_parse_url( $rtrs_mcps_url, PHP_URL_SCHEME );
// The user's own saved connections (D25), with their live state; a revoked password shows "Disconnected" once.
$rtrs_mcps_conns = [];
foreach ( array_keys( $rtrs_mcps_apps ) as $rtrs_mcps_app ) {
	$rtrs_mcps_conns[ $rtrs_mcps_app ] = McpConnections::status( get_current_user_id(), $rtrs_mcps_app );
}
$rtrs_mcps_connected = array_keys( array_filter( $rtrs_mcps_conns, static fn( $c ) => $c && 'connected' === $c['state'] ) );
// D32: the one "Ready-to-use prompt", built per view with this site's current address ('' without one: no prompt, no Copy).
$rtrs_mcps_starter = McpStarterPrompt::text( McpStarterPrompt::site_url() );
?>
<div class="wpwrap rtrs-settings">
	<?php require_once RTRS_PATH . 'views/setting-sections/settings-header.php'; ?>
	<div id="rtrs-mcp-setup" class="rtrs-mcps"<?php echo $rtrs_mcps_mcp_on ? '' : ' data-rtrs-mcp-off="1"'; ?> data-rtrs-mcp-apps data-rtrs-mcp-user="<?php echo esc_attr( (string) get_current_user_id() ); ?>" data-rtrs-mcp-nonce="<?php echo esc_attr( wp_create_nonce( McpSetupPrompt::ACTION ) ); ?>" data-rtrs-mcp-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">

		<header id="setup" class="rtrs-mcps-hero">
			<h1><?php esc_html_e( 'Connect SchemaEngine AI to your AI app', 'review-schema' ); ?></h1>
			<p>
				<?php esc_html_e( 'Ask Claude or another AI app to check and fix your schema, SEO, AEO and GEO, and to manage your reviews — you approve every change.', 'review-schema' ); ?>
				<a href="<?php echo esc_url( $rtrs_mcps_docs . '#rtrs-mcp-overview' ); ?>"><?php esc_html_e( 'What is MCP?', 'review-schema' ); ?></a>
			</p>
		</header>

		<?php if ( $rtrs_mcps_missing ) : ?>
			<section class="rtrs-mcps-reqs" aria-labelledby="rtrs-mcps-reqs-title">
				<h2 id="rtrs-mcps-reqs-title"><?php esc_html_e( 'Before you connect', 'review-schema' ); ?></h2>
				<ul>
					<?php foreach ( $rtrs_mcps_list as $rtrs_mcps_item ) : ?>
						<li class="rtrs-mcps-req <?php echo $rtrs_mcps_item['ok'] ? 'is-ok' : 'is-missing'; ?>" data-rtrs-mcp-req="<?php echo esc_attr( $rtrs_mcps_item['key'] ); ?>">
							<span class="rtrs-mcps-req-icon" aria-hidden="true"><?php echo $rtrs_mcps_item['ok'] ? '✓' : '✗'; ?></span>
							<span class="screen-reader-text"><?php echo $rtrs_mcps_item['ok'] ? esc_html__( 'Done:', 'review-schema' ) : esc_html__( 'Missing:', 'review-schema' ); ?></span>
							<span class="rtrs-mcps-req-body">
								<strong><?php echo esc_html( $rtrs_mcps_item['label'] ); ?></strong>
								<?php if ( ! $rtrs_mcps_item['ok'] ) : ?>
									<span class="rtrs-mcps-req-msg"><?php echo esc_html( $rtrs_mcps_item['message'] ); ?></span>
									<?php if ( '' !== $rtrs_mcps_item['fix_url'] ) : ?>
										<?php $rtrs_mcps_ext = 0 !== strpos( $rtrs_mcps_item['fix_url'], admin_url() ); ?>
										<a class="rtrs-mcps-req-fix" href="<?php echo esc_url( $rtrs_mcps_item['fix_url'] ); ?>"<?php echo $rtrs_mcps_ext ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html( $rtrs_mcps_item['fix_label'] ); ?><?php if ( $rtrs_mcps_ext ) : ?><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'review-schema' ); ?></span><?php endif; ?></a>
									<?php endif; ?>
								<?php endif; ?>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>

		<?php if ( $rtrs_mcps_notice ) : ?>
			<div id="rtrs-mcp-notice-root" class="rtrs-mcps-notice"></div>
		<?php endif; ?>

		<section id="rtrs-mcp-access" class="rtrs-mcps-access" aria-labelledby="rtrs-mcp-access-title">
			<h2 id="rtrs-mcp-access-title"><?php esc_html_e( 'AI app access', 'review-schema' ); ?></h2>
			<?php if ( '' !== $rtrs_mcps_override ) : ?>
				<p class="rtrs-mcps-access-state"><strong><?php echo esc_html( McpAccess::config_text( $rtrs_mcps_override ) ); ?></strong> <span><?php echo esc_html( $rtrs_mcps_texts['text'] ); ?></span></p>
			<?php else : ?>
				<p class="rtrs-mcps-access-state" data-rtrs-mcp-access-state><strong><?php echo esc_html( $rtrs_mcps_texts['state'] ); ?></strong> <span><?php echo esc_html( $rtrs_mcps_texts['text'] ); ?></span></p>
				<?php if ( $rtrs_mcps_admin ) : ?>
					<form class="rtrs-mcps-access-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-rtrs-mcp-access data-rtrs-mcp-confirm="<?php echo esc_attr( McpAccess::texts( true )['confirm'] ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( McpAccessSave::ACTION ); ?>">
						<?php wp_nonce_field( McpAccessSave::ACTION, '_wpnonce', false ); ?>
						<button type="submit" name="enabled" value="<?php echo $rtrs_mcps_mcp_on ? '0' : '1'; ?>" class="button<?php echo $rtrs_mcps_mcp_on ? '' : ' button-primary'; ?> rtrs-mcps-access-btn" data-rtrs-mcp-busy="<?php echo esc_attr( $rtrs_mcps_texts['busy'] ); ?>"><?php echo esc_html( $rtrs_mcps_texts['button'] ); ?></button>
						<span class="rtrs-mcps-access-status" role="status" aria-live="polite"><?php echo in_array( $rtrs_mcps_result, [ 'saved', 'unchanged' ], true ) ? esc_html( 'saved' === $rtrs_mcps_result ? ( $rtrs_mcps_mcp_on ? __( 'Saved: AI apps can use SchemaEngine AI.', 'review-schema' ) : __( 'Saved: AI apps can’t see SchemaEngine AI’s tools.', 'review-schema' ) ) : __( 'Nothing changed.', 'review-schema' ) ) : ''; ?></span>
					</form>
				<?php endif; ?>
			<?php endif; ?>
			<p class="rtrs-mcps-access-last"><?php echo esc_html( $rtrs_mcps_admin ? McpAccess::last_change_text() : __( 'Only administrators can change this.', 'review-schema' ) ); ?></p>
		</section>

		<p class="rtrs-mcps-summary"<?php echo $rtrs_mcps_connected ? '' : ' hidden'; ?>>
			<strong><?php /* translators: Label before the list of AI apps a setup prompt was generated for (saved setups), e.g. "Generated prompt: Claude Desktop, Codex". */ esc_html_e( 'Generated prompt:', 'review-schema' ); ?></strong>
			<span class="rtrs-mcps-summary-list"><?php foreach ( $rtrs_mcps_connected as $rtrs_mcps_i => $rtrs_mcps_app ) : ?><?php echo $rtrs_mcps_i ? ', ' : ''; ?><a href="#rtrs-mcp-tab-<?php echo esc_attr( $rtrs_mcps_app ); ?>" data-rtrs-mcp-goto="<?php echo esc_attr( $rtrs_mcps_app ); ?>"><?php echo esc_html( $rtrs_mcps_apps[ $rtrs_mcps_app ] ); ?></a><?php endforeach; ?></span>
		</p>

		<div class="rtrs-mcps-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Your AI app', 'review-schema' ); ?>">
			<?php
			$rtrs_mcps_first = true;
			foreach ( $rtrs_mcps_apps as $rtrs_mcps_app => $rtrs_mcps_label ) :
				?>
				<button type="button" class="rtrs-mcps-tab" role="tab" id="rtrs-mcp-tab-<?php echo esc_attr( $rtrs_mcps_app ); ?>" aria-controls="rtrs-mcp-panel-<?php echo esc_attr( $rtrs_mcps_app ); ?>" aria-selected="<?php echo $rtrs_mcps_first ? 'true' : 'false'; ?>" tabindex="<?php echo $rtrs_mcps_first ? '0' : '-1'; ?>" data-rtrs-mcp-app="<?php echo esc_attr( $rtrs_mcps_app ); ?>"><?php echo esc_html( $rtrs_mcps_label ); ?></button>
				<?php
				$rtrs_mcps_first = false;
			endforeach;
			?>
		</div>

		<?php
		$rtrs_mcps_first = true;
		foreach ( $rtrs_mcps_apps as $rtrs_mcps_app => $rtrs_mcps_label ) :
			$rtrs_mcps_name = 'other' === $rtrs_mcps_app ? __( 'another AI app', 'review-schema' ) : McpClientConfig::app_name( $rtrs_mcps_app );
			$rtrs_mcps_id   = esc_attr( $rtrs_mcps_app );
			$rtrs_mcps_conn = $rtrs_mcps_conns[ $rtrs_mcps_app ];
			$rtrs_mcps_on   = $rtrs_mcps_conn && 'connected' === $rtrs_mcps_conn['state'];
			// The saved setup, rebuilt now (current server key and URL) with the placeholder instead of the password.
			$rtrs_mcps_saved = $rtrs_mcps_on ? McpClientConfig::prompt( $rtrs_mcps_app, $rtrs_mcps_conn['username'] ) : '';
			?>
			<div class="rtrs-mcps-panel" role="tabpanel" id="rtrs-mcp-panel-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>" aria-labelledby="rtrs-mcp-tab-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>" tabindex="0" data-rtrs-mcp-connected="<?php echo $rtrs_mcps_on ? '1' : '0'; ?>"<?php echo $rtrs_mcps_first ? '' : ' hidden'; ?>>
				<?php if ( $rtrs_mcps_conn && 'disconnected' === $rtrs_mcps_conn['state'] ) : ?>
					<p class="rtrs-mcps-conn is-disconnected" id="rtrs-mcp-conn-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>" role="status"><?php echo esc_html( McpConnections::status_text( $rtrs_mcps_conn ) ); ?></p>
				<?php endif; ?>
				<div class="rtrs-mcps-cols">
					<div class="rtrs-mcps-left">
						<h2>
							<?php
							/* translators: %s: AI app name, e.g. Claude Code, or "another AI app". */
							echo esc_html( sprintf( __( 'Connect this site to %s', 'review-schema' ), $rtrs_mcps_name ) );
							?>
						</h2>
						<p>
							<?php
							/* translators: %s: AI app name, e.g. Claude Code, or "another AI app". */
							echo esc_html( sprintf( __( 'Paste this prompt into %s to connect your site. An application password for your account will be created for the connection.', 'review-schema' ), 'other' === $rtrs_mcps_app ? __( 'your app', 'review-schema' ) : $rtrs_mcps_name ) );
							?>
						</p>
						<form class="rtrs-mcps-generate" data-rtrs-mcp-generate="<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>"<?php echo $rtrs_mcps_blocked ? ' data-rtrs-mcp-blocked="1"' : ''; ?>>
							<p>
								<label>
									<input type="checkbox" data-rtrs-mcp-consent<?php echo $rtrs_mcps_blocked || ! $rtrs_mcps_mcp_on ? ' disabled' : ''; ?>>
									<span><?php esc_html_e( 'I understand that Generate prompt will create an application password for my account on this site. It works like a password: keep the prompt private.', 'review-schema' ); ?></span>
								</label>
							</p>
							<?php if ( $rtrs_mcps_blocked ) : ?>
								<p class="rtrs-mcps-blocked" id="rtrs-mcp-blocked-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>">
									<?php
									/* translators: %s: what is missing, e.g. "The MCP Adapter plugin is not installed." */
									echo esc_html( sprintf( __( 'Generate prompt is not available yet: %s', 'review-schema' ), $rtrs_mcps_blocked ) );
									?>
								</p>
							<?php endif; ?>
							<p class="rtrs-mcps-blocked rtrs-mcps-off-note" id="rtrs-mcp-off-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>"<?php echo $rtrs_mcps_mcp_on ? ' hidden' : ''; ?>><?php echo esc_html( McpAccess::off_text() ); ?></p>
							<p class="rtrs-mcps-actions">
								<button type="submit" class="button button-primary rtrs-mcps-generate-btn" disabled<?php echo $rtrs_mcps_blocked || ! $rtrs_mcps_mcp_on ? ' aria-describedby="' . ( $rtrs_mcps_blocked ? 'rtrs-mcp-blocked-' : 'rtrs-mcp-off-' ) . $rtrs_mcps_id . '"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>>
									<span class="rtrs-mcps-btn-label"><?php echo $rtrs_mcps_on ? esc_html__( 'Regenerate prompt', 'review-schema' ) : esc_html__( 'Generate prompt', 'review-schema' ); ?></span>
								</button>
								<span class="rtrs-mcps-status" role="status" aria-live="polite"></span>
							</p>
						</form>
						<p>
							<button type="button" class="button-link rtrs-mcps-manual-toggle" aria-expanded="false" aria-controls="rtrs-mcp-manual-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>" data-rtrs-mcp-label-open="<?php esc_attr_e( 'Prefer manual configuration?', 'review-schema' ); ?>" data-rtrs-mcp-label-close="<?php esc_attr_e( 'Use the setup prompt instead', 'review-schema' ); ?>"><?php esc_html_e( 'Prefer manual configuration?', 'review-schema' ); ?></button>
						</p>
						<?php
						// D27: how to make the Authorization value (manual setup, or a saved setup with the placeholder).
						$rtrs_mcpa_id    = $rtrs_mcps_app;
						$rtrs_mcpa_level = 3;
						require RTRS_PATH . 'views/pages/mcp-auth-howto.php';
						?>
					</div>

					<div class="rtrs-mcps-right">
						<div class="rtrs-mcps-promptview" id="rtrs-mcp-promptview-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>">
							<div class="rtrs-mcps-code">
								<button type="button" class="button button-small rtrs-mcps-copy" data-rtrs-mcp-copy="rtrs-mcp-prompt-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>"<?php echo $rtrs_mcps_on ? '' : ' hidden'; ?>><?php esc_html_e( 'Copy', 'review-schema' ); ?></button>
								<p class="rtrs-mcps-placeholder"<?php echo $rtrs_mcps_on ? ' hidden' : ''; ?>><?php esc_html_e( 'Your setup prompt will appear here after you generate it.', 'review-schema' ); ?></p>
								<pre class="rtrs-mcps-prompt" id="rtrs-mcp-prompt-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>" tabindex="0" aria-label="<?php esc_attr_e( 'Setup prompt', 'review-schema' ); ?>"<?php echo $rtrs_mcps_on ? ' data-rtrs-mcp-saved="1"' : ' hidden'; ?>><?php echo esc_html( $rtrs_mcps_saved ); ?></pre>
							</div>
							<p class="rtrs-mcps-note rtrs-mcps-saved-note"<?php echo $rtrs_mcps_on ? '' : ' hidden'; ?>><?php esc_html_e( 'Your password was shown once when you generated this. To get a new one, click Regenerate.', 'review-schema' ); ?> <a href="<?php echo esc_url( $rtrs_mcps_profile ); ?>"><?php esc_html_e( 'Manage or revoke in your profile', 'review-schema' ); ?></a></p>
							<p class="rtrs-mcps-warning rtrs-mcps-result-note" hidden>
								<?php esc_html_e( 'This prompt contains a password. Don’t share it. You can revoke it any time under', 'review-schema' ); ?>
								<a href="<?php echo esc_url( $rtrs_mcps_profile ); ?>"><?php esc_html_e( 'Users → Profile → Application Passwords', 'review-schema' ); ?></a>.
							</p>
							<?php [ $rtrs_mcps_older, $rtrs_mcps_older_lines ] = McpConnections::older_note( $rtrs_mcps_app, $rtrs_mcps_on ? $rtrs_mcps_conn['previous'] : [] ); ?>
							<div class="rtrs-mcps-note rtrs-mcps-older"<?php echo '' !== $rtrs_mcps_older ? '' : ' hidden'; ?>>
								<p class="rtrs-mcps-older-text"><?php echo esc_html( $rtrs_mcps_older ); ?></p>
								<ul class="rtrs-mcps-older-list">
									<?php foreach ( $rtrs_mcps_older_lines as $rtrs_mcps_line ) : ?>
										<li><?php echo esc_html( $rtrs_mcps_line ); ?></li>
									<?php endforeach; ?>
								</ul>
								<p><a href="<?php echo esc_url( $rtrs_mcps_profile ); ?>"><?php esc_html_e( 'Manage or revoke in your profile', 'review-schema' ); ?></a></p>
							</div>
						</div>

						<div class="rtrs-mcps-manual" id="rtrs-mcp-manual-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>" hidden>
							<h3><?php esc_html_e( 'Manual configuration', 'review-schema' ); ?></h3>
							<ol>
								<li>
									<?php esc_html_e( 'Create an application password: log in with the account the AI app should use, open', 'review-schema' ); ?>
									<a href="<?php echo esc_url( $rtrs_mcps_profile ); ?>"><?php esc_html_e( 'Users → Profile → Application Passwords', 'review-schema' ); ?></a>,
									<?php esc_html_e( 'enter a name and click “Add Application Password”. Copy it: WordPress shows it only once.', 'review-schema' ); ?>
								</li>
								<li><?php echo esc_html( McpClientConfig::where( $rtrs_mcps_app ) ); ?></li>
								<li>
									<?php
									echo wp_kses(
										sprintf(
											/* translators: %s: link "How to create the Authorization value" to the box in the left column. */
											__( 'Add the server below, with your Authorization value in place of BASE64_OF_USERNAME_COLON_APPLICATION_PASSWORD (see %s).', 'review-schema' ),
											'<a href="#rtrs-mcp-authhowto-' . $rtrs_mcps_id . '" data-rtrs-mcp-goto-auth>' . esc_html__( 'How to create the Authorization value', 'review-schema' ) . '</a>'
										),
										[
											'a' => [
												'href'                    => true,
												'data-rtrs-mcp-goto-auth' => true,
											],
										]
									);
									?>
								</li>
								<li><?php echo esc_html( McpClientConfig::check( $rtrs_mcps_app ) ); ?></li>
							</ol>
							<?php if ( 'other' === $rtrs_mcps_app ) : ?>
								<dl class="rtrs-mcps-details">
									<dt><?php esc_html_e( 'Server URL', 'review-schema' ); ?></dt><dd><code><?php echo esc_html( $rtrs_mcps_url ); ?></code></dd>
									<dt><?php esc_html_e( 'Username', 'review-schema' ); ?></dt><dd><code><?php echo esc_html( McpClientConfig::USERNAME_PLACEHOLDER ); ?></code></dd>
									<dt><?php esc_html_e( 'Application password', 'review-schema' ); ?></dt><dd><code><?php echo esc_html( McpClientConfig::PASSWORD_PLACEHOLDER ); ?></code></dd>
									<dt><?php esc_html_e( 'Server name', 'review-schema' ); ?></dt><dd><code><?php echo esc_html( $rtrs_mcps_key ); ?></code></dd>
									<dt><?php esc_html_e( 'Authorization header', 'review-schema' ); ?></dt><dd><code><?php echo esc_html( McpClientConfig::AUTH_PLACEHOLDER ); ?></code></dd>
								</dl>
							<?php endif; ?>
							<?php foreach ( McpClientConfig::blocks( $rtrs_mcps_app, McpClientConfig::AUTH_PLACEHOLDER ) as $rtrs_mcps_block ) : ?>
								<?php $rtrs_mcps_block_id = 'rtrs-mcp-config-' . $rtrs_mcps_app . '-' . $rtrs_mcps_block[0]; ?>
								<p class="rtrs-mcps-block-label"><?php echo esc_html( $rtrs_mcps_block[1] ); ?></p>
								<div class="rtrs-mcps-code rtrs-mcps-code--dark">
									<button type="button" class="button button-small rtrs-mcps-copy" data-rtrs-mcp-copy="<?php echo esc_attr( $rtrs_mcps_block_id ); ?>"><?php esc_html_e( 'Copy', 'review-schema' ); ?></button>
									<pre class="rtrs-mcp-code" id="<?php echo esc_attr( $rtrs_mcps_block_id ); ?>" data-rtrs-mcp-lang="<?php echo esc_attr( $rtrs_mcps_block[2] ); ?>"><code><?php echo esc_html( $rtrs_mcps_block[3] ); ?></code></pre>
								</div>
							<?php endforeach; ?>
							<?php if ( McpClientConfig::is_http() ) : ?>
								<p class="rtrs-mcps-warning rtrs-mcps-http-note"><?php echo esc_html( McpClientConfig::http_note() ); ?></p>
							<?php endif; ?>
							<?php if ( in_array( $rtrs_mcps_app, [ 'claude-desktop', 'codex', 'other' ], true ) ) : ?>
								<p class="rtrs-mcps-note rtrs-mcps-windows-note"><?php echo esc_html( McpClientConfig::windows_note() ); ?> <a href="<?php echo esc_url( McpClientConfig::MCP_REMOTE_HEADERS_DOC ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'mcp-remote README: custom headers', 'review-schema' ); ?><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'review-schema' ); ?></span></a></p>
							<?php endif; ?>
						</div>
					</div>
				</div>

				<section class="rtrs-mcps-check" id="rtrs-mcp-check-<?php echo $rtrs_mcps_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() above. ?>">
					<h3><?php esc_html_e( 'Check the connection', 'review-schema' ); ?></h3>
					<p>
						<?php
						if ( 'claude-desktop' === $rtrs_mcps_app ) {
							echo wp_kses(
								sprintf(
									/* translators: %s: name of this site's entry in the Claude Desktop configuration. */
									__( 'In <strong>Claude Desktop, open Settings → Desktop app → Extensions</strong>. Under Local MCP servers, %s should show Running. Use Edit config there to change the entry and View logs if it isn’t running; after a change, quit and restart Claude Desktop.', 'review-schema' ),
									esc_html( $rtrs_mcps_key )
								),
								[ 'strong' => [] ]
							);
						} else {
							echo esc_html( McpClientConfig::check( $rtrs_mcps_app ) );
						}
						?>
					</p>
				</section>
			</div>
			<?php
			$rtrs_mcps_first = false;
		endforeach;
		?>

		<section class="rtrs-mcps-starter" aria-labelledby="rtrs-mcps-starter-title">
			<h2 id="rtrs-mcps-starter-title"><?php esc_html_e( 'Ready-to-use prompt', 'review-schema' ); ?></h2>
			<div class="rtrs-mcps-starter-card">
				<div class="rtrs-mcps-starter-head">
					<h3 id="rtrs-mcps-starter-name"><?php esc_html_e( 'Discover SchemaEngine AI', 'review-schema' ); ?></h3>
					<span class="rtrs-mcps-starter-badge"><?php esc_html_e( 'Start Here', 'review-schema' ); ?></span>
				</div>
				<p><?php esc_html_e( 'Discover available MCP tools and learn what you can do with SchemaEngine AI.', 'review-schema' ); ?></p>
				<?php if ( '' !== $rtrs_mcps_starter ) : ?>
					<div class="rtrs-mcps-code">
						<button type="button" class="button button-small rtrs-mcps-copy" data-rtrs-mcp-copy="rtrs-mcps-starter-prompt" aria-describedby="rtrs-mcps-starter-name"><?php esc_html_e( 'Copy prompt', 'review-schema' ); ?></button>
						<pre id="rtrs-mcps-starter-prompt" class="rtrs-mcps-starter-prompt" tabindex="0" aria-labelledby="rtrs-mcps-starter-name"><?php echo esc_html( $rtrs_mcps_starter ); ?></pre>
					</div>
				<?php else : ?>
					<p class="rtrs-mcps-warning rtrs-mcps-starter-missing"><?php esc_html_e( 'The prompt isn’t available: WordPress didn’t return a valid address for this site. Check Site Address (URL) in Settings → General.', 'review-schema' ); ?></p>
				<?php endif; ?>
			</div>
			<p><a href="<?php echo esc_url( $rtrs_mcps_docs . '#rtrs-mcp-ask' ); ?>"><?php esc_html_e( 'More examples and every tool in MCP Docs', 'review-schema' ); ?></a></p>
		</section>

		<div class="rtrs-mcps-notes">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: name of this site's server in the AI app's configuration. */
						__( 'One connection for all your WordPress plugins’ AI tools, through the MCP Adapter’s default server. The server name (%s) starts with this site’s name, so servers for several sites can sit side by side. Your computer must be able to reach this site: a public HTTPS address works best; local-only addresses (for example localhost or *.local) may not work from other computers.', 'review-schema' ),
						$rtrs_mcps_key
					)
				);
				?>
				<code class="rtrs-mcps-url"><?php echo esc_html( $rtrs_mcps_url ); ?></code>
			</p>
			<?php if ( ! $rtrs_mcps_is_https ) : ?>
				<p class="rtrs-mcps-warning"><strong><?php esc_html_e( 'This site’s address does not use HTTPS, so the Application Password would be sent unencrypted. Use an HTTPS address before connecting.', 'review-schema' ); ?></strong></p>
			<?php endif; ?>
			<p class="rtrs-mcps-warning"><?php esc_html_e( 'Your AI app keeps the Application Password in plain text in its configuration on your computer. Keep that file private: don’t share or sync it.', 'review-schema' ); ?></p>
			<p><?php esc_html_e( 'Elementor users: this one connection also gives the AI Elementor’s own tools; you don’t need a second connection from Elementor’s MCP page.', 'review-schema' ); ?></p>
		</div>

		<?php if ( ! function_exists( 'rtrsp' ) ) : ?>
			<aside class="rtrs-mcps-pro" aria-label="<?php esc_attr_e( 'SchemaEngine AI Pro', 'review-schema' ); ?>">
				<p>
					<strong><?php esc_html_e( 'Do more with SchemaEngine AI Pro:', 'review-schema' ); ?></strong>
					<?php esc_html_e( 'let your AI app fix headings, add internal and source links, write meta descriptions and update schema — always with a preview first.', 'review-schema' ); ?>
				</p>
				<a class="button rtrs-mcps-pro-btn" href="<?php echo esc_url( 'https://www.radiustheme.com/downloads/wordpress-review-structure-data-schema-plugin/#pricing' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Upgrade', 'review-schema' ); ?><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'review-schema' ); ?></span></a>
			</aside>
		<?php endif; ?>
	</div>

	<style>
		#rtrs-mcp-setup {
			max-width: 1200px;
			margin: 20px auto 0;
			padding: 32px 32px 48px;
			background: #fff;
			border: 1px solid #e5e7eb;
			border-radius: 12px;
			color: #1d2327;
			font-size: 14px;
			line-height: 1.6;
			box-sizing: border-box;
		}
		#rtrs-mcp-setup [hidden] {
			display: none !important;
		}
		#rtrs-mcp-setup *,
		#rtrs-mcp-setup *::before,
		#rtrs-mcp-setup *::after {
			box-sizing: border-box;
		}
		#rtrs-mcp-setup a {
			color: #4f46e5;
			font-weight: 600;
		}
		.rtrs-mcps-hero {
			text-align: center;
			padding: 24px 0 28px;
		}
		.rtrs-mcps-hero h1 {
			font-size: 32px;
			line-height: 1.3;
			font-weight: 700;
			margin: 0 0 10px;
			padding: 0;
			color: #1d2327;
		}
		.rtrs-mcps-hero p {
			max-width: 744px;
			margin: 0 auto;
			font-size: 16px;
			color: #50575e;
		}
		.rtrs-mcps-reqs {
			max-width: 900px;
			margin: 0 auto 24px;
			padding: 16px 20px;
			background: #fff;
			border: 1px solid #f0c33c;
			border-inline-start: 4px solid #dba617;
			border-radius: 8px;
		}
		.rtrs-mcps-reqs h2 {
			font-size: 16px;
			margin: 0 0 8px;
		}
		.rtrs-mcps-reqs ul {
			list-style: none;
			margin: 0;
			padding: 0;
		}
		.rtrs-mcps-req {
			display: flex;
			gap: 10px;
			align-items: flex-start;
			margin: 0 0 8px;
		}
		.rtrs-mcps-req-icon {
			flex: 0 0 22px;
			height: 22px;
			border-radius: 50%;
			text-align: center;
			line-height: 22px;
			font-weight: 700;
			border: 1px solid currentColor;
		}
		.rtrs-mcps-req.is-ok .rtrs-mcps-req-icon {
			color: #00a32a;
		}
		.rtrs-mcps-req.is-missing .rtrs-mcps-req-icon {
			color: #d63638;
		}
		.rtrs-mcps-req-body > * {
			display: block;
		}
		.rtrs-mcps-req-msg {
			color: #50575e;
		}
		.rtrs-mcps-notice {
			max-width: 900px;
			margin: 0 auto;
		}
		.rtrs-mcps-access {
			max-width: 900px;
			margin: 0 auto 28px;
			padding: 16px 20px;
			border: 1px solid #dcdcde;
			border-radius: 8px;
		}
		.rtrs-mcps-access h2 {
			font-size: 16px;
			margin: 0 0 12px;
		}
		.rtrs-mcps-access-state {
			margin: 0 0 12px;
		}
		.rtrs-mcps-access-state strong {
			display: block;
			color: #1d2327;
		}
		.rtrs-mcps-access-form {
			display: flex;
			flex-wrap: wrap;
			align-items: center;
			gap: 8px 12px;
			margin: 0 0 8px;
		}
		.rtrs-mcps-access-status.is-error {
			color: #b32d2e;
		}
		.rtrs-mcps-access-last {
			margin: 0;
			color: #50575e;
		}
		.rtrs-mcps-tabs {
			display: flex;
			flex-wrap: wrap;
			justify-content: center;
			gap: 4px;
			width: fit-content;
			max-width: 100%;
			margin: 0 auto 32px;
			padding: 6px;
			background: #f6f7f7;
			border: 1px solid #dcdcde;
			border-radius: 32px;
		}
		.rtrs-mcps-tab {
			padding: 6px 16px;
			border: 1px solid transparent;
			border-radius: 40px;
			background: transparent;
			color: #50575e;
			font-size: 14px;
			font-weight: 500;
			line-height: 24px;
			cursor: pointer;
			transition: background-color 0.2s, color 0.2s;
		}
		.rtrs-mcps-tab:hover {
			color: #1d2327;
		}
		.rtrs-mcps-tab[aria-selected="true"] {
			background: #fff;
			border-color: #c3c4c7;
			color: #1d2327;
			font-weight: 600;
		}
		.rtrs-mcps-cols {
			display: grid;
			grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
			gap: 40px;
			align-items: start;
		}
		.rtrs-mcps-left h2 {
			font-size: 20px;
			font-weight: 600;
			margin: 0 0 12px;
		}
		.rtrs-mcps-left label {
			display: flex;
			gap: 10px;
			align-items: flex-start;
			font-size: 14px;
			line-height: 1.5;
			cursor: pointer;
		}
		/* WordPress gives checkboxes margin: -.25rem .25rem 0 0; centre it on the first line (21px) instead. */
		#rtrs-mcp-setup .rtrs-mcps-left input[type="checkbox"] {
			flex: 0 0 auto;
			margin: 2.5px 0 0;
		}
		.rtrs-mcps-actions {
			display: flex;
			flex-wrap: wrap;
			align-items: center;
			gap: 8px 12px;
		}
		#rtrs-mcp-setup .rtrs-mcps-generate-btn {
			min-height: 36px;
			padding: 0 18px;
			display: inline-flex;
			align-items: center;
			gap: 6px;
		}
		.rtrs-mcps-generate-btn .spinner {
			float: none;
			margin: 0;
		}
		.rtrs-mcps-status.is-error,
		.rtrs-mcps-blocked {
			color: #b32d2e;
		}
		#rtrs-mcp-setup .rtrs-mcps-manual-toggle {
			color: #4f46e5;
			font-weight: 600;
			text-decoration: underline;
		}
		/* D27: the Authorization how-to box; the command panels are its most prominent part. */
		.rtrs-mcps-auth {
			container-type: inline-size;
			margin: 20px 0;
			padding: 16px 18px;
			background: #f0f6fc;
			border: 1px solid #c5d9ed;
			border-inline-start: 4px solid #4f46e5;
			border-radius: 8px;
		}
		.rtrs-mcps-auth-title {
			font-size: 16px;
			margin: 0 0 8px;
		}
		.rtrs-mcps-auth-steps {
			margin: 0 0 10px;
			margin-inline-start: 20px;
		}
		.rtrs-mcps-auth-steps > li {
			margin-bottom: 10px;
		}
		.rtrs-mcps-cmds {
			display: grid;
			grid-template-columns: 1fr;
			gap: 12px;
			margin-top: 8px;
		}
		@container (min-width: 640px) {
			.rtrs-mcps-cmds {
				grid-template-columns: 1fr 1fr;
			}
		}
		.rtrs-mcps-cmd {
			display: flex;
			flex-direction: column;
			border-radius: 8px;
			background: #111827;
			color: #f9fafb;
			overflow: hidden;
		}
		.rtrs-mcps-cmd.is-yours {
			box-shadow: 0 0 0 3px #4f46e5;
		}
		.rtrs-mcps-cmd-head {
			display: flex;
			flex-wrap: wrap;
			align-items: center;
			gap: 6px 8px;
			padding: 8px 10px;
			background: #1f2937;
			font-weight: 600;
		}
		.rtrs-mcps-cmd-icon {
			display: inline-flex;
			color: #a5b4fc;
		}
		.rtrs-mcps-cmd-yours {
			padding: 1px 8px;
			border-radius: 10px;
			background: #4f46e5;
			color: #fff;
			font-size: 12px;
		}
		#rtrs-mcp-setup .rtrs-mcps-cmd-head .rtrs-mcps-cmd-copy {
			margin-inline-start: auto;
			background: #fff;
			border-color: #fff;
			color: #1d2327;
			font-weight: 600;
		}
		#rtrs-mcp-setup .rtrs-mcps-cmd-head .rtrs-mcps-cmd-copy:hover {
			background: #e0e7ff;
		}
		.rtrs-mcps-cmd-code {
			padding: 14px 12px;
			cursor: pointer;
			font-family: Menlo, Consolas, monospace;
			font-size: 15px;
			line-height: 1.6;
			overflow-wrap: anywhere;
			direction: ltr;
			text-align: left;
		}
		.rtrs-mcps-cmd-code:hover {
			background: #0b1220;
		}
		#rtrs-mcp-setup .rtrs-mcps-cmd-code code {
			background: none;
			color: #f9fafb;
			padding: 0;
			font-size: inherit;
		}
		.rtrs-mcps-cmd-code mark {
			background: #fde68a;
			color: #111827;
			padding: 0 2px;
			border-radius: 3px;
		}
		.rtrs-mcps-cmd-open {
			margin: 0;
			padding: 0 12px 12px;
			color: #e5e7eb;
			font-size: 13px;
		}
		.rtrs-mcps-auth-tips {
			list-style: disc;
			margin: 0 0 10px;
			margin-inline-start: 20px;
		}
		.rtrs-mcps-auth-helper {
			margin-top: 12px;
			padding-top: 12px;
			border-top: 1px solid #c5d9ed;
		}
		.rtrs-mcps-auth-helper-title {
			font-size: 14px;
			margin: 0 0 8px;
		}
		.rtrs-mcps-auth-field label {
			display: block;
			font-weight: 600;
			margin-bottom: 2px;
		}
		#rtrs-mcp-setup .rtrs-mcps-auth-field input {
			max-width: 100%;
		}
		#rtrs-mcp-setup .rtrs-mcps-auth-result {
			cursor: pointer;
			font-family: Menlo, Consolas, monospace;
			margin-bottom: 6px;
		}
		.rtrs-mcps-auth-local {
			margin: 0;
			color: #50575e;
			font-size: 13px;
		}
		.rtrs-mcps-auth-status:empty {
			display: none;
		}
		.rtrs-mcps-auth-status {
			margin: 8px 0 0;
			font-weight: 600;
		}
		.rtrs-mcps-code {
			position: relative;
			background: #f6f7f7;
			border: 1px solid #dcdcde;
			border-radius: 6px;
			box-shadow: 0 2px 8px rgba(15, 23, 42, 0.06);
		}
		.rtrs-mcps-code--dark {
			background: #1f2937;
			border-color: #1f2937;
			color: #f9fafb;
		}
		.rtrs-mcps-code .rtrs-mcps-copy {
			position: absolute;
			top: 10px;
			inset-inline-end: 10px;
		}
		.rtrs-mcps-placeholder {
			margin: 0;
			padding: 18px 20px;
			min-height: 18em;
			color: #8c8f94;
			font-family: Menlo, Consolas, monospace;
			font-size: 13px;
		}
		.rtrs-mcps-prompt,
		.rtrs-mcps-starter-prompt,
		#rtrs-mcp-setup .rtrs-mcp-code {
			margin: 0;
			padding: 44px 20px 16px;
			max-height: 28em;
			overflow: auto;
			white-space: pre-wrap;
			word-break: break-word;
			font-family: Menlo, Consolas, monospace;
			font-size: 13px;
			line-height: 1.5;
			direction: ltr;
			text-align: left;
		}
		#rtrs-mcp-setup .rtrs-mcp-code {
			white-space: pre;
			word-break: normal;
			color: inherit;
		}
		#rtrs-mcp-setup .rtrs-mcp-code code {
			background: none;
			color: inherit;
			padding: 0;
			font-size: inherit;
		}
		.rtrs-mcps-summary {
			text-align: center;
			margin: -12px 0 20px;
		}
		.rtrs-mcps-conn {
			margin: 0 0 20px;
			padding: 10px 14px;
			border-radius: 6px;
			border: 1px solid #c3c4c7;
			border-inline-start-width: 4px;
		}
		.rtrs-mcps-conn.is-disconnected {
			background: #fcf0f1;
			border-color: #d63638;
		}
		.rtrs-mcps-note {
			padding: 10px 12px;
			background: #f0f6fc;
			border-radius: 6px;
		}
		.rtrs-mcps-older p {
			margin: 0 0 6px;
		}
		.rtrs-mcps-older p:last-child {
			margin-bottom: 0;
		}
		.rtrs-mcps-older-list {
			margin: 0 0 6px;
			margin-inline-start: 20px;
			list-style: disc;
		}
		.rtrs-mcps-warning {
			padding: 10px 12px;
			background: #fef7e0;
			border-radius: 6px;
		}
		.rtrs-mcps-manual h3 {
			font-size: 16px;
			margin: 0 0 8px;
		}
		.rtrs-mcps-manual ol {
			margin-inline-start: 20px;
		}
		.rtrs-mcps-block-label {
			margin: 14px 0 6px;
			font-weight: 600;
		}
		.rtrs-mcps-details dt {
			font-weight: 600;
		}
		.rtrs-mcps-details dd {
			margin: 0 0 6px;
		}
		.rtrs-mcps-details code,
		.rtrs-mcps-url {
			word-break: break-all;
		}
		.rtrs-mcps-check,
		.rtrs-mcps-starter,
		.rtrs-mcps-notes {
			margin-top: 32px;
			padding-top: 20px;
			border-top: 1px solid #dcdcde;
		}
		.rtrs-mcps-check h3,
		.rtrs-mcps-starter h2 {
			font-size: 16px;
			margin: 0 0 8px;
		}
		.rtrs-mcps-starter-card {
			max-width: 960px;
			padding: 16px 20px;
			background: #fff;
			border: 1px solid #dcdcde;
			border-inline-start: 4px solid #2271b1;
			border-radius: 6px;
		}
		.rtrs-mcps-starter-head {
			display: flex;
			flex-wrap: wrap;
			align-items: center;
			gap: 8px;
		}
		.rtrs-mcps-starter-head h3 {
			margin: 0;
			font-size: 15px;
		}
		.rtrs-mcps-starter-badge {
			padding: 2px 8px;
			border-radius: 999px;
			background: #2271b1;
			color: #fff;
			font-size: 12px;
			font-weight: 600;
			line-height: 1.6;
		}
		.rtrs-mcps-starter-card > p {
			margin: 6px 0 12px;
		}
		#rtrs-mcp-setup .rtrs-mcps-starter-prompt {
			max-height: 18em;
			/* A translated text: each line in its own direction. */
			direction: inherit;
			text-align: start;
			unicode-bidi: plaintext;
		}
		.rtrs-mcps-notes {
			color: #50575e;
			font-size: 13px;
		}
		.rtrs-mcps-pro {
			display: flex;
			flex-wrap: wrap;
			align-items: center;
			justify-content: space-between;
			gap: 12px 24px;
			margin-top: 32px;
			padding: 20px 24px;
			background: #fff;
			border: 1px solid #dcdcde;
			border-radius: 6px;
		}
		.rtrs-mcps-pro p {
			margin: 0;
			flex: 1 1 420px;
		}
		#rtrs-mcp-setup .rtrs-mcps-pro-btn {
			color: #4f46e5;
			border-color: #4f46e5;
		}
		/* !important: the settings stylesheet removes the focus outline of every button (.rtrs-settings button:focus). */
		#rtrs-mcp-setup .rtrs-mcps-tab:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-panel:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-prompt:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-starter-prompt:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-manual-toggle:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-generate-btn:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-copy:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-access-btn:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-cmd-copy:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-auth-create:focus-visible,
		#rtrs-mcp-setup .rtrs-mcps-auth-field input:focus-visible,
		#rtrs-mcp-setup input[type="checkbox"]:focus-visible,
		#rtrs-mcp-setup a:focus-visible {
			outline: 2px solid #4f46e5 !important;
			outline-offset: 2px;
		}
		#rtrs-mcp-setup .rtrs-mcps-auth:focus {
			outline: 2px solid #4f46e5;
			outline-offset: 2px;
		}
		#rtrs-mcp-setup .rtrs-mcps-cmd-code:focus-visible {
			outline: 3px solid #fde68a !important;
			outline-offset: -3px;
		}
		@media (max-width: 900px) {
			#rtrs-mcp-setup {
				padding: 24px 16px 32px;
			}
			.rtrs-mcps-cols {
				grid-template-columns: 1fr;
				gap: 24px;
			}
			.rtrs-mcps-hero h1 {
				font-size: 26px;
			}
		}
		@media (forced-colors: active) {
			.rtrs-mcps-tab[aria-selected="true"] {
				border: 2px solid CanvasText;
			}
			.rtrs-mcps-code,
			.rtrs-mcps-reqs,
			.rtrs-mcps-access,
			.rtrs-mcps-pro {
				border: 1px solid CanvasText;
			}
		}
	</style>
	<script>
		( function () {
			var root = document.getElementById( 'rtrs-mcp-setup' );
			if ( ! root ) {
				return;
			}
			var i18n = {
				copied: <?php echo wp_json_encode( __( 'Copied', 'review-schema' ) ); ?>,
				copyFailed: <?php echo wp_json_encode( __( 'Select and copy it', 'review-schema' ) ); ?>,
				generating: <?php echo wp_json_encode( __( 'Generating prompt…', 'review-schema' ) ); ?>,
				creating: <?php echo wp_json_encode( __( 'Creating the application password…', 'review-schema' ) ); ?>,
				done: <?php echo wp_json_encode( __( 'Done. Copy the prompt and paste it into the app.', 'review-schema' ) ); ?>,
				failed: <?php echo wp_json_encode( __( 'The prompt could not be created. Reload the page and try again.', 'review-schema' ) ); ?>,
				manualShown: <?php echo wp_json_encode( __( 'Manual configuration shown.', 'review-schema' ) ); ?>,
				promptShown: <?php echo wp_json_encode( __( 'Setup prompt shown.', 'review-schema' ) ); ?>,
				generate: <?php echo wp_json_encode( __( 'Generate prompt', 'review-schema' ) ); ?>,
				regenerate: <?php echo wp_json_encode( __( 'Regenerate prompt', 'review-schema' ) ); ?>,
				cmdCopied: <?php echo wp_json_encode( __( 'Copied ✓', 'review-schema' ) ); ?>,
				commandCopied: <?php echo wp_json_encode( __( 'Command copied', 'review-schema' ) ); ?>,
				valueCopied: <?php echo wp_json_encode( __( 'Value copied', 'review-schema' ) ); ?>,
				pressCopy: <?php echo wp_json_encode( __( 'Press Ctrl+C / Cmd+C to copy', 'review-schema' ) ); ?>,
				needBoth: <?php echo wp_json_encode( __( 'Enter the username and the application password.', 'review-schema' ) ); ?>,
				valueCreated: <?php echo wp_json_encode( __( 'Base64 value created.', 'review-schema' ) ); ?>,
				appPassOff: <?php echo wp_json_encode( __( 'Application passwords are turned off on this site. WordPress allows them only on HTTPS sites, or on local sites with WP_ENVIRONMENT_TYPE set to local in wp-config.php.', 'review-schema' ) ); ?>,
				appPassRejected: <?php echo wp_json_encode( __( 'The site didn’t accept this password. Check that it is an application password for this username (not your normal login password); spaces are fine. If it is correct, your web server may be removing the Authorization header — see your host’s documentation.', 'review-schema' ) ); ?>,
				appPassUserOff: <?php echo wp_json_encode( __( 'Application passwords are turned off for this user on this site.', 'review-schema' ) ); ?>,
				appPassCheckStatus: <?php /* translators: %d: HTTP status code. */ echo wp_json_encode( __( 'Couldn’t check the password (the site answered with status %d).', 'review-schema' ) ); ?>,
				appPassCheckTimeout: <?php echo wp_json_encode( __( 'Couldn’t check the password (no answer within 20 seconds).', 'review-schema' ) ); ?>,
				appPassCheckBlocked: <?php echo wp_json_encode( __( 'Couldn’t check the password (the request was blocked).', 'review-schema' ) ); ?>,
				valueUnchecked: <?php echo wp_json_encode( __( 'Base64 value created without checking it with the site.', 'review-schema' ) ); ?>,
				appPassOtherUser: <?php /* translators: %s: the display name of the user the application password belongs to. */ echo wp_json_encode( __( 'This application password belongs to another user (%s).', 'review-schema' ) ); ?>,
				accessFailed: <?php echo wp_json_encode( __( 'AI app access could not be saved. Reload the page and try again.', 'review-schema' ) ); ?>,
				confirmRegenerate: <?php /* translators: %s: AI app name. */ echo wp_json_encode( __( 'This creates a new password for %s. Your current password keeps working until you revoke it in your profile. Continue?', 'review-schema' ) ); ?>
			};
			var tabs = Array.prototype.slice.call( root.querySelectorAll( '[role="tab"]' ) );
			var storeKey = 'rtrsMcpApp-' + ( root.getAttribute( 'data-rtrs-mcp-user' ) || '0' );

			// Copy a block; the button says whether it worked.
			var copyCode = function ( button ) {
				var block = document.getElementById( button.getAttribute( 'data-rtrs-mcp-copy' ) );
				if ( ! block ) {
					return;
				}
				var label = button.getAttribute( 'data-rtrs-mcp-label' ) || button.textContent;
				button.setAttribute( 'data-rtrs-mcp-label', label );
				var done = function ( ok ) {
					button.textContent = ok ? i18n.copied : i18n.copyFailed;
					window.setTimeout( function () {
						button.textContent = label;
					}, 2000 );
				};
				if ( navigator.clipboard && window.isSecureContext ) {
					navigator.clipboard.writeText( block.textContent ).then( function () {
						done( true );
					}, function () {
						done( false );
					} );
					return;
				}
				var range = document.createRange();
				range.selectNodeContents( block );
				var selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange( range );
				var ok = false;
				try {
					ok = document.execCommand( 'copy' );
				} catch ( e ) {
					ok = false;
				}
				done( ok );
			};

			// App tabs: arrow keys, Home / End; the last choice remembered per user.
			var selectApp = function ( tab, focus, remember ) {
				tabs.forEach( function ( t ) {
					var on = t === tab;
					t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
					t.tabIndex = on ? 0 : -1;
					document.getElementById( t.getAttribute( 'aria-controls' ) ).hidden = ! on;
				} );
				if ( focus ) {
					tab.focus();
				}
				if ( false !== remember ) {
					try {
						window.localStorage.setItem( storeKey, tab.getAttribute( 'data-rtrs-mcp-app' ) );
					} catch ( e ) {}
				}
			};
			var tabFor = function ( app ) {
				return tabs.filter( function ( t ) {
					return t.getAttribute( 'data-rtrs-mcp-app' ) === app;
				} )[ 0 ];
			};
			tabs.forEach( function ( tab, i ) {
				tab.addEventListener( 'click', function () {
					selectApp( tab, false );
				} );
				tab.addEventListener( 'keydown', function ( event ) {
					var next = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[ event.key ];
					if ( undefined === next ) {
						return;
					}
					if ( 'rtl' === getComputedStyle( root ).direction && ( 'ArrowRight' === event.key || 'ArrowLeft' === event.key ) ) {
						next = 'ArrowRight' === event.key ? i - 1 : i + 1;
					}
					event.preventDefault();
					selectApp( tabs[ ( next + tabs.length ) % tabs.length ], true );
				} );
			} );

			// "Prefer manual configuration?" swaps the right column (and back).
			var showManual = function ( toggle, open ) {
				var panel = toggle.closest( '[role="tabpanel"]' );
				document.getElementById( toggle.getAttribute( 'aria-controls' ) ).hidden = ! open;
				panel.querySelector( '.rtrs-mcps-promptview' ).hidden = open;
				toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				toggle.textContent = toggle.getAttribute( open ? 'data-rtrs-mcp-label-close' : 'data-rtrs-mcp-label-open' );
				panel.querySelector( '.rtrs-mcps-status' ).textContent = open ? i18n.manualShown : i18n.promptShown;
			};

			root.addEventListener( 'click', function ( event ) {
				var copy = event.target.closest( '[data-rtrs-mcp-copy]' );
				if ( copy ) {
					copyCode( copy );
					return;
				}
				var toggle = event.target.closest( '.rtrs-mcps-manual-toggle' );
				if ( toggle ) {
					showManual( toggle, 'true' !== toggle.getAttribute( 'aria-expanded' ) );
				}
			} );

			// "Generated prompt:" summary (D25, D25.3): the apps with a saved setup, rebuilt from the panels.
			var summary = root.querySelector( '.rtrs-mcps-summary' );
			var updateSummary = function () {
				var list = summary.querySelector( '.rtrs-mcps-summary-list' );
				var on = tabs.filter( function ( t ) {
					return '1' === document.getElementById( t.getAttribute( 'aria-controls' ) ).getAttribute( 'data-rtrs-mcp-connected' );
				} );
				list.textContent = '';
				on.forEach( function ( t, i ) {
					if ( i ) {
						list.appendChild( document.createTextNode( ', ' ) );
					}
					var a = document.createElement( 'a' );
					a.href = '#' + t.id;
					a.setAttribute( 'data-rtrs-mcp-goto', t.getAttribute( 'data-rtrs-mcp-app' ) );
					a.textContent = t.textContent;
					list.appendChild( a );
				} );
				summary.hidden = ! on.length;
			};
			root.addEventListener( 'click', function ( event ) {
				var go = event.target.closest( '[data-rtrs-mcp-goto]' );
				if ( go ) {
					event.preventDefault();
					selectApp( tabFor( go.getAttribute( 'data-rtrs-mcp-goto' ) ), true );
				}
			} );

			// Generate / Regenerate. A full prompt (with the password) exists only in the response and this panel.
			root.querySelectorAll( '[data-rtrs-mcp-generate]' ).forEach( function ( form ) {
				var panel = form.closest( '[role="tabpanel"]' );
				var app = form.getAttribute( 'data-rtrs-mcp-generate' );
				var appName = tabFor( app ).textContent;
				var consent = form.querySelector( '[data-rtrs-mcp-consent]' );
				var submit = form.querySelector( 'button[type="submit"]' );
				var label = submit.querySelector( '.rtrs-mcps-btn-label' );
				var status = form.querySelector( '.rtrs-mcps-status' );
				var out = panel.querySelector( '.rtrs-mcps-prompt' );
				// Blocked by a missing requirement, or (D26.1) while MCP access is off (the card can change that).
				var blocked = false;
				var refreshBlocked = function () {
					blocked = '1' === form.getAttribute( 'data-rtrs-mcp-blocked' ) || '1' === root.getAttribute( 'data-rtrs-mcp-off' );
				};
				refreshBlocked();
				var busy = false;
				var connected = function () {
					return '1' === panel.getAttribute( 'data-rtrs-mcp-connected' );
				};
				var idle = function () {
					return connected() ? i18n.regenerate : i18n.generate;
				};
				var say = function ( text, error ) {
					status.textContent = text;
					status.classList.toggle( 'is-error', !! error );
				};
				var show = function ( sel, on ) {
					panel.querySelector( sel ).hidden = ! on;
				};
				var setBusy = function ( on, text ) {
					busy = on;
					submit.setAttribute( 'aria-busy', on ? 'true' : 'false' );
					label.textContent = on ? ( text || i18n.generating ) : idle();
					var spin = submit.querySelector( '.spinner' );
					if ( on && ! spin ) {
						spin = document.createElement( 'span' );
						spin.className = 'spinner is-active';
						spin.setAttribute( 'aria-hidden', 'true' );
						submit.insertBefore( spin, label );
					} else if ( ! on && spin ) {
						spin.remove();
					}
					submit.disabled = on || blocked || ! consent.checked;
				};
				var post = function ( fields ) {
					var body = new window.FormData();
					body.append( 'nonce', root.getAttribute( 'data-rtrs-mcp-nonce' ) );
					body.append( 'app', app );
					Object.keys( fields ).forEach( function ( k ) {
						body.append( k, fields[ k ] );
					} );
					return window.fetch( root.getAttribute( 'data-rtrs-mcp-ajax' ), { method: 'POST', credentials: 'same-origin', cache: 'no-store', body: body } )
						.then( function ( response ) {
							return response.json();
						} )
						.then( function ( json ) {
							if ( ! json || ! json.success || ! json.data ) {
								var failed = new Error( json && json.data && 'string' === typeof json.data.message ? json.data.message : '' );
								failed.rtrsMessage = true;
								throw failed;
							}
							return json.data;
						} );
				};
				form.addEventListener( 'rtrs-mcp-access', function () {
					refreshBlocked();
					consent.disabled = blocked;
					if ( blocked ) {
						consent.checked = false;
					}
					submit.disabled = busy || blocked || ! consent.checked;
				} );
				consent.addEventListener( 'change', function () {
					submit.disabled = busy || blocked || ! consent.checked;
				} );
				form.addEventListener( 'submit', function ( event ) {
					event.preventDefault();
					if ( busy || blocked || ! consent.checked ) {
						return;
					}
					var replace = connected();
					// Generate on an app with a saved setup is Regenerate: confirm first (focus stays on the button when cancelled).
					if ( replace && ! window.confirm( i18n.confirmRegenerate.replace( '%s', appName ) ) ) {
						return;
					}
					setBusy( true );
					say( i18n.creating, false );
					post( { action: 'rtrs_mcp_setup_prompt', consent: '1', replace: replace ? '1' : '0' } )
						.then( function ( data ) {
							if ( 'string' !== typeof data.prompt ) {
								throw new Error( '' );
							}
							var toggle = panel.querySelector( '.rtrs-mcps-manual-toggle' );
							if ( 'true' === toggle.getAttribute( 'aria-expanded' ) ) {
								showManual( toggle, false );
							}
							panel.setAttribute( 'data-rtrs-mcp-connected', '1' );
							out.textContent = data.prompt;
							out.setAttribute( 'data-rtrs-mcp-saved-text', 'string' === typeof data.saved ? data.saved : '' );
							out.hidden = false;
							show( '.rtrs-mcps-placeholder', false );
							show( '.rtrs-mcps-promptview .rtrs-mcps-copy', true );
							show( '.rtrs-mcps-result-note', true );
							show( '.rtrs-mcps-saved-note', false );
							// A "Disconnected" card from an earlier revoke is out of date now.
							var stale = panel.querySelector( '.rtrs-mcps-conn' );
							if ( stale ) {
								stale.remove();
							}
							updateSummary();
							consent.checked = false;
							// D25.2: the older passwords that still work (Regenerate keeps them), as plain text.
							var older = panel.querySelector( '.rtrs-mcps-older' );
							var olderList = older.querySelector( '.rtrs-mcps-older-list' );
							older.querySelector( '.rtrs-mcps-older-text' ).textContent = 'string' === typeof data.older ? data.older : '';
							olderList.textContent = '';
							( Array.isArray( data.older_lines ) ? data.older_lines : [] ).forEach( function ( line ) {
								var li = document.createElement( 'li' );
								li.textContent = String( line );
								olderList.appendChild( li );
							} );
							older.hidden = ! data.older;
							say( i18n.done, false );
							out.focus();
						} )
						.catch( function ( error ) {
							say( error && error.rtrsMessage && error.message ? error.message : i18n.failed, true );
						} )
						.then( function () {
							setBusy( false );
						} );
				} );
			} );

			// A full prompt holds a password: when the user leaves, put back the saved setup (placeholder) or clear it.
			// D27: the Authorization how-to boxes. The command panels and the helper's result copy on click
			// (Enter / Space on the panel). The helper checks the pair with this site first (MCP-H1: one same-origin
			// GET to wp/v2/users/me, no cookies), then calculates the value in the browser; nothing is stored.
			var announce = function ( box, text ) {
				var status = box.querySelector( '[data-rtrs-mcp-auth-status]' );
				status.textContent = '';
				window.setTimeout( function () {
					status.textContent = text;
				}, 50 );
			};
			var authCopy = function ( target ) {
				var box = target.closest( '[data-rtrs-mcp-auth]' );
				var isValue = 'INPUT' === target.tagName;
				var text = isValue ? target.value : target.getAttribute( 'data-rtrs-mcp-command' );
				var button = box.querySelector( '[data-rtrs-mcp-copy-cmd="' + target.id + '"]' );
				if ( ! text ) {
					return;
				}
				var fallback = function () {
					if ( isValue ) {
						target.focus();
						target.select();
					} else {
						var range = document.createRange();
						range.selectNodeContents( target );
						var selection = window.getSelection();
						selection.removeAllRanges();
						selection.addRange( range );
					}
					// MCP-H1: no Clipboard API (http sites): copy the selection; only if that fails, ask for Ctrl+C.
					var copied = false;
					try {
						copied = document.execCommand( 'copy' );
					} catch ( e ) {
						copied = false;
					}
					if ( copied ) {
						done();
					} else {
						announce( box, i18n.pressCopy );
					}
				};
				var done = function () {
					if ( button ) {
						var label = button.getAttribute( 'data-rtrs-mcp-label' ) || button.textContent;
						button.setAttribute( 'data-rtrs-mcp-label', label );
						button.textContent = i18n.cmdCopied;
						window.clearTimeout( button.rtrsTimer );
						button.rtrsTimer = window.setTimeout( function () {
							button.textContent = label;
						}, 2000 );
					}
					announce( box, isValue ? i18n.valueCopied : i18n.commandCopied );
				};
				if ( navigator.clipboard && window.isSecureContext ) {
					navigator.clipboard.writeText( text ).then( done, fallback );
				} else {
					fallback();
				}
			};
			root.addEventListener( 'click', function ( event ) {
				var button = event.target.closest( '[data-rtrs-mcp-copy-cmd]' );
				var target = button ? document.getElementById( button.getAttribute( 'data-rtrs-mcp-copy-cmd' ) ) : event.target.closest( '.rtrs-mcps-cmd-code, [data-rtrs-mcp-auth-result]' );
				if ( target && root.contains( target ) ) {
					authCopy( target );
				}
			} );
			// The manual configuration's step links to the box in the left column (D27): focus it there.
			root.addEventListener( 'click', function ( event ) {
				var link = event.target.closest( '[data-rtrs-mcp-goto-auth]' );
				var box = link ? document.getElementById( link.getAttribute( 'href' ).slice( 1 ) ) : null;
				if ( box ) {
					event.preventDefault();
					box.scrollIntoView( { block: 'start' } );
					box.focus( { preventScroll: true } );
				}
			} );
			root.addEventListener( 'keydown', function ( event ) {
				var panel = event.target.closest( '.rtrs-mcps-cmd-code' );
				if ( panel && ( 'Enter' === event.key || ' ' === event.key ) ) {
					event.preventDefault();
					authCopy( panel );
				}
			} );
			root.querySelectorAll( '[data-rtrs-mcp-auth-helper]' ).forEach( function ( helper ) {
				var box = helper.closest( '[data-rtrs-mcp-auth]' );
				var create = helper.querySelector( '[data-rtrs-mcp-auth-create]' );
				var nocheck = helper.querySelector( '[data-rtrs-mcp-auth-nocheck]' );
				var out = helper.querySelector( '[data-rtrs-mcp-auth-out]' );
				var result = helper.querySelector( '[data-rtrs-mcp-auth-result]' );
				// UTF-8 bytes, then Base64 (btoa takes one byte per character).
				var encode = function ( user, pass ) {
					var bytes = new window.TextEncoder().encode( user + ':' + pass );
					var binary = '';
					bytes.forEach( function ( b ) {
						binary += String.fromCharCode( b );
					} );
					return window.btoa( binary );
				};
				var show = function ( value ) {
					// Only the Base64 value: it goes in place of BASE64_OF_USERNAME_COLON_APPLICATION_PASSWORD (step 3).
					result.value = value;
					out.hidden = false;
				};
				// MCP-H1.1: the page's own origin plus the REST path (and a ?rest_route= query on plain permalinks).
				var checkUrl = function () {
					var path = String( helper.getAttribute( 'data-rtrs-mcp-auth-check' ) || '' );
					if ( '/' !== path.charAt( 0 ) || '/' === path.charAt( 1 ) ) {
						path = '/';
					}
					return window.location.origin + path;
				};
				// The JSON of a response, also when text (e.g. PHP notices) comes before the first "{".
				var parse = function ( text ) {
					var at = text.indexOf( '{' );
					if ( at < 0 ) {
						return null;
					}
					try {
						var json = JSON.parse( text.slice( at ) );
						return json && 'object' === typeof json ? json : null;
					} catch ( e ) {
						return null;
					}
				};
				// One GET with a 20 s timeout; one more try after a timeout or a network error. Resolves { status, text } or { error: timeout | blocked }.
				var check = function ( value, tries ) {
					var controller = new window.AbortController();
					var timedOut = false;
					var timer = window.setTimeout( function () {
						timedOut = true;
						controller.abort();
					}, 20000 );
					helper.rtrsAbort = function () {
						helper.rtrsLeaving = true;
						controller.abort();
					};
					return window.fetch( checkUrl(), { method: 'GET', mode: 'same-origin', credentials: 'omit', cache: 'no-store', headers: { Authorization: 'Basic ' + value }, signal: controller.signal } )
						.then( function ( response ) {
							return response.text().then( function ( text ) {
								return { status: response.status, text: text };
							}, function () {
								return { status: response.status, text: '' };
							} );
						} )
						.then( function ( res ) {
							window.clearTimeout( timer );
							return res;
						}, function () {
							window.clearTimeout( timer );
							if ( helper.rtrsLeaving ) {
								return { error: 'left' };
							}
							return tries > 1 ? check( value, tries - 1 ) : { error: timedOut ? 'timeout' : 'blocked' };
						} );
				};
				create.addEventListener( 'click', function () {
					var user = helper.querySelector( '[data-rtrs-mcp-auth-user]' ).value;
					var pass = helper.querySelector( '[data-rtrs-mcp-auth-pass]' ).value;
					// A new attempt always clears an earlier value first.
					result.value = '';
					out.hidden = true;
					nocheck.hidden = true;
					if ( ! user || ! pass ) {
						announce( box, i18n.needBoth );
						return;
					}
					// MCP-H1: WordPress can't accept application passwords here: no request, no value.
					if ( '1' !== helper.getAttribute( 'data-rtrs-mcp-auth-available' ) ) {
						announce( box, i18n.appPassOff );
						return;
					}
					var value = encode( user, pass );
					helper.rtrsLeaving = false;
					create.disabled = true;
					// Check the pair with this site: GET, same origin, no cookies, the pair only in the header.
					check( value, 2 ).then( function ( res ) {
						// Leaving the page (pagehide wiped the fields): never put a value back.
						if ( helper.rtrsLeaving ) {
							return;
						}
						if ( res.error ) {
							if ( 'left' !== res.error ) {
								announce( box, 'timeout' === res.error ? i18n.appPassCheckTimeout : i18n.appPassCheckBlocked );
								nocheck.hidden = false;
							}
							return;
						}
						var json = parse( res.text );
						var code = json && 'string' === typeof json.code ? json.code : '';
						if ( 200 === res.status ) {
							// Accepted. The other-user note only when the user id can be read.
							show( value );
							var other = json && undefined !== json.id && null !== json.id && String( json.id ) !== helper.getAttribute( 'data-rtrs-mcp-auth-uid' );
							var name = json && 'string' === typeof json.name ? json.name : '';
							// announce() sets textContent: the name is inserted as text, never as HTML.
							announce( box, other ? i18n.valueCreated + ' ' + i18n.appPassOtherUser.replace( '%s', function () {
								return name;
							} ) : i18n.valueCreated );
						} else if ( -1 !== [ 'application_passwords_disabled', 'application_passwords_disabled_for_user' ].indexOf( code ) ) {
							announce( box, i18n.appPassUserOff );
						} else if ( ( 401 === res.status || 403 === res.status ) && ( -1 !== [ 'incorrect_password', 'invalid_username', 'invalid_email', 'rest_not_logged_in' ].indexOf( code ) || ( 401 === res.status && ! json ) ) ) {
							announce( box, i18n.appPassRejected );
						} else {
							announce( box, i18n.appPassCheckStatus.replace( '%d', String( res.status ) ) );
							nocheck.hidden = false;
						}
					} ).then( function () {
						helper.rtrsAbort = null;
						create.disabled = false;
					} );
				} );
				// "Create without checking": the value as before, nothing sent.
				helper.querySelector( '[data-rtrs-mcp-auth-nocheck-btn]' ).addEventListener( 'click', function () {
					var user = helper.querySelector( '[data-rtrs-mcp-auth-user]' ).value;
					var pass = helper.querySelector( '[data-rtrs-mcp-auth-pass]' ).value;
					if ( ! user || ! pass ) {
						announce( box, i18n.needBoth );
						return;
					}
					show( encode( user, pass ) );
					nocheck.hidden = true;
					announce( box, i18n.valueUnchecked );
				} );
			} );
			// Put the visitor's computer first and mark it.
			var uaPlatform = navigator.userAgentData && navigator.userAgentData.platform ? navigator.userAgentData.platform : navigator.userAgent;
			var os = /win/i.test( uaPlatform ) ? 'windows' : ( /mac|linux|x11|cros|android|iphone|ipad/i.test( uaPlatform ) ? 'unix' : '' );
			if ( os ) {
				root.querySelectorAll( '[data-rtrs-mcp-cmds]' ).forEach( function ( list ) {
					var mine = list.querySelector( '[data-rtrs-mcp-os="' + os + '"]' );
					list.insertBefore( mine, list.firstChild );
					mine.classList.add( 'is-yours' );
					mine.querySelector( '.rtrs-mcps-cmd-yours' ).hidden = false;
				} );
			}
			// Leaving the page: the helper forgets everything.
			window.addEventListener( 'pagehide', function () {
				root.querySelectorAll( '[data-rtrs-mcp-auth-helper]' ).forEach( function ( helper ) {
					var user = helper.querySelector( '[data-rtrs-mcp-auth-user]' );
					if ( helper.rtrsAbort ) {
						helper.rtrsAbort();
					}
					helper.querySelector( '[data-rtrs-mcp-auth-pass]' ).value = '';
					helper.querySelector( '[data-rtrs-mcp-auth-result]' ).value = '';
					helper.querySelector( '[data-rtrs-mcp-auth-out]' ).hidden = true;
					helper.querySelector( '[data-rtrs-mcp-auth-nocheck]' ).hidden = true;
					user.value = user.getAttribute( 'data-rtrs-mcp-default' ) || '';
				} );
			} );

			// AI app access (D26.1): one button that does the opposite, saved at once; the card then shows the new state.
			var access = root.querySelector( '[data-rtrs-mcp-access]' );
			if ( access && window.fetch ) {
				var accessBtn = access.querySelector( '.rtrs-mcps-access-btn' );
				var accessStatus = access.querySelector( '.rtrs-mcps-access-status' );
				var accessState = root.querySelector( '[data-rtrs-mcp-access-state]' );
				var accessLast = root.querySelector( '.rtrs-mcps-access-last' );
				var setOff = function ( off ) {
					if ( off ) {
						root.setAttribute( 'data-rtrs-mcp-off', '1' );
					} else {
						root.removeAttribute( 'data-rtrs-mcp-off' );
					}
					root.querySelectorAll( '[data-rtrs-mcp-generate]' ).forEach( function ( form ) {
						var note = form.querySelector( '.rtrs-mcps-off-note' );
						var btn = form.querySelector( 'button[type="submit"]' );
						note.hidden = ! off;
						if ( '1' !== form.getAttribute( 'data-rtrs-mcp-blocked' ) ) {
							if ( off ) {
								btn.setAttribute( 'aria-describedby', note.id );
							} else {
								btn.removeAttribute( 'aria-describedby' );
							}
						}
						form.dispatchEvent( new window.CustomEvent( 'rtrs-mcp-access' ) );
					} );
				};
				access.addEventListener( 'submit', function ( event ) {
					event.preventDefault();
					var turnOn = '1' === accessBtn.value;
					if ( ! turnOn && ! window.confirm( access.getAttribute( 'data-rtrs-mcp-confirm' ) ) ) {
						return;
					}
					var label = accessBtn.textContent;
					accessBtn.disabled = true;
					accessBtn.setAttribute( 'aria-busy', 'true' );
					accessBtn.textContent = accessBtn.getAttribute( 'data-rtrs-mcp-busy' );
					accessStatus.textContent = '';
					accessStatus.classList.remove( 'is-error' );
					var body = new window.FormData( access );
					body.set( 'enabled', accessBtn.value );
					window.fetch( root.getAttribute( 'data-rtrs-mcp-ajax' ), { method: 'POST', credentials: 'same-origin', cache: 'no-store', body: body } )
						.then( function ( response ) {
							return response.json();
						} )
						.then( function ( json ) {
							if ( ! json || ! json.success || ! json.data || 'boolean' !== typeof json.data.enabled ) {
								throw new Error( json && json.data && 'string' === typeof json.data.message ? json.data.message : i18n.accessFailed );
							}
							var d = json.data;
							accessState.querySelector( 'strong' ).textContent = d.state;
							accessState.querySelector( 'span' ).textContent = d.text;
							accessBtn.value = d.enabled ? '0' : '1';
							accessBtn.classList.toggle( 'button-primary', ! d.enabled );
							accessBtn.setAttribute( 'data-rtrs-mcp-busy', d.busy );
							label = d.button;
							if ( accessLast && d.last ) {
								accessLast.textContent = d.last;
							}
							setOff( ! d.enabled );
							accessStatus.textContent = d.saved;
						} )
						.catch( function ( error ) {
							// The state stays as it was; say why.
							accessStatus.textContent = error && error.message ? error.message : i18n.accessFailed;
							accessStatus.classList.add( 'is-error' );
						} )
						.then( function () {
							accessBtn.textContent = label;
							accessBtn.disabled = false;
							accessBtn.removeAttribute( 'aria-busy' );
						} );
				} );
			}

			window.addEventListener( 'pagehide', function () {
				root.querySelectorAll( '.rtrs-mcps-prompt[data-rtrs-mcp-saved-text]' ).forEach( function ( pre ) {
					var panel = pre.closest( '[role="tabpanel"]' );
					var saved = pre.getAttribute( 'data-rtrs-mcp-saved-text' );
					pre.textContent = saved;
					pre.hidden = ! saved;
					panel.querySelector( '.rtrs-mcps-placeholder' ).hidden = !! saved;
					panel.querySelector( '.rtrs-mcps-promptview .rtrs-mcps-copy' ).hidden = ! saved;
					panel.querySelector( '.rtrs-mcps-result-note' ).hidden = true;
					panel.querySelector( '.rtrs-mcps-saved-note' ).hidden = ! saved;
				} );
			} );

			// Start: an app named in the address (old MCP Docs setup links keep their anchor), else the remembered one.
			var hash = window.location.hash.slice( 1 );
			var match = /^rtrs-mcp-(?:tab|panel|prompt|promptview|manual|check|config|authhowto)-(claude-code|claude-desktop|codex|cursor|other)/.exec( hash );
			var start = match ? tabFor( match[ 1 ] ) : null;
			if ( ! start ) {
				var saved = null;
				try {
					saved = window.localStorage.getItem( storeKey );
				} catch ( e ) {}
				start = saved ? tabFor( saved ) : null;
			}
			if ( start ) {
				selectApp( start, false, !! match );
			}
			if ( match && ( 0 === hash.indexOf( 'rtrs-mcp-manual-' ) || 0 === hash.indexOf( 'rtrs-mcp-config-' ) ) ) {
				showManual( document.getElementById( 'rtrs-mcp-panel-' + match[ 1 ] ).querySelector( '.rtrs-mcps-manual-toggle' ), true );
			}
			var target = hash ? document.getElementById( hash ) : null;
			if ( target && root.contains( target ) ) {
				target.scrollIntoView();
			}
		} )();
	</script>
</div>
