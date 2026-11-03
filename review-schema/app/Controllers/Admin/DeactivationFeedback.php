<?php
/**
 * Deactivation feedback modal.
 *
 * Renders a "Quick Feedback" dialog on the WordPress plugins screen when the
 * user clicks the plugin's Deactivate link, collects an optional reason and
 * message, and forwards it to the RadiusTheme plugin survey endpoint. The
 * survey request is strictly best-effort: deactivation always proceeds.
 *
 * @package Rtrs
 */

namespace Rtrs\Controllers\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class DeactivationFeedback
 */
class DeactivationFeedback {

	/**
	 * Base id/class prefix used for every element this class prints.
	 *
	 * Every selector is scoped with this prefix so the dialog cannot clash
	 * with other RadiusTheme plugins that print a similar modal.
	 *
	 * @var string
	 */
	private const PREFIX = 'rtrs-deactivation';

	/**
	 * Plugin identifier expected by the survey endpoint.
	 *
	 * Also selects the spreadsheet tab the row is appended to, so it must
	 * stay exactly "SchemaEngineAI".
	 *
	 * @var string
	 */
	private const PLUGIN_KEY = 'SchemaEngineAI';

	/**
	 * Survey endpoint receiving the feedback.
	 *
	 * @var string
	 */
	private const SURVEY_ENDPOINT = 'https://shopbuilderwp.com/wp-json/RadiusTheme/pluginSurvey/v1/Survey/appendToSheet';

