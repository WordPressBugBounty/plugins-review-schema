<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Rtrs\AI\AIClient;

/*
 * Model dropdown catalog policy (all providers). Listed: generally available,
 * stable text-generation models that work with the request format AIClient
 * sends (OpenAI Chat Completions + json_object, Anthropic Messages, Gemini
 * generateContent) and that the provider does not mark legacy, preview,
 * deprecated or shutdown-scheduled. Order, display-only:
 *   1. The model the provider recommends (labelled Recommended).
 *   2. Other models in the provider's current lineup.
 *   3. Older models outside the current lineup (labelled Older) — still
 *      supported, not deprecated.
 * Within a group: newest provider version first; same version, larger tier first.
 * A saved model that is no longer listed keeps working (shut-down models are
 * remapped via AIClient::MODEL_SHUTDOWNS) and the field shows its raw ID.
 *
 * OpenAI current lineup (models page "Flagship"): gpt-6-astra, gpt-6.1-sol, gpt-6-luna.
 */
$rtrs_openai_models = [
	'gpt-6-astra'   => esc_html__( 'GPT-6 Astra (Recommended)', 'review-schema' ),
	'gpt-6.1-sol'   => esc_html__( 'GPT-6.1 Sol', 'review-schema' ),
	'gpt-6-luna'    => esc_html__( 'GPT-6 Luna', 'review-schema' ),
	'gpt-6-sol'     => esc_html__( 'GPT-6 Sol (Older)', 'review-schema' ),
	'gpt-5.6-sol'   => esc_html__( 'GPT-5.6 Sol (Older)', 'review-schema' ),
	'gpt-5.6-terra' => esc_html__( 'GPT-5.6 Terra (Older)', 'review-schema' ),
	'gpt-5.6-luna'  => esc_html__( 'GPT-5.6 Luna (Older)', 'review-schema' ),
	'gpt-5.5'       => esc_html__( 'GPT-5.5 (Older)', 'review-schema' ),
	'gpt-5.4'       => esc_html__( 'GPT-5.4 (Older)', 'review-schema' ),
	'gpt-5.4-mini'  => esc_html__( 'GPT-5.4 Mini (Older)', 'review-schema' ),
	'gpt-5.2'       => esc_html__( 'GPT-5.2 (Older)', 'review-schema' ),
	'gpt-5'         => esc_html__( 'GPT-5 (Older)', 'review-schema' ),
	'gpt-5-mini'    => esc_html__( 'GPT-5 Mini (Older)', 'review-schema' ),
	'gpt-4.1'       => esc_html__( 'GPT-4.1 (Older)', 'review-schema' ),
	'gpt-4.1-mini'  => esc_html__( 'GPT-4.1 Mini (Older)', 'review-schema' ),
	'gpt-4o'        => esc_html__( 'GPT-4o (Older)', 'review-schema' ),
	'gpt-4o-mini'   => esc_html__( 'GPT-4o Mini (Older)', 'review-schema' ),
];

// OpenAI models whose reasoning tokens count toward Max Tokens (drives the notice below).
$rtrs_reasoning_models = array_values( array_filter( array_keys( $rtrs_openai_models ), [ AIClient::class, 'is_reasoning_model' ] ) );

