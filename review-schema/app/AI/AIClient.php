<?php
/**
 * AI Client - Handles communication with AI APIs (OpenAI / Anthropic Claude / Google Gemini).
 *
 * @package Rtrs\AI
 * @since   1.0.0
 */

namespace Rtrs\AI;

defined( 'ABSPATH' ) || exit;

class AIClient {

	/**
	 * Recommended minimum Max Tokens for OpenAI reasoning models.
	 *
	 * Reasoning tokens count toward max_completion_tokens, so a low limit can
	 * leave too little budget for the visible output. This is a recommendation
	 * shown to the user only — it is never applied to the request.
	 *
	 * @var int
	 */
	const REASONING_RECOMMENDED_MAX_TOKENS = 25000;

	/**
	 * Default OpenAI model, used when no model has been explicitly selected.
	 *
	 * Shared by the settings field default and the runtime fallback so the
	 * model the settings page shows is the model actually requested.
	 *
	 * @var string
	 */
	const DEFAULT_OPENAI_MODEL = 'gpt-4.1';

	/**
	 * Default Gemini model, used when no model has been explicitly selected.
	 *
	 * Gemini 2.5 access is limited to keys that have used it before, so new
	 * installs default to the stable model Google names as its replacement.
	 *
	 * @var string
	 */
	const DEFAULT_GEMINI_MODEL = 'gemini-3.8-flash';

	/**
	 * Default Anthropic model, used when no model has been explicitly selected.
	 *
	 * Claude Haiku 4.5 is a legacy model; Claude Haiku 5.5 is Anthropic's
	 * current Haiku and the lowest-cost current Claude model.
	 *
	 * @var string
	 */
	const DEFAULT_ANTHROPIC_MODEL = 'claude-haiku-5-5';