	/**
	 * Support ticket URL shown inside the dialog.
	 *
	 * @var string
	 */
	private const SUPPORT_URL = 'https://www.radiustheme.com/contact/';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_footer', [ __CLASS__, 'render' ], 99 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
	}

	/**
	 * Deactivation reasons offered in the dialog.
	 *
	 * @return array List of reason key => label pairs.
	 */
	public static function get_reasons() {
		return [
			'bug_issue_detected'     => esc_html__( 'Bug or issue detected', 'review-schema' ),
			'conflict'               => esc_html__( 'Conflicts with my theme or another plugin', 'review-schema' ),
			'found_a_better_plugin'  => esc_html__( 'I found a better plugin', 'review-schema' ),
			'no_longer_needed'       => esc_html__( 'I no longer need the plugin', 'review-schema' ),
			'temporary_deactivation' => esc_html__( "It's a temporary deactivation", 'review-schema' ),
		];
	}

	/**
	 * Print the dialog markup and styles on the plugins screen only (the
	 * script is enqueued by enqueue_scripts()).
	 *
	 * `get_current_screen()` is deliberately not used here: the dialog has to
	 * render even when the screen object is unavailable or filtered away.
	 *
	 * @return void
	 */
	public static function render() {
		global $pagenow;

		if ( 'plugins.php' !== $pagenow ) {
			return;
		}

		self::render_styles();
		self::render_markup();
	}

	/**
	 * Print the dialog markup.
	 *
	 * @return void
	 */
	public static function render_markup() {
		$prefix = self::PREFIX;
		?>
		<div id="<?php echo esc_attr( $prefix ); ?>-dialog" title="<?php esc_attr_e( 'Quick Feedback', 'review-schema' ); ?>">
			<div class="<?php echo esc_attr( $prefix ); ?>-content">
				<div id="<?php echo esc_attr( $prefix ); ?>-form-body">
					<p class="<?php echo esc_attr( $prefix ); ?>-intro">
						<?php esc_html_e( 'Having trouble?', 'review-schema' ); ?><br/>
						<?php
						printf(
							/* translators: %s: Support ticket link. */
							esc_html__( 'For faster and more accurate support, please %s — our support agent will personally review and resolve your issue.', 'review-schema' ),
							sprintf(
								'<a target="_blank" href="%1$s" class="%2$s-support-link">%3$s</a>',
								esc_url( self::SUPPORT_URL ),
								esc_attr( $prefix ),
								esc_html__( 'open a support ticket', 'review-schema' )
							)
						);
						?>
					</p>

					<div class="<?php echo esc_attr( $prefix ); ?>-input-header">
						<?php esc_html_e( 'If you’d prefer not to open a support ticket, please take a moment to share why you’re deactivating SchemaEngine AI:', 'review-schema' ); ?>
					</div>

					<?php foreach ( self::get_reasons() as $reason_key => $reason_label ) : ?>
						<div class="<?php echo esc_attr( $prefix ); ?>-input-wrapper<?php echo 'found_a_better_plugin' === $reason_key ? ' conditional' : ''; ?>">
							<input id="<?php echo esc_attr( $prefix . '-' . $reason_key ); ?>"
								   class="<?php echo esc_attr( $prefix ); ?>-input"
								   type="radio"
								   name="rtrs_reason_key"
								   value="<?php echo esc_attr( $reason_key ); ?>">
							<label for="<?php echo esc_attr( $prefix . '-' . $reason_key ); ?>" class="<?php echo esc_attr( $prefix ); ?>-label">
								<?php echo esc_html( $reason_label ); ?>
							</label>
							<?php if ( 'found_a_better_plugin' === $reason_key ) : ?>
								<input class="<?php echo esc_attr( $prefix ); ?>-better-plugin"
									   type="text"
									   name="rtrs_reason_found_a_better_plugin"
									   placeholder="<?php esc_attr_e( 'Please share the plugin name', 'review-schema' ); ?>">
							<?php endif; ?>
						</div>
					<?php endforeach; ?>

					<span class="<?php echo esc_attr( $prefix ); ?>-error"></span>
				</div>

				<div class="<?php echo esc_attr( $prefix ); ?>-extra" style="display:none;">
					<p>
						<?php esc_html_e( 'Please let us know about any issues you are facing with the plugin. How can we improve the plugin?', 'review-schema' ); ?>
					</p>
					<div class="<?php echo esc_attr( $prefix ); ?>-text-wrapper">
						<textarea id="<?php echo esc_attr( $prefix ); ?>-feedback" rows="2" cols="40"
								  placeholder="<?php esc_attr_e( 'Write something here. How can we improve the plugin?', 'review-schema' ); ?>"></textarea>
						<span class="<?php echo esc_attr( $prefix ); ?>-error"></span>
					</div>
				</div>

				<p class="<?php echo esc_attr( $prefix ); ?>-privacy">
					<?php esc_html_e( '"Submit & Deactivate" sends your selected reason, your message, your site URL and the plugin version to RadiusTheme (shopbuilderwp.com) to help us improve the plugin. "Skip & Deactivate" sends nothing.', 'review-schema' ); ?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Print the dialog styles.
	 *
	 * Every rule is scoped to the plugin specific dialog id, to the widget
	 * class added on open, or to the body class toggled while the dialog is
	 * open, so no jQuery UI defaults leak into other plugins' dialogs.
	 *
	 * @return void
	 */
	public static function render_styles() {
		$prefix = self::PREFIX;
		?>
		<style id="<?php echo esc_attr( $prefix ); ?>-style">
			#<?php echo esc_attr( $prefix ); ?>-dialog {
				display: none;
				padding: 30px !important;
				text-align: left;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget {
				background-color: #fefefe;
				box-shadow: 0 4px 8px 0 rgba(0, 0, 0, 0.2), 0 6px 20px 0 rgba(0, 0, 0, 0.19);
				z-index: 9999;
				position: fixed !important;
				top: 50% !important;
				left: 50% !important;
				transform: translate(-50%, -50%) !important;
				max-height: 90vh;
				overflow-y: auto;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-titlebar {
				padding: 18px 15px;
				box-shadow: 0 0 3px rgba(0, 0, 0, 0.1);
				text-align: left;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-titlebar-close {
				display: none;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-title {
				text-transform: uppercase;
				font-weight: 700;
				font-size: 16px;
				padding-left: 15px;
				padding-right: 15px;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-buttonpane,
			.<?php echo esc_attr( $prefix ); ?>-widget .ui-widget-content {
				border: 0;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-resizable-handle {
				display: none !important;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-buttonset {
				background-color: #fefefe;
				box-shadow: none;
				z-index: 99;
				padding: 0 30px 25px;
				display: flex;
				justify-content: space-between;
				gap: 10px;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-buttonset .ui-button {
				min-width: 110px;
				text-align: center;
				border: none;
				outline: none;
				padding: 8px 16px;
				border-radius: 5px;
				height: 40px;
				font-size: 12px;
				font-weight: 500;
				line-height: 1.2;
				display: inline-flex;
				align-items: center;
				justify-content: center;
				cursor: pointer;
				transition: 0.3s all;
				margin: 0;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-buttonset .ui-button:first-child {
				background: #5d3dfd;
				color: #fff;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-buttonset .ui-button:first-child:hover {
				background: #4a2fd6;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-buttonset .ui-button:last-child {
				background: none;
			}

			.<?php echo esc_attr( $prefix ); ?>-widget .ui-dialog-buttonset .ui-button:last-child:hover {
				background: #d80e0e;
				color: #fff;
			}

			body.<?php echo esc_attr( $prefix ); ?>-open .ui-widget-overlay.ui-front {
				position: fixed;
				top: 0;
				left: 0;
				right: 0;
				bottom: 0;
				z-index: 999;
				background-color: rgba(0, 0, 0, 0.5);
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-content {
				position: relative;
				margin: auto;
				padding: 0;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-content > * {
				width: 100%;
				overflow: hidden;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog p {
				font-size: 14px;
				color: #4b5563;
				line-height: 1.55;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-intro {
				margin: 0 0 15px 0;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-support-link {
				display: inline-block;
				padding: 2px 8px;
				margin: 0 2px;
				background: rgba(216, 14, 14, 0.08);
				color: #d80e0e;
				font-weight: 600;
				border-radius: 4px;
				text-decoration: none;
				border: 1px solid rgba(216, 14, 14, 0.25);
				transition: background 0.15s ease, color 0.15s ease, border-color 0.15s ease;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-support-link:hover,
			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-support-link:focus {
				background: #d80e0e;
				color: #fff;
				border-color: #d80e0e;
				text-decoration: none;
				outline: none;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-input-header {
				font-weight: 600;
				font-size: 14px;
				line-height: 1.5;
				margin-bottom: 16px;
				color: #1f2937;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-input-wrapper {
				margin-bottom: 6px;
				display: flex;
				align-items: center;
				gap: 10px;
				padding: 10px 12px;
				font-size: 14px;
				border: 1px solid #e5e7eb;
				border-radius: 8px;
				background: #fff;
				cursor: pointer;
				transition: border-color 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-input-wrapper:hover {
				border-color: #5d3dfd;
				background: rgba(93, 61, 253, 0.04);
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-input-wrapper:has(input[type="radio"]:checked) {
				border-color: #5d3dfd;
				background: rgba(93, 61, 253, 0.06);
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-label {
				flex: 1;
				cursor: pointer;
				user-select: none;
				color: #1f2937;
				font-weight: 500;
				line-height: 1.4;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog input[type="radio"] {
				appearance: none;
				-webkit-appearance: none;
				width: 18px;
				height: 18px;
				border: 1.5px solid #cbd5e1;
				border-radius: 50%;
				background: #fff;
				cursor: pointer;
				position: relative;
				flex: 0 0 auto;
				box-sizing: border-box;
				outline: none;
				box-shadow: none;
				transition: border-color 0.15s ease;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog input[type="radio"]:hover,
			#<?php echo esc_attr( $prefix ); ?>-dialog input[type="radio"]:focus,
			#<?php echo esc_attr( $prefix ); ?>-dialog input[type="radio"]:focus-visible,
			#<?php echo esc_attr( $prefix ); ?>-dialog input[type="radio"]:active {
				outline: none;
				box-shadow: none;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog input[type="radio"]:hover {
				border-color: #94a3b8;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog input[type="radio"]:checked {
				border-color: #5d3dfd;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog input[type="radio"]:checked::after {
				content: '';
				position: absolute;
				top: 50%;
				left: 50%;
				transform: translate(-50%, -50%);
				width: 8px;
				height: 8px;
				border-radius: 50%;
				background: #5d3dfd;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-input-wrapper.conditional {
				flex-wrap: wrap;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-better-plugin {
				flex: 0 0 calc(100% - 28px);
				margin: 8px 0 0 28px;
				min-width: 250px;
				min-height: 38px;
				border: 1px solid #cbd5e1;
				border-radius: 6px;
				padding: 0 12px;
				font-size: 13px;
				transition: border-color 0.15s ease, box-shadow 0.15s ease;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-better-plugin:focus {
				border-color: #5d3dfd;
				outline: none;
				box-shadow: 0 0 0 3px rgba(93, 61, 253, 0.15);
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-error {
				display: block;
				color: red;
				font-size: 13px;
				margin-top: 5px;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-extra {
				margin: 6px 0 10px;
				padding: 12px 14px;
				background: #f8fafc;
				border: 1px dashed #cbd5e1;
				border-radius: 8px;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog .<?php echo esc_attr( $prefix ); ?>-extra p {
				margin: 0 0 8px !important;
				font-size: 13px !important;
				font-weight: 500;
				color: #4b5563;
				line-height: 1.4;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog textarea {
				border: 1px solid #cbd5e1;
				border-radius: 6px;
				padding: 8px 10px;
				width: 100%;
				min-height: 56px;
				max-height: 120px;
				font-size: 13px;
				line-height: 1.45;
				resize: vertical;
				transition: border-color 0.15s ease, box-shadow 0.15s ease;
			}

			#<?php echo esc_attr( $prefix ); ?>-dialog textarea:focus {
				border-color: #5d3dfd;
				outline: none;
				box-shadow: 0 0 0 3px rgba(93, 61, 253, 0.15);
			}

			.<?php echo esc_attr( $prefix ); ?>-loader {
				position: absolute;
				inset: 0;
				display: flex;
				align-items: center;
				justify-content: center;
				background: rgba(255, 255, 255, 0.72);
				z-index: 100;
				border-radius: inherit;
			}

			.<?php echo esc_attr( $prefix ); ?>-loader .<?php echo esc_attr( $prefix ); ?>-spinner {
				width: 40px;
				height: 40px;
				border: 3px solid rgba(93, 61, 253, 0.2);
				border-top-color: #5d3dfd;
				border-radius: 50%;
				animation: <?php echo esc_attr( $prefix ); ?>-spin 0.8s linear infinite;
			}

			@keyframes <?php echo esc_attr( $prefix ); ?>-spin {
				to {
					transform: rotate(360deg);
				}
			}
		</style>
		<?php
	}

	/**
	 * Enqueue the dialog script on the Plugins screen, with its data and labels.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue_scripts( $hook_suffix ) {
		if ( 'plugins.php' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_script(
			'rtrs-deactivation-feedback',
			rtrs()->get_assets_uri( 'js/deactivation-feedback.js' ),
			[ 'jquery', 'jquery-ui-dialog' ],
			rtrs()->get_assets_version( 'js/deactivation-feedback.js' ),
			true
		);
		wp_localize_script(
			'rtrs-deactivation-feedback',
			'rtrsDeactivationFeedback',
			[
				'prefix'         => self::PREFIX,
				'pluginFile'     => plugin_basename( RTRS_PLUGIN_FILE ),
				'websiteUrl'     => home_url(),
				'surveyEndpoint' => self::SURVEY_ENDPOINT,
				'pluginKey'      => self::PLUGIN_KEY,
				'version'        => defined( 'RTRS_VERSION' ) ? RTRS_VERSION : '',
				'date'           => gmdate( 'M j, Y' ),
				'i18n'           => [
					'chooseReason' => __( 'Choose the reason', 'review-schema' ),
					'moreDetails'  => __( 'Please provide more details regarding the issue so we can address it in future updates.', 'review-schema' ),
					'submit'       => __( 'Submit & Deactivate', 'review-schema' ),
					'skip'         => __( 'Skip & Deactivate', 'review-schema' ),
				],
			]
		);
	}
}
