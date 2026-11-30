<?php
/**
 * Modules Initialization Handler
 *
 * Initializes core plugin modules such as Review and Schema.
 *
 * @package Rtrs\Modules
 */

namespace Rtrs\Modules;

use Rtrs\Block\Faq\FaqBlock;
use Rtrs\Helpers\Functions;
use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Modules\Review\ReviewInit;
use Rtrs\Modules\Review\Helpers\ReviewFns;
use Rtrs\Modules\Schema\SchemaInit;
use Rtrs\Modules\Schema\Ajax\SchemaReportAjax;
use Rtrs\Modules\Seo\SeoInit;
use Rtrs\Modules\Aeo\AeoInit;
use Rtrs\Modules\Geo\GeoInit;
use Rtrs\AI\AIInit;
use Rtrs\Supports\Academy\AcademyReview;
use Rtrs\Supports\FluentCart\FluentCartReview;
use Rtrs\Supports\LearnPress\LearnPressReview;
use Rtrs\Supports\SureCart\SureCartReview;
use Rtrs\Supports\LifterLms\LifterLmsReview;
use Rtrs\Supports\TutorLms\TutorLmsReview;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ModulesInit
 *
 * Loads and initializes all enabled plugin modules.
 * Uses the Singleton pattern to prevent multiple initializations.
 */
class ModulesInit {

	/**
	 * Singleton trait.
	 */
	use SingletonTrait;

	/**
	 * ModulesInit constructor.
	 *
	 * Triggers initialization of plugin modules.
	 * Constructor is private to enforce singleton usage.
	 *
	 * @return void
	 */
	private function __construct() {
		$this->init();
	}

	/**
	 * Initialize plugin modules.
	 *
	 * Boots Review and Schema modules.
	 *
	 * @return void
	 */
	public function init() {
		// Review ratings read as 1–5 everywhere (templates, averages, schema,
		// AI, shop bridges, Pro), including values stored before the limit.
		add_filter( 'get_comment_metadata', [ ReviewFns::class, 'filter_rating_meta' ], 10, 4 );

		if ( Functions::review_enabled() ) {
			ReviewInit::getInstance();
		}
		if ( Functions::schema_enabled() ) {
			SchemaInit::getInstance();
		}
		// AI module: always booted — it hosts the editor panels that carry the
		// (non-AI) SEO/AEO/GEO report and the schema preview. Its AI-only parts
		// (generation REST routes, AI schema output, classic AI metabox) check
		// `ai_enabled` themselves. Not tied to the Schema module: it also powers
		// FAQ content generation.
		AIInit::getInstance();

		// SEO / AEO / GEO are content-analysis channels, not schema output: they
		// score titles, headings, links, answerability and generative readiness.
		// They are booted unconditionally for the same reason as the AI module
		// above — they were previously nested inside SchemaInit, so turning the
		// Schema module off silently unregistered their REST routes and the
		// editor panel's requests 404'd while its buttons stayed clickable.
		// Inside, SEO Metadata Management (meta description output, sync) and SEO/AEO/GEO
		// Analysis (analyzers, H1 probe) register only while their switch is ON;
		// the REST routes stay registered and are refused by ModuleSwitch.
		ModuleSwitch::init();
		// Editor report (schema + SEO/AEO/GEO): needed while either module is ON.
		if ( is_admin() && ( Functions::schema_enabled() || ModuleSwitch::analysis_enabled() ) ) {
			SchemaReportAjax::getInstance();
		}
		SeoInit::getInstance();
		AeoInit::getInstance();
		GeoInit::getInstance();

		FaqBlock::getInstance();

		// Third-party plugin support.
		if ( Functions::review_enabled() && Functions::is_plugin_active( 'tutor/tutor.php' ) ) {
			TutorLmsReview::getInstance();
		}
		if ( Functions::review_enabled() && Functions::is_plugin_active( 'learnpress/learnpress.php' ) ) {
			LearnPressReview::getInstance();
		}
		if ( Functions::review_enabled() && Functions::is_plugin_active( 'lifterlms/lifterlms.php' ) ) {
			LifterLmsReview::getInstance();
		}
		if ( Functions::review_enabled() && Functions::is_plugin_active( 'academy/academy.php' ) ) {
			AcademyReview::getInstance();
		}
		if ( Functions::review_enabled() && Functions::is_plugin_active( 'fluent-cart/fluent-cart.php' ) ) {
			FluentCartReview::getInstance();
		}
		if ( Functions::review_enabled() && Functions::is_plugin_active( 'surecart/surecart.php' ) ) {
			SureCartReview::getInstance();
		}
	}
}