	/**
	 * Allowed shape for a filter-supplied replacement model ID, and for the
	 * final Gemini model ID placed in the request URL.
	 *
	 * Must start with a letter or digit, then letters, digits, '.', '_' or '-'.
	 * Rejects '', '.', '..', whitespace, control characters and slashes.
	 * Replacements from 'rtrs_ai_model_shutdowns' or
	 * 'rtrs_gemini_model_replacements' that do not match are ignored.
	 *
	 * @var string
	 */
	const MODEL_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]*$/D';

	/**
	 * Provider-announced model shutdowns, keyed by provider then model ID.
	 *
	 * From the 'from' date (UTC, inclusive) requests for the model are sent to
	 * the provider's recommended replacement instead. Saved settings are never
	 * rewritten — the remap is applied at request time only.
	 *
	 * Sources:
	 * - OpenAI deprecations (2026-04-22 notice): gpt-4.1-nano → gpt-5.6-luna on 2026-10-23.
	 * - Anthropic model deprecations (2026-09-30 notice): claude-sonnet-4-5-20250929 → claude-sonnet-5-5 on 2026-11-30.
	 *
	 * @var array<string, array<string, array{replacement: string, from: string}>>
	 */
	const MODEL_SHUTDOWNS = [
		'openai'    => [
			'gpt-4.1-nano'            => [
				'replacement' => 'gpt-5.6-luna',
				'from'        => '2026-10-23',
			],
			'gpt-4.1-nano-2025-04-14' => [
				'replacement' => 'gpt-5.6-luna',
				'from'        => '2026-10-23',
			],
		],
		'anthropic' => [
			'claude-sonnet-4-5-20250929' => [
				'replacement' => 'claude-sonnet-5-5',
				'from'        => '2026-11-30',
			],
		],
	];

	/**
	 * API provider identifier.
	 *
	 * @var string
	 */
	private $provider;

	/**
	 * API key for authentication.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * AI model to use for completions.
	 *
	 * @var string
	 */
	private $model;

	/**
	 * Maximum tokens for the AI response.
	 *
	 * @var int
	 */
	private $max_tokens;

	/**
	 * HTTP request timeout, in seconds, for the outbound AI API call.
	 *
	 * @var int
	 */
	private $timeout;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->provider = AIInit::getSetting( 'api_provider', 'openai' );

		// A corrupted (non-string) provider already falls through to OpenAI below; make that explicit.
		if ( ! is_string( $this->provider ) ) {
			$this->provider = 'openai';
		}

		// Read the correct API key and model based on the selected provider.
		switch ( $this->provider ) {
			case 'anthropic':
				$default_model = self::DEFAULT_ANTHROPIC_MODEL;
				$this->api_key = AIInit::getSetting( 'anthropic_api_key', '' );
				$this->model   = self::model_setting_string( AIInit::getSetting( 'anthropic_model', $default_model ) );
				break;
			case 'gemini':
				$default_model = self::DEFAULT_GEMINI_MODEL;
				$this->api_key = AIInit::getSetting( 'gemini_api_key', '' );
				$this->model   = self::model_setting_string( AIInit::getSetting( 'gemini_model', $default_model ) );
				break;
			default:
				$default_model = self::DEFAULT_OPENAI_MODEL;
				$this->api_key = AIInit::getSetting( 'openai_api_key', '' );
				$this->model   = self::model_setting_string( AIInit::getSetting( 'openai_model', $default_model ) );
				break;
		}

		// Backward compatibility: fall back to the old unified 'api_key' setting.
		if ( empty( $this->api_key ) ) {
			$this->api_key = AIInit::getSetting( 'api_key', '' );
		}

		// Backward compatibility: fall back to the old unified 'model' setting.
		if ( empty( $this->model ) ) {
			$this->model = self::model_setting_string( AIInit::getSetting( 'model', $default_model ) );
		}

		// A corrupted (non-string) saved model must not reach the request builders.
		if ( '' === $this->model ) {
			$this->model = $default_model;
		}

		$this->model = self::resolve_model( $this->provider, $this->model );

		// Output token budget comes from the "Max Tokens" settings control.
		$this->max_tokens = (int) AIInit::getSetting( 'max_tokens', 4096 );

		if ( $this->max_tokens < 1 ) {
			$this->max_tokens = 4096;
		}

		/**
		 * Filter the outbound AI request timeout (seconds).
		 *
		 * Keeps the connection bounded so a hung provider cannot hold the
		 * PHP worker open indefinitely. Defaults to 120s; configurable via
		 * the 'request_timeout' setting.
		 *
		 * @param int $timeout Timeout in seconds.
		 */
		$this->timeout = (int) apply_filters( 'rtrs_ai_request_timeout', (int) AIInit::getSetting( 'request_timeout', 120 ) );

		if ( $this->timeout < 30 ) {
			$this->timeout = 120;
		}
	}

	/**
	 * Whether an OpenAI model ID belongs to a reasoning model family.
	 *
	 * Matches the o-series (o1, o3-mini, o4-mini…) and the GPT-5 / GPT-6
	 * families (gpt-5, gpt-5-mini, gpt-5.1, gpt-6-luna…). The family must be
	 * followed by "-" or the end of the ID, so IDs such as gpt-4o, gpt-4.1,
	 * gpt-50 or omni-moderation are not matched.
	 *
	 * @since 3.1.2
	 *
	 * @param string $model OpenAI model ID.
	 * @return bool
	 */
	public static function is_reasoning_model( $model ) {
		if ( ! is_string( $model ) || '' === $model ) {
			return false;
		}

		return 1 === preg_match( '/^(?:o\d+|gpt-[56](?:\.\d+)?)(?:-|$)/', $model );
	}

	/**
	 * Resolve the model ID actually sent to the provider.
	 *
	 * Applies provider-announced shutdowns from their effective date, then the
	 * legacy Gemini replacement map. The saved setting is left untouched, so a
	 * user's explicit selection is never overwritten in the database.
	 *
	 * @since 3.1.2
	 *
	 * @param string   $provider  Provider identifier (openai|anthropic|gemini).
	 * @param string   $model     Saved model ID.
	 * @param int|null $timestamp Unix time to evaluate shutdown dates at. Defaults to now.
	 * @return string Model ID to send.
	 */
	public static function resolve_model( $provider, $model, $timestamp = null ) {
		$model = self::model_setting_string( $model );

		if ( '' === $model ) {
			return $model;
		}

		$provider  = is_string( $provider ) ? $provider : '';
		$timestamp = null === $timestamp ? time() : (int) $timestamp;
		$shutdowns = self::MODEL_SHUTDOWNS[ $provider ] ?? [];

		/**
		 * Filter the provider-announced model shutdowns.
		 *
		 * Return an empty array to disable remapping, or add entries to route a
		 * shut-down model to another replacement from a given UTC date. A
		 * replacement that does not match MODEL_ID_PATTERN is ignored.
		 *
		 * @since 3.1.2
		 *
		 * @param array  $shutdowns model_id => [ 'replacement' => string, 'from' => 'Y-m-d' ].
		 * @param string $provider  Provider identifier.
		 * @param string $model     Saved model ID being resolved.
		 */
		$shutdowns = apply_filters( 'rtrs_ai_model_shutdowns', $shutdowns, $provider, $model );

		$entry = is_array( $shutdowns ) && isset( $shutdowns[ $model ] ) && is_array( $shutdowns[ $model ] ) ? $shutdowns[ $model ] : null;

		if (
			$entry
			&& isset( $entry['replacement'] ) && is_string( $entry['replacement'] )
			&& self::is_valid_model_id( $entry['replacement'] )
			&& ! empty( $entry['from'] ) && is_string( $entry['from'] )
			&& gmdate( 'Y-m-d', $timestamp ) >= $entry['from']
		) {
			$model = $entry['replacement'];
		}

		if ( 'gemini' === $provider ) {
			$model = self::map_gemini_model( $model );
		}

		return $model;
	}

	/**
	 * Normalise a saved model setting to a string.
	 *
	 * Valid string IDs are returned unchanged; a corrupted non-string value
	 * (array, object, number, null) becomes '' so callers can fall back to a
	 * default instead of throwing a TypeError in the request builders.
	 *
	 * @since 3.1.2
	 *
	 * @param mixed $value Saved model setting.
	 * @return string
	 */
	private static function model_setting_string( $value ) {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Whether a Gemini model ID belongs to the Gemini 3 generation or later.
	 *
	 * Google recommends keeping temperature at its default of 1.0 for all
	 * Gemini 3 models; lowering it can cause looping or degraded output.
	 *
	 * @since 3.1.2
	 *
	 * @param string $model Gemini model ID.
	 * @return bool
	 */
	public static function is_gemini_3_or_later( $model ) {
		return is_string( $model ) && 1 === preg_match( '/^gemini-(\d+)(?:[.-]|$)/', $model, $m ) && (int) $m[1] >= 3;
	}

	/**
	 * Whether a value is a well-formed model ID per MODEL_ID_PATTERN.
	 *
	 * @since 3.1.2
	 *
	 * @param mixed $model Candidate model ID.
	 * @return bool
	 */
	public static function is_valid_model_id( $model ) {
		return is_string( $model ) && 1 === preg_match( self::MODEL_ID_PATTERN, $model );
	}

	/**
	 * Remap legacy Gemini model IDs to their current replacements, so an
	 * already-saved selection keeps working without the user having to
	 * re-pick it in the settings.
	 *
	 * A replacement that is not a valid model ID is ignored and the incoming
	 * model (the saved ID, or an already-validated shutdown replacement) is
	 * kept, so the filter can never redirect a request to a malformed ID.
	 *
	 * @param string $model Saved Gemini model ID.
	 * @return string Current model ID.
	 */
	private static function map_gemini_model( $model ) {
		$replacements = [
			'gemini-2.5-flash-lite' => 'gemini-3.5-flash-lite',
		];

		/**
		 * Filter the map of legacy Gemini model IDs to their replacements.
		 *
		 * A replacement that does not match MODEL_ID_PATTERN is ignored.
		 *
		 * @param array  $replacements old_id => new_id pairs.
		 * @param string $model        The saved model ID being resolved.
		 */
		$replacements = apply_filters( 'rtrs_gemini_model_replacements', $replacements, $model );

		return is_array( $replacements ) && isset( $replacements[ $model ] ) && self::is_valid_model_id( $replacements[ $model ] ) ? $replacements[ $model ] : $model;
	}

	/**
	 * Send a prompt to the AI API and get a response.
	 *
	 * @since 1.0.0
	 *
	 * @param string $system_prompt System-level instructions.
	 * @param string $user_prompt   User-level prompt with content data.
	 *
	 * @return array|\WP_Error Parsed response array or WP_Error on failure.
	 */
	public function complete( $system_prompt, $user_prompt ) {
		// Every provider call goes through here: AI off means no call of any kind.
		if ( ! AIInit::ai_enabled() ) {
			return AIInit::ai_disabled_error();
		}

		if ( empty( $this->api_key ) ) {
			return new \WP_Error( 'no_api_key', __( 'AI API key is not configured. Add your provider API key in the AI settings.', 'review-schema' ) );
		}

		$this->prepare_runtime();

		switch ( $this->provider ) {
			case 'anthropic':
				return $this->call_anthropic( $system_prompt, $user_prompt );
			case 'gemini':
				return $this->call_gemini( $system_prompt, $user_prompt );
			default:
				return $this->call_openai( $system_prompt, $user_prompt );
		}
	}

	/**
	 * Raise PHP execution time and memory limits for the long-running AI request.
	 *
	 * AI generation routinely exceeds PHP's default 30s max_execution_time. When
	 * the worker is killed mid-request the server returns an HTML error page
	 * instead of JSON, which surfaces as "The response is not a valid JSON
	 * response" in the block editor. Extending the limit to cover the bounded
	 * HTTP timeout (plus a parsing buffer) keeps the REST response valid.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function prepare_runtime() {
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- guarded + silenced; set_time_limit may be disabled by host, failure is non-fatal.
			@set_time_limit( $this->timeout + 30 );
		}

		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
	}

	/**
	 * Build a user-friendly, actionable error from a failed API response.
	 *
	 * Maps the HTTP status to a clear hint about what the user should adjust,
	 * then appends the provider's own message for context. This ensures every
	 * failure tells the user what to do, not just a raw provider string.
	 *
	 * @since 1.0.0
	 *
	 * @param int        $code HTTP status code returned by the provider.
	 * @param array|null $body Decoded response body (may contain error.message).
	 *
	 * @return \WP_Error
	 */
	private function build_api_error( $code, $body ) {
		$provider_msg = isset( $body['error']['message'] ) ? trim( (string) $body['error']['message'] ) : '';

		switch ( (int) $code ) {
			case 401:
				$hint = __( 'Your AI API key is invalid or expired. Update it in the AI settings.', 'review-schema' );
				break;
			case 403:
				$hint = __( 'The AI provider denied access. Check your API key permissions and billing status in the AI settings.', 'review-schema' );
				break;
			case 404:
				$hint = __( 'The selected AI model was not found. Choose a valid model in the AI settings.', 'review-schema' );
				break;
			case 429:
				$hint = __( 'AI provider rate limit or quota exceeded. Check your plan/usage and try again shortly.', 'review-schema' );
				break;
			case 400:
			case 422:
				$hint = __( 'The AI provider rejected the request. Check the selected model and Max Tokens in the AI settings.', 'review-schema' );
				break;
			case 500:
			case 502:
			case 503:
			case 529:
				$hint = __( 'The AI provider is temporarily unavailable. Please try again in a moment.', 'review-schema' );
				break;
			default:
				/* translators: %d: HTTP status code. */
				$hint = sprintf( __( 'The AI request failed (HTTP %d).', 'review-schema' ), (int) $code );
				break;
		}

		$message = $provider_msg
			? sprintf( '%s (%s)', $hint, $provider_msg )
			: $hint;

		return new \WP_Error( 'api_error', $message, [ 'status' => 500 ] );
	}

	/**
	 * Call the OpenAI Chat Completions API.
	 *
	 * @since 1.0.0
	 *
	 * @param string $system_prompt System instructions.
	 * @param string $user_prompt   User prompt.
	 *
	 * @return array|\WP_Error Parsed JSON response or WP_Error.
	 */
	private function call_openai( $system_prompt, $user_prompt ) {
		$is_o_series = (bool) preg_match( '/^o\d/', $this->model );
		$is_legacy   = (bool) preg_match( '/^gpt-4o/', $this->model );

		$messages = [
			[
				'role'    => $is_o_series ? 'developer' : 'system',
				'content' => $system_prompt,
			],
			[
				'role'    => 'user',
				'content' => $user_prompt,
			],
		];

		$body = [
			'model'           => $this->model,
			'messages'        => $messages,
			'response_format' => [ 'type' => 'json_object' ],
		];

		$body['max_completion_tokens'] = $this->max_tokens;

		if ( $is_legacy ) {
			$body['temperature'] = 0.2;
		}

		$response = wp_remote_post(
			// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Bring-your-own-key: the site admin enters the provider key; the WordPress AI Client is not available on the plugin's WP 6.0 minimum.
			'https://api.openai.com/v1/chat/completions',
			[
				'timeout' => $this->timeout,
				'headers' => [
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $this->api_key,
				],
				'body'    => wp_json_encode( $body ),
			]
		);

		return $this->parse_openai_response( $response );
	}

	/**
	 * Call the Anthropic Messages API.
	 *
	 * @since 1.0.0
	 *
	 * @param string $system_prompt System instructions.
	 * @param string $user_prompt   User prompt.
	 *
	 * @return array|\WP_Error Parsed JSON response or WP_Error.
	 */
	private function call_anthropic( $system_prompt, $user_prompt ) {
		$response = wp_remote_post(
			// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Bring-your-own-key: the site admin enters the provider key; the WordPress AI Client is not available on the plugin's WP 6.0 minimum.
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => $this->timeout,
				'headers' => [
					'Content-Type'      => 'application/json',
					'x-api-key'         => $this->api_key,
					'anthropic-version' => '2023-06-01',
				],
				'body'    => wp_json_encode(
					[
						'model'      => $this->model,
						'max_tokens' => $this->max_tokens,
						'system'     => $system_prompt,
						'messages'   => [
							[
								'role'    => 'user',
								'content' => $user_prompt,
							],
						],
					]
				),
			]
		);

		return $this->parse_anthropic_response( $response );
	}

	/**
	 * Parse OpenAI API response and extract JSON content.
	 *
	 * @since 1.0.0
	 *
	 * @param array|\WP_Error $response HTTP response.
	 *
	 * @return array|\WP_Error Parsed data or WP_Error.
	 */
	private function parse_openai_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code     = wp_remote_retrieve_response_code( $response );
		$raw_body = wp_remote_retrieve_body( $response );
		$body     = json_decode( $raw_body, true );

		if ( $code !== 200 ) {
			return $this->build_api_error( $code, $body );
		}

		if ( null === $body ) {
			return new \WP_Error( 'api_error', __( 'Could not decode API response.', 'review-schema' ) );
		}

		// Handle truncated responses.
		$finish_reason = $body['choices'][0]['finish_reason'] ?? '';
		if ( 'length' === $finish_reason ) {
			if ( self::is_reasoning_model( $this->model ) ) {
				return new \WP_Error( 'api_error', $this->build_reasoning_truncation_message( $body ) );
			}

			return new \WP_Error( 'api_error', __( 'AI response was truncated. Increase Max Tokens in the AI settings, or try a simpler schema type.', 'review-schema' ) );
		}

		$content = $body['choices'][0]['message']['content'] ?? '';

		if ( empty( $content ) ) {
			$refusal = $body['choices'][0]['message']['refusal'] ?? '';
			if ( $refusal ) {
				return new \WP_Error( 'api_error', $refusal );
			}

			return new \WP_Error( 'api_error', __( 'AI returned an empty response.', 'review-schema' ) );
		}

		return $this->extract_json( $content );
	}

	/**
	 * Build the truncation message for an OpenAI reasoning model.
	 *
	 * Reports the reasoning-token count only when the response actually
	 * carries usage.completion_tokens_details.reasoning_tokens; otherwise
	 * explains the cause without quoting a number.
	 *
	 * @since 3.1.2
	 *
	 * @param array $body Decoded Chat Completions response body.
	 * @return string
	 */
	private function build_reasoning_truncation_message( $body ) {
		$reasoning   = $body['usage']['completion_tokens_details']['reasoning_tokens'] ?? null;
		$recommended = self::format_token_count( self::REASONING_RECOMMENDED_MAX_TOKENS );

		if ( is_int( $reasoning ) && $reasoning >= 0 ) {
			return sprintf(
				/* translators: 1: reasoning tokens used, 2: configured Max Tokens limit, 3: recommended Max Tokens. */
				__( 'AI response was truncated at the Max Tokens limit (%2$s tokens), of which %1$s were used for the model\'s internal reasoning. Reasoning tokens count toward this limit. Review the Max Tokens setting in the AI settings — %3$s or more is recommended for reasoning models.', 'review-schema' ),
				self::format_token_count( $reasoning ),
				self::format_token_count( $this->max_tokens ),
				$recommended
			);
		}

		return sprintf(
			/* translators: 1: configured Max Tokens limit, 2: recommended Max Tokens. */
			__( 'AI response was truncated at the Max Tokens limit (%1$s tokens). This is a reasoning model: its internal reasoning tokens count toward that limit and can leave too little room for the schema. Review the Max Tokens setting in the AI settings — %2$s or more is recommended for reasoning models.', 'review-schema' ),
			self::format_token_count( $this->max_tokens ),
			$recommended
		);
	}

	/**
	 * Format a token count for a plain-text error message.
	 *
	 * number_format_i18n() may return "&nbsp;" as the thousands separator for
	 * some locales; error messages are rendered as text, so decode it.
	 *
	 * @since 3.1.2
	 *
	 * @param int $count Token count.
	 * @return string
	 */
	private static function format_token_count( $count ) {
		return html_entity_decode( number_format_i18n( $count ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Parse Anthropic API response and extract JSON content.
	 *
	 * @since 1.0.0
	 *
	 * @param array|\WP_Error $response HTTP response.
	 *
	 * @return array|\WP_Error Parsed data or WP_Error.
	 */
	private function parse_anthropic_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 ) {
			return $this->build_api_error( $code, $body );
		}

		// Handle truncated responses (output hit the max_tokens limit).
		if ( 'max_tokens' === ( $body['stop_reason'] ?? '' ) ) {
			return new \WP_Error( 'api_error', __( 'AI response was truncated. Increase Max Tokens in the AI settings, or try a simpler schema type.', 'review-schema' ) );
		}

		$content = '';

		foreach ( ( $body['content'] ?? [] ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$content .= $block['text'];
			}
		}

		return $this->extract_json( $content );
	}

	/**
	 * Call the Google Gemini generateContent API.
	 *
	 * @since 1.0.0
	 *
	 * @param string $system_prompt System instructions.
	 * @param string $user_prompt   User prompt.
	 *
	 * @return array|\WP_Error Parsed JSON response or WP_Error.
	 */
	private function call_gemini( $system_prompt, $user_prompt ) {
		// The model ID becomes a URL path segment: refuse anything malformed
		// rather than send a request to an unexpected model.
		if ( ! self::is_valid_model_id( $this->model ) ) {
			return new \WP_Error( 'invalid_model', __( 'The selected Gemini model ID is not valid. Choose a Gemini model in the AI settings.', 'review-schema' ) );
		}

		// The key goes in a header, never the URL: request URLs surface in
		// Query Monitor, server access logs and error messages.
		$url = sprintf(
			// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Bring-your-own-key: the site admin enters the provider key; the WordPress AI Client is not available on the plugin's WP 6.0 minimum.
			'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
			rawurlencode( $this->model )
		);

		$generation_config = [
			'temperature'      => 0.2,
			'maxOutputTokens'  => $this->max_tokens,
			'responseMimeType' => 'application/json',
		];

		// Gemini 3+ should run at the provider's default temperature (1.0).
		if ( self::is_gemini_3_or_later( $this->model ) ) {
			unset( $generation_config['temperature'] );
		}

		$response = wp_remote_post(
			$url,
			[
				'timeout' => $this->timeout,
				'headers' => [
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $this->api_key,
				],
				'body'    => wp_json_encode(
					[
						'contents'          => [
							[
								'role'  => 'user',
								'parts' => [
									[ 'text' => $user_prompt ],
								],
							],
						],
						'systemInstruction' => [
							'parts' => [
								[ 'text' => $system_prompt ],
							],
						],
						'generationConfig'  => $generation_config,
					]
				),
			]
		);

		return $this->parse_gemini_response( $response );
	}

	/**
	 * Parse Google Gemini API response and extract JSON content.
	 *
	 * @since 1.0.0
	 *
	 * @param array|\WP_Error $response HTTP response.
	 *
	 * @return array|\WP_Error Parsed data or WP_Error.
	 */
	private function parse_gemini_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 ) {
			return $this->build_api_error( $code, $body );
		}

		// Handle truncated responses (output hit the max_tokens limit).
		if ( 'MAX_TOKENS' === ( $body['candidates'][0]['finishReason'] ?? '' ) ) {
			return new \WP_Error( 'api_error', __( 'AI response was truncated. Increase Max Tokens in the AI settings, or try a simpler schema type.', 'review-schema' ) );
		}

		$content = $body['candidates'][0]['content']['parts'][0]['text'] ?? '';

		return $this->extract_json( $content );
	}

	/**
	 * Extract JSON from AI response text, handling markdown code fences.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text Raw AI response text.
	 *
	 * @return array|\WP_Error Decoded JSON array or WP_Error.
	 */
	private function extract_json( $text ) {
		/** Strip markdown code fences if present. */
		$text = preg_replace( '/```(?:json)?\s*/i', '', $text );
		$text = trim( $text );

		/**
		 * Sanitize control characters that break JSON parsing.
		 * Replace raw tabs/newlines/carriage returns inside string values
		 * with their escaped equivalents, and strip other control chars.
		 */
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text );

		/** Try direct parse first (fastest path). */
		$decoded = json_decode( $text, true );

		if ( json_last_error() === JSON_ERROR_NONE ) {
			return $decoded;
		}

		/**
		 * Fallback: extract the outermost JSON object from the response.
		 * Uses string-aware balanced-brace matching so stray braces in
		 * surrounding prose or inside string values cannot corrupt the slice.
		 */
		$first_brace = strpos( $text, '{' );

		if ( false !== $first_brace ) {
			$json_str = $this->slice_balanced_object( $text, $first_brace );

			if ( null !== $json_str ) {
				// Remove trailing commas before } or ] (common AI mistake).
				$json_str = preg_replace( '/,\s*([\}\]])/', '$1', $json_str );

				$decoded = json_decode( $json_str, true );

				if ( json_last_error() === JSON_ERROR_NONE ) {
					return $decoded;
				}
			}
		}

		return new \WP_Error(
			'json_parse_error',
			sprintf(
				/* translators: %s: JSON error message */
				__( 'The AI returned data that could not be read (%s). Click Regenerate to try again, or raise Max Tokens in the AI settings if the schema is large.', 'review-schema' ),
				json_last_error_msg()
			)
		);
	}

	/**
	 * Extract a single balanced {...} object starting at the given offset.
	 *
	 * Walks the string tracking brace depth while respecting quoted strings
	 * and escape sequences, so braces inside string values or trailing prose
	 * cannot corrupt the slice. Returns null when no complete object is found
	 * (e.g. the response was truncated mid-object).
	 *
	 * @since 1.0.0
	 *
	 * @param string $text  Source text.
	 * @param int    $start Offset of the opening brace.
	 *
	 * @return string|null The balanced object substring, or null if incomplete.
	 */
	private function slice_balanced_object( $text, $start ) {
		$depth     = 0;
		$in_string = false;
		$escaped   = false;
		$length    = strlen( $text );

		for ( $i = $start; $i < $length; $i++ ) {
			$char = $text[ $i ];

			if ( $in_string ) {
				if ( $escaped ) {
					$escaped = false;
				} elseif ( '\\' === $char ) {
					$escaped = true;
				} elseif ( '"' === $char ) {
					$in_string = false;
				}
				continue;
			}

			if ( '"' === $char ) {
				$in_string = true;
			} elseif ( '{' === $char ) {
				++$depth;
			} elseif ( '}' === $char ) {
				--$depth;
				if ( 0 === $depth ) {
					return substr( $text, $start, $i - $start + 1 );
				}
			}
		}

		return null; // Unbalanced — response was truncated mid-object.
	}
}