$rtrs_options = [
	'general_section'      => [
		'title' => esc_html__( 'General AI Settings', 'review-schema' ),
		'type'  => 'title',
	],
	'ai_enabled'           => [
		'title'       => esc_html__( 'Use AI provider (your API key)', 'review-schema' ),
		'label'       => esc_html__( 'Allow', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => '',
		'description' => esc_html__( 'Turns SchemaEngine AI\'s built-in AI provider on or off. MCP integrations are not affected: MCP tools keep working when this is off, subject to their own permissions, modules and license.', 'review-schema' ),
	],
	// Missing key = on (AiSchemaOutput::render_enabled()); 'no' keeps saved AI schema but stops it printing.
	'render_ai_schema'     => [
		'title'       => esc_html__( 'Render AI-generated Schema', 'review-schema' ),
		'label'       => esc_html__( 'Enable', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => 'yes',
		'description' => esc_html__( 'Control whether previously generated AI schemas are rendered on the frontend. When enabled, saved AI schemas take priority over manual and automatic schemas.', 'review-schema' ),
	],
	'ai_output_notice'     => [
		'type'         => 'html',
		'html_content' => '<div class="rtrs-field-notice rtrs-ai-output-notice" style="background:#fef7e0;border-left:3px solid #e37400;padding:8px 12px;border-radius:4px;font-size:13px;color:#6b5900;">'
			. '<p style="margin:0 0 6px;"><strong>' . esc_html__( 'Important:', 'review-schema' ) . '</strong> '
			. esc_html__( 'Disabling the AI provider prevents new AI schema generation using your API key. Previously generated AI schemas will continue to be used on the frontend as long as \'Render AI-generated Schema\' is enabled.', 'review-schema' )
			. '</p>'
			. '<p style="margin:0;">' . esc_html__( 'To use manual or automatic schema instead, disable \'Render AI-generated Schema\'. You can also delete the saved AI schema from the respective post or page.', 'review-schema' ) . '</p>'
			. '</div>',
	],
	// No API key needed with MCP; the link (MCP Setup) only for users who can open it.
	'mcp_notice'           => [
		'type'         => 'html',
		'html_content' => '<div class="rtrs-field-notice rtrs-mcp-key-notice" style="background:#f0f6fc;border-left:3px solid #2271b1;padding:8px 12px;border-radius:4px;font-size:13px;color:#1d2327;">'
			. esc_html__( 'Using MCP? You don\'t need an AI provider API key. Claude or another MCP app uses its own AI to write schema, FAQs and improvement suggestions, and — with SchemaEngine AI Pro — SEO titles and descriptions. SchemaEngine AI checks everything and saves it.', 'review-schema' )
			. ( '' !== \Rtrs\Controllers\Admin\AdminSettings::mcp_setup_url()
				? ' <a href="' . esc_url( \Rtrs\Controllers\Admin\AdminSettings::mcp_setup_url() ) . '">' . esc_html__( 'Set up MCP', 'review-schema' ) . '</a>'
				: '' )
			. '</div>',
	],

	'api_section'          => [
		'title'   => esc_html__( 'API Configuration', 'review-schema' ),
		'type'    => 'title',
		'depends' => [
			'on' => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
	'api_provider'         => [
		'title'       => esc_html__( 'API Provider', 'review-schema' ),
		'type'        => 'select',
		'default'     => 'openai',
		'options'     => [
			'openai'    => esc_html__( 'OpenAI', 'review-schema' ),
			'anthropic' => esc_html__( 'Anthropic (Claude)', 'review-schema' ),
			'gemini'    => esc_html__( 'Google Gemini', 'review-schema' ),
		],
		'description' => esc_html__( 'Select the AI provider for schema generation.', 'review-schema' ),
		'depends'     => [
			'on' => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
	'openai_api_key'       => [
		'title'       => esc_html__( 'OpenAI API Key', 'review-schema' ),
		'type'        => 'password',
		'default'     => '',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Enter your OpenAI API key.', 'review-schema' ),
		'depends'     => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.api_provider',
					'value'     => 'openai',
					'condition' => '=',
				],
			],
		],
	],
	'openai_model'         => [
		'title'       => esc_html__( 'OpenAI Model', 'review-schema' ),
		'type'        => 'select',
		'default'     => AIClient::DEFAULT_OPENAI_MODEL,
		'options'     => $rtrs_openai_models,
		'description' => esc_html__( 'Select the OpenAI model to use.', 'review-schema' ),
		'depends'     => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.api_provider',
					'value'     => 'openai',
					'condition' => '=',
				],
			],
		],
	],
	'anthropic_api_key'    => [
		'title'       => esc_html__( 'Anthropic API Key', 'review-schema' ),
		'type'        => 'password',
		'default'     => '',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Enter your Anthropic API key.', 'review-schema' ),
		'depends'     => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.api_provider',
					'value'     => 'anthropic',
					'condition' => '=',
				],
			],
		],
	],
	'anthropic_model'      => [
		'title'       => esc_html__( 'Anthropic Model', 'review-schema' ),
		'type'        => 'select',
		'default'     => AIClient::DEFAULT_ANTHROPIC_MODEL,
		// Order: see the note above $rtrs_openai_models. Current: Opus 5.5 (Recommended), Sonnet 5.5,
		// Haiku 5.5, Fable 5.1.
		// Newer Claude models think by default; thinking counts toward Max Tokens.
		'options'     => [
			'claude-opus-5-5'            => esc_html__( 'Claude Opus 5.5 (Recommended)', 'review-schema' ),
			'claude-sonnet-5-5'          => esc_html__( 'Claude Sonnet 5.5', 'review-schema' ),
			'claude-haiku-5-5'           => esc_html__( 'Claude Haiku 5.5', 'review-schema' ),
			'claude-fable-5-1'           => esc_html__( 'Claude Fable 5.1', 'review-schema' ),
		],
		'description' => esc_html__( 'Select the Anthropic model to use.', 'review-schema' ),
		'depends'     => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.api_provider',
					'value'     => 'anthropic',
					'condition' => '=',
				],
			],
		],
	],
	'gemini_api_key'       => [
		'title'       => esc_html__( 'Gemini API Key', 'review-schema' ),
		'type'        => 'password',
		'default'     => '',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Enter your Google Gemini API key.', 'review-schema' ),
		'depends'     => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.api_provider',
					'value'     => 'gemini',
					'condition' => '=',
				],
			],
		],
	],
	'gemini_model'         => [
		'title'       => esc_html__( 'Gemini Model', 'review-schema' ),
		'type'        => 'select',
		'default'     => AIClient::DEFAULT_GEMINI_MODEL,
		// Order: see the note above $rtrs_openai_models. Current: 3.8 Flash (Recommended), 3.5 Flash-Lite.
		// Older: 3.6 Flash (Google: "previous-generation"). Not listed: 3.1 Flash-Lite (shuts down
		// 2027-05-07), 3.1 Pro / 3 Flash (preview), 2.5 family (limited access).
		'options'     => [
			'gemini-3.8-flash'       => esc_html__( 'Gemini 3.8 Flash (Recommended)', 'review-schema' ),
			'gemini-3.5-flash-lite'  => esc_html__( 'Gemini 3.5 Flash Lite (Lower cost)', 'review-schema' ),
			'gemini-3.6-flash'       => esc_html__( 'Gemini 3.6 Flash (Older)', 'review-schema' ),
		],
		'description' => esc_html__( 'Select the Google Gemini model to use.', 'review-schema' ),
		'depends'     => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.api_provider',
					'value'     => 'gemini',
					'condition' => '=',
				],
			],
		],
	],
	'max_tokens'           => [
		'title'       => esc_html__( 'Max Tokens', 'review-schema' ),
		'type'        => 'number',
		'default'     => 4096,
		'class'       => 'small-text',
		'description' => esc_html__( 'Maximum number of tokens for the AI response. Higher values allow longer/more detailed schema output but cost more. Default: 4096.', 'review-schema' ),
		'depends'     => [
			'on' => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
	'reasoning_notice'     => [
		'title'        => esc_html__( 'Reasoning Model Notice', 'review-schema' ),
		'type'         => 'html',
		'html_content' => '<div class="rtrs-field-notice" style="background:#fef7e0;border-left:3px solid #e37400;padding:8px 12px;border-radius:4px;font-size:13px;color:#6b5900;">'
			. esc_html(
				sprintf(
					/* translators: %s: recommended Max Tokens value. */
					__( 'The selected OpenAI model is a reasoning model. Its internal reasoning tokens count toward the Max Tokens limit, so a low limit can leave too little room for the schema and the output may be incomplete. A limit of %s or more is recommended. Your Max Tokens value is always sent exactly as configured.', 'review-schema' ),
					number_format_i18n( AIClient::REASONING_RECOMMENDED_MAX_TOKENS )
				)
			)
			. '</div>',
		// Visible only with AI on, for an OpenAI reasoning model with Max Tokens below the recommendation.
		'depends'      => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.api_provider',
					'value'     => 'openai',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.openai_model',
					'value'     => $rtrs_reasoning_models,
					'condition' => 'includes',
				],
				[
					'field'     => 'rtrs_ai_settings.max_tokens',
					'value'     => AIClient::REASONING_RECOMMENDED_MAX_TOKENS,
					'condition' => '<',
				],
			],
		],
	],

	'schema_gen_section'   => [
		'title'   => esc_html__( 'Schema Generation', 'review-schema' ),
		'type'    => 'title',
		// Visible only when global Schema output AND AI are both enabled.
		'depends' => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.schema_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
	'confidence_threshold' => [
		'title'       => esc_html__( 'Confidence Threshold', 'review-schema' ),
		'type'        => 'number',
		'default'     => 60,
		'class'       => 'small-text',
		'description' => esc_html__( 'If AI confidence is below this threshold (0-100), it will fallback to generic WebPage schema.', 'review-schema' ),
		// Visible only when global Schema output AND AI are both enabled.
		'depends'     => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.schema_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
	'faq_count'            => [
		'title'       => esc_html__( 'FAQ Count', 'review-schema' ),
		'type'        => 'number',
		'default'     => 8,
		'class'       => 'small-text',
		'description' => esc_html__( 'Number of FAQs to auto-generate for FAQ content (also applies to FAQPage schema when enabled).', 'review-schema' ),
		// Visible only when global Schema output AND AI are both enabled.
		'depends'     => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.schema_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],

	'auto_gen_section'     => [
		'title'   => esc_html__( 'Auto-Generation', 'review-schema' ),
		'type'    => 'title',
		// Visible only when global Schema output AND AI are both enabled.
		'depends' => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.schema_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
	'auto_generate'        => [
		'title'       => esc_html__( 'Auto-Generate', 'review-schema' ),
		'label'       => esc_html__( 'Enable', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => '',
		'is_pro'      => true,
		'description' => esc_html__( 'Automatically generate schema with AI in the background for post types that have Apply Schema Automatically enabled in Schema > Post Types Schema.', 'review-schema' ),
		// Visible only when global Schema output AND AI are both enabled.
		'depends'     => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.schema_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
	'reset_batch'          => [
		'title'        => esc_html__( 'Reset Auto-Generation', 'review-schema' ),
		'type'         => 'html',
		'is_pro'       => true,
		'html_content' => '<a style="font-size: 14px;" href="' . esc_url( wp_nonce_url( admin_url( 'admin.php?page=review-schema&tab=ai&rtrs_reset_batch=1' ), 'rtrs_reset_ai_batch' ) . '#/ai' ) . '">'
			. esc_html__( 'Reset & Re-run Auto-Generation', 'review-schema' )
			. '</a><p class="description" style="font-size: 14px;">'
			. esc_html__( 'Re-runs AI schema generation for every eligible published post that does not yet have an AI-generated schema. This clears the batch completion flag, cancels any scheduled run, and starts a fresh background batch via WP-Cron (about one post every 30 seconds). Posts that already have a saved AI schema are skipped — delete the schema from the post first if you want to regenerate it.', 'review-schema' )
			. '</p><p class="description" style="font-size: 14px;"><a target="_blank" rel="noopener noreferrer" href="'
			. esc_url( 'https://schemaengineai.com/docs/docs/ai-settings/' )
			. '">' . esc_html__( 'Learn more about AI auto-generation →', 'review-schema' ) . '</a></p>',
		// Visible only when Schema output, AI, and Auto-Generate are all enabled.
		'depends'      => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.schema_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.auto_generate',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
	'auto_gen_progress'    => [
		'title'   => esc_html__( 'Auto-Generation Progress', 'review-schema' ),
		'type'    => 'auto_gen_progress',
		'is_pro'  => true,
		// Visible only when Schema output, AI, and Auto-Generate are all enabled.
		'depends' => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.schema_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.ai_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_ai_settings.auto_generate',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
];

return apply_filters( 'rtrs_ai_settings_options', $rtrs_options );
